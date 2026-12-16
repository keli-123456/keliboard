<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudResource;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverMember as ServiceMember;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use App\Services\ServerMachine\Dns\DnsException;
use App\Services\ServerMachine\Dns\DnsRequestFailure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Persisted cleanup intent precedes DELETE. Recovery only reads back that exact resource.
class MachineCandidateRetry
{
    private const KEY = 'candidate_retry';
    private const FAILURE_WINDOW_SECONDS = 60;
    public const READBACK_GAP = 10;
    private const RETRYABLE_READ_ERRORS = ['provider_unavailable', 'provider_rate_limited', 'rate_limited'];

    // These runs end at confirmed cleanup; another creation requires a new intent.
    public static function closeoutKey(Execution $run, Member $member): ?string
    {
        if (isset($run->payload['automatic_generation'])) return 'auto_policy';
        if (isset($run->payload['manual_child'], $member->payload['planned_retry'])
            && $run->payload['manual_child']['member'] === $member->member_id
            && $run->payload['manual_child']['policy'] === $member->policy_id) return 'planned_policy';
        return ($member->payload['planned'] ?? false) === true
            && isset($member->payload[self::KEY]) ? 'planned_policy' : null;
    }

    public function pin(Policy $policy, string $workflow): ?array
    {
        return $workflow === MachineFailoverWorkflow::READINESS && $this->allowed($policy->id)
            ? ['schema' => 1, 'failure_threshold' => $policy->failure_threshold, 'cooldown_seconds' => $policy->cooldown_seconds] : null;
    }

    private function allowed(int $policy): bool
    {
        $operator = MachineFailoverOperatorPermit::current();
        if ($operator) {
            MachineFailoverOperatorPermit::requireEnabled();
            return $operator->allowsPolicy($policy);
        }
        return $this->legacyAllowed($policy);
    }

    private function legacyAllowed(int $policy): bool
    {
        return config('machine_failover.allow_candidate_retry') === true
            && in_array($policy, config('machine_failover.allowed_candidate_retry_policy_ids', []), true);
    }

    public function sampling(Member $member, bool $operator): bool
    {
        return $member->phase === 'checking_ipv4' && isset($member->payload[self::KEY])
            && ($operator ? MachineFailoverOperatorPermit::enabled() : $this->legacyAllowed($member->policy_id));
    }

    public function pending(Attempt $attempt): bool
    {
        return isset($attempt->payload[self::KEY]['delete_dispatched_at']);
    }

    public function pendingChild(Task $task): bool
    {
        return isset($task->payload['auto_candidate_cleanup']['delete_dispatched_at']);
    }

    public function preflightDeferred(array $journal): bool
    {
        return ($journal['state'] ?? null) === 'observing' && !isset($journal['delete_dispatched_at'])
            && ($journal['next_check_at'] ?? 0) > $this->clock();
    }

