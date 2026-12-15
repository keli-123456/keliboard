<?php

declare(strict_types=1);
namespace App\Services\ServerMachine\Cloud;

use App\Jobs\MachineMemberIpv6CheckJob;
use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverDnsSlot as Slot;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance as Instance;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MachineMemberIpv6Sync
{
    public const SETTINGS = 'v2_failover_ipv6_sync', RECORDS = 'v2_failover_member_aaaa';
    private ?array $dispatch = null;
    public function __construct(private DnsProviderClient $provider, private MachineFailoverServiceRegistry $services) {}

    private static function settings(int $id) { return DB::table(self::SETTINGS)->useWritePdo()->where('set_id',$id); }
    private static function records(int $id) { return DB::table(self::RECORDS)->useWritePdo()->where('set_id',$id); }
    public static function scope(DnsSet $set): string
    {
        return MachineFailoverHandoverEvidence::hash($set->only(['id','service_id','revision','credential_id','credential_revision','provider','zone','hostname','ttl']));
    }

    public static function independentOfA(array $pin): bool
    {
        if (!Schema::hasTable(self::SETTINGS)) return false;
        $s = self::settings($pin['set_id'])->first();
        // After opt-out, manual AAAA may remain. They must not block this same pinned A writer.
        if (!$s) return false;
        $set = DnsSet::query()->useWritePdo()->find($pin['set_id']);
        return $set && MachineFailoverMemberDns::matchesProvider($pin,$set->provider,$set->zone)
            && $set->revision === $pin['set_revision'] && $set->hostname === $pin['hostname']
            && $set->credential_id === $pin['credential_id'] && $set->credential_revision === $pin['credential_revision']
            && $set->ttl === $pin['ttl'] && $s->scope_hash === self::scope($set);
    }

    public static function separateWriter(array $pin): bool
    {
        if (!Schema::hasTable(self::SETTINGS)) return false;
        $set = DnsSet::query()->useWritePdo()->find($pin['set_id']);
        if (!$set || !self::ownsSavedScope($set)) return false;
        $scope = MachineMemberAInspection::scope($set);
        return !empty($scope['explicit']) && MachineIntentJson::same($scope['pin'],$pin);
    }

    public static function ownsSavedScope(DnsSet $set): bool
    {
        return Schema::hasTable(self::SETTINGS) && Schema::hasTable(self::RECORDS)
            && self::settings($set->id)->value('scope_hash') === self::scope($set);
    }

    public static function hasTtlEdit(DnsSet $set): bool
    {
        if (!Schema::hasTable(self::SETTINGS)) return false;
        $settings = self::settings($set->id)->first();
        return isset($settings->marker_scope) && $settings->scope_hash === self::scope($set);
    }

    /** A different saved revision may only hide individually verified sibling records from the A planner. */
    public function withoutOwnedIpv6(array $pin, array $rows): array
    {
        if (!Schema::hasTable(self::SETTINGS) || !Schema::hasTable(self::RECORDS)) return $rows;
        $set = DnsSet::query()->useWritePdo()->find($pin['set_id']);
        if (!$set || $set->revision === $pin['set_revision']) return $rows;
        $scope = MachineMemberAInspection::scope($set);
        if (empty($scope['explicit']) || !MachineIntentJson::same($scope['pin'],$pin)) return $rows;
        $records = self::records($set->id)->get();
        if ($records->isEmpty()) return $rows;
        if (self::settings($set->id)->value('scope_hash') !== self::scope($set)) throw new CloudException('ipv6_ownership_unconfirmed');
        $ids = array_count_values(array_column($rows,'id'));
        $owned = [];
        foreach ($records as $record) {
            $id = $record->record_id;
            $member = (int)$record->member_id;
            $peer = $scope['peers'][$member] ?? [];
            $derived = !isset($scope['explicit'][$member]) && !empty($peer['inherited']) && $peer['id'] && $peer['ip'];
            if ($record->state !== 'verified' || !$id || ($ids[$id] ?? 0) !== 1 || isset($owned[$id])
                || (!isset($scope['explicit'][$member]['A']) && !$derived) || !$this->exact($set,$record,$rows))
                throw new CloudException('ipv6_ownership_unconfirmed');
            $owned[$id] = true;
        }
        return array_values(array_filter($rows, fn ($row) => !isset($owned[$row['id']])));
    }

    public static function view(DnsSet $set): ?array
    {
        if (!Schema::hasTable(self::SETTINGS)) return null;
        $s = self::settings($set->id)->first();
        $slots = Slot::query()->where('set_id',$set->id)->get();
        if ((!$s || !$s->enabled && !self::records($set->id)->exists()) && ($slots->isEmpty() || !$slots->every(fn ($r) => $r->type === 'A' && $r->line === 'default'))) {
            try { if (empty(MachineMemberAInspection::scope($set)['explicit'])) return null; }
            catch (CloudException) { return null; }
        }
        return ['enabled'=>(bool)($s->enabled ?? false),'generation'=>(int)($s->generation ?? 0),
            'withdrawing'=>$s && !$s->enabled && self::records($set->id)->whereIn('state',['withdraw','deleting'])->exists(),
            'unresolved'=>$s && !$s->enabled && self::records($set->id)->where('state','review')->exists(),
            'blocker'=>$s->blocker ?? null];
    }

    public function inspectRecords(int $setId,array $members,array $addresses,array $inventory,array &$report): void
    {
        if (!Schema::hasTable(self::SETTINGS) || !self::settings($setId)->exists()) return;
        $set = DnsSet::query()->findOrFail($setId);
        if (self::settings($setId)->value('scope_hash') !== self::scope($set)) return;
        foreach (self::records($setId)->orderBy('member_id')->get() as $r) {
            $member = (int)$r->member_id;
            if (!isset($members[$member])) continue;
            $expected = $addresses[$member]['AAAA'] ?? null;
            try { $owned = $r->record_id ? $this->exact($set,$r,$inventory) : null; }
            catch (CloudException) { $owned = null; }
            if ($owned && isset($report['unassigned_records'])) $report['unassigned_records']--;
            $reason = match (true) {
                !$members[$member]['enabled'] => 'member_disabled',
                !$owned || $r->state !== 'verified' => 'ownership_unconfirmed',
                !$expected => 'address_unconfirmed',
                $expected !== $r->address => 'address_mismatch',
                default => 'exact_match',
            };
            $report['ipv6_rows'][] = ['slot_id'=>null,'member_id'=>$member,'type'=>'AAAA','line'=>'default',
                'state'=>match ($reason) { 'exact_match'=>'match','address_mismatch'=>'conflict',default=>'unconfirmed' },
                'reason'=>$reason,'panel_marker'=>(bool)$owned,'expected_ip'=>$expected,'observed_ips'=>$owned ? [$owned['content']] : [],
                'record_count'=>$owned ? 1 : 0];
        }
    }

    public static function assertEditable(DnsSet $set): void
    {
        MachineManagedDnsTtl::assertSettled($set->id);
        if (Schema::hasTable(self::SETTINGS) && (self::settings($set->id)->where('enabled',true)->exists() || self::records($set->id)->exists()))
            throw new CloudException('disable_ipv6_sync_first');
    }

    // Called inside the settings transaction after checking that every slot and identity field is unchanged.
    public static function prepareTtlEdit(DnsSet $set,int $admin): void
    {
        MachineManagedDnsTtl::assertSettled($set->id);
        if (\App\Models\MachineFailoverHandoverGrant::query()->whereNotNull('writer_slot')->exists()
            || self::records($set->id)->where('state','!=','verified')->exists()) throw new CloudException('dns_writer_busy');
        $s = self::settings($set->id)->first();
        $old = self::scope($set);
        if ($s && $s->scope_hash !== $old || !$s && self::records($set->id)->exists()) throw new CloudException('config_changed');
        if (!$s) {
            $binding = app(MachineFailoverManagedDns::class)->find($set->service_id);
            $pin = $binding?->payload['pin'] ?? [];
            if (($pin['set_id'] ?? null) !== $set->id || $pin['set_revision'] !== $set->revision || $pin['ttl'] !== $set->ttl) return;
            self::settings($set->id)->insert(['set_id'=>$set->id,'enabled'=>false,'generation'=>0,'admin_id'=>$admin,'scope_hash'=>$old]);
        }
        self::settings($set->id)->whereNull('marker_scope')->update(['marker_scope'=>$old]);
        self::records($set->id)->whereNull('publication_ttl')->update(['publication_ttl'=>$set->ttl]);
    }

    public static function finishTtlEdit(DnsSet $set): void
    {
        self::settings($set->id)->update(['scope_hash'=>self::scope($set),'next_check'=>0,'generation'=>DB::raw('generation + 1')]);
    }

    public function locked(DnsSet $set, callable $work): mixed
    {
        return $this->services->withDnsLocks($set->hostname, $set->credential_id, function () use ($set,$work) {
            $fresh = DnsSet::query()->useWritePdo()->findOrFail($set->id);
            if (self::scope($set) !== self::scope($fresh)) throw new CloudException('config_changed');
            return $work($fresh);
        });
    }

    private function credential(DnsSet $set): MachineDnsCredential
    {
        $c = MachineDnsCredential::query()->useWritePdo()->find($set->credential_id);
        if (!$c || $c->revision !== $set->credential_revision || $c->provider !== $set->provider) throw new CloudException('dns_credential_changed');
        return $c;
    }

    public function configure(int $admin, int $service, int $revision, int $id, int $setRevision, int $generation,
        bool $enable, ?string $confirmation): array
    {
        $this->services->actor($admin);
        $set = DnsSet::query()->where('service_id',$service)->findOrFail($id);
        return $this->locked($set,function ($set) use ($admin,$service,$revision,$setRevision,$generation,$enable,$confirmation) {
            if (MachineDnsEnrollmentSync::pending($service)) throw new CloudException('dns_enrollment_pending');
            MachineManagedDnsTtl::assertSettled($set->id);
            $this->services->actor($admin);
            app(MachineFailoverDnsRegistry::class)->service($service,$revision);
            $view = self::view($set);
            if (!$view || $set->revision !== $setRevision || $view['generation'] !== $generation || ($view['enabled'] === $enable && ($enable || !$view['unresolved']))
                || $view['withdrawing']) throw new CloudException('config_changed');
            $scope = self::scope($set);
            $c = $this->credential($set);
            $list = $blocked = [];
            if (!$enable) {
                if (self::settings($set->id)->value('scope_hash') !== $scope) throw new CloudException('config_changed');
                $rows = $this->provider->inspectRecordSet($c,$set->toArray());
                foreach (self::records($set->id)->orderBy('member_id')->get() as $r) {
                    try { $owned = $r->record_id && in_array($r->state,['verified','review'],true) && $this->exact($set,$r,$rows); }
                    catch (CloudException) { $owned = false; }
                    if (!$owned) { $blocked[] = (int)$r->member_id; continue; }
                    $list[] = ['member_id'=>(int)$r->member_id,'id'=>$r->record_id,'address'=>$r->address];
                }
            }
            $proof = MachineFailoverHandoverEvidence::hash([$admin,$scope,$revision,$generation,$enable,$list,$blocked]);
            if ($confirmation === null) return ['records'=>$list,'blocked'=>$blocked,'proof'=>$proof];
            if (!hash_equals($proof,$confirmation)) throw new CloudException('config_changed');
            if ($enable && self::records($set->id)->exists()) throw new CloudException('ipv6_ownership_unconfirmed');
            DB::transaction(function () use ($set,$scope,$enable,$generation,$admin,$blocked,$list) {
                if (!$enable) {
                    self::records($set->id)->whereIn('member_id',$blocked)->update(['state'=>'review']);
                    self::records($set->id)->whereIn('member_id',array_column($list,'member_id'))->update(['state'=>'withdraw']);
                }
                self::settings($set->id)->updateOrInsert(['set_id'=>$set->id],['scope_hash'=>$scope,'enabled'=>$enable,'generation'=>$generation+1,
                    'admin_id'=>$admin,'cursor'=>0,'blocker'=>$blocked ? 'ipv6_ownership_unconfirmed' : null,'next_check'=>0]);
            });
            return ['saved'=>true];
        });
    }

    public static function schedule(): void
    {
        if (!Schema::hasTable(self::SETTINGS)) return;
        $due = DB::table(self::SETTINGS)->where('next_check','<=',time())->where(function ($q) {
            $q->where('enabled',true)->orWhereIn('set_id',DB::table(self::RECORDS)->whereIn('state',['withdraw','deleting'])->select('set_id'));
        });
        foreach ($due->orderBy('next_check')->limit(5)->get() as $s) {
            if (self::settings($s->set_id)->where('generation',$s->generation)->where('next_check',$s->next_check)
                ->update(['next_check'=>time()+60])) MachineMemberIpv6CheckJob::dispatch((int)$s->set_id,(int)$s->generation);
        }
    }

    public function check(int $id,int $generation): void
    {
        $set = DnsSet::query()->useWritePdo()->find($id);
        if (!$set) return;
        $check = fn (?array $read = null) => $this->locked($set,function ($set) use ($id,$generation,$read) {
            if (MachineDnsEnrollmentSync::pending($set->service_id)) return;
            $s = self::settings($id)->first();
            if (!$s || (int)$s->generation !== $generation) return;
            $state = self::settings($id)->where('generation',$generation);
            try {
                MachineFailoverOperatorPermit::requireEnabled();
                $this->services->actor((int)$s->admin_id);
                if ($s->scope_hash !== self::scope($set)) throw new CloudException('config_changed');
                app(MachineFailoverHandover::class)->assertSettledForManaged($set->service_id);
                foreach (['run','execution','dns_run'] as $name)
                    if (DB::table('v2_machine_failover_'.$name)->where('service_id',$set->service_id)->where('status','running')->exists()) throw new CloudException('run_active');
                if (MachineFailoverPool::conflicts($set->service_id,$set->hostname)
                    || DB::table('v2_machine_dns_binding')->where('hostname',$set->hostname)->where('enabled',true)->exists()) throw new CloudException('dns_writer_busy');
                $credential = $this->credential($set);
                if (!$s->enabled) {
                    $record = self::records($id)->whereIn('state',['withdraw','deleting'])->orderBy('member_id')->first();
                    if ($record) {
                        try { $this->reconcile($set,$credential,(int)$record->member_id,null); }
                        catch (CloudException $err) {
                            if ($err->getMessage() === 'ipv6_ownership_unconfirmed') self::records($id)->where('member_id',$record->member_id)->update(['state'=>'review']);
                            throw $err;
                        }
                    }
                } else {
                    $members = array_values(array_unique(array_merge(Slot::query()->where('set_id',$id)->where('type','A')->where('line','default')
                        ->pluck('member_id')->all(), MachineMemberAInspection::memberIds($set))));
                    sort($members);
                    $member = collect($members)->first(fn ($m) => $m > $s->cursor) ?? ($members[0] ?? null);
                    if (!$member) return;
                    $ledger = self::records($id)->where('member_id',$member)->first();
                    if ($read !== null) {
                        if ($read['cursor'] !== $s->cursor || $read['member'] !== $member || $read['ledger'] !== (array)$ledger
                            || $read['admin'] !== (int)$s->admin_id) return;
                    } elseif ($ledger && $ledger->state === 'verified' && $ledger->record_id
                        && (int)($ledger->publication_ttl ?? $set->ttl) === $set->ttl) {
                        return ['member'=>$member, 'admin'=>(int)$s->admin_id, 'cursor'=>$s->cursor, 'ledger'=>(array)$ledger];
                    }
                    $state->update(['cursor'=>$member]);
                    if (isset($read['error'])) throw $read['error'];
                    $this->syncMember($set,$credential,$member,(int)$s->admin_id,verification: $read['verification'] ?? null);
                }
                $state->update(['blocker'=>self::records($id)->where('state','review')->exists() ? 'ipv6_ownership_unconfirmed' : null]);
            } catch (CloudException|\App\Services\ServerMachine\Dns\DnsException $e) {
                $state->update(['blocker'=>preg_match('/^[a-z0-9_]{1,64}$/D',$e->getMessage()) ? $e->getMessage() : 'ipv6_sync_unconfirmed']);
            }
        });
        try {
            if ($read = $check()) {
                try {
                    $revision = \App\Models\MachineFailoverService::query()->findOrFail($set->service_id)->revision;
                    $read['verification'] = app(MachineFailoverDnsInspection::class)->inspectWithInventory(
                        $set->service_id,$revision,$id,$set->revision,$read['admin']);
                } catch (CloudException|\App\Services\ServerMachine\Dns\DnsException $e) {
                    $read['error'] = $e;
                }
                $check($read);
            }
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $error) {
            if ($error->getMessage() !== 'dns_acquisition_timeout') throw $error;
            // Only reschedule this DNS check. Do not retry an uncertain create/update/delete here.
            $retry = time() + 5 + $id % 5;
            self::settings($id)->where('generation',$generation)->where('next_check','>',$retry)
                ->where(fn ($q) => $q->whereNull('blocker')->orWhere('blocker','dns_writer_busy'))
                ->update(['blocker'=>'dns_writer_busy','next_check'=>$retry]);
        }
    }

    public function syncPlannedChild(int $id,\App\Models\MachineFailoverExecution $run,Member $member): void
    {
        $this->locked(DnsSet::query()->findOrFail($id), function ($set) use ($run,$member) {
            app(MachineManualChildReplacement::class)->assertDnsWriter($run,$member,$set->id);
            $s = self::settings($set->id)->first();
            if (!$s || !$s->enabled) return;
            if ($set->service_id !== $member->service_id || $s->scope_hash !== self::scope($set)) throw new CloudException('config_changed');
            $this->services->actor((int)$s->admin_id);
            if (DB::table('v2_machine_dns_binding')->where('hostname',$set->hostname)->where('enabled',true)->exists())
                throw new CloudException('dns_writer_busy');
            $this->syncMember($set,$this->credential($set),$member->id,(int)$s->admin_id,true);
        });
    }

    private function syncMember(DnsSet $set,MachineDnsCredential $c,int $id,int $admin,bool $mandatory = false,?array $verification = null): void
    {
        $m = Member::query()->where('service_id',$set->service_id)->where('enabled',true)->find($id);
        if (!$m && !$mandatory) return;
        if (!$m) throw new CloudException('member_missing');
        $p = Policy::query()->find($m->policy_id);
        $i = Instance::query()->where('active_policy_id',$m->policy_id)->where('status','active')->first();
        if (!$i || !$p || $p->revision !== $m->policy_revision || $i->policy_revision !== $p->revision || $m->machine_id !== $p->machine_id) {
            if ($mandatory) throw new CloudException('member_dns_acceptance_unverified');
            return;
        }
        $pin = app(MachineNativeDnsAdmission::class)->sourcePin($p,$i);
        $inspection = app(MachineFailoverDnsInspection::class);
        $service = \App\Models\MachineFailoverService::query()->findOrFail($set->service_id);
        $ip = $pin['addresses']['AAAA'] ?? null;
        // A pre-read may only confirm a settled, unchanged AAAA. Changes always use
        // a fresh locked inspection and the normal intent and readback sequence.
        if ($verification && ($verification[0]['service_revision'] !== $service->revision || !$ip
            || self::records($set->id)->where('member_id',$id)->value('address') !== $ip)) $verification = null;
        $report = $verification[0] ?? $inspection->inspect($service->id,$service->revision,$set->id,$set->revision,$admin);
        if (!collect($report['rows'])->contains(fn ($r) => $r['type'] === 'A' && $r['line'] === 'default' && $r['member_id'] === $id
            && $r['state'] === 'match' && $r['expected_ip'] === $i->ip)) throw new CloudException('member_dns_acceptance_unverified');
        if ($ip !== null) {
            [, $reported,$task] = $inspection->ownedAddresses($p);
            if (MachineEntryProbe::publicIp($ip) !== $ip || !str_contains($ip,':') || $task !== $i->task_id || !in_array($ip,$reported,true))
                throw new CloudException('member_dns_acceptance_unverified');
        }
        $this->reconcile($set,$c,$id,$ip,$verification[1] ?? null);
        if ($mandatory) {
            $record = self::records($set->id)->where('member_id',$id)->first();
            if ($ip === null ? $record !== null : (!$record || $record->state !== 'verified' || $record->address !== $ip
                || (int)($record->publication_ttl ?? $set->ttl) !== $set->ttl))
                throw new CloudException('ipv6_readback_unconfirmed');
        }
        if ($m->auto_joined_at) {
            $task = \App\Models\MachineProvisionTask::query()->useWritePdo()->findOrFail($i->task_id);
            MachineChildRetirement::published($task, $m, $set->id, true);
        }
    }

    public function marker(DnsSet $set,int $member): string
    {
        $scope = self::settings($set->id)->first()->marker_scope ?? self::scope($set);
        return 'keli-set-'.substr(hash('sha256',$scope.':AAAA:'.$member),0,48);
    }

    public function exact(DnsSet $set,object $r,array $rows): ?array
    {
        $row = null;
        foreach ($rows as $record) if ($record['id'] === $r->record_id) { $row = $record; break; }
        if (!$row) return null;
        if ($row['type'] !== 'AAAA' || $row['hostname'] !== $set->hostname || $row['ttl'] !== (int)($r->publication_ttl ?? $set->ttl) || $row['line'] !== 'default'
            || $row['locked'] || $row['proxied'] || $row['marker'] !== ($set->provider === 'aliyun' ? '' : $this->marker($set,(int)$r->member_id))
            || $row['content'] !== $r->address) throw new CloudException('ipv6_ownership_unconfirmed');
        return $row;
    }

    private function reconcile(DnsSet $set,MachineDnsCredential $c,int $member,?string $ip,?array $verification = null): void
    {
        $table = self::records($set->id)->where('member_id',$member);
        $r = (clone $table)->first();
        if ($verification !== null && (!$r || !$ip || $r->state !== 'verified' || $r->address !== $ip
            || (int)($r->publication_ttl ?? $set->ttl) !== $set->ttl)) throw new CloudException('ipv6_ownership_unconfirmed');
        if (!$r && !$ip) return;
        if ($r && !$r->record_id) throw new CloudException('ipv6_ownership_unconfirmed');
        $siblings = self::records($set->id)->where('member_id','!=',$member);
        if ($ip && (clone $siblings)->where('address',$ip)->exists()) throw new CloudException('dns_shared_address');
        if ($r && $siblings->where('record_id',$r->record_id)->exists()) throw new CloudException('ipv6_ownership_unconfirmed');
        $wire = $set->toArray();
        if ($ip !== null && $r && $r->state === 'verified' && isset($r->publication_ttl) && (int)$r->publication_ttl !== $set->ttl) {
            $marker = $this->marker($set,$member);
            MachineManagedDnsTtl::reconcile($this->provider,$c,$wire,self::scope($set).':'.$member,$r->record_id,'AAAA',$r->address,
                hash('sha256',$set->provider === 'aliyun' ? '' : $marker),(int)$r->publication_ttl,$marker,
                function ($action) use ($c,$wire) {
                    $this->dispatch = [$c->id,$c->revision,$wire,$action];
                    try { return $this->provider->publishMemberIpv6($c,$wire,$action,$this); }
                    finally { $this->dispatch = null; }
                },function () use ($table,$r,$set) {
                    if ((clone $table)->where('record_id',$r->record_id)->where('address',$r->address)->where('state','verified')
                        ->where('publication_ttl',$r->publication_ttl)->update(['publication_ttl'=>$set->ttl]) !== 1)
                        throw new CloudException('ipv6_ownership_unconfirmed');
                });
            return;
        }
        if ($r) MachineManagedDnsTtl::assertSettled($set->id, $r->record_id);
        $inventory = $verification ?? $this->provider->inspectRecordSet($c,$wire);
        if (count(array_unique(array_column($inventory,'id'))) !== count($inventory)) throw new CloudException('ipv6_ownership_unconfirmed');
        $marker = $this->marker($set,$member);
        if ($set->provider === 'cloudflare' && collect($inventory)->contains(fn ($row) =>
            $row['marker'] === $marker && $row['id'] !== ($r->record_id ?? null))) throw new CloudException('ipv6_ownership_unconfirmed');
        $before = $r ? $this->exact($set,$r,$inventory) : null;
        if ($r && $r->state !== 'verified' && !($r->state === 'withdraw' && $ip === null)) {
            // After a lost write response only read back the known ID. Never repeat an uncertain mutation.
            if ($r->state === 'deleting' && !$before) { $table->delete(); return; }
            if (in_array($r->state,['creating','updating'],true) && $before) { $table->update(['state'=>'verified']); return; }
            throw new CloudException('ipv6_ownership_unconfirmed');
        }
        if ($r && !$before) throw new CloudException('ipv6_ownership_unconfirmed');
        if ($r && $ip === $r->address) return;
        if ($verification !== null) throw new CloudException('ipv6_ownership_unconfirmed');
        if ($ip && collect($inventory)->contains(fn ($v) => $v['type'] === 'CNAME'
            || ($v['type'] === 'AAAA' && $v['line'] === 'default' && $v['content'] === $ip))) throw new CloudException('dns_foreign_record');
        $after = $ip ? ['hostname'=>$set->hostname,'type'=>'AAAA','line'=>'default','ttl'=>$set->ttl,'content'=>$ip,'marker'=>$marker,'locked'=>false,'proxied'=>false] : null;
        $action = ['kind'=>!$r ? 'create' : ($ip ? 'update' : 'delete'),'before'=>$before,'after'=>$after];
        if (!$ip) $action['before']['marker'] = $marker; // The Aliyun delete codec requires a slot; the wire sends only RecordId.
        if (!$r) self::records($set->id)->insert(['set_id'=>$set->id,'member_id'=>$member,'state'=>'creating','address'=>$ip]);
        else $table->update(['state'=>$ip ? 'updating' : 'deleting','address'=>$ip ?? $r->address]);
        $this->dispatch = [$c->id,$c->revision,$wire,$action];
        try { $id = $this->provider->publishMemberIpv6($c,$wire,$action,$this); }
        finally { $this->dispatch = null; }
        if ($r ? $id !== $r->record_id : in_array($id,array_column($inventory,'id'),true)) throw new CloudException('ipv6_ownership_unconfirmed');
        if (!$r) $table->update(['record_id'=>$id]);
        $readback = $this->provider->inspectRecordSet($c,$wire);
        $others = fn ($rows) => array_column(array_filter($rows,fn ($v) => $v['id'] !== $id),null,'id');
        if (!MachineIntentJson::same($others($inventory),$others($readback))) throw new CloudException('dns_inventory_changed');
        if ((bool)$this->exact($set,(clone $table)->first(),$readback) !== ($ip !== null)) throw new CloudException('ipv6_readback_unconfirmed');
        if ($ip) $table->update(['state'=>'verified']); else $table->delete();
    }

    public function consume(MachineDnsCredential $c,array $set,array $action): void
    {
        if ($this->dispatch !== [$c->id,$c->revision,$set,$action]) throw new CloudException('orchestration_disabled');
        $this->dispatch = null;
    }
}
