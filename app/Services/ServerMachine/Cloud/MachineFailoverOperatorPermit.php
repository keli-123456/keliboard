<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineProvisionTask as Task;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/** Process-local authority reconstructed from a persisted handover, never from a queued ticket. */
final class MachineFailoverOperatorPermit
{
    public const MODE = 'operator_v1';
    private const WORK = ['runner', 'advance', 'context', 'native_task', 'queue', 'node_readiness', 'dns_readback', 'dns_write',
        'native_address_verify', 'native_address_read', 'native_dns_admission', 'native_dns_prepare', 'native_dns_binding', 'native_dns_complete',
        'candidate_cleanup', 'candidate_retry', 'dns_set_start', 'dns_set_advance', 'dns_set_transport', 'dns_set_read', 'dns_set_write'];
    private const LEGACY_SWITCHES = ['machine_failover.runner_enabled', 'machine_failover.admission_enabled', 'machine_failover.allow_replacement',
        'machine_failover.allow_rotation', 'machine_failover.allow_candidate_retry', 'machine_provision.allow_live',
        'machine_acceptance.allow_readiness', 'machine_acceptance.allow_verification', 'machine_acceptance.allow_dns'];

    private ?Task $creating = null;

    private function __construct(private readonly string $phase, private readonly string $grant, private readonly ?string $execution,
        private readonly array $policies, private readonly array $plans, private readonly ?string $callback = null,
        private readonly ?int $plannedMember = null, public readonly ?int $automaticGeneration = null,
        private readonly ?array $firstInstance = null) {}

    public static function pending(array $pin, callable $work): mixed
    {
        self::requireEnabled();
        return (new self('pending', '', null, [], [], automaticGeneration: $pin['generation'], firstInstance: $pin))->within($work);
    }

    public function allowsPending(array $pin): bool
    {
        return $this->phase === 'pending' && self::enabled() && $this->firstInstance === $pin;
    }

    public function pendingPin(): array
    {
        if (!$this->firstInstance || !$this->allowsPending($this->firstInstance)) throw new CloudException('initial_source_not_authorized');
        return $this->firstInstance;
    }

    // Budget-only match. A previous refusal never authorizes another POST.
    public function sameFirstTemplate(Task $task): bool
    {
        $current = $this->firstInstance;
        $prior = $task->payload['pending_source'] ?? [];
        if (!$current || !$this->allowsPending($current) || !isset($current['retry_after_task'])
            || isset($prior['operation']) || isset($current['operation'])) return false;
        foreach (['id','revision','service','template'] as $key)
            if (!isset($current[$key]) || $current[$key] !== ($prior[$key] ?? null)) return false;
        return $task->slot === MachineFailoverPendingSource::slot($current);
    }

    public function automaticCandidate(Task $task): bool
    {
        if ($this->automaticGeneration === null || !self::enabled()) return false;
        $pin = $task->payload['pending_source'] ?? [];
        if ($pin) return !MachineManualChildReplacement::is($pin) && $this->allowsPending($pin);
        if ($this->phase !== 'worker' || !isset($task->payload['coordinated_attempt'])) return false;
        $attempt = Attempt::query()->find($task->payload['coordinated_attempt']);
        return $attempt && app(MachineFailoverNativeBridge::class)->bindingCurrent($attempt,$task)
            && Member::query()->whereKey($attempt->execution_member_id)->where('execution_id',$this->execution)
                ->whereIn('policy_id',$this->policies)->exists();
    }

    public function fencePendingDispatch(Task $task): void
    {
        if ($this->phase !== 'pending') throw new CloudException('initial_source_not_authorized');
        app(MachineFailoverPendingSource::class)->assertTask($task, $this->firstInstance, lock: true);
    }

    public static function current(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }

    public static function enabled(): bool
    {
        return config('machine_failover.operator_enabled') === true;
    }

    public static function requireEnabled(): void
    {
        if (!self::enabled()) throw new CloudException('orchestration_disabled');
        self::requireLegacyClosed();
        if (MachineFailoverDomainState::enabled()) MachineFailoverOperatorRedis::assertCoordination();
        $queue = config('queue.connections.' . MachineFailoverQueue::operatorConnection(), []);
        if (($queue['driver'] ?? null) !== 'redis' || ($queue['retry_after'] ?? 0) <= MachineFailoverQueue::JOB_TIMEOUT
            || ($queue['block_for'] ?? null) !== null) throw new CloudException('runner_disabled');
    }

    public static function requireLegacyClosed(): void
    {
        foreach (self::LEGACY_SWITCHES as $key) if (config($key) !== false) throw new CloudException('operator_scope_changed');
    }

    // Code readiness only: do not acquire a permit, inspect a grant or call a provider.
    public static function requireDnsRuntime(): void
    {
        try {
            $guard = app(MachineUsdo1SingleAExecution::class);
            if ($guard instanceof MachineUsdo1SingleAExecution && is_callable([$guard, 'guard'])
                && is_callable([MachineUsdo1HandoverScope::class, 'validate'])) return;
        } catch (\Throwable) {
            // Container and autoloader errors may include full deployment paths.
        }
        throw new CloudException('operator_dns_runtime_incomplete');
    }

