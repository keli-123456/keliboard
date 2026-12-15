<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverManagedRecord as Binding;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A confirmed, frozen inventory, never a standing permission to adopt newly found records. */
final class MachineDnsEnrollmentSync
{
    private ?array $dispatch = null;

    public function __construct(private MachineFailoverServiceRegistry $registry, private DnsProviderClient $provider) {}

    public static function ipv6(int $set): array
    {
        $row = Schema::hasTable(MachineMemberIpv6Sync::SETTINGS)
            ? DB::table(MachineMemberIpv6Sync::SETTINGS)->useWritePdo()->where('set_id',$set)->first(['enabled','generation','scope_hash'])
            : null;
        return [(bool)($row->enabled ?? false),(int)($row->generation ?? 0),$row->scope_hash ?? null];
    }

    private function targets(array $snapshot,array $primary,bool $ipv6): array
    {
        $anchor = $snapshot['members'][0]['id'];
        $members = Member::query()->useWritePdo()->where('service_id',$snapshot['service']['id'])->where('enabled',true)
            ->orderBy('priority')->orderBy('id')->get()->keyBy('id');
        if (!$members->has($anchor) || $members->count()>10) throw new CloudException('invalid_dns_members');
        $targets = $seen = [];
        foreach ([$anchor,...array_diff($members->keys()->all(),[$anchor])] as $id) {
            $member = $members[$id];
            if ($member->auto_task_id) throw new CloudException('run_active');
            if ($id === $anchor) $source = $primary;
            else {
                if (!$member->auto_joined_at) throw new CloudException('member_dns_acceptance_unverified');
                [, $source] = MachineFailoverMemberDns::acceptedSource($member,$anchor);
            }
            $policy = Policy::query()->useWritePdo()->findOrFail($member->policy_id);
            $ips = $source['addresses'];
            $v4 = $ips['A'] ?? null;
            if (!is_string($v4) || MachineEntryProbe::publicIp($v4)!==$v4 || !filter_var($v4,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))
                throw new CloudException('member_dns_acceptance_unverified');
            $addresses = ['A'=>$v4];
            if ($ipv6 && isset($ips['AAAA'])) {
                [, $reported,$task] = app(MachineFailoverDnsInspection::class)->ownedAddresses($policy);
                $v6 = $ips['AAAA'];
                if ($task && $task === $source['task']['id'] && in_array($v6,$reported,true)
                    && str_contains($v6,':') && MachineEntryProbe::publicIp($v6)===$v6) $addresses['AAAA']=$v6;
            }
            foreach ($addresses as $type=>$ip) {
                if (isset($seen[$ip])) throw new CloudException('dns_shared_address');
                $seen[$ip]=true;
                $targets[$id.':'.$type]=['member'=>$id,'type'=>$type,'ip'=>$ip,'task'=>$source['task']['id'] ?? null,
                    'source'=>MachineFailoverHandoverEvidence::hash([$member->policy_revision,$source])];
            }
        }
        return $targets;
    }

    public function plan(array $snapshot,array $source,array $records,array $ipv6): array
    {
        $set = $snapshot['dns_sets'][0];
        if ($ipv6[0] && !Schema::hasColumn(MachineMemberIpv6Sync::RECORDS,'publication_ttl'))
            throw new CloudException('managed_dns_migration_required');
        $targets = $this->targets($snapshot,$source,$ipv6[0]);
        $slots = self::assign($targets,$records,$set['hostname']);
        $used = array_column(array_column($slots,'selected'),'id');
        $rest = array_values(array_filter($records,fn($r)=>!in_array($r['id'],$used,true)));
        return ['slots'=>$slots,'untouched'=>MachineEntryDomainInventory::fingerprint($rest),'preserved'=>count($rest),
            'targets'=>MachineFailoverHandoverEvidence::hash($targets),'ipv6'=>$ipv6];
    }

    public static function assign(array $targets,array $records,string $host): array
    {
        $available = $exact = $ids = [];
        foreach ($records as $r) {
            if ($r['hostname']!==$host || $r['type']==='CNAME' || !is_string($r['id']) || $r['id']==='' || isset($ids[$r['id']]))
                throw new CloudException('dns_foreign_record');
            $ids[$r['id']]=true;
            if ($r['line']!=='default' || !in_array($r['type'],['A','AAAA'],true)) continue;
            $exact[$r['content']][]=$r;
            if (!MachineEntryDomainInventory::reason($r)) $available[$r['type']][$r['id']]=$r;
        }
        // Reserve exact matches before assigning old IDs. Provider page order is not member order.
        $slots = [];
        foreach ($targets as $key=>$target) {
            $matches = $exact[$target['ip']] ?? [];
            if (count($matches)>1 || ($matches && ($matches[0]['type']!==$target['type'] || MachineEntryDomainInventory::reason($matches[0]))))
                throw new CloudException('dns_foreign_record');
            $slots[$key]=$target;
            if ($matches) {
                $slots[$key]['selected']=$matches[0];
                unset($available[$target['type']][$matches[0]['id']]);
            }
        }
        foreach ($available as $type=>$rows) {
            $keys = array_keys(array_filter($slots,fn($v)=>$v['type']===$type && !isset($v['selected'])));
            if (!$keys) continue;
            if (count($rows)>count($keys)) throw new CloudException('enrollment_ambiguous');
            ksort($rows,SORT_STRING);
            foreach ($rows as $record) $slots[array_shift($keys)]['selected']=$record;
        }
        return $slots;
    }

