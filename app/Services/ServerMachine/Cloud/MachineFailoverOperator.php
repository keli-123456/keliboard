<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverHandoverGrant as Grant;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverOperator
{
    private const PURPOSE = 'native_failover_start_v1';
    private const ENROLL = 'native_failover_dns_enroll_v1';
    private static ?string $checkingBinding = null;

    public static function checkingBinding(string $digest): bool
    {
        return self::$checkingBinding !== null && hash_equals(self::$checkingBinding, $digest);
    }

    public function __construct(private MachineFailoverServiceRegistry $registry, private MachineFailoverShadow $shadow,
        private MachineFailoverTriggerPreview $plans, private MachineFailoverNativeBridge $native, private MachineFailoverRunner $runner,
        private MachineFailoverHandover $handover) {}

    public function preview(int $service, int $revision, int $admin, ?int $plannedMember = null, bool $retryDefault = false): array
    {
        [$view, $scope] = $this->inspect($service, $revision, $admin, $plannedMember);
        if ($scope === null) return $view + ['request_id' => null, 'confirmation' => null];

        if ($plannedMember !== null) {
            // Compare complete previews without exposing the pins. Only the encrypted token authorizes a start.
            $view['scope_hash'] = MachineFailoverHandoverEvidence::hash([
                self::PURPOSE, $admin, $service, $revision, $plannedMember, $view['members'], $scope,
            ]);
        }
        $request = bin2hex(random_bytes(16));
        $token = ['purpose' => self::PURPOSE, 'admin' => $admin, 'service' => $service, 'revision' => $revision,
            'request' => $request, 'expires_at' => $view['valid_until'], 'scope' => $scope];
        if ($plannedMember !== null && MachineFailoverOperatorRequests::available()) {
            $token['deferred'] = true;
            // The short preview is valid only for submission and claim. Pin a separate,
            // bounded verification budget in new tickets, never in the service settings.
            $token['check_seconds'] = MachineFailoverOperatorRequests::CHECK_SECONDS;
            if (isset($scope['managed_record'])) $token['binding_digest'] = app(MachineFailoverManagedDns::class)
                ->submissionProof($service, $scope['managed_record'], $admin);
            if ($retry = MachinePlannedRetry::offer($token, $retryDefault)) {
                $view['retry_cooldown'] = $retry['cooldown'];
                $continuous = $token + ['retry_generation' => $retry['generation'], 'retry_cooldown' => $retry['cooldown']];
                // Legacy clients submit confirmation when the checkbox is cleared. Never
                // change its meaning unless the client requested the new default.
                if ($retryDefault) {
                    $view['single_confirmation'] = Crypt::encryptString(json_encode($token, JSON_THROW_ON_ERROR));
                    $token = $continuous;
                } else {
                    $view['retry_confirmation'] = Crypt::encryptString(json_encode($continuous, JSON_THROW_ON_ERROR));
                }
                $view['scope_hash'] = MachineFailoverHandoverEvidence::hash([$view['scope_hash'], $retry]);
            }
        }
        return $view + ['request_id' => $request, 'confirmation' => Crypt::encryptString(json_encode($token, JSON_THROW_ON_ERROR))];
    }

    public function start(int $service, string $confirmation, int $admin): array
    {
        $this->registry->actor($admin);
        $token = $this->decode($service, $confirmation, $admin);
        $existing = $this->receipt($service, $token['request'], $admin);
        if ($existing['status'] !== null) return $existing;
        if ($token['expires_at'] <= now()->getTimestamp()) throw new CloudException('operator_confirmation_expired');
        if (!empty($token['deferred'])) {
            if (isset($token['binding_digest']) && !hash_equals($token['binding_digest'],
                app(MachineFailoverManagedDns::class)->submissionProof($service, $token['scope']['managed_record'], $admin)))
                throw new CloudException('managed_dns_scope_changed');
            return MachineFailoverOperatorRequests::submit($token, $confirmation);
        }
        return $this->execute($token);
    }

    private function decode(int $service, string $confirmation, int $admin): array
    {
        try {
            $token = json_decode(Crypt::decryptString($confirmation), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException) {
            throw new CloudException('operator_confirmation_invalid');
        }
        if (!is_array($token) || ($token['purpose'] ?? null) !== self::PURPOSE || ($token['admin'] ?? null) !== $admin
            || ($token['service'] ?? null) !== $service || !is_int($token['revision'] ?? null)
            || !is_int($token['expires_at'] ?? null) || !is_array($token['scope'] ?? null)
            || !is_string($token['request'] ?? null)) throw new CloudException('operator_confirmation_invalid');

        return $token;
    }

    public function processStart(int $service, string $confirmation, int $admin): void
    {
        $token = $this->decode($service, $confirmation, $admin);
        if (!app()->runningInConsole() || self::$checkingBinding !== null || empty($token['deferred']) || !isset($token['scope']['planned']['member_id'])
            || ($started = MachineFailoverOperatorRequests::claim($token, $confirmation)) === null) return;

        try {
            if ($token['expires_at'] <= now()->getTimestamp()) throw new CloudException('operator_confirmation_expired');
            self::$checkingBinding = $token['binding_digest'] ?? null;
            $deadline = ($token['check_seconds'] ?? null) === MachineFailoverOperatorRequests::CHECK_SECONDS
                ? $started + MachineFailoverOperatorRequests::CHECK_SECONDS : $token['expires_at'];
            $retry = null;
            if (isset($token['retry_generation'])) {
                $retry = MachinePlannedRetry::offer($token);
                if (!$retry || $retry['generation'] !== $token['retry_generation']
                    || $retry['cooldown'] !== ($token['retry_cooldown'] ?? null)) throw new CloudException('operator_scope_changed');
            }
            $work = fn () => $this->execute($token, $deadline, $retry);
            $result = app()->bound(MachineFailoverWorkerHeartbeat::class)
                ? app(MachineFailoverWorkerHeartbeat::class)->duringCheck($deadline, $work) : $work();
            if ($result['execution_id'] !== null) return;
            $reason = 'operator_start_busy';
        } catch (CloudException $error) {
            $reason = preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $error->getMessage()) ? $error->getMessage() : 'unavailable';
        } catch (\Throwable $error) {
            MachineFailoverOperatorRequests::reject($token, 'unavailable');
            throw $error;
        } finally {
            self::$checkingBinding = null;
        }
        // A committed run has already changed 'checking' to 'registered', so a
        // post-commit notification failure cannot turn success into rejection.
        MachineFailoverOperatorRequests::reject($token, $reason);
    }

    public function continuePlanned(object $row, array $members): void
    {
        if (!app()->runningInConsole() || self::$checkingBinding !== null) return;
        $retry = MachinePlannedRetry::next($row, $members);
        if (!$retry) return;
        // One deterministic successor per closed round, with a new verification
        // budget and a new grant. Never extend or resubmit the old confirmation.
        $deadline = time() + MachineFailoverOperatorRequests::CHECK_SECONDS;
        $scope = $retry['scope'];
        if (!isset($scope['child'])) $scope['release_id'] = MachineFailoverAgentRelease::current()['id'];
        $token = ['service' => (int) $row->service_id, 'revision' => (int) $row->service_revision,
            'admin' => (int) $row->admin_id, 'scope' => $scope, 'deferred' => true,
            'request' => substr(hash('sha256', 'planned-retry:' . $retry['parent']), 0, 32)];
        self::$checkingBinding = $retry['binding_digest'];
        try {
            $work = fn () => MachinePlannedRetry::duringContinuation($retry, fn () => $this->execute($token, $deadline, $retry));
            if (app()->bound(MachineFailoverWorkerHeartbeat::class)) {
                app(MachineFailoverWorkerHeartbeat::class)->duringCheck($deadline, $work);
            } else $work();
        } finally {
            self::$checkingBinding = null;
        }
    }

    private function execute(array $token, ?int $checkDeadline = null, ?array $retry = null): array
    {
        ['request' => $request, 'admin' => $admin, 'service' => $service] = $token;

        $checking = true;
        try {
            $plannedMember = $token['scope']['planned']['member_id'] ?? null;
            [$view, $scope] = $this->inspect($service, $token['revision'], $admin, $plannedMember, !empty($token['deferred']));
            if ($scope === null) throw new CloudException($view['blocker']);
            if ($scope !== $token['scope']) throw new CloudException('operator_scope_changed');
            $expiry = $checkDeadline === null ? $token['expires_at'] : min($checkDeadline, $view['valid_until']);
            if ($expiry <= now()->getTimestamp()) throw new CloudException('operator_confirmation_expired');
            $checking = false;
            if (isset($scope['child'])) {
                $result = app(MachineManualChildReplacement::class)->start($scope, $admin, $request, $expiry, $retry);
            } else {
                $result = isset($scope['managed_record'])
                    ? $this->native->startManaged($scope['managed_record'], $service, $token['revision'], $scope['release_id'], $request, $admin, $scope['planned'], $scope['context'], $expiry, $retry)
                    : MachineFailoverOperatorPermit::start($scope['grant_id'], $service, $token['revision'], $scope['release_id'], $admin,
                        $scope['plan_ids'], fn () => $this->native->start($service, $token['revision'], $scope['plan_ids'], $scope['release_id'],
                            $request, $admin, handoverGrantId: $scope['grant_id'], planned: $scope['planned'] ?? null,
                            confirmationExpiry: $expiry), $plannedMember);
            }
        } catch (CloudException|LockTimeoutException $error) {
            // A concurrent submission can bind this grant before the second check finishes.
            $existing = $this->receipt($service, $request, $admin);
            if ($existing['execution_id'] !== null) return $existing;
            if (($checking && $error instanceof LockTimeoutException)
                || ($error instanceof CloudException && $error->getMessage() === 'operator_start_busy')) {
                return ['execution_id' => null, 'status' => 'not_dispatched', 'request_id' => $request];
            }
            throw $error;
        }
        return ['execution_id' => $result['id'], 'status' => $result['status']];
    }

    public function receipt(int $service, string $request, int $admin): array
    {
        $this->registry->actor($admin);
        if (!preg_match('/^[a-f0-9]{32}$/D', $request)) throw new CloudException('invalid_request_id');
        if (!Schema::hasTable('v2_machine_failover_execution')) throw new CloudException('runtime_migration_required');
        $run = $this->execution($service, $request, $admin);
        if (!$run) return MachineFailoverOperatorRequests::receipt($service, $admin, $request)
            ?? ['execution_id' => null, 'status' => null];
        return ['execution_id' => $run->id, 'status' => $run->status];
    }

    private function execution(int $service, string $request, int $admin): ?Execution
    {
        return Execution::query()->useWritePdo()->where('admin_id', $admin)->where('service_id', $service)
            ->where('request_key', hash('sha256', json_encode([$admin, $request], JSON_THROW_ON_ERROR)))
            ->first(['id', 'status']);
    }

    public function reviewEnrollment(int $service, int $revision, int $set, int $setRevision, int $admin): array
    {
        $this->registry->actor($admin);
        $snapshot = $this->registry->snapshot($service,$revision);
        $review = app(MachineFailoverManagedDns::class)->reviewSet($snapshot,$set,$setRevision,$admin);
        $pin = $review['pin'];
        $token = ['purpose'=>self::ENROLL,'admin'=>$admin,'service'=>$service,'revision'=>$revision,
            'set'=>[$set,$setRevision],'member'=>$pin['member_id'],'expires_at'=>now()->timestamp+120,
            'review'=>MachineFailoverHandoverEvidence::hash($review)];
        return ['set_id'=>$set,'hostname'=>$pin['hostname'],'address'=>$review['address'],'member_id'=>$pin['member_id'],
            'record_id'=>$pin['id'],'ttl'=>$pin['ttl'],'line'=>'default','automatic'=>$review['automation'][0],
            'confirmation'=>Crypt::encryptString(json_encode($token,JSON_THROW_ON_ERROR))]
            + (isset($review['enrollment']) ? ['changes'=>MachineDnsEnrollmentSync::preview($review['enrollment'],$pin),
                'preserved'=>$review['enrollment']['preserved']] : []);
    }

    public function enroll(int $service, string $confirmation, int $admin): array
    {
        try {
            $token = json_decode(Crypt::decryptString($confirmation), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException) {
            throw new CloudException('operator_confirmation_invalid');
        }
        if (($token['purpose'] ?? null) !== self::ENROLL || ($token['admin'] ?? null) !== $admin
            || ($token['service'] ?? null) !== $service) throw new CloudException('operator_confirmation_invalid');
        app(MachineFailoverManagedDns::class)->enrollManual($service, $token['revision'], $token['member'], $admin,
            $token['review'], hash('sha256', $confirmation), $token['expires_at'], $token['set'] ?? null);
        return MachineDnsEnrollmentSync::pending($service) ? ['managed'=>false,'pending'=>true] : ['managed'=>true];
    }

    private function inspect(int $service, int $revision, int $admin, ?int $plannedMember = null, bool $worker = false): array
    {
        return MachineFailoverDomainState::withEvidence(fn () =>
            $this->inspectEvidence($service, $revision, $admin, $plannedMember, $worker));
    }

    private function inspectEvidence(int $service, int $revision, int $admin, ?int $plannedMember, bool $worker): array
    {
        $this->registry->actor($admin);
        $report = $plannedMember === null ? $this->shadow->report($service, $revision, $admin, manualPreview: true) : null;
        $snapshot = $this->registry->snapshot($service, $revision);
        $view = ['service_id' => $service, 'service_revision' => $revision, 'valid_until' => $report['valid_until'] ?? now()->getTimestamp() + 30,
            'members' => [], 'blocker' => null] + ($plannedMember !== null ? ['planned_member_id' => $plannedMember] : []);
        $ids = [];
        $candidates = array_column($snapshot['members'], null, 'id');
        $attempts = Schema::hasTable('v2_machine_failover_execution_member');
        foreach ($report['members'] ?? [] as $member) {
            $id = $member['member_id'];
            $decision = $member['decision'];
            $reason = $member['blockers'][0] ?? null;
            if ($decision === 'would_replace') {
                $plan = $this->plans->qualifiedPlan($member);
                if (MachineFailoverExistingSource::isDraftSlot($candidates[$id]['policy']['slot'] ?? '')) {
                    $decision = 'blocked'; $reason = 'existing_source_draft_only';
                } elseif (!$plan) {
                    $decision = 'blocked'; $reason = 'operator_plan_missing';
                } elseif ($attempts && Member::query()->useWritePdo()->where('episode_key', $plan->evidence['episode_key'])->exists()) {
                    $decision = 'blocked'; $reason = 'replacement_episode_used';
                } else {
                    $ids[$member['policy_id']] = $plan->id;
                }
            }
            $view['members'][] = ['id' => $id, 'name' => $member['name'], 'decision' => $decision, 'reason' => $reason];
        }

        try {
            MachineFailoverOperatorPermit::requireEnabled();
            if (!empty($snapshot['dns_sets'])) MachineFailoverOperatorPermit::requireDnsRuntime();
            if (!$this->runner->available() || !$this->native->available() || !Schema::hasTable(Grant::TABLE))
                throw new CloudException('runtime_migration_required');
            if (Execution::query()->useWritePdo()->where('service_id', $service)->where('status', 'running')->exists())
                throw new CloudException('run_active');
            foreach ($plannedMember === null ? $candidates : [] as $member) {
                if (MachineFailoverExistingSource::isDraftSlot($member['policy']['slot'])) throw new CloudException('existing_source_draft_only');
            }
            $planned = null;
            $blockers = [];
            $managed = $plannedMember !== null ? app(MachineFailoverManagedDns::class)->find($service) : null;
            if ($plannedMember !== null) {
                if (!isset($candidates[$plannedMember])) {
                    $child = app(MachineManualChildReplacement::class);
                    $scope = $child->inspect($snapshot, $plannedMember, $admin);
                    if ($worker) MachineFailoverWorkerHeartbeat::progress();
                    MachineFailoverOperatorPermit::requireConsumer();
                    $view['members'][] = ['id'=>$plannedMember,'name'=>$scope['child']['name'],'decision'=>'planned','reason'=>null];
                    $view['valid_until'] = min($view['valid_until'], $scope['until'] ?? PHP_INT_MAX);
                    if (isset($scope['managed_record'])) $view['dns_managed'] = true;
                    return [$view,$scope];
                }
                $serviceCheck = app(MachineFailoverPlannedReplacement::class);
                try {
                    if ($managed) app(MachineFailoverManagedDns::class)->assertCurrent($managed, $snapshot, $admin, $plannedMember, initiating: true, settingsOnly: true);
                    $planned = $serviceCheck->inspect($snapshot, $plannedMember);
                    if (!$worker) $view['valid_until'] = min($view['valid_until'], $planned['valid_until']);
                    $planned['pin']['dns_baseline'] = $serviceCheck->dnsBaseline($snapshot, $plannedMember, $managed);
                    if ($managed) $view['dns_managed'] = true;
                    $view['members'][] = ['id' => $plannedMember, 'name' => $candidates[$plannedMember]['name'], 'decision' => 'planned', 'reason' => null];
                } catch (CloudException $error) {
                    $blockers[] = $error->getMessage();
                }
            } elseif (!$ids) throw new CloudException('operator_no_eligible_members');
            if (count($ids) > 10) throw new CloudException('invalid_native_intent');
            $context = $this->registry->fingerprint($snapshot);
            try {
                if ($managed) {
                    $this->handover->assertSettledForManaged($service);
                    if (MachineFailoverPool::conflicts($service, $managed->payload['pin']['hostname'])) throw new CloudException('handover_slot_held');
                    $release = MachineFailoverAgentRelease::current()['id'];
                    $expiry = $view['valid_until'];
                } else {
                    [$grant, $release, $expiry] = $this->grant($service, $revision, $admin, $context);
                }
            } catch (CloudException $error) {
                if ($plannedMember === null) throw $error;
                array_unshift($blockers, $error->getMessage());
            }
            if ($blockers) {
                $view['blockers'] = array_values(array_unique($blockers));
                if (!$managed && $planned !== null && $view['blockers'] === ['handover_not_authorized', 'dns_foreign_record']) {
                    try {
                        $review = app(MachineFailoverManagedDns::class)->manualReview($snapshot, $plannedMember, $admin);
                        if ($review) {
                            $token = ['purpose' => self::ENROLL, 'admin' => $admin, 'service' => $service, 'revision' => $revision,
                                'member' => $plannedMember, 'expires_at' => $view['valid_until'],
                                'review' => MachineFailoverHandoverEvidence::hash($review)];
                            $view['enrollment'] = ['hostname' => $review['pin']['hostname'],
                                'confirmation' => Crypt::encryptString(json_encode($token, JSON_THROW_ON_ERROR))];
                        }
                    } catch (CloudException $error) {
                        $view['blockers'] = [$error->getMessage()];
                    }
                }
                throw new CloudException($view['blockers'][0]);
            }
            if ($plannedMember !== null) {
                if ($worker) MachineFailoverWorkerHeartbeat::progress();
                $checks = app(MachineReplacementService::class)->plannedBlockers($snapshot, $plannedMember, $worker);
                if ($checks) {
                    $view['blockers'] = array_values(array_unique(array_map(
                        fn ($code) => $code === 'pre_create_check_unknown' ? 'replacement_guard_failed' : $code, $checks)));
                    throw new CloudException($view['blockers'][0]);
                }
            }
            if ($worker) {
                MachineFailoverWorkerHeartbeat::progress();
                // Provider reads can outlive the first probe. Only a fresh report
                // for the exact same installation and probe context may replace it.
                $fresh = $serviceCheck->inspect($snapshot, $plannedMember);
                $pin = $planned['pin'];
                unset($pin['dns_baseline']);
                if ($pin !== $fresh['pin']) throw new CloudException('planned_source_changed');
                $view['valid_until'] = min(now()->getTimestamp() + 30, $fresh['valid_until']);
                if ($managed) $expiry = $view['valid_until'];
            }
            MachineFailoverOperatorPermit::requireConsumer();
            $view['valid_until'] = min($view['valid_until'], $expiry);
            if ($view['valid_until'] <= now()->getTimestamp()) throw new CloudException('shadow_read_expired');
            $ids = array_values($ids);
            sort($ids);
            return [$view, ['context' => $context, 'plan_ids' => $ids, 'release_id' => $release]
                + ($managed ? ['managed_record' => $managed->id] : ['grant_id' => $grant->id])
                + ($planned !== null ? ['planned' => $planned['pin']] : [])];
        } catch (CloudException $error) {
            $view['blocker'] = $error->getMessage();
            return [$view, null];
        }
    }

    public function grant(int $service, int $revision, int $admin, string $context): array
    {
        $grant = Grant::query()->useWritePdo()->where('service_id', $service)->where('service_revision', $revision)
            ->where('admin_id', $admin)->whereNotNull('writer_slot')->whereNull('execution_id')->first();
        if (!MachineFailoverOperatorPermit::issuedForOperator($grant)) throw new CloudException('handover_not_authorized');
        $release = $grant->release['id'] ?? 0;
        if (!is_int($release) || $release < 1) throw new CloudException('release_unavailable');
        $expiry = $this->handover->assertStart($grant->id, $service, $revision, $release, $admin);
        if (!hash_equals($grant->context_hash, $context)) throw new CloudException('handover_scope_changed');
        if ($release !== MachineFailoverAgentRelease::current()['id']) throw new CloudException('release_changed');
        return [$grant, $release, $expiry];
    }
}