    public static function requireConsumer(): void
    {
        if (MachineFailoverDomainState::enabled()) {
            MachineFailoverWorkerHeartbeat::requirePrivateReady();
            return;
        }
        if (config('database.redis.'.MachineFailoverWorkerHeartbeat::CONNECTION.'.username') === MachineFailoverWorkerHeartbeat::ROLE) {
            MachineFailoverWorkerHeartbeat::requireReady();
            return;
        }
        try { $ready = Cache::get(MachineFailoverQueue::OPERATOR_HEARTBEAT); }
        catch (\Throwable) { throw new CloudException('runner_disabled'); }
        if (!is_string($ready) || !preg_match('/^[a-f0-9]{32}$/D', $ready)) throw new CloudException('runner_disabled');
    }

    public static function matches(?Execution $run): bool
    {
        return ($run?->payload['launch_mode'] ?? null) === self::MODE;
    }

    public static function issuedForOperator(?Grant $grant): bool
    {
        return ($grant?->stop_receipt['launch_mode'] ?? null) === self::MODE
            && !isset($grant->stop_receipt['manual_usdo1']);
    }

    public static function readback(Grant $grant, int $admin, callable $work): array
    {
        if (!self::issuedForOperator($grant) || !is_string($grant->execution_id))
            throw new CloudException('handover_not_authorized');
        $run = app(MachineFailoverHandover::class)->stoppedOriginal($grant->execution_id, $admin);
        if (!self::matches($run) || ($run->payload['handover_grant_id'] ?? null) !== $grant->id)
            throw new CloudException('operator_scope_changed');
        return (new self('readback', $grant->id, $run->id, [], []))->within($work);
    }

    public static function start(string $grantId, int $service, int $revision, int $release, int $admin, array $planIds, callable $work,
        ?int $plannedMember = null, ?int $automaticGeneration = null): array
    {
        self::requireEnabled();
        $grant = Grant::query()->useWritePdo()->find($grantId);
        if (!self::issuedForOperator($grant)) throw new CloudException('handover_not_authorized');
        $managed = app(MachineFailoverManagedDns::class)->forGrant($grant);
        if (($grant->stop_receipt['automatic_generation'] ?? null) !== $automaticGeneration)
            throw new CloudException('operator_scope_changed');
        if ($automaticGeneration !== null) {
            if ($plannedMember !== null || count($planIds) !== 1 || $automaticGeneration < 1)
                throw new CloudException('operator_scope_changed');
            if ($managed) {
                $member = \App\Models\MachineFailoverMember::query()->where('service_id', $service)->where('enabled', true)
                    ->findOrFail($managed->payload['pin']['member_id']);
                if (!Plan::query()->whereKey($planIds[0])->where('policy_id', $member->policy_id)->where('status', 'blocked')->exists())
                    throw new CloudException('managed_dns_scope_changed');
            }
        } elseif ($managed && $managed->payload['pin']['member_id'] !== $plannedMember) throw new CloudException('managed_dns_scope_changed');
        app(MachineFailoverHandover::class)->assertStart($grantId, $service, $revision, $release, $admin);
        if ($plannedMember !== null) {
            if ($planIds || $plannedMember < 1) throw new CloudException('operator_scope_changed');
            $snapshot = app(MachineFailoverServiceRegistry::class)->snapshot($service, $revision);
            $member = collect($snapshot['members'])->firstWhere('id', $plannedMember);
            if (!$member) throw new CloudException('operator_scope_changed');
            return (new self('start', $grantId, null, [$member['policy_id']], [], plannedMember: $plannedMember))->within($work);
        }
        $policies = Plan::query()->useWritePdo()->whereIn('id', $planIds)->pluck('policy_id')->all();
        if (count($policies) !== count($planIds) || !$policies) throw new CloudException('operator_scope_changed');
        return (new self('start', $grantId, null, $policies, $planIds, automaticGeneration: $automaticGeneration))->within($work);
    }

    public static function worker(Execution $run, callable $work): mixed
    {
        return self::running($run)->within($work);
    }

    public static function forCallback(Task $task): ?self
    {
        if ($pin = $task->payload['pending_source'] ?? null) {
            app(MachineFailoverPendingSource::class)->assertCallback($task);
            return new self('callback', '', null, [], [], callback: $task->id);
        }
        $id = $task->payload['coordinated_attempt'] ?? null;
        if (!self::enabled() || !is_string($id) || !Schema::hasTable('v2_machine_failover_attempt')) return null;
        $attempt = Attempt::query()->useWritePdo()->find($id);
        if (!$attempt || $attempt->task_id !== $task->id) return null;
        $member = Member::query()->useWritePdo()->find($attempt->execution_member_id);
        $run = $member ? Execution::query()->useWritePdo()->find($member->execution_id) : null;
        return self::matches($run) ? self::running($run, $task->id) : null;
    }