    public static function preview(array $plan,array $set): array
    {
        $result=[];
        foreach ($plan['slots'] as $s) {
            $old=$s['selected'] ?? null;
            $result[]=['member_id'=>$s['member'],'type'=>$s['type'],'line'=>'default','address'=>$s['ip'],
                'record_id'=>$old['id'] ?? null,'previous'=>$old['content'] ?? null,'previous_ttl'=>$old['ttl'] ?? null,
                'action'=>!$old ? 'create' : ($old['content']===$s['ip'] && $old['ttl']===$set['ttl'] && ($set['provider'] ?? 'aliyun')==='aliyun' ? 'keep' : 'update')];
        }
        return $result;
    }

    public static function pending(int $service): ?Binding
    {
        if (!Schema::hasTable(Binding::TABLE)) return null;
        $row = Binding::query()->useWritePdo()->where('service_id',$service)
            ->whereNull('active_service_id')->whereNull('superseded_at')->first();
        return isset($row?->payload['enrollment']) ? $row : null;
    }

    // Called under the service lock. Once a write might have left the panel, keep its receipt.
    public static function invalidateUnsent(int $service): void
    {
        $pending=self::pending($service);
        if (!$pending) return;
        $plan=$pending->payload['enrollment'];
        if (isset($plan['sending']) || array_column($plan['slots'],'new')) throw new CloudException('dns_enrollment_pending');
        if (!$pending->update(['superseded_at'=>time()])) throw new CloudException('config_changed');
    }

    public function check(Binding $job,object $scan): ?string
    {
        $started = microtime(true);
        $set = DnsSet::query()->useWritePdo()->where('service_id',$job->service_id)->findOrFail($job->payload['pin']['set_id']);
        // Release the shared locks between writes. Resume on the next service check if slow.
        for ($i=0;$i<4 && microtime(true)-$started<12;$i++) {
            $complete = app(MachineMemberIpv6Sync::class)->locked($set,function ($fresh) use ($job,$scan) {
                try { return $this->step($fresh,$job,$scan); }
                catch (CloudException $error) {
                    if (in_array($error->getMessage(),['entry_inventory_changed','dns_ownership_changed','managed_dns_scope_changed',
                        'member_dns_acceptance_unverified','native_source_identity_changed','config_changed'],true)) {
                        $current=self::pending($job->service_id);
                        if ($current?->id===$job->id) {
                            $this->current($current,$scan);
                            if (isset($current->payload['enrollment']['sending'])) throw new CloudException('entry_write_unconfirmed');
                            self::invalidateUnsent($job->service_id);
                            throw new CloudException('managed_dns_scope_changed');
                        }
                    }
                    throw $error;
                }
            });
            if ($complete) return null;
        }
        return 'dns_enrollment_pending';
    }

    private function current(Binding $job,object $scan): void
    {
        $row = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id',$job->service_id)
            ->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->first();
        if (!$row || !$row->enabled || $row->binding_id || $row->scan_ticket || $row->generation!==$scan->generation
            || $row->admin_id!==$job->admin_id || $row->service_revision!==$job->service_revision
            || $row->next_check_at!==$scan->next_check_at || $row->next_check_at<=now()->timestamp
            || !hash_equals($row->context_hash,$job->payload['enrollment']['previous_hash']))
            throw new CloudException('config_changed');
    }

