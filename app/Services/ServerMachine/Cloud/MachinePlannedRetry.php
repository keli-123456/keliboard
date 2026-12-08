<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Step;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverRuntime as Runtime;
use App\Models\MachineProvisionTask as Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A separate opt-in on the encrypted member journal, never a replay of a start ticket.
final class MachinePlannedRetry
{
    private const RETRY_SECONDS = 60;
    private const ACTIVE = 'failover.planned-retry-history';

    public static function offer(array $token, bool $requireCurrentScope = false): ?array
    {
        $scope = $token['scope'];
        if (!isset($token['binding_digest'], $scope['planned']['policy_id'], $scope['context'])
            || !Schema::hasTable(MachineFailoverServiceAuto::TABLE)) return null;
        $row = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $token['service'])->first();
        if (!$row || !$row->enabled) return null;
        if ((int) $row->admin_id !== $token['admin']
            || $row->binding_id !== $scope['managed_record'] || $row->context_hash !== $scope['context']
            || (int) $row->service_revision !== $token['revision']) {
            if ($requireCurrentScope) throw new CloudException('operator_scope_changed');
            return null;
        }
        $policy = Policy::query()->findOrFail($scope['planned']['policy_id']);
        if (!MachineFailoverAgentOnly::unbound($policy->machine_id)
            || MachineFailoverWorkflow::configured() !== MachineFailoverWorkflow::READINESS) return null;

