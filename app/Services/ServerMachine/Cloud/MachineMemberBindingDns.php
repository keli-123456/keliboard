<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Only update existing managed records, after manual confirmation or signed, accepted first-build handoff. */
final class MachineMemberBindingDns
{
    private ?array $dispatch = null;

    public function __construct(private MachineFailoverServiceRegistry $services, private MachineFailoverManagedDns $managed,
        private MachineMemberIpv6Sync $ipv6, private DnsProviderClient $provider) {}

    public function assertIdle(Member $member): void
    {
        if (Instance::whereIn('status',['unbound','dns_pending'])->whereIn('policy_id',
            Member::where('service_id',$member->service_id)->whereKeyNot($member->id)->select('policy_id'))->exists())
            throw new CloudException('binding_incomplete');
        if (Schema::hasTable(MachineEntryDomainChange::TABLE) && DB::table(MachineEntryDomainChange::TABLE)
            ->where('service_id',$member->service_id)->whereNotNull('pending_set')->exists()) throw new CloudException('entry_change_pending');
        if (Schema::hasTable(MachineMemberIpv6Sync::RECORDS) && DB::table(MachineMemberIpv6Sync::RECORDS)
            ->where('member_id',$member->id)->where('state','!=','verified')->exists()) throw new CloudException('ipv6_ownership_unconfirmed');
        if ($binding = $this->managed->find($member->service_id)) {
            $pin = $binding->payload['pin'];
            MachineManagedDnsTtl::assertSettled($pin['set_id']);
            if (MachineFailoverPool::conflicts($member->service_id,$pin['hostname'])) throw new CloudException('dns_writer_busy');
        }
    }

    private function peer(Member $m)
    {
        return DB::table(MachineFailoverMemberDns::TABLE)->where('service_id',$m->service_id)->where('member_id',$m->id);
    }

    private function v6(Member $m,int $set)
    {
        return DB::table(MachineMemberIpv6Sync::RECORDS)->where('set_id',$set)->where('member_id',$m->id);
    }