    private function step(DnsSet $set,Binding $job,object $scan): bool
    {
        $binding=self::pending($job->service_id);
        if (!$binding || $binding->id!==$job->id) throw new CloudException('managed_dns_scope_changed');
        $this->current($binding,$scan);
        $payload=$binding->payload;
        $plan=$payload['enrollment'];
        $pin=$payload['pin'];
        $managed=app(MachineFailoverManagedDns::class);
        [$snapshot,$credential,$source]=$managed->pendingContext($binding,$set);
        $targets=$this->targets($snapshot,$source,$plan['ipv6'][0]);
        if (!hash_equals($plan['targets'],MachineFailoverHandoverEvidence::hash($targets)))
            throw new CloudException('member_dns_acceptance_unverified');
        $wire=$snapshot['dns_sets'][0];
        $inventory=$this->provider->inspectRecordSet($credential,$wire);
        if (isset($plan['sending'])) {
            // Recover only known IDs. A matching address cannot settle a lost create.
            $sent=$plan['slots'][$plan['sending']]['new'] ?? null;
            if (!$sent) throw new CloudException('entry_write_unconfirmed');
            MachineEntryDomainInventory::expect($inventory,$sent);
            unset($plan['sending']);
        }
        MachineEntryDomainInventory::target($plan['slots'],$inventory,false,$plan['untouched']);
        $anchor=$pin['member_id'].':A';
        foreach ($plan['slots'] as $key=>$slot) {
            if (isset($slot['new'])) continue;
            $primary=$key===$anchor;
            $before=$slot['selected'] ?? null;
            $marker=match (true) {
                $primary=>$pin['slot_marker'],
                $slot['type']==='AAAA'=>app(MachineMemberIpv6Sync::class)->marker($set,$slot['member']),
                default=>MachineFailoverMemberDns::marker(MachineFailoverHandoverEvidence::hash(
                    MachineFailoverMemberDns::scope(array_replace($pin,['id'=>$plan['slots'][$anchor]['new']['id']]))),$slot['member']),
            };
            $after=['hostname'=>$set->hostname,'type'=>$slot['type'],'line'=>'default','ttl'=>$set->ttl,
                'content'=>$slot['ip'],'locked'=>false,'proxied'=>false,'marker'=>$marker];
            $expected=array_replace($after,['marker'=>$set->provider==='cloudflare' ? $marker : '']);
            if ($before) {
                $plan['slots'][$key]['new']=$expected+['id'=>$before['id']];
                if (MachineIntentJson::same($before,$plan['slots'][$key]['new'])) continue;
            }
            $this->current($binding,$scan);
            $plan['sending']=$key;
            $this->checkpoint($binding,$plan);
            $action=['kind'=>$before ? 'update':'create','before'=>$before,'after'=>$after];
            $this->dispatch=[$credential->id,$credential->revision,$wire,$action];
            try { $id=$this->provider->entryDomainWrite($credential,$wire,$action,$this); }
            finally { $this->dispatch=null; }
            if ($before ? $id!==$before['id'] : in_array($id,array_column($inventory,'id'),true))
                throw new CloudException('dns_ownership_changed');
            $plan['slots'][$key]['new']=$expected+['id'=>$id];
            $this->checkpoint($binding,$plan);
            $inventory=$this->provider->inspectRecordSet($credential,$wire);
            MachineEntryDomainInventory::target($plan['slots'],$inventory,false,$plan['untouched']);
            unset($plan['sending']);
            $this->checkpoint($binding,$plan);
            if (count(array_column($plan['slots'],'new'))!==count($targets)) return false;
            break;
        }
        MachineEntryDomainInventory::target($plan['slots'],$inventory,true,$plan['untouched']);
        DB::transaction(function () use ($binding,$scan,$managed,$set,$targets,$plan,$pin,$anchor,$payload) {
            $this->current($binding,$scan);
            [$snapshot,,$source]=$managed->pendingContext($binding,$set);
            if (!MachineIntentJson::same($targets,$this->targets($snapshot,$source,$plan['ipv6'][0])))
                throw new CloudException('member_dns_acceptance_unverified');
            $primary=$plan['slots'][$anchor]['new'];
            $pin['id']=$primary['id'];
            $pin['remark_hash']=hash('sha256',$primary['marker']);
            $scope=MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($pin));
            foreach ($plan['slots'] as $key=>$slot) {
                if ($key===$anchor) continue;
                $fields=['member_id'=>$slot['member'],'record_id'=>$slot['new']['id'],'publication_ttl'=>$set->ttl];
                if ($slot['type']==='A') DB::table(MachineFailoverMemberDns::TABLE)->insert($fields+[
                    'service_id'=>$set->service_id,'scope_hash'=>$scope,'desired_ip'=>$slot['ip'],'published_ip'=>$slot['ip'],
                    'task_id'=>$slot['task'],'inherited'=>true,'verified_at'=>time()]);
                else DB::table(MachineMemberIpv6Sync::RECORDS)->insert($fields+[
                    'set_id'=>$set->id,'state'=>'verified','address'=>$slot['ip']]);
            }
            $payload['record_set_policy']['record_id']=$pin['id'];
            $payload['authority_sha256']=MachineFailoverHandoverEvidence::hash($payload['record_set_policy']);
            $payload['pin']=$pin;
            $payload['enrollment_receipt']=MachineFailoverHandoverEvidence::hash($plan);
            unset($payload['enrollment']);
            if (!$binding->update(['payload'=>$payload,'active_service_id'=>$binding->service_id,'enrolled_at'=>time()]))
                throw new CloudException('config_changed');
            if (!hash_equals($binding->context_hash,$this->registry->fingerprint($this->registry->latestSnapshot($binding->service_id))))
                throw new CloudException('config_changed');
            if (DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$binding->service_id)
                ->whereNull('binding_id')->update(['binding_id'=>$binding->id,'context_hash'=>$binding->context_hash])!==1)
                throw new CloudException('config_changed');
        });
        return true;
    }

    private function checkpoint(Binding $binding,array $plan): void
    {
        if (!$binding->update(['payload'=>array_replace($binding->payload,['enrollment'=>$plan])]))
            throw new CloudException('entry_write_unconfirmed');
    }

    public function consume(MachineDnsCredential $credential,array $set,array $action): void
    {
        if ($this->dispatch!==[$credential->id,$credential->revision,$set,$action] || !in_array($action['kind'],['create','update'],true))
            throw new CloudException('entry_write_not_authorized');
        $this->dispatch=null;
    }
}
