<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverHandoverGrant;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverMemberDns
{
    public const TABLE = 'v2_failover_member_a';
    private ?array $dispatch = null;

    public function __construct(private DnsProviderClient $provider) {}

    public static function scope(array $pin): array
    {
        return array_intersect_key($pin, array_flip(['set_id','set_revision','credential_id','credential_revision','hostname','ttl','id','member_id','provider','zone']));
    }

    public static function matchesProvider(array $pin, string $provider, ?string $zone): bool
    {
        // Existing Aliyun receipts predate provider pins. They must never authorize a Cloudflare zone.
        return ($pin['provider'] ?? 'aliyun') === $provider && ($provider === 'aliyun'
            || ($provider === 'cloudflare' && is_string($zone) && preg_match('/^[a-f0-9]{32}$/D',$zone) && ($pin['zone'] ?? null) === $zone));
    }

    public static function marker(string $hash, int $member): string
    {
        return 'keli-set-'.substr(hash('sha256',$hash.':'.$member),0,48);
    }

    public static function assertAnchorReady(array $snapshot, array $pin): void
    {
        MachineManagedDnsTtl::assertSettled($pin['set_id'], $pin['id']);
        if (Schema::hasTable(MachineMemberIpv6Sync::SETTINGS))
            self::checkIpv6Receipt($snapshot['member_dns_scope']['saved_set'] ?? $snapshot['dns_sets'][0],$pin['member_id']);
    }

    public static function checkReceipts(array $set, int $service, int $member, int $originalTtl): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasTable(MachineMemberIpv6Sync::SETTINGS))
            throw new CloudException('runtime_migration_required');
        $a = DB::table(self::TABLE)->useWritePdo()->where('service_id',$service)->where('member_id',$member)->first();
        if ($a && (!$a->record_id || $a->desired_ip !== $a->published_ip || !$a->verified_at))
            throw new CloudException('member_dns_unconfirmed');
        if ($a) MachineManagedDnsTtl::assertSettled($set['id'], $a->record_id);
        if ($a && (int)($a->publication_ttl ?? $originalTtl) !== $set['ttl']) throw new CloudException('dns_ttl_readback_unconfirmed');
        self::checkIpv6Receipt($set,$member);
    }

    private static function checkIpv6Receipt(array $set, int $member): void
    {
        if (!DB::table(MachineMemberIpv6Sync::SETTINGS)->useWritePdo()->where('set_id',$set['id'])->where('enabled',true)->exists()) return;
        if (!Schema::hasTable(MachineMemberIpv6Sync::RECORDS)) throw new CloudException('runtime_migration_required');
        $aaaa = DB::table(MachineMemberIpv6Sync::RECORDS)->useWritePdo()->where('set_id',$set['id'])->where('member_id',$member)->first();
        if ($aaaa && (!$aaaa->record_id || $aaaa->state !== 'verified')) throw new CloudException('ipv6_readback_unconfirmed');
        if ($aaaa) MachineManagedDnsTtl::assertSettled($set['id'], $aaaa->record_id);
        if ($aaaa && (int)($aaaa->publication_ttl ?? $set['ttl']) !== $set['ttl']) throw new CloudException('dns_ttl_readback_unconfirmed');
    }

    public static function assertChildReady(array $snapshot, Member $member, object $auto): void
    {
        $service = $member->service_id;
        $allowed = MachineFailoverManagedDns::memberAllowance($service);
        $owned = Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->useWritePdo()
            ->where('service_id',$service)->where('member_id',$member->id)->first() : null;
        $required = $snapshot['member_dns_scope']['owners'][$member->id] ?? null;
        if (!$owned && !$required && !$allowed) return; // A genuinely DNS-free child.
        $managed = app(MachineFailoverManagedDns::class);
        $binding = $managed->find($service);
        $pin = $binding?->payload['pin'] ?? [];
        if (!$binding || $binding->id !== $auto->binding_id || !$allowed || !MachineIntentJson::same(self::scope($pin), $allowed)
            || ($required && $required !== ($owned->record_id ?? null))
            || ($owned && $owned->scope_hash !== MachineFailoverHandoverEvidence::hash($allowed)))
            throw new CloudException('member_dns_scope_changed');
        $managed->assertCurrent($binding,$snapshot,(int)$auto->admin_id,$pin['member_id']);
        self::checkReceipts($snapshot['member_dns_scope']['saved_set'] ?? $snapshot['dns_sets'][0],$service,$member->id,$pin['ttl']);
    }

    public function syncTtls(array $snapshot, object $scan): void
    {
        $service = (int)$scan->service_id;
        $saved = $snapshot['member_dns_scope']['saved_set'] ?? null;
        if (!$saved || !MachineFailoverManagedDns::memberAllowance($service)
            || !Schema::hasTable(MachineManagedDnsTtl::PENDING)) return;
        $managed = app(MachineFailoverManagedDns::class);
        $binding = $managed->find($service);
        $pin = $binding?->payload['pin'] ?? [];
        if (!$binding || $binding->id !== $scan->binding_id || !MachineIntentJson::same(self::scope($pin),MachineFailoverManagedDns::memberAllowance($service)))
            throw new CloudException('member_dns_scope_changed');
        $peers = fn () => DB::table(self::TABLE)->useWritePdo()->where('service_id',$service);
        if (($binding->payload['publication_ttl'] ?? $pin['ttl']) === $saved['ttl']
            && !$peers()->whereNotNull('record_id')->whereRaw('COALESCE(publication_ttl, ?) <> ?',[$pin['ttl'],$saved['ttl']])->exists()) return;

        $registry = app(MachineFailoverServiceRegistry::class);
        $registry->withDnsLocks($pin['hostname'], $pin['credential_id'],
            function () use ($service,$managed,$binding,$pin,$saved,$peers,$scan,$registry) {
                MachineFailoverOperatorPermit::requireEnabled();
                $current = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id',$service)->first();
                $active = $managed->find($service);
                if (!$current || !$current->enabled || $current->generation !== $scan->generation || $active?->id !== $binding->id
                    || $current->binding_id !== $active->id) throw new CloudException('member_dns_scope_changed');
                $snapshot = $registry->snapshot($service,(int)$current->service_revision);
                if (!hash_equals($current->context_hash,$registry->fingerprint($snapshot))
                    || !MachineIntentJson::same($snapshot['member_dns_scope']['saved_set'] ?? [],$saved))
                    throw new CloudException('config_changed');
                $registry->actor((int)$current->admin_id);
                $managed->assertCurrent($active,$snapshot,(int)$current->admin_id,$pin['member_id']);
                app(MachineFailoverHandover::class)->assertSettledForManaged($service);
                foreach (['run','execution','dns_run'] as $name)
                    if (DB::table('v2_machine_failover_'.$name)->where('service_id',$service)->where('status','running')->exists())
                        throw new CloudException('run_active');
                if (MachineFailoverPool::conflicts($service,$pin['hostname'])) throw new CloudException('dns_writer_busy');
                $c = MachineDnsCredential::query()->useWritePdo()->findOrFail($pin['credential_id']);
                if ($saved['id'] !== $pin['set_id'] || $saved['hostname'] !== $pin['hostname'] || !self::matchesProvider($pin,$saved['provider'],$saved['zone'])
                    || $c->provider !== $saved['provider'] || $c->id !== $saved['credential_id'] || $c->revision !== $pin['credential_revision']
                    || $c->revision !== $saved['credential_revision']) throw new CloudException('member_dns_scope_changed');
                $write = function ($action) use ($c,$saved) {
                    $this->dispatch = [$c->id,$c->revision,$saved,$action];
                    try { return $this->provider->publishMemberA($c,$saved,$action,$this); }
                    finally { $this->dispatch = null; }
                };
                $old = $active->payload['publication_ttl'] ?? $pin['ttl'];
                if ($old !== $saved['ttl']) {
                    $source = app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$pin['member_id']];
                    if (!Instance::query()->useWritePdo()->whereKey($source['instance']['id'])->where('status','active')->exists())
                        throw new CloudException('member_dns_acceptance_unverified');
                    if ($peers()->where(fn ($q) => $q->where('record_id',$pin['id'])->orWhere('desired_ip',$source['addresses']['A'])
                        ->orWhere('published_ip',$source['addresses']['A']))->exists()) throw new CloudException('dns_ownership_changed');
                    MachineManagedDnsTtl::reconcile($this->provider,$c,$saved,$active->id,$pin['id'],'A',$source['addresses']['A'],
                        $pin['remark_hash'],$old,$pin['slot_marker'],$write,function () use ($active,$saved) {
                            $active->fill(['payload'=>array_replace($active->payload,['publication_ttl'=>$saved['ttl']])])->saveOrFail();
                        });
                    return; // Bound provider work per lock lease; the next check advances the next member.
                }
                $hash = MachineFailoverHandoverEvidence::hash(self::scope($pin));
                foreach ($peers()->orderBy('member_id')->get() as $peer) {
                    $old = (int)($peer->publication_ttl ?? $pin['ttl']);
                    if (!$peer->record_id || $old === $saved['ttl']) continue;
                    $child = Member::query()->where('service_id',$service)->where('enabled',true)->whereNotNull('auto_joined_at')->find($peer->member_id);
                    if (!$child) continue;
                    $owner = $snapshot['member_dns_scope']['owners'][$child->id] ?? null;
                    $instances = Instance::query()->useWritePdo()->where('active_policy_id',$child->policy_id)->where('status','active')->limit(2)->get();
                    if ($instances->count() !== 1) throw new CloudException('member_dns_acceptance_unverified');
                    $instance = $instances->first();
                    if ($peer->scope_hash !== $hash || $peer->record_id === $pin['id'] || !$peer->verified_at
                        || $peer->task_id !== $instance->task_id || $peer->desired_ip !== $instance->ip || $peer->published_ip !== $instance->ip
                        || ($owner !== null ? $owner !== $peer->record_id : !$peer->inherited)
                        || !MachineMemberDnsExecutionScope::allowsChild($snapshot,$child)) throw new CloudException('dns_ownership_changed');
                    $policy = Policy::query()->findOrFail($child->policy_id);
                    if ($policy->machine_id !== $child->machine_id || $policy->revision !== $child->policy_revision
                        || $instance->policy_revision !== $policy->revision
                        || (app(MachineNativeDnsAdmission::class)->sourcePin($policy,$instance)['addresses']['A'] ?? null) !== $instance->ip)
                        throw new CloudException('member_dns_acceptance_unverified');
                    $marker = self::marker($hash,$child->id);
                    MachineManagedDnsTtl::reconcile($this->provider,$c,$saved,$hash.':'.$child->id.':'.$peer->task_id,$peer->record_id,
                        'A',$instance->ip,hash('sha256',$saved['provider'] === 'cloudflare' ? $marker : ''),$old,$marker,$write,function () use ($peers,$peer,$saved) {
                            if ($peers()->where('member_id',$peer->member_id)->where('scope_hash',$peer->scope_hash)
                                ->where('record_id',$peer->record_id)->where('task_id',$peer->task_id)->where('publication_ttl',$peer->publication_ttl)
                                ->update(['publication_ttl'=>$saved['ttl'],'verified_at'=>time()]) !== 1) throw new CloudException('dns_ownership_changed');
                        });
                    return;
                }
            });
    }

    public function sync(Member $child, ?object $scan, ?MachineFailoverExecution $manual = null): void
    {
        $allowed = MachineFailoverManagedDns::memberAllowance($child->service_id);
        if ($allowed === null && !$manual) return;
        if (!is_array($allowed) || !Schema::hasTable(self::TABLE)) throw new CloudException('member_dns_scope_changed');
        MachineFailoverOperatorPermit::requireEnabled();
        $managed = app(MachineFailoverManagedDns::class);
        $binding = $managed->find($child->service_id);
        $pin = $binding?->payload['pin'] ?? [];
        if (!$binding || !MachineIntentJson::same(self::scope($pin), $allowed)) throw new CloudException('member_dns_scope_changed');
        $hash = MachineFailoverHandoverEvidence::hash(self::scope($pin));
        $instance = Instance::query()->useWritePdo()->where('active_policy_id',$child->policy_id)->where('status','active')->first();
        $row = DB::table(self::TABLE)->useWritePdo()->where('member_id',$child->id)->first();
        if (!$manual && $instance && $row && $row->scope_hash === $hash && $row->record_id !== null && $row->task_id === $instance->task_id
            && $row->desired_ip === $instance->ip && $row->published_ip === $instance->ip
            && $row->verified_at > time() - max(60,$pin['ttl'])) return;

        $registry = app(MachineFailoverServiceRegistry::class);
        $sync = fn (?array $read = null) => $registry->withDnsLocks($pin['hostname'], $pin['credential_id'],
            function () use ($registry,$managed,$binding,$pin,$hash,$child,$scan,$manual,$read) {
                MachineFailoverOperatorPermit::requireEnabled();
                if ($manual) {
                    app(MachineManualChildReplacement::class)->assertDnsWriter($manual,$child,$pin['set_id']);
                    $current = $manual;
                } else {
                    $current = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id',$child->service_id)->first();
                    if (!$scan || !$current || !$current->enabled || $current->binding_id !== $binding->id
                        || (int)$current->generation !== (int)$scan->generation) throw new CloudException('member_dns_scope_changed');
                }
                if ($managed->find($child->service_id)?->id !== $binding->id) throw new CloudException('member_dns_scope_changed');
                $snapshot = $registry->snapshot($child->service_id,(int)$current->service_revision);
                $registry->actor((int)$current->admin_id);
                if (!hash_equals($current->context_hash,$registry->fingerprint($snapshot))) throw new CloudException('config_changed');
                $managed->assertCurrent($binding,$snapshot,(int)$current->admin_id,$pin['member_id']);
                if (MachineFailoverPool::conflicts($child->service_id,$pin['hostname'],$manual?->id)
                    || MachineFailoverExecution::query()->where('service_id',$child->service_id)->where('status','running')->when($manual,fn ($q) => $q->where('id','!=',$manual->id))->exists())
                    throw new CloudException('run_active');
                $set = $snapshot['dns_sets'][0];
                $anchor = app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$pin['member_id']];
                if ($set['id'] !== $pin['set_id'] || $set['revision'] !== $pin['set_revision'] || $set['hostname'] !== $pin['hostname']
                    || $set['credential_id'] !== $pin['credential_id'] || $set['credential_revision'] !== $pin['credential_revision']
                    || $set['ttl'] !== $pin['ttl'] || !self::matchesProvider($pin,$set['provider'],$set['zone'])
                    || !Instance::query()->whereKey($anchor['instance']['id'])->where('status','active')->exists())
                    throw new CloudException('member_dns_scope_changed');
                $child = Member::query()->useWritePdo()->where('service_id',$child->service_id)->where('enabled',true)
                    ->whereNotNull('auto_joined_at')->find($child->id);
                if (!$child) throw new CloudException('member_dns_scope_changed');
                $layout = $snapshot['member_dns_scope'] ?? null;
                $inherited = false;
                if (!isset($layout['owners'][$child->id])) {
                    if (Schema::hasColumns(self::TABLE,['inherited','publication_ttl'])) {
                        $mode = DB::table(self::TABLE)->useWritePdo()->where('member_id',$child->id)->value('inherited');
                        $inherited = $mode === null || (bool)$mode;
                    } elseif ($layout !== null) throw new CloudException('migration_required');
                    if ($layout !== null && !$inherited) throw new CloudException('member_dns_scope_changed');
                }
                [$task,$source] = self::acceptedSource($child,$pin['member_id']);
                $ip = $source['addresses']['A'];
                if (!MachineMemberDnsExecutionScope::allowsChild($snapshot,$child)) throw new CloudException('member_dns_scope_changed');
                $credential = MachineDnsCredential::query()->findOrFail($set['credential_id']);
                $ledger = DB::table(self::TABLE)->useWritePdo()->where('service_id',$child->service_id)->where('member_id',$child->id)->first();
                if ($manual) {
                    if ($ledger && (int)($ledger->publication_ttl ?? $pin['ttl']) !== ($layout['saved_set']['ttl'] ?? $set['ttl']))
                        throw new CloudException('member_dns_unconfirmed');
                } elseif ($read !== null) {
                    if ($read['ledger'] !== (array)$ledger || $ledger->task_id !== $task->id || $ledger->published_ip !== $ip
                        || $read['anchor'] !== $anchor['addresses']['A'] || $read['set'] !== $set)
                        throw new CloudException('dns_writer_busy');
                } elseif ($ledger && $ledger->scope_hash === $hash && $ledger->record_id !== null && $ledger->task_id === $task->id
                    && $ledger->published_ip === $ip && $ledger->desired_ip === $ip) {
                    return ['credential'=>$credential, 'set'=>$set, 'ledger'=>(array)$ledger, 'anchor'=>$anchor['addresses']['A']];
                }
                $this->publish($child->service_id,$child->id,$task->id,$ip,$hash,$credential,$set,$pin,$anchor['addresses']['A'],
                    $layout['owners'][$child->id] ?? null,$inherited,$layout['saved_set']['ttl'] ?? $set['ttl'],
                    $managed->find($child->service_id)?->payload['publication_ttl'] ?? $pin['ttl'],$manual !== null,$read['inventory'] ?? null);
                MachineChildRetirement::published($task, $child, $pin['set_id'], false);
            });
        // Routine verification only: read outside the write locks, then repeat all scope checks.
        if ($read = $sync()) {
            $read['inventory'] = $this->provider->inspectRecordSet($read['credential'], $read['set']);
            $sync($read);
        }
    }

    public static function acceptedSource(Member $child,int $anchor): array
    {
        $policy = Policy::query()->findOrFail($child->policy_id);
        $instance = Instance::query()->where('active_policy_id',$policy->id)->where('status','active')->first();
        if (!$instance || $child->id === $anchor || $policy->machine_id !== $child->machine_id
            || $policy->revision !== $child->policy_revision || $policy->revision !== $instance->policy_revision
            || $policy->dns_hostname || $policy->dns_credential_id)
            throw new CloudException('member_dns_scope_changed');
        $source = app(MachineNativeDnsAdmission::class)->sourcePin($policy,$instance);
        $task = Task::query()->findOrFail($instance->task_id);
        $identity = $task->payload['pending_source'] ?? [];
        $rebound = MachineFailoverSourceAdmission::rebound($child,$instance,$task);
        if ($rebound) $identity = ['service'=>$child->service_id,'member'=>$child->id,'id'=>$task->id];
        $ip = $source['addresses']['A'] ?? null;
        if (($identity['service'] ?? null) !== $child->service_id || !isset($identity['id'])
            || (isset($identity['member']) && $identity['member'] !== $child->id)
            || $policy->slot !== MachineFailoverPendingSource::slot($identity)
            || (!$rebound && ($task->bootstrap_state !== 'succeeded' || ($task->evidence['first_resource_id'] ?? null) !== $instance->resource_id
            || !self::accepted($task->evidence ?? [], (int)$task->dispatched_at,(int)$task->finished_at)))
            || !is_string($ip) || $ip !== $instance->ip || !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
            || \App\Services\ServerMachine\MachineEntryProbe::publicIp($ip) !== $ip) throw new CloudException('member_dns_acceptance_unverified');
        return [$task,$source];
    }

    public static function accepted(array $e, int $start, int $finish): bool
    {
        $times = $e['first_report_times'] ?? null;
        $probe = $e['first_ipv4_checked_at'] ?? null;
        return ($e['ipv4_probe'] ?? null) === 'reachable' && ($e['reports']['ready'] ?? null) === true
            && is_array($times) && array_is_list($times) && count($times) === 3 && count(array_filter($times,'is_int')) === 3
            && $start > 0 && $start < $times[0] && $times[0] < $times[1] && $times[1] < $times[2] && $times[2] <= $finish
            && is_int($probe) && $start < $probe && $probe <= $finish;
    }

    /** Remove only independently recorded, unchanged peers from the legacy single-record view. */
    public static function anchorRows(int $service, array $pin, array $rows, bool $pinnedWrite = false): array
    {
        $rows = self::aInventory($rows,$pin,$pinnedWrite);
        if (!Schema::hasTable(self::TABLE)) return $rows;
        $hash = MachineFailoverHandoverEvidence::hash(self::scope($pin));
        $peers = DB::table(self::TABLE)->useWritePdo()->where('service_id',$service)->get();
        if ($pinnedWrite) return self::isolatePeers($rows,$peers,$pin,$hash);
        $addresses = [];
        foreach ($peers as $peer) {
            if ($peer->scope_hash !== $hash || !$peer->record_id || !$peer->verified_at || !$peer->published_ip || $peer->published_ip !== $peer->desired_ip)
                throw new CloudException('member_dns_unconfirmed');
            if (isset($addresses[$peer->published_ip])) throw new CloudException('dns_shared_address');
            $addresses[$peer->published_ip] = true;
            $rows = self::removePeer($rows,$peer,$pin);
        }
        foreach ($rows as $record) if ($record['type'] === 'A' && isset($addresses[$record['content']])) throw new CloudException('dns_shared_address');
        return array_values($rows);
    }

    // Exclude siblings only from the working view. Never adopt their ID, settle
    // their journal, or drop them from the inventory compared after a write.
    private static function isolatePeers(array $rows, iterable $peers, array $pin, string $hash, ?int $member = null, ?string $ip = null): array
    {
        $ids = [$pin['id'] => true];
        $reserved = [];
        $pending = [];
        $siblings = [];
        foreach ($peers as $peer) {
            $id = $peer->record_id;
            if ($peer->scope_hash !== $hash || (int)$peer->member_id === $pin['member_id']
                || ($id !== null && (!$id || isset($ids[$id])))) throw new CloudException('member_dns_scope_changed');
            if ($id !== null) $ids[$id] = true;
            if ((int)$peer->member_id === $member) continue;
            foreach (array_unique(array_filter([$peer->published_ip,$peer->desired_ip])) as $address) {
                if ($address === $ip) throw new CloudException('dns_shared_address');
                $reserved[$address] = true;
            }
            if ($id) $siblings[$id] = true;
            elseif ($peer->desired_ip) $pending[$peer->desired_ip] = true;
        }
        $addresses = [];
        $result = [];
        foreach ($rows as $record) {
            $id = $record['id'];
            if ($record['type'] === 'A' && $record['line'] === 'default' && $record['hostname'] === $pin['hostname']) {
                $address = $record['content'];
                if (isset($addresses[$address])) throw new CloudException('dns_shared_address');
                $addresses[$address] = true;
                if (isset($siblings[$id])) {
                    if ($ip === $address) throw new CloudException('dns_shared_address');
                    continue;
                }
                if (isset($ids[$id]) && isset($reserved[$address])) throw new CloudException('dns_shared_address');
                // A lost add has no ID. Its possible result remains read-only;
                // neither its address nor the anchor ID may be used for adoption.
                if (!isset($ids[$id]) && isset($pending[$address])) continue;
            }
            $result[] = $record;
        }
        return $result;
    }

    public static function removePeer(array $rows, object $peer, array $pin): array
    {
        foreach ($rows as $i => $row) {
            if ($row['id'] !== $peer->record_id) continue;
            if ($row['id'] === $pin['id'] || $row['hostname'] !== $pin['hostname'] || $row['type'] !== 'A' || $row['line'] !== 'default'
                || $row['ttl'] !== (int)($peer->publication_ttl ?? $pin['ttl']) || $row['locked'] || $row['proxied']
                || $row['marker'] !== (($pin['provider'] ?? null) === 'cloudflare' ? self::marker($peer->scope_hash,(int)$peer->member_id) : '')
                || $row['content'] !== $peer->published_ip) throw new CloudException('dns_ownership_changed');
            unset($rows[$i]);
            return $rows;
        }
        throw new CloudException('dns_ownership_changed');
    }

    private function publish(int $service, int $member, string $task, string $ip, string $hash, MachineDnsCredential $credential,
        array $set, array $pin, string $anchorIp, ?string $requiredRecordId = null, bool $inherited = false, ?int $savedTtl = null,
        ?int $anchorTtl = null, bool $planned = false, ?array $verification = null): void
    {
        if (DB::transactionLevel() !== 0) throw new CloudException('member_dns_unconfirmed');
        if (!self::matchesProvider($pin,$set['provider'],$set['zone'])) throw new CloudException('member_dns_scope_changed');
        $peers = DB::table(self::TABLE)->useWritePdo()->where('service_id',$service)->get();
        $self = $peers->firstWhere('member_id',$member);
        if ($self?->record_id) MachineManagedDnsTtl::assertSettled($set['id'], $self->record_id);
        $all = $verification ?? $this->provider->inspectRecordSet($credential,$set);
        $rows = self::isolatePeers(self::aInventory($all,$pin,true),$peers,$pin,$hash,$member,$ip);
        if ($requiredRecordId !== null && ($self->record_id ?? null) !== $requiredRecordId
            || $inherited && $self && empty($self->inherited)) throw new CloudException('dns_ownership_changed');
        // A lost AddDomainRecord reply cannot establish ownership, even if the IP appears.
        if ($self && !$self->record_id) throw new CloudException('member_dns_unconfirmed');
        if (!$self && $peers->count() >= 9) throw new CloudException('invalid_dns_members');
        if ($anchorIp === $ip) throw new CloudException('dns_shared_address');
        $anchor = array_values(array_filter($rows,fn ($r) => $r['id'] === $pin['id']));
        if (count($anchor) !== 1 || $anchor[0]['content'] !== $anchorIp || $anchor[0]['type'] !== 'A' || $anchor[0]['line'] !== 'default'
            || $anchor[0]['hostname'] !== $set['hostname'] || $anchor[0]['ttl'] !== ($anchorTtl ?? $pin['ttl']) || $anchor[0]['locked'] || $anchor[0]['proxied']
            || !hash_equals($pin['remark_hash'],hash('sha256',$anchor[0]['marker']))) throw new CloudException('managed_dns_identity_changed');
        $rows = array_values(array_filter($rows,fn ($r) => $r['id'] !== $pin['id']));
        if ($inherited || ($planned && $requiredRecordId !== null) || $set['provider'] === 'cloudflare' || !empty($pin['entry_selected'])) {
            // Unrelated records are read back unchanged; never adopt a matching address without our own returned ID.
            $reserved = [$ip,$anchorIp,...$peers->pluck('published_ip')->all(),...$peers->pluck('desired_ip')->all()];
            foreach ($rows as $record) {
                if ($record['id'] === ($self->record_id ?? null)) continue;
                if (($set['provider'] === 'cloudflare' && $record['marker'] === self::marker($hash,$member))
                    || $record['type'] === 'CNAME' || ($record['type'] === 'A' && $record['line'] === 'default'
                    && in_array($record['content'],$reserved,true))) throw new CloudException('dns_foreign_record');
            }
            $rows = array_values(array_filter($rows,fn ($r) => $r['id'] === ($self->record_id ?? null)));
        }
        $table = DB::table(self::TABLE)->where('service_id',$service)->where('member_id',$member)->where('scope_hash',$hash);
        if ($verification !== null && (!$self || $self->desired_ip !== $ip || $self->published_ip !== $ip || $self->task_id !== $task
            || count($rows) !== 1 || $rows[0]['content'] !== $ip)) throw new CloudException('dns_ownership_changed');
        $before = null;
        if ($self) {
            $before = $rows[0] ?? null;
            if (count($rows) !== 1 || $before['id'] !== $self->record_id) throw new CloudException('dns_ownership_changed');
            $observed = clone $self;
            $observed->published_ip = $self->desired_ip;
            if ($before['content'] === $self->desired_ip) {
                self::removePeer($rows,$observed,$pin);
                if ($ip === $self->desired_ip) {
                    $table->update(['published_ip'=>$ip,'task_id'=>$task,'verified_at'=>time()]);
                    return;
                }
                $table->update(['published_ip'=>$self->desired_ip]);
            } else {
                if ($self->desired_ip !== $self->published_ip) throw new CloudException('member_dns_unconfirmed');
                self::removePeer($rows,$self,$pin);
            }
        } elseif ($rows) throw new CloudException('dns_foreign_record');

        if ($verification !== null) throw new CloudException('dns_ownership_changed');
        // Commit intent before the only outbound mutation. Even a process death must not replay it.
        // Address changes preserve the last verified TTL; TTL-only reconciliation is separate.
        $set['ttl'] = (int)($self->publication_ttl ?? ($inherited ? ($savedTtl ?? $set['ttl']) : $set['ttl']));
        $claimed = $self
            ? (clone $table)->where('record_id',$self->record_id)->where('desired_ip',$self->desired_ip)
                ->where('published_ip',$self->desired_ip)->where('task_id',$self->task_id)->update(['desired_ip'=>$ip,'task_id'=>$task])
            : DB::table(self::TABLE)->insertOrIgnore(['service_id'=>$service,'member_id'=>$member,'scope_hash'=>$hash,'desired_ip'=>$ip,'task_id'=>$task]
                + ($inherited ? ['inherited'=>true,'publication_ttl'=>$set['ttl']] : []));
        if ($claimed !== 1) throw new CloudException('member_dns_unconfirmed');
        $after = ['hostname'=>$set['hostname'],'type'=>'A','line'=>'default','ttl'=>$set['ttl'],'content'=>$ip,
            // The wire codec requires a slot identifier; Aliyun Add/Update do not transmit a remark.
            'marker'=>self::marker($hash,$member),'locked'=>false,'proxied'=>false];
        $action = ['kind'=>$self ? 'update' : 'create','before'=>$before,'after'=>$after];
        $this->dispatch = [$credential->id,$credential->revision,$set,$action];
        try { $id = $this->provider->publishMemberA($credential,$set,$action,$this); }
        finally { $this->dispatch = null; }
        if (($self && $id !== $self->record_id) || (!$self && in_array($id,array_column($all,'id'),true))) throw new CloudException('dns_ownership_changed');
        $table->where('task_id',$task)->where('desired_ip',$ip);
        if (!$self && (clone $table)->whereNull('record_id')->update(['record_id'=>$id]) !== 1) throw new CloudException('member_dns_unconfirmed');
        // Read back the entire set: no missing, replaced, or newly introduced peer is a success.
        $verified = $this->provider->inspectRecordSet($credential,$set);
        $verified = self::removePeer($verified,(object)['record_id'=>$id,'published_ip'=>$ip,'publication_ttl'=>$set['ttl'],
            'scope_hash'=>$hash,'member_id'=>$member],$pin);
        $unchanged = array_filter($all,fn ($r) => $r['id'] !== $id);
        if (!MachineIntentJson::same(array_column($verified,null,'id'),array_column($unchanged,null,'id')))
            throw new CloudException('dns_ownership_changed');
        if ($table->where('record_id',$id)->update(['published_ip'=>$ip,'verified_at'=>time()]) !== 1)
            throw new CloudException('member_dns_unconfirmed');
    }

    public function consume(MachineDnsCredential $credential, array $set, array $action): void
    {
        if ($this->dispatch !== [$credential->id,$credential->revision,$set,$action]) throw new CloudException('orchestration_disabled');
        $this->dispatch = null;
    }

    // The pinned A writer never claims AAAA. CNAMEs and foreign A records still block it.
    private static function aInventory(array $rows,array $pin,bool $pinnedWrite = false): array
    {
        if (count(array_unique(array_column($rows,'id'))) !== count($rows)) throw new CloudException('dns_ownership_changed');
        if (MachineMemberIpv6Sync::independentOfA($pin) || ($pinnedWrite && MachineMemberIpv6Sync::separateWriter($pin)))
            return array_values(array_filter($rows, static fn ($row) => $row['type'] !== 'AAAA'));
        return app(MachineMemberIpv6Sync::class)->withoutOwnedIpv6($pin,$rows);
    }
}