    // Only before the adapter's dispatch boundary. Never undo an uncertain DELETE.
    private function deferRead(?Attempt $attempt, Task $task, array $observed, CloudException|DnsException $error, string $stage): string
    {
        $reason = $error->getMessage();
        if (!self::retryableRead($error)) throw $error;
        $delay = match (true) {
            $error instanceof CloudRequestFailure => (int) ($error->decision['cooldown_seconds'] ?? 0),
            $error instanceof DnsRequestFailure => $error->retryAfterSeconds,
            default => 0,
        };
        $observed['first_error'] ??= $reason;
        $observed['identity'] = $this->identity($task);
        $observed['next_check_at'] = $this->clock() + max($delay, $reason === 'provider_unavailable' ? 20 : 120);
        $this->save($attempt, $task, $observed);
        DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id' => $task->id,
            'state' => $stage, 'reason' => $reason, 'created_at' => $this->clock()]);
        return 'checking_ipv4';
    }

    private static function retryableRead(CloudException|DnsException $error): bool
    {
        return in_array($error->getMessage(), self::RETRYABLE_READ_ERRORS, true)
            && (!$error instanceof DnsRequestFailure || $error->retryable);
    }

    // Even services with spare parallel capacity must not create through an uncertain DELETE.
    public function assertCleanupClear(int $service): void
    {
        if (Schema::hasColumn('v2_machine_failover_service','pending_members')) {
            $svc = Service::query()->lockForUpdate()->find($service);
            foreach (array_column($svc->pending_members ?? [], 'first_task_id') as $id) {
                $first = Task::query()->lockForUpdate()->find($id);
                if (!$first || $this->pendingChild($first)) throw new CloudException('candidate_cleanup_unconfirmed');
            }
        }
        if (Schema::hasColumn('v2_machine_failover_member','auto_task_id')) {
            $ids = \App\Models\MachineFailoverMember::query()->where('service_id',$service)->whereNotNull('auto_task_id')
                ->lockForUpdate()->pluck('auto_task_id');
            foreach ($ids as $id) {
                $task = Task::query()->lockForUpdate()->find($id);
                if (!$task || $this->pendingChild($task)) throw new CloudException('candidate_cleanup_unconfirmed');
            }
        }
        if (!Schema::hasTable('v2_machine_failover_attempt')) return;
        $members = Member::query()->whereIn('execution_id',Execution::query()->where('service_id',$service)->select('id'));
        foreach (Attempt::query()->whereIn('execution_member_id',$members->select('id'))
            ->whereNotIn('status',['completed','rejected'])->lockForUpdate()->get() as $attempt) {
            if (!$this->pending($attempt)) continue;
            if (!in_array($attempt->status, ['cleaned', 'released'], true) || !$attempt->task_id)
                throw new CloudException('candidate_cleanup_unconfirmed');
            $task = Task::query()->lockForUpdate()->find($attempt->task_id);
            if (!$task) throw new CloudException('candidate_cleanup_unconfirmed');
            $this->closedCleanup($attempt, $task);
        }
    }

    public function cooling(array $proof): bool
    {
        return $this->clock() < $proof['retry_at'];
    }

    public function lastAutomatic(Policy $policy): ?array
    {
        $task = Task::query()->useWritePdo()->where('machine_id', $policy->machine_id)->where('slot', $policy->slot)
            ->where('reason', 'candidate_ipv4_unreachable')->latest('finished_at')->first();
        if (!$task) return null;
        if ($this->pendingChild($task)) $proof = $this->confirmedChild($task);
        elseif ($id = $task->payload['coordinated_attempt'] ?? null) {
            $attempt = Attempt::query()->findOrFail($id);
            if (!isset($attempt->payload[self::KEY]['auto_policy'])) return null;
            $proof = $this->closedCleanup($attempt, $task);
        } else return null;
        return ($proof['auto_policy'] ?? null) === $policy->id ? $proof : null;
    }

    public function originalDelete(Attempt $attempt, Task $task): array
    {
        $journal = $attempt->payload[self::KEY] ?? [];
        if (!$task->dispatched_at || !$task->external_id || !is_int($journal['delete_dispatched_at'] ?? null)
            || $journal['delete_dispatched_at'] < $task->dispatched_at || !in_array($journal['state'] ?? null, ['confirming', 'confirmed'], true)
            || !MachineIntentJson::same($journal['identity'] ?? null, $this->identity($task)))
            throw new CloudException('candidate_cleanup_identity_changed');
        return $journal['state'] === 'confirmed' || $attempt->status === 'cleaned' ? $this->closedCleanup($attempt, $task) : $journal;
    }

    public function advance(Attempt $attempt, Task $task, Member $member, Execution $run, Policy $policy): ?string
    {
        if (!isset($member->payload[self::KEY])) return null;
        if (!$this->allowed($policy->id)) {
            if ($this->pending($attempt)) throw new CloudException('candidate_retry_disabled');
            return null;
        }
        return $this->cleanup($attempt, $task, $policy, $member, $run);
    }

    public function advanceChild(Task $task, array $pin): void
    {
        if (MachineFailoverOperatorPermit::current()?->allowsPending($pin) !== true || MachineManualChildReplacement::is($pin))
            throw new CloudException('candidate_retry_disabled');
        if (!isset($pin['operation'])) {
            // Legacy first machines never received a candidate probe profile.
            if (empty($task->payload['candidate_probe'])) return;
            $policy = app(MachineFailoverPendingSource::class)->firstPolicy($task,$pin);
        } elseif ($pin['operation'] === MachineFailoverChildReplacement::MODE) {
            $policy = Policy::query()->findOrFail($pin['policy']);
        } else throw new CloudException('candidate_retry_disabled');
        $this->cleanup(null, $task, $policy, null, null);
    }

    public function advancePlannedChild(Task $task, Member $step, Execution $run): void
    {
        $pin = $task->payload['pending_source'] ?? [];
        if (!MachineManualChildReplacement::is($pin) || !MachineIntentJson::same($pin, $run->payload['manual_child'] ?? null)
            || $step->execution_id !== $run->id || self::closeoutKey($run, $step) !== 'planned_policy')
            throw new CloudException('candidate_retry_disabled');
        $this->cleanup(null, $task, Policy::query()->findOrFail($pin['policy']), $step, $run);
    }

    // Child candidates carry their journal on the task, not a coordinated native attempt.
    // A stopped run never re-enters cleanup(): its sole cloud operation is the original instance GET.
    public function finishStoppedDelete(string $id): void
    {
        $scope = $this->stoppedDelete($id);
        if (!$scope) return;
        [$task, $attempt, , $journal, $child] = $scope;
        if (($journal['next_check_at'] ?? 0) > $this->clock()
            || ($journal['absent_at'] && $journal['absent_at'][0] + self::READBACK_GAP > $this->clock())) return;
        MachineFailoverOperatorPermit::requireEnabled();
        MachineFailoverOperatorPermit::requireConsumer();
        $key = 'machine-cloud:account:' . $task->account_id;
        $lock = class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::lock($key, 120) : Cache::lock($key, 120);
        if (!$lock->get()) return;
        try {
            $fresh = $this->stoppedDelete($id);
            if (!$fresh || $fresh[0]->id !== $task->id || !MachineIntentJson::same($fresh[3], $journal)) return;
            $next = $this->readAbsence($task, $journal);
            DB::transaction(function () use ($id, $task, $attempt, $journal, $next, $child) {
                $current = $this->stoppedDelete($id, true);
                if (!$current || $current[0]->id !== $task->id || $current[1]->id !== $attempt->id
                    || !MachineIntentJson::same($current[3], $journal) || $current[4] !== $child) return;
                [$task, $attempt, $member] = $current;
                $owner = $child ? $task : $attempt;
                $done = count($next['absent_at']) === 2;
                if ($done) $next = $this->sealAbsence($next, 'planned_policy', $member->policy_id);
                $owner->fill(['payload' => array_replace($owner->payload, [$child ? 'auto_candidate_cleanup' : self::KEY => $next])])->save();
                if (!$done) return;
                if ($child && ServiceMember::query()->whereKey($member->member_id)->where('auto_task_id', $task->id)
                    ->update(['auto_task_id' => null]) !== 1) throw new CloudException('candidate_cleanup_scope_changed');
                $this->markAbsent($task);
                $attempt->fill(['status' => 'cleaned'])->save();
                // Preserve the admin stop on both the run and the member. Never arm a successor.
                $member->fill(['phase' => 'cancelled', 'reason' => 'cancelled_by_admin'])->save();
                if (!app(MachineFailoverHandover::class)->settleManaged($id))
                    throw new CloudException('candidate_cleanup_unconfirmed');
            });
        } finally { $lock->release(); }
    }

    private function stoppedDelete(string $id, bool $lock = false): ?array
    {
        $query = fn (string $model) => $model::query()->useWritePdo()->when($lock, fn ($q) => $q->lockForUpdate());
        $runtime = $query(\App\Models\MachineFailoverRuntime::class)->find($id);
        if (!$runtime || $runtime->state !== 'stopped' || !$runtime->stop_requested_at || $runtime->lease_until !== null
            || $runtime->ticket_hash !== null || $runtime->reason !== 'cancelled_by_admin') return null;
        $grant = $query(\App\Models\MachineFailoverHandoverGrant::class)->where('execution_id', $id)->whereNotNull('writer_slot')->first();
        $run = $query(Execution::class)->find($id);
        if (!$run || $run->status !== 'stopped' || !MachineFailoverOperatorPermit::matches($run)
            || !MachineFailoverOperatorPermit::issuedForOperator($grant) || $grant->released_at || $grant->revoked_at
            || !MachineFailoverPool::valid($grant) || !app(MachineFailoverManagedDns::class)->forGrant($grant)) return null;
        $members = $query(Member::class)->where('execution_id', $id)->limit(2)->get();
        $member = $members->first();
        if ($members->count() !== 1 || $member->phase !== 'needs_review'
            || self::closeoutKey($run, $member) !== 'planned_policy') return null;
        $attempt = $query(Attempt::class)->where('execution_member_id', $member->id)->find($member->attempt_id);
        $task = $attempt?->task_id ? $query(Task::class)->find($attempt->task_id) : null;
        if (!$task || !$task->external_id || !$task->dispatched_at || $task->admin_id !== $run->admin_id
            || $task->bootstrap_state !== 'succeeded' || $task->dispatched_at > $run->deadline_at
            || isset($attempt->payload['instance_id']) || isset($attempt->payload['transition_id']) || !empty($attempt->payload['dns_set_runs'])) return null;
        $child = isset($run->payload['manual_child']);
        if ($child) {
            $pin = $run->payload['manual_child'];
            if (!MachineManualChildReplacement::is($pin) || $task->status !== 'waiting_ipv4_probe'
                || !MachineIntentJson::same($task->payload['pending_source'] ?? [], $pin)
                || $pin['execution'] !== $id || $pin['member'] !== $member->member_id || $pin['policy'] !== $member->policy_id
                || !$query(ServiceMember::class)->where('service_id',$run->service_id)->where('machine_id',$task->machine_id)
                    ->where('auto_task_id',$task->id)->find($member->member_id)) return null;
            $journal = $task->payload['auto_candidate_cleanup'] ?? [];
        } else {
            if ($attempt->status !== 'needs_review' || $task->status !== 'needs_review' || $task->reason !== 'native_stop_requested'
                || !app(MachineFailoverNativeBridge::class)->bindingCurrent($attempt, $task)) return null;
            $journal = $attempt->payload[self::KEY] ?? [];
        }
        if (!$this->confirming($task, $journal)) return null;
        app(MachineFailoverHandover::class)->assertOriginal($grant, $run);
        return [$task, $attempt, $member, $journal, $child];
    }

    public function confirming(Task $task, array $journal): bool
    {
        $at = $journal['delete_dispatched_at'] ?? null;
        $reads = $journal['absent_at'] ?? null;
        return ($journal['state'] ?? null) === 'confirming' && is_int($at) && $at >= $task->dispatched_at && $at <= $this->clock()
            && is_array($reads) && array_is_list($reads) && count($reads) <= 1
            && (!$reads || (is_int($reads[0]) && $reads[0] >= $at && $reads[0] <= $this->clock()))
            && is_int($journal['retry_after_seconds'] ?? null) && is_int($journal['threshold'] ?? null)
            && ($journal['failures'] ?? null) === $journal['threshold'] && $journal['threshold'] >= 1
            && in_array($journal['source_ip'] ?? null, $task->public_ips ?? [], true)
            && MachineIntentJson::same($journal['identity'] ?? null, $this->identity($task));
    }

    private function readAbsence(Task $task, array $journal): array
    {
        try {
            $snapshot = app(MachineCandidateCleanupClient::class)->inspect($task);
        } catch (CloudException $error) {
            $journal['first_error'] ??= $this->reason($error);
            $journal['absent_at'] = [];
            $journal['next_check_at'] = $this->clock() + max(self::READBACK_GAP,
                $error instanceof CloudRequestFailure ? (int) ($error->decision['cooldown_seconds'] ?? 0) : 0);
            return $journal;
        }
        if ($snapshot !== null) $journal['absent_at'] = [];
        else $journal['absent_at'][] = $this->clock();
        $journal['next_check_at'] = $this->clock() + self::READBACK_GAP;
        return $journal;
    }

    private function sealAbsence(array $journal, ?string $scope, int|string $policy): array
    {
        $journal['state'] = 'confirmed';
        $journal['confirmed_at'] = $this->clock();
        $journal['retry_at'] = $journal['confirmed_at'] + $journal['retry_after_seconds'];
        if ($scope !== null) $journal[$scope] = $policy;
        $journal['seal'] = $this->seal($journal);
        return $journal;
    }

    private function markAbsent(Task $task): void
    {
        $task->fill(['status' => 'failed', 'reason' => 'candidate_ipv4_unreachable', 'finished_at' => $this->clock()])->save();
        DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id' => $task->id, 'state' => 'candidate_cleanup_confirmed',
            'reason' => 'candidate_ipv4_unreachable', 'created_at' => $this->clock()]);
    }

    // Completing a recorded DELETE needs no create, DNS or delete permission. This path
    // remains available while automation is off, but cannot initiate any cloud mutation.
    public function confirmAutomatic(Task $task): void
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $key = 'machine-cloud:account:' . $task->account_id;
        $lock = class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::lock($key, 120) : Cache::lock($key, 120);
        $lock->block(2, function () use ($task) {
            $task->refresh();
            $pin = $task->payload['pending_source'] ?? [];
            $journal = $task->payload['auto_candidate_cleanup'] ?? [];
            if ($task->status !== 'waiting_ipv4_probe' || ($journal['next_check_at'] ?? 0) > $this->clock()) return;
            if (!$pin || (isset($pin['operation']) && $pin['operation'] !== MachineFailoverChildReplacement::MODE)
                || !$this->confirming($task,$journal) || $task->bootstrap_state !== 'succeeded')
                throw new CloudException('candidate_cleanup_scope_changed');
            if ($journal['absent_at'] && $journal['absent_at'][0] + self::READBACK_GAP > $this->clock()) return;
            $next = $this->readAbsence($task,$journal);
            DB::transaction(function () use ($task,$pin,$journal,$next) {
                $member = app(MachineFailoverPendingSource::class)->boundReceipt($task);
                $current = Task::query()->lockForUpdate()->findOrFail($task->id);
                if ($current->status !== 'waiting_ipv4_probe' || !$this->confirming($current,$journal)
                    || !MachineIntentJson::same($current->payload['auto_candidate_cleanup'] ?? [], $journal)
                    || !MachineIntentJson::same($current->payload['pending_source'] ?? [], $pin)
                    || MachineOwnedInstance::query()->where('task_id',$task->id)->exists()
                    || MachineCloudResource::query()->where('provider',$task->payload['plan']['provider'] ?? 'linode')
                        ->where('external_id',$task->external_id)->exists()) throw new CloudException('candidate_cleanup_scope_changed');
                $done = count($next['absent_at']) === 2;
                if ($done) $next = $this->sealAbsence($next, $member ? 'auto_policy' : 'first_member', $member ? $pin['policy'] : $pin['id']);
                $current->payload = array_replace($current->payload, ['auto_candidate_cleanup'=>$next]);
                if (!$done) {
                    $current->saveOrFail();
                    return;
                }
                $this->markAbsent($current);
                $this->confirmedChild($current);
                if ($member) {
                    $member->auto_task_id = null;
                    $member->saveOrFail();
                } else app(MachineFailoverPendingSource::class)->releaseFirst($current);
            });
        });
    }

    private function cleanup(?Attempt $attempt, Task $task, Policy $policy, ?Member $member, ?Execution $run): ?string
    {
        $key = 'machine-cloud:account:' . $task->account_id;
        $lock = class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::lock($key, 120) : Cache::lock($key, 120);
        try { $lock->block(2); }
        catch (LockTimeoutException) { throw new CloudException('account_reserved'); }
        try {
            $attempt?->refresh(); $task->refresh();
            $journal = $attempt ? ($attempt->payload[self::KEY] ?? []) : ($task->payload['auto_candidate_cleanup'] ?? []);
            if (!$attempt && $task->status !== 'waiting_ipv4_probe') return null;
            if (!$attempt && !$member && isset($journal['delete_dispatched_at'])) return 'confirming_candidate_cleanup';
            if (!$attempt && ($journal['state'] ?? null) === 'confirmed') throw new CloudException('candidate_cleanup_unconfirmed');
            if (!isset($journal['delete_dispatched_at']) && ($task->bootstrap_state !== 'succeeded' || $task->status !== 'waiting_ipv4_probe')) {
                if ($journal) $this->save($attempt, $task, ['state' => 'observing', 'failures' => 0,
                    'last_checked_at' => $journal['last_checked_at'] ?? 0]);
                return null;
            }
            $this->guard($attempt, $task, $member, $run, $policy);
            if (($journal['state'] ?? null) === 'confirmed') {
                $this->confirmed($attempt, $task);
                return 'candidate_retry_cooldown';
            }
            if (!isset($journal['delete_dispatched_at'])) {
                if ($task->status !== 'waiting_ipv4_probe' || $task->bootstrap_state !== 'succeeded') return null;
                if ($this->preflightDeferred($journal) || ($task->next_check_at > $this->clock()
                    && in_array($task->reason, self::RETRYABLE_READ_ERRORS, true))) return 'checking_ipv4';
                unset($journal['next_check_at']);
                $journal = $this->observe($journal, $task, $run, $policy);
                $this->save($attempt, $task, $journal);
                if (!$this->failureConfirmed($task, $journal)) return null;
                $client = app(MachineCandidateCleanupClient::class);
                $stage = 'cleanup_source_check';
                try {
                    if ($attempt) app(MachineFailoverNativeBridge::class)->assertDns($task, false);
                    $stage = 'cleanup_instance_check';
                    $snapshot = $client->inspect($task);
                } catch (CloudException|DnsException $error) {
                    return $this->deferRead($attempt, $task, $journal, $error, $stage);
                }
                if ($snapshot === null) throw new CloudException('candidate_cleanup_identity_missing');
                if (!MachineIntentJson::same($this->identity($task), $this->identity($task->fresh())))
                    throw new CloudException('candidate_cleanup_identity_changed');
                $this->guard($attempt?->fresh(), $task->fresh(), $member, $run, $policy);
                $journal = $this->observe($journal, $task, $run, $policy);
                $this->save($attempt, $task, $journal);
                if (!$this->failureConfirmed($task, $journal)) return 'checking_ipv4';
                $observed = $journal;
                // A crash after this write must never dispatch a second delete or a new create.
                $journal += ['identity' => $this->identity($task), 'delete_dispatched_at' => $this->clock(),
                    'retry_after_seconds' => $member?->payload['planned_retry']['cooldown'] ?? $policy->cooldown_seconds];
                $journal['state'] = 'confirming'; $journal['absent_at'] = [];
                $this->save($attempt, $task, $journal);
                $this->guard($attempt?->fresh(), $task->fresh(), $member, $run, $policy);
                $dispatchReady = false;
                try {
                    $client->delete($task, function () use ($attempt, $task, $member, $run, $policy, $journal, &$dispatchReady) {
                        $current = $task->fresh();
                        $latest = $attempt?->fresh();
                        $this->guard($latest, $current, $member, $run, $policy);
                        $intent = $latest ? ($latest->payload[self::KEY] ?? null) : ($current->payload['auto_candidate_cleanup'] ?? null);
                        if (!MachineIntentJson::same($intent, $journal) || $current->deadline_at <= $this->clock())
                            throw new CloudException('candidate_cleanup_scope_changed');
                        if ($attempt) app(MachineFailoverNativeBridge::class)->assertDns($current, false);
                        $this->failureCurrent($journal, $current, $run, $policy);
                        $dispatchReady = true;
                    });
                } catch (LockTimeoutException $error) {
                    if ($dispatchReady) throw $error;
                    // The adapter could not enter its identity lock: no DELETE was sent.
                    $this->save($attempt, $task, $observed);
                    return 'checking_ipv4';
                } catch (CloudException|DnsException $error) {
                    $journal['first_error'] ??= $this->reason($error);
                    if (!$dispatchReady) {
                        if (self::retryableRead($error))
                            return $this->deferRead($attempt, $task, $observed, $error, 'cleanup_delete_check');
                        DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id' => $task->id,
                            'state' => 'candidate_delete_aborted', 'reason' => $this->reason($error), 'created_at' => $this->clock()]);
                        $journal = ['state' => 'observing', 'failures' => 0, 'last_checked_at' => $journal['last_checked_at'],
                            'first_error' => $journal['first_error']];
                        $this->save($attempt, $task, $journal);
                        if ($error->getMessage() === 'candidate_failure_no_longer_current') return 'checking_ipv4';
                        throw $error;
                    }
                    $this->save($attempt, $task, $journal);
                }
                return 'confirming_candidate_cleanup';
            }
            if (($journal['next_check_at'] ?? 0) > $this->clock()) return 'confirming_candidate_cleanup';
            if (!MachineIntentJson::same($journal['identity'] ?? null, $this->identity($task))) throw new CloudException('candidate_cleanup_identity_changed');
            $journal = $this->readAbsence($task, $journal);
            $this->guard($attempt?->fresh(), $task->fresh(), $member, $run, $policy);
            if (count($journal['absent_at']) >= 2) {
                $scope = $member ? self::closeoutKey($run, $member) : 'auto_policy';
                $journal = $this->sealAbsence($journal, $scope, $policy->id);
                DB::transaction(function () use ($attempt, $task, $journal, $member, $run) {
                    $this->save($attempt, $task, $journal);
                    $this->markAbsent($task);
                    if ($attempt) {
                        $attempt->status = 'cleaned'; $attempt->save();
                    } else {
                        $this->confirmedChild($task->refresh());
                        $pin = $task->payload['pending_source'];
                        if (\App\Models\MachineFailoverMember::query()->whereKey($pin['member'])->where('service_id',$pin['service'])
                            ->where('auto_task_id',$task->id)->update(['auto_task_id'=>null]) !== 1)
                            throw new CloudException('candidate_cleanup_scope_changed');
                        if ($member) {
                            app(MachineFailoverRunner::class)->guard($run->id);
                            $bound = Attempt::query()->where('execution_member_id',$member->id)->where('task_id',$task->id)
                                ->lockForUpdate()->findOrFail($member->attempt_id);
                            $bound->fill(['status'=>'cleaned'])->save();
                            $this->confirmed($bound, $task);
                            $member->fill(['phase'=>'cancelled','reason'=>'candidate_ipv4_unreachable'])->save();
                            $run->fill(['status'=>'cancelled'])->save();
                        }
                    }
                });
                return 'candidate_retry_cooldown';
            }
            $this->save($attempt, $task, $journal); return 'confirming_candidate_cleanup';
        } finally { $lock->release(); }
    }

    private function observe(array $journal, Task $task, ?Execution $run, Policy $policy): array
    {
        $machine = ServerMachine::query()->findOrFail($task->machine_id);
        $inventory = app(MachineAddressInventory::class);
        $row = $inventory->snapshots([$machine], true)[$machine->id][$task->installation_id] ?? [];
        $probeService = app(MachineEntryProbe::class); $config = $probeService->configuration();
        $probe = $probeService->normalizeReport($row['entry_probe'] ?? null);
        $snapshot = $inventory->probes([$task->installation_id => $row], $this->clock())[$task->installation_id] ?? [];
        $state = MachineCandidateProbe::state($task, $row, $snapshot, $this->clock());
        $threshold = $state === null ? $policy->failure_threshold : max(2, $policy->failure_threshold);
        $runtime = $row['runtime'] ?? [];
        $release = $run ? $run->payload['release'] : MachineFailoverAgentRelease::reported($task->payload, $runtime);
        $health = app(MachineCloudHealth::class)->snapshot(new MachineCloudResource(['machine_id' => $task->machine_id,
            'installation_id' => $task->installation_id, 'machine_authority' => $task->machine_authority, 'public_ips' => $task->public_ips]), $task->dispatched_at);
        $ips = array_values(array_filter($task->public_ips ?? [], fn ($ip) => !str_contains($ip, ':')));
        $agentOnly = MachineFailoverAgentOnly::forTask($task);
        $valid = ($state === null || $state === 'round_failed')
            && $health['ready'] && $health['nodes'] === ($agentOnly ? 'not_bound' : 'fresh')
            && $release !== null
            && MachineFailoverAgentOnly::reportsReady($task, $row, $this->clock(), $ips, $agentOnly)
            && $config['enabled'] && $probe !== null
            && ($snapshot['address_installation_id'] ?? null) === $task->installation_id
            && ($snapshot['valid_until'] ?? 0) >= $this->clock() && ($snapshot['checked_at'] ?? 0) > $task->dispatched_at
            && ($snapshot['checked_at'] ?? PHP_INT_MAX) <= $this->clock()
            && count($probe['targets']) === count($config['targets']) && count($ips) === 1
            && ($runtime['binary_sha256'] ?? null) === $release['binary_sha256']
            && ($runtime['version'] ?? null) === $release['version']
            && is_string($runtime['observation_session'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $runtime['observation_session']);
        if ($valid) foreach ($probe['targets'] as $target) {
            if (($target['source_ip'] ?? null) !== $ips[0] || $target['status'] !== 'unreachable') { $valid = false; break; }
        }
        if (!$valid) return ['state' => 'observing', 'failures' => 0, 'last_checked_at' => max($journal['last_checked_at'] ?? 0, $probe['checked_at'] ?? 0)];
        $context = hash('sha256', MachineIntentJson::encode([$this->identity($task), $config, $runtime['observation_session']]));
        $at = $probe['checked_at']; $last = $journal['last_checked_at'] ?? 0;
        $since = $journal['first_failed_at'] ?? null;
        $break = $row['candidate_failure_break_at'] ?? 0;
        // Old journals have counts but no window. Re-observe rather than deleting on a replay.
        if ($state !== null && (!is_int($since) || $since < $break || $since > $last)) {
            $since = null;
            $journal['failures'] = 0;
            unset($journal['first_failed_at']);
        }
        if (($journal['context'] ?? null) !== $context) $journal['failures'] = 0;
        $journal['threshold'] = $threshold;
        if ($at <= $last) return ($journal['context'] ?? null) === $context ? $journal
            : ['state' => 'observing', 'failures' => 0, 'last_checked_at' => $last];
        $continuous = ($journal['context'] ?? null) === $context && $at - $last >= $config['interval_seconds']
            && $at - $last <= min($policy->stale_after_seconds, $config['interval_seconds'] * 2 + 30);
        // A successful or invalid intermediate round may have fallen between worker polls.
        if ($state !== null && ($probe['consecutive_failures'] < 2 || $probe['source_failures'][$ips[0]] < 2)) {
            $continuous = false;
        }
        $window = [];
        if ($state !== null) {
            if ($at < $break) return ['state' => 'observing', 'failures' => 0, 'last_checked_at' => $last];
            $window = ['first_failed_at' => $continuous && $since !== null ? $since : $at];
        }
        return $window + ['state' => 'observing', 'context' => $context, 'last_checked_at' => $at,
            'failures' => $continuous ? min($threshold, ($journal['failures'] ?? 0) + 1) : 1,
            'threshold' => $threshold, 'source_ip' => $ips[0], 'probe_revision' => $config['revision']]
            + array_intersect_key($journal, ['first_error'=>true]);
    }

    private function guard(?Attempt $attempt, Task $task, ?Member $member, ?Execution $run, Policy $policy): void
    {
        if ($attempt) {
            app(MachineFailoverExecutionGate::class)->assertAllowed('candidate_cleanup');
            app(MachineFailoverNativeBridge::class)->assertAttempt($attempt, $task);
            if (!$this->allowed($policy->id) || MachineFailoverWorkflow::forRun($run) !== MachineFailoverWorkflow::READINESS
                || !MachineIntentJson::same($member->payload[self::KEY] ?? null, $this->pin($policy, MachineFailoverWorkflow::READINESS)))
                throw new CloudException('candidate_retry_disabled');
            $journal = $attempt->payload[self::KEY] ?? [];
        } else {
            $pin = $task->payload['pending_source'] ?? [];
            $journal = $task->payload['auto_candidate_cleanup'] ?? [];
            if ($member) {
                $bound = Attempt::query()->where('execution_member_id',$member->id)->findOrFail($member->attempt_id);
                if (!$run || !MachineManualChildReplacement::is($pin) || $bound->task_id !== $task->id
                    || $bound->account_id !== $task->account_id || $bound->account_revision !== $task->account_revision
                    || !MachineIntentJson::same($run->payload['manual_child'] ?? null,$pin)
                    || self::closeoutKey($run,$member) !== 'planned_policy') throw new CloudException('candidate_cleanup_scope_changed');
                app(MachineFailoverRunner::class)->guard($run->id);
            }
            $permit = MachineFailoverOperatorPermit::current();
            $effective = $permit?->pendingPin();
            if (!$effective || (!$member && isset($pin['operation']) && $pin['operation'] !== MachineFailoverChildReplacement::MODE)
                || ($pin['policy'] ?? null) !== $policy->id || $pin['revision'] !== $policy->revision
                || (!isset($journal['delete_dispatched_at']) && $task->deadline_at <= $this->clock()))
                throw new CloudException('candidate_retry_disabled');
            app(MachineFailoverPendingSource::class)->assertTask($task, $effective);
        }
        if (isset($journal['identity']) && !MachineIntentJson::same($journal['identity'], $this->identity($task)))
            throw new CloudException('candidate_cleanup_identity_changed');
        if ($task->bootstrap_state !== 'succeeded' || !$task->external_id || !$task->provider_created_at || !$task->dispatched_at
            || !in_array($task->status, ['waiting_ipv4_probe', 'failed'], true)
            || isset($attempt->payload['instance_id']) || isset($attempt->payload['transition_id']) || !empty($attempt->payload['dns_set_runs'])
            || MachineOwnedInstance::query()->where('task_id', $task->id)->exists()
            || MachineCloudResource::query()->where('provider', $task->payload['plan']['provider'] ?? 'linode')
                ->where('external_id', $task->external_id)->exists())
            throw new CloudException('candidate_cleanup_scope_changed');
    }

    private function failureConfirmed(Task $task, array $journal): bool
    {
        return ($journal['failures'] ?? 0) >= ($journal['threshold'] ?? PHP_INT_MAX)
            && (empty($task->payload['candidate_probe']) || (isset($journal['first_failed_at'], $journal['last_checked_at'])
                && $journal['last_checked_at'] - $journal['first_failed_at'] >= self::FAILURE_WINDOW_SECONDS));
    }

    private function failureCurrent(array $journal, Task $task, ?Execution $run, Policy $policy): void
    {
        $current = $this->observe($journal, $task, $run, $policy);
        if (!$this->failureConfirmed($task, $current) || ($current['context'] ?? null) !== ($journal['context'] ?? null))
            throw new CloudException('candidate_failure_no_longer_current');
    }

    public function ready(Attempt $attempt, Task $task): bool
    {
        $proof = $this->confirmed($attempt, $task);
        return $proof['retry_at'] <= $this->clock();
    }

    public function confirmed(Attempt $attempt, Task $task): array
    {
        if ($attempt->status !== 'cleaned') throw new CloudException('candidate_cleanup_unconfirmed');
        return $this->closedCleanup($attempt, $task);
    }

    // Legacy reviews changed cleaned to released. Accept the original proof for accounting,
    // never as authorization to resume a retry or to dispatch another delete.
    public function closedCleanup(Attempt $attempt, Task $task): array
    {
        if (!in_array($attempt->status, ['cleaned', 'released'], true) || $attempt->task_id !== $task->id)
            throw new CloudException('candidate_cleanup_unconfirmed');
        $pin = $task->payload['pending_source'] ?? [];
        if (MachineManualChildReplacement::is($pin)) {
            $step = Member::query()->findOrFail($attempt->execution_member_id);
            $run = Execution::query()->findOrFail($step->execution_id);
            if ($step->attempt_id !== $attempt->id
                || self::closeoutKey($run,$step) !== 'planned_policy'
                || !MachineIntentJson::same($run->payload['manual_child'] ?? null,$pin)) throw new CloudException('candidate_cleanup_unconfirmed');
            return $this->confirmedChild($task);
        }
        if (!app(MachineFailoverNativeBridge::class)->bindingCurrent($attempt, $task))
            throw new CloudException('candidate_cleanup_unconfirmed');
        return $this->verify($attempt->payload[self::KEY] ?? [], $task);
    }

    // The identity guard retains recent installation IDs after deletion. This is never report authority.
    public function recentlyCleaned(ServerMachine $machine, int $service, string $installation): bool
    {
        if (!Schema::hasTable((new Attempt())->getTable())) return false;
        $now = $this->clock();
        $since = $now - max(180, (int) admin_setting('server_push_interval', 60) * 3);
        $tasks = Task::query()->useWritePdo()->where('machine_id', $machine->id)->where('installation_id', $installation)
            ->whereBetween('finished_at', [$since, $now])->limit(2)->get();
        if ($tasks->count() !== 1) return false;
        $task = $tasks->first();
        if ($task->installation_id !== $installation || !hash_equals((string) $task->machine_authority, hash('sha256', (string) $machine->token))) return false;
        $released = $task->status === 'cancelled' && $task->reason === 'stopped_candidate_absent';
        if (!$released && ($task->status !== 'failed' || $task->reason !== 'candidate_ipv4_unreachable')) return false;
        // Automatic children store the sealed proof on the task, without an execution attempt.
        $pin = $task->payload['pending_source'] ?? [];
        if (!$released && !isset($pin['operation']) && ($pin['service'] ?? null) === $service && isset($pin['id'])) {
            try { $proof = $this->confirmedChild($task); } catch (CloudException) { return false; }
            return $proof['confirmed_at'] >= $since && $proof['confirmed_at'] <= $task->finished_at;
        }
        if (!$released && ($pin['operation'] ?? null) === MachineFailoverChildReplacement::MODE) {
            if (($pin['service'] ?? null) !== $service || !is_string($pin['id'] ?? null)
                || !is_int($pin['policy'] ?? null) || !is_int($pin['member'] ?? null)
                || $task->slot !== MachineFailoverPendingSource::slot($pin)
                || !ServiceMember::query()->useWritePdo()->whereKey($pin['member'])
                    ->where('service_id', $service)->where('machine_id', $machine->id)->where('policy_id', $pin['policy'])->exists()) return false;
            try { $proof = $this->confirmedChild($task); } catch (CloudException) { return false; }
            return $proof['confirmed_at'] >= $since && $proof['confirmed_at'] <= $task->finished_at;
        }
        $attempts = Attempt::query()->useWritePdo()->where('task_id', $task->id)->limit(2)->get();
        if ($attempts->count() !== 1) return false;
        $attempt = $attempts->first();
        $member = Member::query()->useWritePdo()->find($attempt->execution_member_id);
        if (!$member || $member->attempt_id !== $attempt->id) return false;
        $run = Execution::query()->useWritePdo()->find($member->execution_id);
        if (!$run || $run->service_id !== $service) return false;
        if ($released) return MachineFailoverStoppedCandidateCleanup::confirmedRelease($run, $member, $attempt, $task, $now);
        $scope = self::closeoutKey($run, $member);
        if ($scope === null) return false;
        try { $proof = $this->closedCleanup($attempt, $task); } catch (CloudException) { return false; }
        return ($proof[$scope] ?? null) === $member->policy_id
            && $proof['confirmed_at'] >= $since && $proof['confirmed_at'] <= $task->finished_at;
    }

    public function confirmedChild(Task $task): array
    {
        $pin = $task->payload['pending_source'] ?? [];
        $j = $task->payload['auto_candidate_cleanup'] ?? [];
        if (isset($pin['id']) && !isset($pin['operation']) && ($j['first_member'] ?? null) === $pin['id']
            && $task->slot === MachineFailoverPendingSource::slot($pin)) return $this->verify($j,$task);
        $manual = MachineManualChildReplacement::is($pin);
        if ((!$manual && ($pin['operation'] ?? null) !== MachineFailoverChildReplacement::MODE)
            || ($j[$manual ? 'planned_policy' : 'auto_policy'] ?? null) !== $pin['policy']) throw new CloudException('candidate_cleanup_unconfirmed');
        return $this->verify($j, $task);
    }

    private function verify(array $j, Task $task): array
    {
        if ($task->status !== 'failed' || $task->reason !== 'candidate_ipv4_unreachable'
            || ($j['state'] ?? null) !== 'confirmed' || !MachineIntentJson::same($j['identity'] ?? null, $this->identity($task))
            || !is_string($j['seal'] ?? null) || !hash_equals($j['seal'], $this->seal(array_diff_key($j, ['seal' => true])))
            || count($j['absent_at'] ?? []) !== 2 || $j['absent_at'][1] - $j['absent_at'][0] < self::READBACK_GAP
            || $j['absent_at'][0] < $j['delete_dispatched_at'] || $j['retry_at'] < $j['confirmed_at'] + $j['retry_after_seconds']
            || ($j['failures'] ?? 0) < ($j['threshold'] ?? PHP_INT_MAX)) throw new CloudException('candidate_cleanup_unconfirmed');
        return $j;
    }

    public function proof(Attempt $next): void
    {
        $p = $next->payload['candidate_replacement'] ?? [];
        $previous = Attempt::query()->find($next->payload['previous_attempt_id'] ?? '');
        $task = $previous?->task_id ? Task::query()->find($previous->task_id) : null;
        if (!$previous || !$task || $previous->execution_member_id !== $next->execution_member_id || $previous->ordinal + 1 !== $next->ordinal
            || $previous->account_id !== $next->account_id || $previous->account_revision !== $next->account_revision
            || ($p['from_attempt_id'] ?? null) !== $previous->id || ($p['cleanup_seal'] ?? null) !== $this->confirmed($previous, $task)['seal']
            || !$this->ready($previous, $task)) throw new CloudException('candidate_cleanup_unconfirmed');
    }

    public function assertEnabled(Member $member): void
    {
        app(MachineFailoverExecutionGate::class)->assertAllowed('candidate_retry');
        $policy = Policy::query()->findOrFail($member->policy_id);
        if (!$this->allowed($policy->id) || !MachineIntentJson::same($member->payload[self::KEY] ?? null,
            $this->pin($policy, MachineFailoverWorkflow::READINESS))) throw new CloudException('candidate_retry_disabled');
    }

    private function identity(Task $task): array
    {
        return $task->only(['id', 'account_id', 'account_revision', 'machine_id', 'installation_id', 'marker',
            'external_id', 'provider_created_at', 'public_ips', 'dispatched_at', 'plan_hash']);
    }

    private function save(?Attempt $attempt, Task $task, array $journal): void
    {
        if (!$attempt) {
            DB::transaction(function () use ($task, $journal) {
                $pin = $task->payload['pending_source'];
                $effective = MachineFailoverOperatorPermit::current()?->pendingPin() ?? throw new CloudException('candidate_retry_disabled');
                app(MachineFailoverPendingSource::class)->assertTask($task, $effective, false, true);
                $current = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
                if ($current->status !== 'waiting_ipv4_probe' || $current->bootstrap_state !== 'succeeded'
                    || !MachineIntentJson::same($current->payload['pending_source'] ?? null,$pin)
                    || !MachineIntentJson::same($this->identity($current), $this->identity($task))
                    || !MachineIntentJson::same($current->payload['auto_candidate_cleanup'] ?? [], $task->payload['auto_candidate_cleanup'] ?? []))
                    throw new CloudException('candidate_cleanup_scope_changed');
                $current->payload = array_replace($current->payload,['auto_candidate_cleanup'=>$journal]);
                $current->save();
            });
            $task->refresh();
            return;
        }
        DB::transaction(function () use ($attempt, $journal) {
            $current = Attempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $task = Task::query()->findOrFail($current->task_id);
            app(MachineFailoverNativeBridge::class)->assertAttempt($current, $task);
            $payload = $current->payload; $payload[self::KEY] = $journal;
            $current->payload = $payload; $current->save();
        });
        $attempt->refresh();
    }

    private function seal(array $journal): string
    {
        $key = config('app.key');
        if (!is_string($key) || strlen($key) < 32) throw new CloudException('candidate_cleanup_authority_missing');
        return hash_hmac('sha256', 'candidate-cleanup-v1:' . MachineIntentJson::encode($journal), $key);
    }

    private function reason(CloudException|DnsException $error): string
    {
        return preg_match('/^[a-z_]{1,60}$/D', $error->getMessage()) ? $error->getMessage() : 'candidate_cleanup_uncertain';
    }

    protected function clock(): int { return time(); }

    public function summary(Attempt $attempt): ?array
    {
        $j = $attempt->payload[self::KEY] ?? null;
        return is_array($j) ? array_intersect_key($j, array_flip(['state', 'failures', 'threshold', 'last_checked_at',
            'delete_dispatched_at', 'absent_at', 'confirmed_at', 'retry_at', 'first_error'])) : null;
    }
}