        return ['generation' => (int) $row->generation, 'cooldown' => self::RETRY_SECONDS,
            'policy_cooldown' => $policy->cooldown_seconds,
            'binding_digest' => $token['binding_digest'], 'scope' => $scope, 'parent' => null];
    }

    // Called in lockedStart, inside the same transaction as the new grant and execution.
    public static function attach(string $id, array $intent): void
    {
        $run = Execution::query()->findOrFail($id);
        $step = Step::query()->where('execution_id', $id)->sole();
        $row = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $run->service_id)->lockForUpdate()->first();
        $scope = $intent['scope'];
        $child = $run->payload['manual_child'] ?? null;
        $cooldown = $child ? Policy::query()->findOrFail($step->policy_id)->cooldown_seconds
            : ($step->payload['candidate_retry']['cooldown_seconds'] ?? null);
        if (!$row || !$row->enabled || (int) $row->generation !== $intent['generation']
            || (int) $row->admin_id !== $run->admin_id || (int) $row->service_revision !== $run->service_revision
            || $row->context_hash !== $run->context_hash || $scope['context'] !== $run->context_hash
            || $row->binding_id !== $scope['managed_record'] || $scope['planned']['member_id'] !== $step->member_id
            || $scope['planned']['policy_id'] !== $step->policy_id
            || $cooldown !== ($intent['policy_cooldown'] ?? $intent['cooldown'])
            || ($child ? !MachineIntentJson::same($scope['child'] ?? null, array_diff_key($child,['execution'=>1,'grant'=>1]))
                : MachineCandidateRetry::closeoutKey($run, $step) !== 'planned_policy'))
            throw new CloudException('operator_scope_changed');

        // First use may materialize settings_scope on the already checked binding.
        // Persist that exact post-admission digest, never refresh it while waiting.
        $grant = Grant::query()->where('execution_id', $id)->findOrFail($run->payload['handover_grant_id']);
        $binding = app(MachineFailoverManagedDns::class)->forGrant($grant);
        if (!$binding || $binding->id !== $row->binding_id) throw new CloudException('managed_dns_scope_changed');
        if ($intent['parent'] === null) {
            $intent['binding_digest'] = MachineFailoverManagedDns::bindingDigest($binding);
            // A new request owns its own retry chain, not the stopped request's ticket.
            $history = self::stoppedHistory(Policy::query()->findOrFail($step->policy_id));
            if ($history) $intent['cleaned'] = $history;
        } else {
            if (!hash_equals($intent['binding_digest'], MachineFailoverManagedDns::bindingDigest($binding)))
                throw new CloudException('managed_dns_scope_changed');
            $previous = Step::query()->where('member_id', $step->member_id)->where('id', '<', $step->id)
                ->orderByDesc('id')->lockForUpdate()->first();
            if (!$previous || $previous->execution_id !== $intent['parent']
                || self::successor($previous, $row) !== $intent) throw new CloudException('operator_scope_changed');
            app(MachineCandidateRetry::class)->assertCleanupClear($run->service_id);
        }
        $step->fill(['payload' => $step->payload + ['planned_retry' => $intent]])->save();
    }

    public static function next(object $row, array $members): ?array
    {
        if (!$row->enabled || !$row->binding_id || !$members || !Schema::hasTable('v2_machine_failover_execution_member')) return null;
        // Look up the latest step BEFORE filtering by outcome. A success, stop or
        // later one-shot request supersedes a previous retry for this member only.
        $latest = Step::query()->whereIn('member_id', array_column($members, 'id'))->groupBy('member_id')->selectRaw('MAX(id)');
        $steps = Step::query()->useWritePdo()->whereIn('id', $latest)->where('phase', 'cancelled')
            ->where('reason', 'candidate_ipv4_unreachable')->orderBy('id')->get();
        foreach ($steps as $step) {
            if ($intent = self::successor($step, $row)) return $intent;
        }
        return null;
    }

    private static function successor(Step $step, object $row): ?array
    {
        $intent = $step->payload['planned_retry'] ?? null;
        if (!$intent || $intent['generation'] !== (int) $row->generation
            || $step->phase !== 'cancelled' || $step->reason !== 'candidate_ipv4_unreachable') return null;
        $run = Execution::query()->useWritePdo()->findOrFail($step->execution_id);
        if ($run->service_id !== (int) $row->service_id || $run->service_revision !== (int) $row->service_revision
            || $run->admin_id !== (int) $row->admin_id || $run->context_hash !== $row->context_hash
            || $intent['scope']['managed_record'] !== $row->binding_id || $run->status !== 'cancelled'
            || MachineCandidateRetry::closeoutKey($run, $step) !== 'planned_policy'
            || !Runtime::query()->useWritePdo()->whereKey($run->id)->where('state', 'finished')->whereNull('stop_requested_at')->exists()) return null;

        $grant = Grant::query()->useWritePdo()->where('execution_id', $run->id)->find($run->payload['handover_grant_id']);
        if (!$grant || $grant->writer_slot !== null || !$grant->released_at || $grant->revoked_at
            || ($grant->stop_receipt['managed_record_id'] ?? null) !== $row->binding_id
            || ($grant->closure_receipt['result'] ?? null) !== 'candidate_cleaned') return null;
        $attempt = Attempt::query()->useWritePdo()->where('execution_member_id', $step->id)->findOrFail($step->attempt_id);
        $retry = app(MachineCandidateRetry::class);
        $proof = $retry->confirmed($attempt, Task::query()->useWritePdo()->findOrFail($attempt->task_id));
        if (($proof['planned_policy'] ?? null) !== $step->policy_id
            || $proof['retry_after_seconds'] !== $intent['cooldown'] || $retry->cooling($proof)) return null;
        // Carry forward only this chain's proven deletions. Do not change historical
        // counts, account quotas, or the cooldown of any unrelated creation.
        if (isset($intent['policy_cooldown'])) {
            $since = $proof['confirmed_at'] - max(300, $intent['policy_cooldown']);
            $intent['cleaned'] = array_filter($intent['cleaned'] ?? [], fn ($row) => $row['at'] >= $since);
            $intent['cleaned'][$attempt->task_id] = ['at' => $proof['confirmed_at'],
                'installation' => $proof['identity']['installation_id']];
        }
        $intent['parent'] = $run->id;
        return $intent;
    }

    public static function duringContinuation(?array $intent, callable $work): mixed
    {
        if (empty($intent['parent']) || empty($intent['cleaned'])) return $work();
        $app = app();
        if (!$app->runningInConsole() || $app->bound(self::ACTIVE)) throw new CloudException('operator_scope_changed');
        $app->instance(self::ACTIVE, $intent);
        try { return $work(); }
        finally { $app->forgetInstance(self::ACTIVE); }
    }

    // A fresh manual request can disregard only this policy's already settled stop.
    // This is not a continuation: next() must never schedule work for a stopped run.
    private static function stoppedHistory(Policy $policy): array
    {
        if (!MachineFailoverOperatorPermit::enabled() || !Schema::hasTable('v2_machine_failover_execution_member')) return [];
        $step = Step::query()->useWritePdo()->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)
            ->where('phase', 'cancelled')->where('reason', 'cancelled_by_admin')->latest('id')->first();
        if (!$step?->attempt_id || !\App\Models\MachineOwnedInstance::query()->useWritePdo()
            ->where('active_policy_id', $policy->id)->where('status', 'active')
            ->whereKey($step->payload['source_instance_id'] ?? null)->exists()) return [];
        $run = Execution::query()->useWritePdo()->find($step->execution_id);
        if (!$run || $run->status !== 'stopped' || !MachineFailoverOperatorPermit::matches($run)
            || MachineCandidateRetry::closeoutKey($run, $step) !== 'planned_policy') return [];
        $grant = Grant::query()->useWritePdo()->where('execution_id', $run->id)->find($run->payload['handover_grant_id'] ?? null);
        if (!$grant || $grant->writer_slot !== null || !$grant->released_at || $grant->revoked_at
            || ($grant->closure_receipt['result'] ?? null) !== 'candidate_cleaned') return [];
        $attempt = Attempt::query()->useWritePdo()->where('execution_member_id', $step->id)->find($step->attempt_id);
        $task = $attempt?->task_id ? Task::query()->useWritePdo()->find($attempt->task_id) : null;
        if (!$task || $task->machine_id !== $policy->machine_id || $task->slot !== $policy->slot) return [];
        try { $proof = app(MachineCandidateRetry::class)->confirmed($attempt, $task); }
        catch (CloudException) { return []; }
        $since = time() - max(300, $policy->cooldown_seconds);
        if (($proof['planned_policy'] ?? null) !== $policy->id || $proof['confirmed_at'] < $since) return [];
        $history = array_filter($step->payload['planned_retry']['cleaned'] ?? [], fn ($row) => $row['at'] >= $since);
        $history[$task->id] = ['at' => $proof['confirmed_at'], 'installation' => $task->installation_id];
        return $history;
    }

    public static function cooled(Policy $policy, bool $manual = false): array
    {
        if (!app()->bound(self::ACTIVE)) {
            $permit = MachineFailoverOperatorPermit::current();
            return $manual || ($permit?->automaticGeneration === null && $permit?->allowsPolicy($policy->id))
                ? self::stoppedHistory($policy) : [];
        }
        $intent = app(self::ACTIVE);
        $pin = $intent['scope']['planned'];
        return $pin['policy_id'] === $policy->id && $pin['policy_revision'] === $policy->revision
            ? $intent['cleaned'] : [];
    }

    public static function staleReport(Policy $policy, string $installation, int $at): bool
    {
        foreach (self::cooled($policy, true) as $item) {
            if ($item['installation'] === $installation && $at > 0 && $at < $item['at']) return true;
        }
        return false;
    }
}