    public function prior(Member $m,Instance $old,int $revision,int $admin): ?array
    {
        $this->assertIdle($m);
        $binding = $this->managed->find($m->service_id);
        if (!$binding) {
            if (Schema::hasTable('v2_machine_failover_dns_slot') && DB::table('v2_machine_failover_dns_slot')->where('member_id',$m->id)->exists())
                throw new CloudException('rebind_dns_bound');
            return null;
        }
        $snapshot = $this->services->snapshot($m->service_id,$revision);
        if (!app(MachineNativeDnsAdmission::class)->available()) throw new CloudException('migration_required');
        $pin = $binding->payload['pin'];
        $set = DnsSet::where('service_id',$m->service_id)->findOrFail($pin['set_id']);
        $service = Service::findOrFail($m->service_id);
        $first = MachineTemplateRebind::entry($service);
        if ($first) {
            // A staged anchor no longer has an active source. Its verified plan pins the still-published A.
            MachineTemplateRebind::review($service,$first,$admin,$binding->id);
            $saved = $first['dns'];
            if ($first['rebind']['member'] === $m->id || $saved['set'] !== $set->id
                || $saved['scope'] !== MachineMemberIpv6Sync::scope($set)
                || $saved['anchor_ttl'] !== ($binding->payload['publication_ttl'] ?? $pin['ttl'])
                || $saved['digest'] !== $this->managed->submissionProof($m->service_id,$binding->id,$admin))
                throw new CloudException('managed_dns_scope_changed');
            $primaryIp = $saved['anchor_ip'];
        } else {
            $this->managed->entryPolicy($binding,$admin,$snapshot);
            $primaryIp = app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$pin['member_id']]['addresses']['A'];
        }
        $anchor = $pin['member_id'] === $m->id;
        $peer = $this->peer($m)->first();
        if ($anchor === (bool)$m->auto_joined_at || ($anchor && $peer)
            || (!$anchor && (!$peer || !$peer->verified_at || !$peer->record_id || $peer->task_id !== $old->task_id
                || $peer->scope_hash !== MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($pin))
                || $peer->published_ip !== $old->ip || $peer->desired_ip !== $old->ip)))
            throw new CloudException('member_dns_unconfirmed');
        $ttl = $anchor ? ($binding->payload['publication_ttl'] ?? $pin['ttl']) : (int)($peer->publication_ttl ?? $pin['ttl']);
        if ($set->ttl !== $ttl) throw new CloudException('member_dns_scope_changed');
        $records = ['A'=>['id'=>$anchor ? $pin['id'] : $peer->record_id,'from'=>$old->ip]];
        $v6 = $this->v6($m,$set->id)->first();
        $sync = DB::table(MachineMemberIpv6Sync::SETTINGS)->where('set_id',$set->id)->first();
        if ($v6) {
            if (!$v6->record_id || !$v6->address || empty($sync->enabled) || $sync->scope_hash !== MachineMemberIpv6Sync::scope($set)
                || (int)($v6->publication_ttl ?? $set->ttl) !== $ttl) throw new CloudException('ipv6_ownership_unconfirmed');
            $records['AAAA'] = ['id'=>$v6->record_id,'from'=>$v6->address];
        }
        return ['binding'=>$binding->id,'digest'=>MachineFailoverManagedDns::bindingDigest($binding),'admin'=>$admin,
            'anchor_ip'=>$primaryIp,'anchor_ttl'=>$binding->payload['publication_ttl'] ?? $pin['ttl'],
            'anchor'=>$anchor,'set'=>$set->id,'scope'=>MachineMemberIpv6Sync::scope($set),'generation'=>(int)($sync->generation ?? 0),
            'records'=>$records,'previous_task'=>$old->task_id];
    }

    public function hold(array $plan,Member $member,Instance $owner,Service $service): void
    {
        $set = DnsSet::findOrFail($plan['set']);
        $addresses = app(MachineNativeDnsAdmission::class)->sourcePin(Policy::findOrFail($owner->policy_id),$owner)['addresses'];
        $preview = ['hostname'=>$set->hostname,'ttl'=>$set->ttl,'addresses'=>[]];
        foreach ($plan['records'] as $family=>$r) {
            if (empty($addresses[$family])) throw new CloudException('native_address_required');
            $preview['addresses'][] = ['type'=>$family,'from'=>$r['from'],'to'=>$addresses[$family]];
        }
        $plan['context'] = $this->services->fingerprint($this->services->snapshot($service->id,$service->revision));
        $preview['confirmation'] = MachineFailoverHandoverEvidence::hash([$plan,$member->id,$owner->id,$preview]);
        $plan['preview'] = $preview;
        // A pending source cannot be picked up by automatic publication or a new replacement.
        $owner->fill(['status'=>'dns_pending','active_policy_id'=>null,'verification'=>['binding_dns'=>$plan]])->save();
    }

    private function pending(callable $check,array $input,int $admin,DnsSet $set,?object $auto): array
    {
        [$m,$policy,$i] = $check();
        $plan = $i->verification['binding_dns'] ?? [];
        if ($i->status !== 'dns_pending' || $i->active_policy_id || ($plan['admin'] ?? null) !== $admin
            || ($plan['preview']['confirmation'] ?? null) !== $input['confirmation'] || $plan['set'] !== $set->id
            || $plan['scope'] !== MachineMemberIpv6Sync::scope($set)
            || $plan['generation'] !== (int)DB::table(MachineMemberIpv6Sync::SETTINGS)->where('set_id',$set->id)->value('generation')
            || (!$auto && $plan['digest'] !== $this->managed->submissionProof($m->service_id,$plan['binding'],$admin)))
            throw new CloudException('config_changed');
        $this->assertIdle($m);
        $snapshot = $this->services->snapshot($m->service_id,$input['expected_revision']);
        $task = Task::findOrFail($i->task_id);
        if ($plan['context'] !== $this->services->fingerprint($snapshot))
            throw new CloudException('source_identity_changed');
        $batch = [];
        if ($auto) {
            $proof = $plan['rebind'] ?? throw new CloudException('binding_incomplete');
            if ($plan['context'] !== $auto->context_hash || $plan['digest'] !== $proof['digest']
                || !MachineTemplateRebind::ready($m,$i,$task,$proof)) throw new CloudException('source_identity_changed');
            $this->managed->assertAutomaticRebind($m->service_id,$proof,$auto);
            $batch = MachineTemplateRebind::idleBatch(Service::findOrFail($m->service_id),$admin,$auto->binding_id);
        } elseif (!MachineFailoverSourceAdmission::rebound($m,$i,$task)) throw new CloudException('source_identity_changed');
        $candidate = clone $i;
        $candidate->fill(['status'=>'active','active_policy_id'=>$policy->id]);
        $ips = app(MachineNativeDnsAdmission::class)->sourcePin($policy,$candidate)['addresses'];
        $machine = ServerMachine::findOrFail($m->machine_id);
        $read = fn () => app(MachineAddressInventory::class)->snapshots([$machine],true)[$machine->id][$i->installation_id] ?? [];
        $report = $auto ? MachineFailoverAcceptedReports::forDnsObservation($m->policy_id, $read) : $read();
        $reported = array_column(array_filter($report['ips'] ?? [],fn($r)=>($r['observed'] ?? true) === false),'ip');
        if (($report['installation_id'] ?? null) !== $i->installation_id || ($report['at'] ?? 0) < time()-180
            || $report['at'] > time()+30 || ($report['runtime']['binary_sha256'] ?? null) !== $i->binary_sha256
            || ($report['runtime']['version'] ?? null) !== $i->version || array_diff($ips,$reported))
            throw new CloudException('source_agent_unverified');
        foreach ($plan['preview']['addresses'] as $change) {
            if (($ips[$change['type']] ?? null) !== $change['to']) throw new CloudException('source_identity_changed');
        }
        return [$m,$i,$plan,$snapshot,$batch];
    }

    public function sync(array $input,int $admin,callable $check,?object $auto = null): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        if (!app(MachineNativeDnsAdmission::class)->available()) throw new CloudException('migration_required');
        $set = DnsSet::where('service_id',$input['service_id'])->first() ?? throw new CloudException('config_changed');
        return $this->ipv6->locked($set,function (DnsSet $set) use ($input,$admin,$check,$auto) {
            $pending = fn () => $this->pending($check,$input,$admin,$set,$auto);
            [$m,$owner,$plan] = DB::transaction($pending);
            $credential = MachineDnsCredential::findOrFail($set->credential_id);
            $binding = $this->managed->find($m->service_id);
            $pin = $binding->payload['pin'];
            if (!MachineIntentJson::same(MachineFailoverManagedDns::memberAllowance($m->service_id) ?? [],MachineFailoverMemberDns::scope($pin)))
                throw new CloudException('managed_dns_scope_changed');
            if ($credential->provider !== $set->provider || $credential->revision !== $set->credential_revision
                || DB::table('v2_machine_dns_binding')->where('enabled',true)->where('hostname',$set->hostname)->exists())
                throw new CloudException('dns_writer_busy');
            $wire = $set->toArray();
            $read = fn () => $this->provider->inspectRecordSet($credential,$wire);
            $before = $read();
            $changes = $plan['preview']['addresses'];
            $rows = $this->verifyInventory($set,$m,$pin,$plan,$before);
            foreach ($changes as $change) {
                $family = $change['type'];
                $record = $rows[$family];
                if ($record['content'] === $change['to']) continue;
                // Persist intent before network I/O. After an ambiguous reply only a readback may advance this family.
                DB::transaction(function () use ($pending,$family,$admin) {
                    [, $i,$p] = $pending();
                    if (isset($p['sent'][$family])) throw new CloudException('dns_outcome_unknown');
                    $p['sent'][$family] = ['admin_id'=>$admin,'at'=>time()];
                    $i->fill(['verification'=>['binding_dns'=>$p] + $i->verification])->save();
                });
                $after = array_replace($record,['content'=>$change['to'],'marker'=>$pin['slot_marker']]);
                $action = ['kind'=>'update','before'=>$record,'after'=>$after];
                $this->dispatch = [$credential->id,$credential->revision,$wire,$action];
                try { $id = $this->provider->syncReboundAddress($credential,$wire,$action,$this); }
                finally { $this->dispatch = null; }
                $plan['sent'][$family] = true;
                $inventory = $read();
                $before = array_column($before,null,'id');
                $before[$record['id']]['content'] = $change['to'];
                if ($id !== $record['id'] || !MachineIntentJson::same($before,array_column($inventory,null,'id')))
                    throw new CloudException('dns_outcome_unknown');
                $rows = $this->verifyInventory($set,$m,$pin,$plan,$inventory);
                $before = $inventory;
            }
            return DB::transaction(function () use ($pending,$set,$admin,$binding,$before,$auto) {
                [$m,$i,$p,$snapshot,$batch] = $pending();
                if (!$p['anchor'] && $this->peer($m)->where('record_id',$p['records']['A']['id'])
                    ->where('task_id',$p['previous_task'])->where('published_ip',$p['records']['A']['from'])
                    ->where('desired_ip',$p['records']['A']['from'])->update(['task_id'=>$i->task_id,'desired_ip'=>$i->ip,
                        'published_ip'=>$i->ip,'verified_at'=>time()]) !== 1) throw new CloudException('member_dns_unconfirmed');
                foreach ($p['preview']['addresses'] as $c) {
                    if ($c['type'] === 'AAAA' && $c['from'] !== $c['to'] && $this->v6($m,$set->id)
                        ->where('record_id',$p['records']['AAAA']['id'])->where('state','verified')->where('address',$c['from'])
                        ->update(['address'=>$c['to']]) !== 1) throw new CloudException('ipv6_ownership_unconfirmed');
                }
                $p['verified_at'] = time();
                $i->fill(['verification'=>['binding_dns'=>$p] + $i->verification,'active_policy_id'=>$m->policy_id,'status'=>'active'])->save();
                app(MachineInstanceOwnership::class)->assertExclusive(Policy::findOrFail($m->policy_id));
                $this->managed->completeRebind($binding,$snapshot,$admin,$before,$auto,$p['rebind'] ?? null);
                $service = Service::findOrFail($m->service_id);
                if ($batch) {
                    // Only advance the queued members' anchor receipt after the verified readback.
                    $next = $this->managed->find($service->id);
                    if (!$next || !MachineIntentJson::same($binding->payload['pin'],$next->payload['pin'])
                        || $next->context_hash !== $p['context'] || $next->admin_id !== $admin)
                        throw new CloudException('managed_dns_scope_changed');
                    foreach ($batch as $id => [,,,,$dns]) {
                        if ($dns['anchor'] || $dns['anchor_ip'] !== $p['anchor_ip'] || $dns['scope'] !== $p['scope'])
                            throw new CloudException('managed_dns_scope_changed');
                        $batch[$id][4] = ['binding'=>$next->id,'digest'=>MachineFailoverManagedDns::bindingDigest($next),
                            'anchor_ip'=>$p['anchor'] ? $i->ip : $p['anchor_ip']] + $dns;
                    }
                    MachineTemplateRebind::restage($service,$batch,$p['context'],$admin);
                }
                return $this->services->present($service);
            });
        });
    }

    private function verifyInventory(DnsSet $set,Member $m,array $pin,array $plan,array $inventory): array
    {
        $byId = array_column($inventory,null,'id');
        if (count($byId) !== count($inventory) || in_array('CNAME',array_column($inventory,'type'),true))
            throw new CloudException('dns_foreign_record');
        // Check all A owners before the first write, including on recovery of a partially applied change.
        $other = array_values(array_filter($inventory,fn ($r)=>$r['type'] === 'A' && $r['id'] !== $plan['records']['A']['id']));
        if (!$plan['anchor']) {
            $primary = $byId[$pin['id']] ?? null;
            if (!$primary || $primary['content'] !== $plan['anchor_ip'] || $primary['hostname'] !== $set->hostname
                || $primary['type'] !== 'A' || $primary['line'] !== 'default' || $primary['ttl'] !== $plan['anchor_ttl']
                || $primary['locked'] || $primary['proxied'] || hash('sha256',$primary['marker']) !== $pin['remark_hash'])
                throw new CloudException('managed_dns_identity_changed');
            $other = array_values(array_filter($other,fn ($r)=>$r['id'] !== $pin['id']));
        }
        $hash = MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($pin));
        foreach (DB::table(MachineFailoverMemberDns::TABLE)->where('service_id',$m->service_id)->where('member_id','!=',$m->id)->get() as $peer) {
            if ($peer->scope_hash !== $hash || !$peer->verified_at || $peer->published_ip !== $peer->desired_ip)
                throw new CloudException('member_dns_unconfirmed');
            $other = MachineFailoverMemberDns::removePeer($other,$peer,$pin);
        }
        if ($other && $set->provider !== 'cloudflare') throw new CloudException('dns_foreign_record');
        $result = [];
        foreach ($plan['preview']['addresses'] as $c) {
            $family = $c['type'];
            $row = $byId[$plan['records'][$family]['id']] ?? null;
            if (!$row || $row['hostname'] !== $set->hostname || $row['type'] !== $family || $row['line'] !== 'default'
                || $row['ttl'] !== $set->ttl || $row['locked'] || $row['proxied']
                || ($row['content'] !== $c['from'] && (!isset($plan['sent'][$family]) || $row['content'] !== $c['to'])))
                throw new CloudException('dns_ownership_changed');
            foreach ($inventory as $other) {
                if ($other['id'] !== $row['id'] && $other['type'] === $family && in_array($other['content'],[$c['from'],$c['to']],true))
                    throw new CloudException('dns_shared_address');
            }
            if ($family === 'AAAA') {
                $receipt = $this->v6($m,$set->id)->first();
                if (!$receipt || $receipt->address !== $c['from'] || $receipt->record_id !== $row['id'] || $receipt->state !== 'verified')
                    throw new CloudException('ipv6_ownership_unconfirmed');
                $receipt->address = $row['content'];
                $this->ipv6->exact($set,$receipt,$inventory);
            } elseif ($plan['anchor']) {
                if ($row['id'] !== $pin['id'] || hash('sha256',$row['marker']) !== $pin['remark_hash']) throw new CloudException('managed_dns_identity_changed');
            } else {
                $peer = $this->peer($m)->first();
                if (!$peer || !$peer->verified_at || $peer->scope_hash !== $hash || $peer->task_id !== $plan['previous_task'] || $peer->record_id !== $row['id']
                    || $peer->published_ip !== $c['from'] || $peer->desired_ip !== $c['from']) throw new CloudException('member_dns_unconfirmed');
                $peer->published_ip = $row['content'];
                MachineFailoverMemberDns::removePeer($inventory,$peer,$pin);
            }
            $result[$family] = $row;
        }
        return $result;
    }

    public function consume(MachineDnsCredential $credential,array $set,array $action): void
    {
        if ($this->dispatch !== [$credential->id,$credential->revision,$set,$action]) throw new CloudException('orchestration_disabled');
        $this->dispatch = null;
    }
}
