<?php

declare(strict_types=1);
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverManagedRecord as Binding;
use App\Models\MachineFailoverMember;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MachineEntryDomainChange
{
    public const TABLE = 'v2_failover_entry_change';
    private ?array $dispatch = null;
    public function __construct(private MachineFailoverServiceRegistry $services,private MachineFailoverManagedDns $managed,
        private MachineFailoverDnsInspection $inspection,private DnsProviderClient $provider) {}

    private function manifest(object $job): array
    {
        $m=json_decode(Crypt::decryptString($job->manifest),true,flags:JSON_THROW_ON_ERROR);
        if ($m['operation'] !== $job->id || $m['admin'] !== (int)$job->admin_id || $m['wire']['id'] !== (int)$job->set_id
            || $m['wire']['service_id'] !== (int)$job->service_id || $m['state'] !== $job->state) throw new CloudException('config_changed');
        return $m;
    }

    private function seal(array $m,string $state): string
    {
        return Crypt::encryptString(json_encode(array_replace($m,['state'=>$state]),JSON_THROW_ON_ERROR));
    }

    private function source(DnsSet $set,int $revision,int $admin): array
    {
        $snapshot = $this->services->snapshot($set->service_id,$revision);
        $binding = $this->managed->find($set->service_id);
        if (!$binding || ($binding->payload['pin']['set_id'] ?? null) !== $set->id) throw new CloudException('managed_dns_scope_changed');
        $policy = $this->managed->entryPolicy($binding,$admin,$snapshot);
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$set->service_id)->first();
        if (!empty($auto->scan_ticket) || !empty($auto->enabled) && ($auto->binding_id !== $binding->id || (int)$auto->admin_id !== $admin))
            throw new CloudException('dns_writer_busy');
        MachineManagedDnsTtl::assertSettled($set->id);
        $pin = $binding->payload['pin'];
        $report = $this->inspection->inspect($set->service_id,$revision,$set->id,$set->revision,$admin,requireEnrolledAnchor:true);
        $scope = MachineMemberAInspection::scope($set);
        $v6 = DB::table(MachineMemberIpv6Sync::RECORDS)->where('set_id',$set->id)->get()->keyBy('member_id');
        $sync = DB::table(MachineMemberIpv6Sync::SETTINGS)->where('set_id',$set->id)->first();
        $credential = MachineDnsCredential::findOrFail($set->credential_id);
        $records = $this->provider->inspectRecordSet($credential,$set->toArray());
        $byId = array_column($records,null,'id');
        $slots = []; $seen = [];
        foreach (array_merge($report['rows'],$report['ipv6_rows'] ?? []) as $r) {
            $id = $r['member_id']; $family = $r['type'];
            if ($family === 'AAAA' && !($sync->enabled ?? false) && !isset($v6[$id])) continue;
            $rid = $family === 'AAAA' ? ($v6[$id]->record_id ?? null) : ($id === $pin['member_id'] ? $pin['id'] : ($scope['peers'][$id]['id'] ?? null));
            $wire = $byId[$rid] ?? null;
            if ($r['state'] !== 'match' || $r['reason'] !== 'exact_match' || !$r['panel_marker'] || !$wire || isset($seen[$rid])
                || $r['observed_ips'] !== [$r['expected_ip']] || $r['record_count'] !== 1 || $wire['content'] !== $r['expected_ip']
                || $wire['type'] !== $family || $wire['line'] !== $r['line'] || $wire['hostname'] !== $set->hostname
                || $wire['ttl'] !== $set->ttl || $wire['locked'] || $wire['proxied']) throw new CloudException('entry_domain_unverified');
            if ($family === 'AAAA') {
                if (!$sync->enabled || !app(MachineMemberIpv6Sync::class)->exact($set,$v6[$id],$records)) throw new CloudException('ipv6_ownership_unconfirmed');
            } elseif ($id === $pin['member_id'] ? hash('sha256',$wire['marker']) !== $pin['remark_hash'] :
                $wire['marker'] !== ($set->provider === 'aliyun' ? '' : MachineFailoverMemberDns::marker(MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($pin)),$id))) {
                throw new CloudException('dns_ownership_changed');
            }
            $slots[$id.':'.$family] = ['member'=>$id,'old'=>$wire];
            $seen[$rid] = true;
        }
        foreach (MachineFailoverMember::where('service_id',$set->service_id)->where('enabled',true)->pluck('id') as $id)
            if (!isset($slots[$id.':A']) || (($sync->enabled ?? false) && !isset($slots[$id.':AAAA']))) throw new CloudException('entry_domain_unverified');
        if (!isset($slots[$pin['member_id'].':A']) || count($slots) !== count($seen)) throw new CloudException('entry_domain_unverified');
        return [$binding,$policy,$slots,$credential,$snapshot];
    }

    public function start(int $admin,int $service,int $revision,int $id,int $setRevision,string $host,bool $withdraw,?string $zone=null,?string $zoneName=null): array
    {
        return $this->services->locked(function () use ($admin,$service,$revision,$id,$setRevision,$host,$withdraw,$zone,$zoneName) {
            $this->services->actor($admin);
            $set = DnsSet::where('service_id',$service)->findOrFail($id);
            if ($set->revision !== $setRevision) throw new CloudException('config_changed');
            $zone ??= $set->zone; $zoneName ??= $set->zone_name;
            $host = MachineEntryDomainInventory::hostname($host,$zoneName,$set->hostname);
            if ($prev = DB::table(self::TABLE)->where('pending_set',$id)->first()) {
                $prevManifest = $this->manifest($prev);
                if ((int)$prev->admin_id !== $admin || $prevManifest['host'] !== $host || $prevManifest['zone'] !== $zone || $prevManifest['withdraw'] !== $withdraw)
                    throw new CloudException('entry_change_pending');
                return $this->view($prev);
            }
            app(MachineFailoverDnsRegistry::class)->conflict($host,null);
            if (DB::table(self::TABLE)->where('pending_host',hash('sha256',$host))->exists()) throw new CloudException('entry_change_pending');
            [$binding,,$slots,$c] = $this->source($set,$revision,$admin);
            if ($zone !== $set->zone || $zoneName !== $set->zone_name) {
                if (!filter_var($zoneName,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
                    || !collect($this->provider->zones($c,1,$zoneName)['items'])->contains(fn ($r) => $r['id'] === $zone && $r['name'] === $zoneName))
                    throw new CloudException('entry_zone_unverified');
                if ($set->provider === 'aliyun' && $set->ttl < DnsProviderClient::ALIYUN_STANDARD_TTL) {
                    $minimum=$this->provider->aliyunDomainMinTtl($c,$zone);
                    if ($minimum === null || $set->ttl < $minimum) throw new CloudException('dns_ttl_below_minimum');
                }
            }
            if ($this->provider->inspectRecordSet($c,array_replace($set->toArray(),['hostname'=>$host,'zone'=>$zone,'zone_name'=>$zoneName]))) throw new CloudException('dns_foreign_record');
            $job = (string) Str::uuid();
            $manifest = ['operation'=>$job,'admin'=>$admin,'host'=>$host,'zone'=>$zone,'zone_name'=>$zoneName,'old'=>$set->hostname,'set_revision'=>$setRevision,'revision'=>$revision,'binding'=>$binding->id,
                'wire'=>$set->toArray(),'withdraw'=>$withdraw,'slots'=>$slots];
            DB::table(self::TABLE)->insert(['id'=>$job,'set_id'=>$id,'pending_set'=>$id,'pending_host'=>hash('sha256',$host),'service_id'=>$service,'admin_id'=>$admin,
                'state'=>'preparing','manifest'=>$this->seal($manifest,'preparing'),'created_at'=>time()]);
            return $this->status($admin,$id);
        });
    }

    private function view(object $row): array
    {
        $m = $this->manifest($row);
        return ['id'=>$row->id,'state'=>$row->state,'hostname'=>$m['host'],'old_hostname'=>$m['old'],'withdraw'=>$m['withdraw'],
            'total'=>count($m['slots']),'verified'=>count(array_filter($m['slots'],fn ($r) => !empty($r['checked']))),
            'withdrawn'=>count(array_filter($m['slots'],fn ($r) => !empty($r['removed'])))];
    }

    public function status(int $admin,int $set): ?array
    {
        $this->services->actor($admin);
        $row = DB::table(self::TABLE)->where('set_id',$set)->orderByRaw('CASE WHEN pending_set IS NULL THEN 1 ELSE 0 END')->orderByDesc('sequence')->first();
        return $row ? $this->view($row) : null;
    }

    public function retained(int $admin,int $set): array
    {
        $this->services->actor($admin);
        return DB::table(self::TABLE)->where('set_id',$set)->where('admin_id',$admin)->where('state','retained')
            ->orderByDesc('sequence')->get()->map(fn ($r) => $this->view($r))->all();
    }

    public function retire(int $admin,string $id): array
    {
        return $this->services->locked(function () use ($admin,$id) {
            $this->services->actor($admin);
            $job = DB::table(self::TABLE)->where('id',$id)->first();
            if (!$job || (int)$job->admin_id !== $admin) throw new CloudException('permission_revoked');
            if ($job->state !== 'retained') return $this->view($job);
            $m=$this->manifest($job);
            $set=DnsSet::where('service_id',$job->service_id)->findOrFail($job->set_id);
            if ($set->hostname === $m['old']
                || DB::table(self::TABLE)->where('pending_set',$set->id)->exists()) throw new CloudException('config_changed');
            $this->source($set,\App\Models\MachineFailoverService::findOrFail($set->service_id)->revision,$admin);
            $m['withdraw']=true;
            return $this->save($job,$m,'withdrawing');
        });
    }

    public function step(int $admin,string $id): array
    {
        return $this->services->locked(function () use ($admin,$id) {
            $this->services->actor($admin);
            $job = DB::table(self::TABLE)->where('id',$id)->first();
            if (!$job || (int)$job->admin_id !== $admin) throw new CloudException('permission_revoked');
            if ($job->pending_set === null) return $this->view($job);
            $m = $this->manifest($job);
            $set = DnsSet::where('service_id',$job->service_id)->findOrFail($job->set_id);
            $work = fn () => $this->advance($job,$set,$m,$admin);
            return Cache::lock('machine-dns:hostname:'.hash('sha256',$m['old']),120)->block(2,fn () =>
                Cache::lock('machine-dns:hostname:'.hash('sha256',$m['host']),120)->block(2,fn () =>
                    Cache::lock('machine-dns:credential:'.$set->credential_id,120)->block(2,$work)));
        });
    }

    private function save(object $job,array $m,string $state,bool $done=false): array
    {
        DB::table(self::TABLE)->where('id',$job->id)->update(['manifest'=>$job->manifest=$this->seal($m,$state),
            'state'=>$job->state=$state,'pending_set'=>$done ? null : $job->set_id] + ($done ? ['pending_host'=>null] : []));
        return $this->view($job);
    }

    private function advance(object $job,DnsSet $set,array $m,int $admin): array
    {
        $c = MachineDnsCredential::findOrFail($set->credential_id);
        $target = array_replace($m['wire'],['hostname'=>$m['host'],'zone'=>$m['zone'],'zone_name'=>$m['zone_name']]);
        if ($job->state === 'withdrawing') {
            if ($set->hostname === $m['old'] || $set->id !== $m['wire']['id']) throw new CloudException('config_changed');
            $this->source($set,\App\Models\MachineFailoverService::findOrFail($set->service_id)->revision,$admin);
            app(MachineFailoverDnsRegistry::class)->conflict($m['old'],null);
            $oldRows = $this->provider->inspectRecordSet($c,$m['wire']);
            foreach ($m['slots'] as $key=>$slot) {
                if (!empty($slot['removed'])) continue;
                $before = $slot['old'];
                if (in_array($before['id'],array_column($oldRows,'id'),true)) {
                    MachineEntryDomainInventory::expect($oldRows,$before);
                    if (isset($m['deleting'])) throw new CloudException('entry_write_unconfirmed');
                    $m['deleting'] = $key;
                    $this->save($job,$m,'withdrawing');
                    $before['marker'] = $slot['wire_marker'];
                    $this->write($admin,$c,$m['wire'],['kind'=>'delete','before'=>$before,'after'=>null]);
                    $oldRows = $this->provider->inspectRecordSet($c,$m['wire']);
                    if (in_array($before['id'],array_column($oldRows,'id'),true)) throw new CloudException('entry_write_unconfirmed');
                }
                unset($m['deleting']); $m['slots'][$key]['removed'] = true;
                return $this->save($job,$m,'withdrawing');
            }
            return $this->save($job,$m,'complete',true);
        }
        if ($set->revision !== $m['set_revision'] || $set->hostname !== $m['old']) throw new CloudException('config_changed');
        app(MachineFailoverDnsRegistry::class)->conflict($m['host'],null);
        [$binding,$policy,$slots,,$snapshot] = $this->source($set,$m['revision'],$admin);
        $old = array_map(fn ($r) => ['member'=>$r['member'],'old'=>$r['old']],$m['slots']);
        if ($binding->id !== $m['binding'] || !MachineIntentJson::same($old,$slots)) throw new CloudException('entry_source_changed');
        $rows = $this->provider->inspectRecordSet($c,$target);
        if (isset($m['creating']) && !isset($m['slots'][$m['creating']]['new'])) throw new CloudException('entry_write_unconfirmed');
        MachineEntryDomainInventory::target($m['slots'],$rows,false);
        foreach ($m['slots'] as $k=>$s) if (isset($s['new'])) $m['slots'][$k]['checked'] = true;
        $pin = $binding->payload['pin'];
        $anchorKey = $pin['member_id'].':A';
        foreach (array_unique([$anchorKey,...array_keys($slots)]) as $key) {
            if (isset($m['slots'][$key]['new'])) continue;
            $slot = $slots[$key];
            $nextPin = array_replace($pin,['hostname'=>$m['host'],'id'=>$m['slots'][$anchorKey]['new']['id'] ?? '']);
            if ($set->provider === 'cloudflare') $nextPin['zone'] = $m['zone'];
            $marker = match (true) {
                $key === $anchorKey => $pin['slot_marker'],
                $slot['old']['type'] === 'AAAA' => app(MachineMemberIpv6Sync::class)->marker($set,$slot['member']),
                default => MachineFailoverMemberDns::marker(MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($nextPin)),$slot['member']),
            };
            $after = array_replace($slot['old'],['hostname'=>$m['host'],'marker'=>$marker]); unset($after['id']);
            $m['creating'] = $key;
            $this->save($job,$m,'preparing');
            $rid = $this->write($admin,$c,$target,['kind'=>'create','before'=>null,'after'=>$after]);
            $m['slots'][$key]['wire_marker'] = $marker;
            $m['slots'][$key]['new'] = array_replace($after,['id'=>$rid,'marker'=>$set->provider === 'aliyun' ? '' : $marker]);
            // Persist the provider receipt before readback. A lost create response is never redispatched.
            $this->save($job,$m,'preparing');
            MachineEntryDomainInventory::target($m['slots'],$this->provider->inspectRecordSet($c,$target),false);
            $m['slots'][$key]['checked'] = true;
            unset($m['creating']);
            return $this->save($job,$m,'preparing');
        }
        MachineEntryDomainInventory::target($m['slots'],$rows,true);
        return DB::transaction(function () use ($job,$set,$m,$binding,$policy,$snapshot,$anchorKey,$admin) {
            $this->services->actor($admin);
            if (!MachineIntentJson::same($this->services->snapshot($set->service_id,$m['revision']),$snapshot)) throw new CloudException('config_changed');
            $this->activate($set,$binding,$policy,$m,$anchorKey,$admin,$job->id);
            DB::table(MachineEntryDomainNodes::TABLE)->where('set_id',$set->id)->update(['hostname'=>$m['host']]);
            return $this->save($job,$m,$m['withdraw'] ? 'withdrawing' : 'retained',!$m['withdraw']);
        });
    }

    public function consume(MachineDnsCredential $c,array $set,array $action): void
    {
        if ($this->dispatch !== [$c->id,$c->revision,$set,$action]) throw new CloudException('entry_write_not_authorized');
        $this->dispatch = null;
    }

    private function write(int $admin,MachineDnsCredential $c,array $set,array $action): string
    {
        $this->services->actor($admin);
        MachineFailoverOperatorPermit::requireEnabled();
        if (!MachineDnsCredential::query()->useWritePdo()->whereKey($c->id)->where('revision',$c->revision)->where('provider',$c->provider)->exists())
            throw new CloudException('dns_credential_changed');
        $this->dispatch = [$c->id,$c->revision,$set,$action];
        try { return $this->provider->entryDomainWrite($c,$set,$action,$this); }
        finally { $this->dispatch = null; }
    }

    private function activate(DnsSet $set,Binding $binding,array $policy,array $m,string $anchorKey,int $admin,string $job): void
    {
        $pin = $binding->payload['pin']; $anchor = $m['slots'][$anchorKey]['new'];
        $nextPin = array_replace($pin,['hostname'=>$m['host'],'id'=>$anchor['id'],'remark_hash'=>hash('sha256',$anchor['marker'])]);
        if ($set->provider === 'cloudflare') $nextPin['zone'] = $m['zone'];
        $nextPolicy = array_replace($policy,['hostname'=>$m['host'],'record_id'=>$anchor['id'],'service_revision'=>$m['revision']]);
        if (!isset($binding->payload['release'])) unset($nextPolicy['release_id']);
        $previous = $binding->payload['entry_authority'] ?? [];
        $authority = ['original_scope'=>$previous['original_scope'] ?? MachineFailoverMemberDns::scope($pin),
            'original_policy'=>$previous['original_policy'] ?? $policy,'policy'=>$nextPolicy];
        $markerScope = MachineMemberIpv6Sync::scope($set);
        $set->fill(['hostname'=>$m['host'],'zone'=>$m['zone'],'zone_name'=>$m['zone_name'],'scope'=>hash('sha256',$m['host']),'revision'=>$set->revision+1,'updated_by'=>$admin])->save();
        $settings = DB::table(MachineMemberIpv6Sync::SETTINGS)->where('set_id',$set->id);
        $existing = $settings->first();
        DB::table(MachineMemberIpv6Sync::SETTINGS)->updateOrInsert(['set_id'=>$set->id],
            ['scope_hash'=>MachineMemberIpv6Sync::scope($set),'marker_scope'=>$existing->marker_scope ?? $markerScope]
            + (!$existing ? ['enabled'=>false,'generation'=>0,'admin_id'=>$admin] : []));
        foreach ($m['slots'] as $key=>$slot) {
            if ($key === $anchorKey) continue;
            $v6 = $slot['old']['type'] === 'AAAA';
            $q = $v6 ? DB::table(MachineMemberIpv6Sync::RECORDS)->where('set_id',$set->id) : DB::table(MachineFailoverMemberDns::TABLE)->where('service_id',$set->service_id);
            if ($q->where('member_id',$slot['member'])->where('record_id',$slot['old']['id'])->update(['record_id'=>$slot['new']['id']]
                + ($v6 ? [] : ['scope_hash'=>MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($nextPin))])) !== 1)
                throw new CloudException('dns_ownership_changed');
        }
        $binding->fill(['active_service_id'=>null,'superseded_at'=>time()])->save();
        $receipt = MachineFailoverHandoverEvidence::hash(['entry_domain_v1',$job,$binding->id,$m]);
        $payload = array_replace($binding->payload,['pin'=>$nextPin,'entry_authority'=>$authority,'previous_binding'=>$binding->id,
            'authority_sha256'=>MachineFailoverHandoverEvidence::hash($nextPolicy),
            'stop_receipt'=>['manual_attestation_sha256'=>$receipt,'baseline_sha256'=>$receipt,'observed_at'=>time()]]);
        $next = Binding::create(['id'=>(string)Str::uuid(),'service_id'=>$set->service_id,'active_service_id'=>$set->service_id,
            'service_revision'=>$m['revision'],'admin_id'=>$admin,'context_hash'=>$binding->context_hash,'proof_hash'=>$receipt,'enrolled_at'=>time(),'payload'=>$payload]);
        $snapshot = $this->services->snapshot($set->service_id,$m['revision']);
        $this->managed->finishEntryScope($next,$snapshot);
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$set->service_id);
        $row = $prefs->lockForUpdate()->first();
        if ($row && ($row->enabled || $row->binding_id !== null)) {
            if ($row->binding_id !== $binding->id || !empty($row->scan_ticket)) throw new CloudException('managed_dns_scope_changed');
            $prefs->update(['binding_id'=>$next->id,'context_hash'=>$next->context_hash,'service_revision'=>$m['revision']]);
        }
    }
}