    private static function running(Execution $run, ?string $callback = null): self
    {
        self::requireEnabled();
        $grant = $run->payload['handover_grant_id'] ?? null;
        if (!self::matches($run) || isset($run->payload['manual_child']) || !is_string($grant) || $run->status !== 'running') throw new CloudException('handover_not_authorized');
        app(MachineFailoverHandover::class)->assertNewWork($run->id);
        $members = Member::query()->useWritePdo()->where('execution_id', $run->id)->get(['policy_id', 'plan_id']);
        return new self($callback === null ? 'worker' : 'callback', $grant, $run->id,
            $members->pluck('policy_id')->all(), $members->pluck('plan_id')->all(), $callback,
            automaticGeneration: $run->payload['automatic_generation'] ?? null);
    }

    public function within(callable $work): mixed
    {
        if (self::current() !== null) throw new CloudException('operator_scope_changed');
        $container = app();
        $container->instance(self::class, $this);
        try { return $work(); }
        finally { $container->forgetInstance(self::class); }
    }

    public function allows(string $operation): bool
    {
        if ($this->phase === 'readback') return in_array($operation, ['handover_readback', 'dns_set_read'], true);
        if (!self::enabled()) return false;
        return match ($this->phase) {
            'start' => $operation === 'start',
            'worker' => in_array($operation, self::WORK, true),
            'callback' => in_array($operation, ['context', 'native_task'], true),
            default => false,
        };
    }

    public function requireReadbackRun(string $execution): void
    {
        if ($this->phase !== 'readback' || $this->execution !== $execution) throw new CloudException('operator_scope_changed');
    }

    public function allowsStart(?string $grant, array $plans, ?int $plannedMember = null): bool
    {
        return $this->allows('start') && $this->grant === $grant && $this->plans === $plans && $this->plannedMember === $plannedMember;
    }

    public function allowsPlannedPlan(Plan $plan): bool
    {
        if (!$this->allowsPolicy($plan->policy_id) || ($plan->evidence['grant_id'] ?? null) !== $this->grant) return false;
        return $this->phase === 'start'
            ? $this->plannedMember !== null && ($plan->evidence['pin']['member_id'] ?? null) === $this->plannedMember
            : $this->phase === 'worker' && $this->allowsPlan($plan->id);
    }

    public function allowsPolicy(int $policy): bool
    {
        return self::enabled() && $this->phase !== 'callback' && in_array($policy, $this->policies, true);
    }

    public function coversMemberReplacement(?int $policy): bool
    {
        if ($policy === null) return false; // A pending first machine has no enrolled policy yet.
        return $this->allowsPolicy($policy) || ($this->phase === 'pending' && self::enabled()
            && ($this->firstInstance['policy'] ?? null) === $policy
            && MachineFailoverChildReplacement::is($this->firstInstance));
    }

    public function allowsPlan(int $plan): bool
    {
        return self::enabled() && $this->phase !== 'callback' && in_array($plan, $this->plans, true);
    }

    public function requireRun(Execution $run, bool $requireLease): void
    {
        if (!$this->allows('context') || ($requireLease ? $this->phase !== 'worker' : $this->phase !== 'callback')
            || $this->execution !== $run->id || !self::matches($run) || ($run->payload['handover_grant_id'] ?? null) !== $this->grant)
            throw new CloudException('operator_scope_changed');
    }

    public function allowsAttempt(?Attempt $attempt): bool
    {
        if (!$this->allows('queue') || !$attempt) return false;
        $member = Member::query()->useWritePdo()->find($attempt->execution_member_id);
        return $member && $member->execution_id === $this->execution && $member->attempt_id === $attempt->id
            && $this->allowsPolicy($member->policy_id);
    }

    public function allowsTask(Task $task): bool
    {
        if ($this->phase === 'callback') return self::enabled() && $this->callback === $task->id;
        if ($this->phase === 'pending' && isset($task->payload['pending_source'])) {
            app(MachineFailoverPendingSource::class)->assertTask($task, $this->firstInstance);
            return true;
        }
        $id = $task->payload['coordinated_attempt'] ?? null;
        if (!$this->allows('queue') || !is_string($id)) return false;
        $attempt = Attempt::query()->useWritePdo()->find($id);
        return $attempt?->task_id === $task->id && $this->allowsAttempt($attempt);
    }

    public function create(Task $task, callable $work): array
    {
        self::requireEnabled();
        if (!$this->allowsTask($task) || !$task->dispatched_at || $task->status !== 'dispatching' || $this->creating !== null)
            throw new CloudException('operator_scope_changed');
        $this->creating = $task;
        try { return $work(); }
        finally { $this->creating = null; }
    }

    public static function allowsCreate(Account $account, array $request, int $since): bool
    {
        $scope = self::current(); $task = $scope?->creating;
        if (!$task || !$scope->allowsTask($task) || $account->id !== $task->account_id || $account->revision !== $task->account_revision
            || $since !== $task->dispatched_at || !MachineIntentJson::same($request, $task->payload['request'])) return false;
        if ($scope->phase !== 'pending') app(MachineFailoverNativeBridge::class)->assertTask($task);
        $scope->creating = null;
        return true;
    }
}
