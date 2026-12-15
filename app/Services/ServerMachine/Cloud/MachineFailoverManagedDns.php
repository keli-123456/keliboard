<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsBinding;
use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverDnsRun as DnsRun;
use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverManagedRecord as Binding;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverService;
use App\Models\MachineOwnedInstance;
use App\Services\ServerMachine\Dns\DnsException;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class MachineFailoverManagedDns
{
    public const PURPOSE = 'managed_record_enrollment_v1';

    public function __construct(private MachineFailoverServiceRegistry $registry, private DnsProviderClient $provider) {}

    public function find(int $service): ?Binding
    {
        return Schema::hasTable(Binding::TABLE) ? Binding::query()->useWritePdo()->where('active_service_id', $service)->first() : null;
    }

    public function review(array $scope, int $member): array
    {
        if (!Schema::hasTable(Binding::TABLE)) throw new CloudException('managed_dns_migration_required');
        $snapshot = $this->registry->snapshot($scope['service_id'], $scope['service_revision']);
        $set = $this->oneA($snapshot, $member);
        $this->assertNoLegacyWriter($set['hostname']);
        $credential = MachineDnsCredential::query()->useWritePdo()->find($set['credential_id']);
        if (!$credential || $credential->revision !== $set['credential_revision'] || $credential->provider !== $set['provider'])
            throw new CloudException('dns_credential_changed');
        try {
            $rows = $this->provider->inspectRecordSet($credential, $set);
        } catch (DnsException) { throw new CloudException('dns_inventory_unconfirmed'); }
        return $this->reviewInventory($scope,$member,$snapshot,$set,$rows);
    }

    private function reviewInventory(array $scope,int $member,array $snapshot,array $set,array $rows,?array $source=null): array
    {
        $binding = $this->find($scope['service_id']);
        if ($binding) {
            if (!MachineFailoverMemberDns::matchesProvider($binding->payload['pin'],$set['provider'],$set['zone']))
                throw new CloudException('managed_dns_scope_changed');
            $rows = MachineFailoverMemberDns::anchorRows($scope['service_id'], $binding->payload['pin'], $rows);
        }
        $recordId = $binding?->payload['pin']['id'] ?? $scope['record_id'] ?? null;
        if (($set['provider'] === 'cloudflare' || !empty($binding?->payload['pin']['entry_selected']) || !empty($scope['entry_selected'])) && is_string($recordId))
            $rows = $this->pinnedAnchor($rows,$recordId);
        $record = $this->singleRecord($rows);
        $source ??= app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$member];
        if ($record['ttl'] !== ($binding?->payload['publication_ttl'] ?? $set['ttl']) || $record['content'] !== $source['addresses']['A']
            || (str_starts_with($record['marker'], 'keli-') && $record['marker'] !== $set['slots'][0]['marker']))
            throw new CloudException('managed_dns_identity_changed');
        $pin = ['id' => $record['id'], 'set_id' => $set['id'], 'set_revision' => $set['revision'],
            'member_id' => $member, 'hostname' => $set['hostname'], 'credential_id' => $set['credential_id'],
            'credential_revision' => $set['credential_revision'], 'ttl' => $set['ttl'], 'remark_hash' => hash('sha256', $record['marker']),
            'slot_marker' => $set['slots'][0]['marker']];
        if ($set['provider'] === 'cloudflare') $pin += ['provider'=>'cloudflare','zone'=>$set['zone']];
        if (!empty($binding?->payload['pin']['entry_selected']) || !empty($scope['entry_selected'])) $pin['entry_selected'] = true;
        return ['pin' => $pin, 'baseline_sha256' => MachineFailoverHandoverEvidence::hash([$scope['context_hash'], $pin, $record['content']])];
    }

    public function enroll(array $scope, array $review, array $proof, int $admin, MachineFailoverHandoverEvidence $evidence): Binding
    {
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $receipt = $evidence->stopped($scope, $admin, $proof, time());
        return $this->registry->locked(fn () => DB::transaction(function () use ($scope, $review, $receipt, $admin) {
            $this->registry->actor($admin);
            if (MachineDnsEnrollmentSync::pending($scope['service_id'])) throw new CloudException('dns_enrollment_pending');
            if (($scope['launch_mode'] ?? null) !== self::PURPOSE
                || !hash_equals($scope['baseline_sha256'], $receipt['baseline_sha256'] ?? '')
                || !hash_equals($scope['baseline_sha256'], $review['baseline_sha256'])
                || ($scope['record_id'] ?? null) !== $review['pin']['id']
                || ($receipt['observed_at'] ?? 0) < time() - 300 || $scope['expires_at'] <= time())
                throw new CloudException('handover_stop_unconfirmed');
            $snapshot = $this->registry->snapshot($scope['service_id'], $scope['service_revision']);
            if (!hash_equals($scope['context_hash'], $this->registry->fingerprint($snapshot))) throw new CloudException('handover_scope_changed');
            $this->assertNoLegacyWriter($review['pin']['hostname']);
            if (Grant::query()->useWritePdo()->whereNotNull('writer_slot')->exists())
                throw new CloudException('run_active');
            app(MachineFailoverHandover::class)->assertSettledForManaged($scope['service_id']);
            if ($current = $this->find($scope['service_id'])) {
                if (hash_equals($current->proof_hash, $receipt['proof_sha256'])) return $current;
                if ($current->admin_id === $admin && hash_equals($current->context_hash, $scope['context_hash'])
                    && MachineIntentJson::same($current->payload['pin'], $review['pin'])) throw new CloudException('managed_dns_already_enrolled');
                $current->fill(['active_service_id' => null, 'superseded_at' => time()])->save();
            }
            return Binding::query()->create(['id' => (string) Str::uuid(), 'service_id' => $scope['service_id'],
                'active_service_id' => $scope['service_id'],
                'service_revision' => $scope['service_revision'], 'admin_id' => $admin, 'context_hash' => $scope['context_hash'],
                'proof_hash' => $receipt['proof_sha256'], 'enrolled_at' => time(),
                'payload' => ['pin' => $review['pin'], 'release' => $scope['release'], 'stop_receipt' => $receipt,
                    'authority_sha256' => $scope['authority_sha256']]]);
        }));
    }

    public function manualReview(array $snapshot, int $member, int $admin): ?array
    {
        $service = $snapshot['service'];
        if (MachineDnsEnrollmentSync::pending($service['id'])) throw new CloudException('dns_enrollment_pending');
        $policy = $this->manualPolicy($service['id']);
        if (!is_array($policy) || ($policy['service_revision'] ?? null) !== $service['revision']
            || ($policy['admin_id'] ?? null) !== $admin || ($policy['member_id'] ?? null) !== $member) return null;

        MachineFailoverOperatorPermit::requireLegacyClosed();
        $this->assertIdle($service['id']);
        // Machine software is selected at execution, not when the administrator confirms DNS ownership.
        unset($policy['release_id']);
        $scope = ['service_id' => $service['id'], 'service_revision' => $service['revision'],
            'context_hash' => $this->registry->fingerprint($snapshot)];
        $review = $this->review($scope + ['record_id'=>$policy['record_id'] ?? null], $member);
        if (($policy['record_id'] ?? null) !== $review['pin']['id']
            || ($policy['hostname'] ?? null) !== $review['pin']['hostname'])
            throw new CloudException('managed_dns_identity_changed');
        return $scope + $review + ['authority_sha256' => MachineFailoverHandoverEvidence::hash($policy)];
    }

    // Review is deliberately independent of a replacement, a failed probe, or a cloud token.
    public function reviewSet(array $snapshot, int $setId, int $setRevision, int $admin): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $this->registry->actor($admin);
        $service = $snapshot['service']['id'];
        $previousHash = $this->registry->fingerprint($snapshot);
        $snapshot = MachineMemberDnsExecutionScope::forEnrollment($snapshot);
        $member = $snapshot['members'][0]['id'] ?? throw new CloudException('native_source_identity_changed');
        $set = $this->oneA($snapshot,$member);
        if ($set['id'] !== $setId || $set['revision'] !== $setRevision) throw new CloudException('config_changed');
        if (!Schema::hasTable(Binding::TABLE) || !Schema::hasTable(MachineFailoverServiceAuto::TABLE)
            || !Schema::hasColumns(MachineFailoverMemberDns::TABLE,['inherited','publication_ttl']))
            throw new CloudException('managed_dns_migration_required');
        if ($this->find($service) || MachineDnsEnrollmentSync::pending($service)) throw new CloudException('managed_dns_already_enrolled');
        [$credential,$source]=$this->enrollmentInputs($snapshot,$set,$member);
        $ip=$source['addresses']['A'];
        try { $rows = $this->provider->inspectRecordSet($credential,$set); }
        catch (DnsException) { throw new CloudException('dns_inventory_unconfirmed'); }
        $ipv6=MachineDnsEnrollmentSync::ipv6($setId);
        $scope = ['service_id'=>$service,'service_revision'=>$snapshot['service']['revision'],'context_hash'=>$this->registry->fingerprint($snapshot),
            'entry_selected'=>true];
        $matches = array_values(array_filter($rows,fn ($r) => $r['hostname'] === $set['hostname'] && $r['type'] === 'A'
            && $r['line'] === 'default' && $r['content'] === $ip));
        $eligible=array_filter($rows,fn($r)=>$r['line']==='default' && !MachineEntryDomainInventory::reason($r)
            && ($r['type']==='A' || $ipv6[0]));
        if (count($matches)===1 && $matches[0]['ttl']===$set['ttl'] && ($matches[0]['marker']!=='' || count($eligible)===1)) {
            // Preserve the original single-record enrollment, including its pre-existing remark.
            $scope['record_id']=$matches[0]['id'];
            $review = $this->reviewInventory($scope,$member,$snapshot,$set,$rows,$source);
        } else {
            $plan=app(MachineDnsEnrollmentSync::class)->plan($snapshot,$source,$rows,$ipv6);
            $plan['previous_hash']=$previousHash;
            $pin=['id'=>$plan['slots'][$member.':A']['selected']['id'] ?? null,'member_id'=>$member,'entry_selected'=>true,
                'set_id'=>$setId,'set_revision'=>$setRevision,'credential_id'=>$set['credential_id'],'credential_revision'=>$set['credential_revision'],
                'hostname'=>$set['hostname'],'ttl'=>$set['ttl'],'slot_marker'=>$set['slots'][0]['marker']];
            if ($set['provider']==='cloudflare') $pin+=['provider'=>'cloudflare','zone'=>$set['zone']];
            $review=['pin'=>$pin,'enrollment'=>$plan,'baseline_sha256'=>MachineFailoverHandoverEvidence::hash([$scope,$plan])];
        }
        $policy = ['admin_id'=>$admin,'member_id'=>$member,'service_revision'=>$scope['service_revision'],
            'hostname'=>$set['hostname'],'record_id'=>$review['pin']['id']];
        return $scope + $review + ['record_set_policy'=>$policy,'authority_sha256'=>MachineFailoverHandoverEvidence::hash($policy),
            'source'=>MachineFailoverHandoverEvidence::hash($source),'address'=>$ip,'ipv6'=>$ipv6,
            'previous_hash'=>$previousHash,'automation'=>$this->automationScope($service,$admin,$scope['service_revision'],$previousHash)];
    }

    private function enrollmentInputs(array $snapshot,array $set,int $member): array
    {
        $service=$snapshot['service']['id'];
        $setId=$set['id'];
        $this->assertIdle($service);
        $this->assertNoLegacyWriter($set['hostname']);
        app(MachineFailoverDnsRegistry::class)->conflict($set['hostname'],$setId);
        if (DB::table(MachineFailoverMemberDns::TABLE)->where('service_id',$service)->exists()
            || (Schema::hasTable(MachineMemberIpv6Sync::RECORDS) && DB::table(MachineMemberIpv6Sync::RECORDS)->where('set_id',$setId)->exists())
            || MachineFailoverPool::conflicts($service,$set['hostname'])) throw new CloudException('dns_writer_busy');
        $credential = MachineDnsCredential::query()->useWritePdo()->find($set['credential_id']);
        if (!$credential || $credential->revision !== $set['credential_revision'] || $credential->provider !== $set['provider'])
            throw new CloudException('dns_credential_changed');
        $source = app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$member];
        $ip = $source['addresses']['A'] ?? null;
        if (!is_string($ip) || !MachineOwnedInstance::query()->whereKey($source['instance']['id'])->where('status','active')->where('ip',$ip)->exists())
            throw new CloudException('native_source_identity_changed');
        return [$credential,$source];
    }

    public function pendingContext(Binding $job,DnsSet $set): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $this->registry->actor($job->admin_id);
        $primary=$job->payload['pin']['member_id'];
        $raw=$this->registry->snapshot($job->service_id,$job->service_revision);
        $snapshot=MachineMemberDnsExecutionScope::forEnrollment($raw);
        $wire=$this->oneA($snapshot,$primary);
        $plan=$job->payload['enrollment'];
        if ($this->find($job->service_id) || $job->proof_hash!==$job->payload['stop_receipt']['manual_attestation_sha256']
            || $set->id!==$wire['id'] || $set->revision!==$wire['revision'] || $set->hostname!==$wire['hostname']
            || !hash_equals($job->context_hash,$this->registry->fingerprint($snapshot))
            || !hash_equals($plan['previous_hash'],$this->registry->fingerprint($raw))
            || $plan['ipv6']!==MachineDnsEnrollmentSync::ipv6($set->id)
            || ($plan['ipv6'][0] && !MachineMemberIpv6Sync::ownsSavedScope($set)))
            throw new CloudException('managed_dns_scope_changed');
        return [$snapshot,...$this->enrollmentInputs($snapshot,$wire,$primary)];
    }

    private function automationScope(int $service,int $admin,int $revision,string $hash): array
    {
        $row = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id',$service)
            ->when(DB::transactionLevel() > 0,fn ($q) => $q->lockForUpdate())->first();
        if ($row && ($row->binding_id || ($row->enabled && ((int)$row->admin_id !== $admin
            || (int)$row->service_revision !== $revision || !hash_equals($hash,(string)$row->context_hash)))))
            throw new CloudException('managed_dns_scope_changed');
        return [(bool)($row->enabled ?? false),(int)($row->generation ?? 0)];
    }

    public function enrollManual(int $service, int $revision, int $member, int $admin, string $reviewHash, string $requestHash, int $expires, ?array $set = null): void
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $this->registry->actor($admin);
        $work = function () use ($service, $revision, $member, $admin, $reviewHash, $requestHash, $expires, $set) {
            $this->registry->actor($admin);
            $snapshot = $this->registry->snapshot($service, $revision);
            if ($pending=MachineDnsEnrollmentSync::pending($service)) {
                if ($pending->proof_hash!==$requestHash || $pending->admin_id!==$admin) throw new CloudException('dns_enrollment_pending');
                return;
            }
            if ($current = $this->find($service)) {
                if (!hash_equals($current->proof_hash, $requestHash)) throw new CloudException('managed_dns_already_enrolled');
                $this->assertCurrent($current, $snapshot, $admin, $member, initiating: true);
                return;
            }
            if ($set && Binding::query()->useWritePdo()->where('proof_hash',$requestHash)->exists())
                throw new CloudException('managed_dns_scope_changed');
            $review = $set ? $this->reviewSet($snapshot,$set[0],$set[1],$admin) : $this->manualReview($snapshot, $member, $admin);
            if (!$review || !hash_equals($reviewHash, MachineFailoverHandoverEvidence::hash($review)))
                throw new CloudException('managed_dns_scope_changed');
            DB::transaction(function () use ($service, $revision, $admin, $review, $requestHash, $expires) {
                $this->registry->actor($admin);
                $snapshot = $this->registry->snapshot($service, $revision);
                if (isset($review['record_set_policy'])) {
                    if (!hash_equals($review['previous_hash'],$this->registry->fingerprint($snapshot)))
                        throw new CloudException('config_changed');
                    $snapshot = MachineMemberDnsExecutionScope::forEnrollment($snapshot);
                    $source = app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$review['pin']['member_id']];
                    if (!hash_equals($review['source'], MachineFailoverHandoverEvidence::hash($source))
                        || !MachineOwnedInstance::query()->whereKey($source['instance']['id'])->where('status','active')
                            ->where('ip',$review['address'])->lockForUpdate()->first()) throw new CloudException('native_source_identity_changed');
                }
                if (!hash_equals($review['context_hash'], $this->registry->fingerprint($snapshot)))
                    throw new CloudException('managed_dns_scope_changed');
                $this->assertNoLegacyWriter($review['pin']['hostname']);
                $this->assertIdle($service);
                if ($expires <= now()->getTimestamp()) throw new CloudException('operator_confirmation_expired');
                $binding = Binding::query()->create(['id' => (string) Str::uuid(), 'service_id' => $service,
                    'active_service_id' => isset($review['enrollment']) ? null : $service,
                    'service_revision' => $revision, 'admin_id' => $admin, 'context_hash' => $review['context_hash'],
                    'proof_hash' => $requestHash, 'enrolled_at' => time(),
                    'payload' => ['pin' => $review['pin'], 'authority_sha256' => $review['authority_sha256'],
                        'settings_scope' => $this->settingsScope($snapshot, $review['pin']['member_id']),
                        'stop_receipt' => ['manual_attestation_sha256' => $requestHash, 'baseline_sha256' => $review['baseline_sha256'],
                            'observed_at' => time()]] + array_intersect_key($review,['record_set_policy'=>true,'enrollment'=>true])]);
                if (isset($review['automation'])) {
                    if ($review['automation'] !== $this->automationScope($service,$admin,$revision,$review['previous_hash']))
                        throw new CloudException('config_changed');
                    if ($review['automation'][0] && !isset($review['enrollment'])) {
                        $changed = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service)
                            ->whereNull('scan_ticket')->whereNull('binding_id')->update(['binding_id'=>$binding->id,'context_hash'=>$review['context_hash']]);
                        if ($changed !== 1) throw new CloudException('dns_writer_busy');
                    }
                }
            });
        };
        if (!$set) { $this->registry->locked($work); return; }
        $model = DnsSet::where('service_id',$service)->where('revision',$set[1])->find($set[0]);
        if (!$model) throw new CloudException('config_changed');
        app(MachineMemberIpv6Sync::class)->locked($model,$work);
    }

    private function assertIdle(int $service): void
    {
        if (Grant::query()->useWritePdo()->whereNotNull('writer_slot')->exists()
            || Execution::query()->useWritePdo()->where('service_id', $service)->where('status', 'running')->exists())
            throw new CloudException('run_active');
        app(MachineFailoverHandover::class)->assertSettledForManaged($service);
    }

    private function manualPolicy(int $service): ?array
    {
        $binding = $this->find($service);
        if (isset($binding?->payload['record_set_policy'])) {
            return $binding->payload['entry_authority']['policy'] ?? $binding->payload['record_set_policy'];
        }
        // The Web container's scope may be supplied independently of the shared configuration cache.
        $env = env('MACHINE_FAILOVER_MANUAL_RECORD_ENROLLMENT');
        $scopes = is_string($env) ? json_decode($env, true) : config('machine_failover.manual_record_enrollment_scopes');
        $policy = is_array($scopes) ? ($scopes[$service] ?? null) : null;
        if (!is_array($policy)) return null;
        $continuity = $binding?->payload['entry_authority'] ?? null;
        if (!$continuity || !MachineIntentJson::same($policy,$continuity['original_policy'])) return $policy;
        return $continuity['policy'];
    }

    public static function memberAllowance(int $service): ?array
    {
        $binding = app(self::class)->find($service);
        if (!$binding) return null;
        // The active enrollment, never an environment entry or an IP match, owns this set.
        $pin = $binding->payload['pin'] ?? [];
        if ($binding->service_id !== $service || !isset($pin['set_id'],$pin['set_revision'],$pin['member_id'],
            $pin['credential_id'],$pin['credential_revision'],$pin['hostname'],$pin['ttl'],$pin['slot_marker'],$pin['remark_hash'])
            || !is_string($pin['id'] ?? null) || $pin['id'] === '') throw new CloudException('managed_dns_scope_changed');
        return MachineFailoverMemberDns::scope($pin);
    }

    public function entryPolicy(Binding $binding,int $admin,array $snapshot): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $this->assertIdle($binding->service_id);
        $this->assertCurrent($binding,$snapshot,$admin,$binding->payload['pin']['member_id'],initiating:true,settingsOnly:true);
        $policy = $this->manualPolicy($binding->service_id);
        $pin = $binding->payload['pin'];
        if (!$policy || !isset($binding->payload['stop_receipt']['manual_attestation_sha256'])
            || $policy['hostname'] !== $pin['hostname'] || $policy['record_id'] !== $pin['id']
            || !MachineIntentJson::same(self::memberAllowance($binding->service_id),MachineFailoverMemberDns::scope($pin)))
            throw new CloudException('managed_dns_scope_changed');
        return $policy;
    }

    public function finishEntryScope(Binding $binding,array $snapshot): void
    {
        if (DB::transactionLevel() < 1 || !isset($binding->payload['entry_authority'])) throw new CloudException('managed_dns_scope_changed');
        $binding->fill(['context_hash'=>$this->registry->fingerprint($snapshot),'payload'=>array_replace($binding->payload,
            ['settings_scope'=>$this->settingsScope($snapshot,$binding->payload['pin']['member_id'])])])->save();
    }

    // Recheck the Web-only enrollment policy on submission. A worker can verify
    // the signed digest of this existing binding, never enroll a new record.
    public function submissionProof(int $service, string $id, int $admin): string
    {
        $binding = $this->find($service);
        if (!$binding || $binding->id !== $id || $binding->admin_id !== $admin)
            throw new CloudException('managed_dns_scope_changed');
        if (isset($binding->payload['stop_receipt']['manual_attestation_sha256'])) $this->assertManualPolicy($binding);
        return self::bindingDigest($binding);
    }

    public static function bindingDigest(Binding $binding): string
    {
        return MachineFailoverHandoverEvidence::hash([$binding->id, $binding->service_id, $binding->service_revision,
            $binding->admin_id, $binding->context_hash, $binding->proof_hash, $binding->payload]);
    }

    private function assertManualPolicy(Binding $binding): void
    {
        $policy = $this->manualPolicy($binding->service_id);
        if (!array_key_exists('release', $binding->payload)) unset($policy['release_id']);
        if ($policy === null || !hash_equals($binding->payload['authority_sha256'], MachineFailoverHandoverEvidence::hash($policy)))
            throw new CloudException('managed_dns_scope_changed');
    }

    public function assertCurrent(Binding $binding, array $snapshot, int $admin, int $member, bool $initiating = false, bool $settingsOnly = false, ?int $automaticGeneration = null): void
    {
        if ($binding->admin_id !== $admin || $binding->active_service_id !== $snapshot['service']['id']
            || ($binding->payload['pin']['member_id'] ?? null) !== $member)
            throw new CloudException('managed_dns_scope_changed');
        $anchored = $settingsOnly && $initiating
            && isset($binding->payload['stop_receipt']['manual_attestation_sha256'], $binding->payload['settings_scope']);
        if ($anchored ? !hash_equals($binding->payload['settings_scope'], $this->settingsScope($snapshot, $member))
            : !$this->exactContext($binding, $snapshot))
            throw new CloudException('managed_dns_scope_changed');
        $set = $this->oneA($snapshot, $member);
        $pin = $binding->payload['pin'];
        if (!MachineFailoverMemberDns::matchesProvider($pin,$set['provider'],$set['zone'])
            || $pin['set_id'] !== $set['id'] || $pin['set_revision'] !== $set['revision']
            || $pin['credential_id'] !== $set['credential_id'] || $pin['credential_revision'] !== $set['credential_revision']
            || $pin['hostname'] !== $set['hostname'] || $pin['ttl'] !== $set['ttl'] || $pin['slot_marker'] !== $set['slots'][0]['marker'])
            throw new CloudException('managed_dns_scope_changed');
        if (isset($binding->payload['record_set_policy'])) $this->assertManualPolicy($binding);
        $this->assertNoLegacyWriter($set['hostname']);
        if ($automaticGeneration !== null) {
            if (!$anchored || !app()->runningInConsole()) throw new CloudException('managed_dns_scope_changed');
            $this->assertAutomationOwnsBinding($binding, $admin, $automaticGeneration);
        } elseif ($initiating && isset($binding->payload['stop_receipt']['manual_attestation_sha256'])) {
            if ($settingsOnly && app()->runningInConsole() && MachineFailoverOperator::checkingBinding(self::bindingDigest($binding))
                && env('MACHINE_FAILOVER_MANUAL_RECORD_ENROLLMENT') === null
                && config('machine_failover.manual_record_enrollment_scopes', []) === []) return;
            $this->assertManualPolicy($binding);
        }
    }

    // A staged move deliberately changes the service revision, not the authority over the old record.
    public function assertAutomaticRebind(int $service, array $proof, object $auto): void
    {
        $binding = $this->find($service);
        if (!$binding || !app()->runningInConsole() || (int)$auto->service_id !== $service
            || $binding->admin_id !== (int)$auto->admin_id || $binding->id !== $auto->binding_id
            || self::bindingDigest($binding) !== $proof['digest']) throw new CloudException('managed_dns_scope_changed');
        MachineTemplateRebind::verify($proof,(int)$auto->admin_id,$auto->context_hash,$binding->id);
        $this->assertNoLegacyWriter($binding->payload['pin']['hostname']);
        $this->assertAutomationOwnsBinding($binding,(int)$auto->admin_id,(int)$auto->generation,$auto);
    }

    private function assertAutomationOwnsBinding(Binding $binding, int $admin, int $generation, ?object $rebind = null): void
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $this->registry->actor($admin);
        $pin = $binding->payload['pin'];
        $allowed = self::memberAllowance($binding->service_id);
        if (!is_array($allowed) || !MachineIntentJson::same($allowed, MachineFailoverMemberDns::scope($pin)))
            throw new CloudException('managed_dns_scope_changed');
        $row = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $binding->service_id)->first();
        if (!$row || !$row->enabled || $generation < 1 || (int)$row->generation !== $generation || (int)$row->admin_id !== $admin
            || $row->binding_id !== $binding->id || (int)$row->service_revision !== (int)($rebind->service_revision ?? $binding->service_revision)
            || !hash_equals($rebind->context_hash ?? $binding->context_hash, (string)$row->context_hash)) throw new CloudException('managed_dns_scope_changed');

        // Settings continuity retains the original manual receipt, even when the active binding is a successor.
        $receipt = $binding->payload['stop_receipt']['manual_attestation_sha256'];
        if (!is_string($receipt) || !preg_match('/^[a-f0-9]{64}$/D', $receipt)) throw new CloudException('managed_dns_scope_changed');
        $origins = Binding::query()->useWritePdo()->where('service_id', $binding->service_id)->where('admin_id', $admin)
            ->where('proof_hash', $receipt)->limit(2)->get();
        $origin = $origins->count() === 1 ? $origins->first() : null;
        if (!$origin || ($origin->payload['stop_receipt']['manual_attestation_sha256'] ?? null) !== $receipt
            || !MachineIntentJson::same($origin->payload['pin'], $pin)
            || !MachineIntentJson::same($origin->payload['release'] ?? null, $binding->payload['release'] ?? null)) throw new CloudException('managed_dns_scope_changed');
        $authority = ['admin_id' => $admin, 'member_id' => $pin['member_id'], 'service_revision' => $origin->service_revision,
            'hostname' => $pin['hostname'], 'record_id' => $pin['id']];
        if (isset($origin->payload['release'])) $authority['release_id'] = $origin->payload['release']['id'];
        $digest = MachineFailoverHandoverEvidence::hash($authority);
        if (($origin->payload['authority_sha256'] ?? null) !== $digest || ($binding->payload['authority_sha256'] ?? null) !== $digest)
            throw new CloudException('managed_dns_scope_changed');
        if (isset($binding->payload['record_set_policy']) || $this->manualPolicy($binding->service_id) !== null) {
            $this->assertManualPolicy($binding);
        }
    }

    private function exactContext(Binding $binding, array $snapshot): bool
    {
        return $binding->service_revision === $snapshot['service']['revision']
            && hash_equals($binding->context_hash, $this->registry->fingerprint($snapshot));
    }

    public function linkPolicySettings(Policy $next, int $admin): void
    {
        if (array_diff(array_keys($next->getDirty()), ['daily_limit', 'cooldown_seconds', 'revision', 'updated_by', 'catalog_checked_at'])
            || !Schema::hasTable(Binding::TABLE)) return;
        $member = MachineFailoverMember::query()->where('policy_id', $next->id)->where('enabled', true)->first();
        $binding = $member ? $this->find($member->service_id) : null;
        if (!$binding || !isset($binding->payload['stop_receipt']['manual_attestation_sha256'])) return;
        if (DB::transactionLevel() < 1) throw new CloudException('operator_scope_changed');
        $revision = MachineFailoverService::query()->findOrFail($member->service_id)->revision;
        $snapshot = $this->registry->snapshot($member->service_id, $revision);
        $this->assertIdle($member->service_id);
        $this->assertCurrent($binding, $snapshot, $admin, $member->id, initiating: true, settingsOnly: true);
        $this->rememberSettingsScope($member->service_id, $revision, $admin);
        $source = app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$member->id];
        if ($next->revision !== $member->policy_revision + 1
            || MachineOwnedInstance::query()->whereKey($source['instance']['id'])->where('active_policy_id', $next->id)
                ->where('policy_revision', $member->policy_revision)->update(['policy_revision' => $next->revision]) !== 1)
            throw new CloudException('source_ownership_unverified');
        $member->fill(['policy_revision' => $next->revision])->save();
    }

    private function settingsScope(array $snapshot, int $member): string
    {
        $this->oneA($snapshot, $member);
        $source = app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$member];
        $policy = Policy::query()->useWritePdo()->findOrFail($snapshot['members'][0]['policy_id'])->getAttributes();
        // A nullable migration must not invalidate previously enrolled A records.
        if ((bool)($policy['create_ipv6'] ?? true)) unset($policy['create_ipv6']);
        // Compare all other fields, including new ones, the physical source and the exact DNS slots.
        foreach (['revision', 'daily_limit', 'cooldown_seconds', 'updated_by', 'updated_at', 'catalog_checked_at'] as $field) unset($policy[$field]);
        // This historical digest binds the original A only. Review and execution separately pin the entire saved layout.
        unset($snapshot['member_dns_scope']);
        unset($source['instance']['policy_revision'], $snapshot['service']['revision'], $snapshot['service']['attempt_limit'],
            $snapshot['members'][0]['policy_revision'], $snapshot['members'][0]['attempt_limit'], $snapshot['members'][0]['policy']['daily_limit']);
        return MachineFailoverHandoverEvidence::hash([$snapshot, $policy, $source]);
    }

    // Keep only the identity anchor. The old execution context is deliberately not rewritten:
    // the next manual start still needs a fresh review and provider readback.
    public function anchorMemberTemplate(Binding $binding, array $snapshot, int $member): void
    {
        if (DB::transactionLevel() < 1 || !isset($binding->payload['stop_receipt']['manual_attestation_sha256'])
            || $binding->active_service_id !== $snapshot['service']['id'] || $binding->payload['pin']['member_id'] !== $member)
            throw new CloudException('managed_dns_scope_changed');
        $binding->fill(['payload' => array_replace($binding->payload, ['settings_scope' => $this->settingsScope($snapshot, $member)])])->save();
    }

    /** Anchor an exact legacy registration, or its proven successor after a completed cutover. */
    public function rememberSettingsScope(int $service, int $revision, int $admin, ?string $acceptedTask = null, ?string $settledBinding = null): void
    {
        if (DB::transactionLevel() < 1) throw new CloudException('operator_scope_changed');
        $binding = $this->find($service);
        if (!$binding || $binding->admin_id !== $admin || $binding->service_revision !== $revision
            || ($acceptedTask !== null && $binding->id !== $settledBinding)
            || !isset($binding->payload['stop_receipt']['manual_attestation_sha256'])
            || ($acceptedTask === null && isset($binding->payload['settings_scope']))) return;
        try {
            $snapshot = $this->registry->snapshot($service, $revision);
            if (!$this->exactContext($binding, $snapshot)) return;
            $member = $binding->payload['pin']['member_id'];
            // A worker settling its already-bound grant does not need the Web-only enrollment policy.
            $this->assertCurrent($binding, $snapshot, $admin, $member, initiating: $acceptedTask === null);
            if ($acceptedTask !== null && app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$member]['task']['id'] !== $acceptedTask) return;
            $scope = $this->settingsScope($snapshot, $member);
        } catch (CloudException|ModelNotFoundException) { return; } // A stale registration cannot acquire a new scope.
        $binding->fill(['payload' => array_replace($binding->payload, ['settings_scope' => $scope])])->save();
    }

    public function reviewSettingsChange(Binding $binding, array $snapshot, int $admin, int $member, ?int $automaticGeneration = null): ?array
    {
        if ($this->exactContext($binding, $snapshot)) return null;
        $this->assertCurrent($binding, $snapshot, $admin, $member, initiating: true, settingsOnly: true, automaticGeneration: $automaticGeneration);
        $context = $this->registry->fingerprint($snapshot);
        return ['context' => $context] + $this->review(['service_id' => $binding->service_id,
            'service_revision' => $snapshot['service']['revision'], 'context_hash' => $context], $member);
    }

    /** No provider I/O in the transaction. Bind the readback to this exact snapshot and A record. */
    public function bindingForStart(Binding $binding, array $snapshot, int $admin, int $member, ?array $review, ?int $automaticGeneration = null): Binding
    {
        if (DB::transactionLevel() < 1) throw new CloudException('operator_scope_changed');
        $this->assertCurrent($binding, $snapshot, $admin, $member, initiating: true, settingsOnly: true, automaticGeneration: $automaticGeneration);
        return $this->successor($binding,$snapshot,$admin,$member,$review);
    }

    private function successor(Binding $binding,array $snapshot,int $admin,int $member,?array $review): Binding
    {
        if (!isset($binding->payload['stop_receipt']['manual_attestation_sha256'])) return $binding;
        if ($this->exactContext($binding, $snapshot)) {
            if (!isset($binding->payload['settings_scope']))
                $binding->fill(['payload' => $binding->payload + ['settings_scope' => $this->settingsScope($snapshot, $member)]])->save();
            return $binding;
        }
        $revision = $snapshot['service']['revision'];
        $context = $this->registry->fingerprint($snapshot);
        $payload = $binding->payload;
        if (!$review || $review['context'] !== $context || !MachineIntentJson::same($payload['pin'], $review['pin']))
            throw new CloudException('managed_dns_identity_changed');
        $payload['previous_binding'] = $binding->id;
        $payload['stop_receipt']['baseline_sha256'] = $review['baseline_sha256'];
        $binding->fill(['active_service_id' => null, 'superseded_at' => time()])->save();
        return Binding::query()->create(['id' => (string) Str::uuid(), 'service_id' => $binding->service_id,
            'active_service_id' => $binding->service_id, 'service_revision' => $revision, 'admin_id' => $admin, 'context_hash' => $context,
            'proof_hash' => MachineFailoverHandoverEvidence::hash(['settings_continuity_v1', $binding->id, $binding->proof_hash, $context, $review]),
            'enrolled_at' => $binding->enrolled_at, 'payload' => $payload]);
    }

    /** Caller holds the service and hostname locks and has reconciled only the confirmed record IDs. */
    public function completeRebind(Binding $binding, array $snapshot, int $admin, array $inventory, ?object $auto = null, ?array $proof = null): void
    {
        $member = $binding->payload['pin']['member_id'];
        $context = $this->registry->fingerprint($snapshot);
        if ($auto) {
            if (!$proof || $context !== $auto->context_hash || DB::transactionLevel() < 1) throw new CloudException('config_changed');
            $this->assertAutomaticRebind($binding->service_id,$proof,$auto);
        }
        $scope = ['service_id'=>$binding->service_id,'service_revision'=>$snapshot['service']['revision'],'context_hash'=>$context];
        $review = $this->reviewInventory($scope,$member,$snapshot,$this->oneA($snapshot,$member),$inventory);
        $this->anchorMemberTemplate($binding,$snapshot,$member);
        if (!$auto) {
            $this->bindingForStart($binding,$snapshot,$admin,$member,['context'=>$context]+$review);
            return;
        }
        $next = $this->successor($binding,$snapshot,$admin,$member,['context'=>$context]+$review);
        if ($next->id !== $binding->id && DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$binding->service_id)
            ->where('enabled',true)->where('generation',$auto->generation)->where('binding_id',$binding->id)
            ->update(['binding_id'=>$next->id]) !== 1) throw new CloudException('config_changed');
    }

    public function forGrant(?Grant $grant): ?Binding
    {
        $id = $grant?->stop_receipt['managed_record_id'] ?? null;
        if ($id === null) return null;
        if (!is_string($id) || !Schema::hasTable(Binding::TABLE)
            || !($binding = Binding::query()->useWritePdo()->find($id))
            || $binding->service_id !== $grant->service_id || $binding->service_revision !== $grant->service_revision
            || $binding->admin_id !== $grant->admin_id || !hash_equals($binding->context_hash, $grant->context_hash)
            || !hash_equals($binding->proof_hash, $grant->stop_receipt['ownership_proof'] ?? '')
            || ($binding->payload['authority_sha256'] ?? null) !== ($grant->stop_receipt['authority_sha256'] ?? null)
            || !MachineIntentJson::same($binding->payload['stop_receipt'],
                array_intersect_key($grant->stop_receipt, $binding->payload['stop_receipt']))
            || (array_key_exists('task_release_sha256', $grant->stop_receipt)
                ? $grant->stop_receipt['task_release_sha256'] !== MachineFailoverHandoverEvidence::hash($grant->release)
                : !MachineIntentJson::same($binding->payload['release'] ?? null, $grant->release)))
            throw new CloudException('managed_dns_scope_changed');
        return $binding;
    }

    public function forRun(string $run): ?Binding
    {
        if (!Schema::hasTable(Binding::TABLE)) return null;
        $parent = Execution::query()->useWritePdo()->find($run);
        if (!$parent && ($child = DnsRun::query()->useWritePdo()->find($run)))
            $parent = Execution::query()->useWritePdo()->find($child->payload['native_binding']['context']['execution_id'] ?? '');
        $id = $parent?->payload['handover_grant_id'] ?? null;
        return is_string($id) ? $this->forGrant(Grant::query()->useWritePdo()->find($id)) : null;
    }

    public function applyIdentity(Binding $binding, array $set, array $rows): array
    {
        MachineManagedDnsTtl::assertSettled($set['id'], $binding->payload['pin']['id']);
        $pin = $binding->payload['pin'];
        $rows = MachineFailoverMemberDns::anchorRows($binding->service_id, $pin, $rows, pinnedWrite: true);
        $record = $this->singleRecord(($set['provider'] === 'cloudflare' || !empty($pin['entry_selected'])) ? $this->pinnedAnchor($rows,$pin['id']) : $rows);
        if (!MachineFailoverMemberDns::matchesProvider($pin,$set['provider'],$set['zone']) || $set['id'] !== $pin['set_id'] || $set['revision'] !== $pin['set_revision']
            || $set['credential_id'] !== $pin['credential_id'] || $set['credential_revision'] !== $pin['credential_revision']
            || $record['hostname'] !== $pin['hostname'] || $record['ttl'] !== ($binding->payload['publication_ttl'] ?? $pin['ttl']) || $record['id'] !== $pin['id']
            || !hash_equals($pin['remark_hash'], hash('sha256', $record['marker'])))
            throw new CloudException('managed_dns_identity_changed');
        // The journal uses the registered slot identity; the provider remark is never changed.
        return [array_replace($record, ['marker' => $pin['slot_marker']])];
    }

    public function assertUpdate(Binding $binding, array $set, array $action, ?string $knownId = null): void
    {
        MachineManagedDnsTtl::assertSettled($set['id'], $binding->payload['pin']['id']);
        $pin = $binding->payload['pin'];
        $address = $action['after']['content'] ?? null;
        if (is_string($address) && Schema::hasTable(MachineFailoverMemberDns::TABLE)
            && DB::table(MachineFailoverMemberDns::TABLE)->useWritePdo()->where('service_id',$binding->service_id)
                ->where(fn ($q) => $q->where('published_ip',$address)->orWhere('desired_ip',$address))->exists())
            throw new CloudException('dns_shared_address');
        if (($action['kind'] ?? null) !== 'update' || !MachineFailoverMemberDns::matchesProvider($pin,$set['provider'],$set['zone']) || $set['id'] !== $pin['set_id']
            || ($knownId !== null && $knownId !== $pin['id'])
            || $set['revision'] !== $pin['set_revision'] || $set['credential_id'] !== $pin['credential_id']
            || $set['credential_revision'] !== $pin['credential_revision']
            || ($action['before']['id'] ?? null) !== $pin['id'] || ($action['member_id'] ?? null) !== $pin['member_id']
            || ($action['after']['hostname'] ?? null) !== $pin['hostname'] || ($action['after']['ttl'] ?? null) !== ($binding->payload['publication_ttl'] ?? $pin['ttl'])
            || $set['ttl'] !== ($binding->payload['publication_ttl'] ?? $pin['ttl'])
            || ($action['after']['marker'] ?? null) !== $pin['slot_marker']
            || ($action['after']['type'] ?? null) !== 'A' || ($action['after']['line'] ?? null) !== 'default')
            throw new CloudException('managed_dns_identity_changed');
    }

    public function oneA(array $snapshot, int $member): array
    {
        $sets = $snapshot['dns_sets'] ?? [];
        $set = $sets[0] ?? [];
        $slot = $set['slots'][0] ?? [];
        if (count($sets) !== 1 || count($set['slots'] ?? []) !== 1 || count($snapshot['members']) !== 1
            || $snapshot['service']['max_parallel'] !== 1
            || ($snapshot['members'][0]['id'] ?? null) !== $member || ($slot['member_id'] ?? null) !== $member
            || !in_array($set['provider'] ?? null,['aliyun','cloudflare'],true) || ($slot['type'] ?? null) !== 'A' || ($slot['line'] ?? null) !== 'default')
            throw new CloudException('managed_dns_single_a_required');
        return $set;
    }

    private function singleRecord(array $rows): array
    {
        $record = $rows[0] ?? [];
        if (count($rows) !== 1 || ($record['type'] ?? null) !== 'A' || ($record['line'] ?? null) !== 'default'
            || ($record['locked'] ?? true) || ($record['proxied'] ?? true))
            throw new CloudException('managed_dns_single_a_required');
        return $record;
    }

    // The primary slot may coexist with unrelated records. A hostname or matching IP is not ownership.
    private function pinnedAnchor(array $rows,string $id): array
    {
        $selected = array_values(array_filter($rows,fn ($row) => $row['id'] === $id));
        if (count($selected) !== 1) throw new CloudException('managed_dns_identity_changed');
        $anchor = $this->singleRecord($selected);
        foreach ($rows as $row) {
            if ($row['id'] !== $id && ($row['type'] === 'CNAME'
                || ($row['type'] === 'A' && $row['content'] === $anchor['content'])))
                throw new CloudException('dns_foreign_record');
        }
        return $selected;
    }

    private function assertNoLegacyWriter(string $hostname): void
    {
        if (Schema::hasTable('v2_machine_dns_binding')
            && MachineDnsBinding::query()->useWritePdo()->where('hostname', $hostname)->where('enabled', true)->exists())
            throw new CloudException('legacy_dns_writer_active');
    }
}
