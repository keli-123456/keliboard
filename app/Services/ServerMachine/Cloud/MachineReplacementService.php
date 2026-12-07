<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineDnsTransition;
use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask as Task;
use App\Models\MachineReplacementTask as Replacement;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ServerMachine\MachineOperationNotifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MachineReplacementService
{
    public function __construct(private MachineFailoverObserver $observer, private MachineInstanceOwnership $ownership) {}

    public function available(): bool
    {
        return Schema::hasTable('v2_machine_replacement_task') && Schema::hasColumn('v2_machine_provision_task', 'replacement_id');
    }

    public function overview(): array
    {
        return ['available' => $this->available(), 'execution_enabled' => false, 'dns_cutover' => false,
            'tasks' => $this->available() ? Replacement::query()->latest('id')->limit(100)->get() : []];
    }

    public function gate(int $policy): void
    {
        if (config('machine_failover.allow_replacement') !== true) throw new CloudException('replacement_disabled');
        if (!in_array($policy, config('machine_failover.allowed_replacement_policy_ids', []), true)) throw new CloudException('replacement_not_allowed');
        if (config('machine_provision.allow_live') !== true) throw new CloudException('provisioning_disabled');
        if (!$this->available()) throw new CloudException('migration_required');
    }

    // Internal entry only: no observation, browser request or scheduler calls this automatically.
    public function queue(int $planId, int $revision, string $requestId, int $admin): array
    {
        return Cache::lock('machine-failover:write', 120)->block(2, function () use ($planId, $revision, $requestId, $admin) {
            $plan = Plan::query()->findOrFail($planId);
            $this->gate($plan->policy_id);
            $policy = Policy::query()->findOrFail($plan->policy_id);
            if ($policy->revision !== $revision) throw new CloudException('config_changed');
            $input = $this->input($policy);
            return app(MachineProvisionService::class)->queueReplacement($input, $requestId, $admin, $planId);
        });
    }

    private function input(Policy $policy, ?Task $task = null): array
    {
        return app(MachineFailoverCredentials::class)->context($policy, $task) + ['machine_id' => $policy->machine_id, 'slot' => $policy->slot,
            'panel_origin' => app(ProvisionBootstrap::class)->configuredOrigin(), 'region' => $policy->region,
            'size' => $policy->size, 'image' => $policy->image, 'authorized_keys' => [],
            'monthly_limit_usd' => $policy->monthly_limit_usd];
    }

    public function plannedBlockers(array $snapshot, int $memberId, bool $worker = false): array
    {
        $member = collect($snapshot['members'])->firstWhere('id', $memberId);
        if (!$member) throw new CloudException('member_missing');
        $policy = Policy::query()->useWritePdo()->findOrFail($member['policy_id']);
        if ($policy->revision !== $member['policy_revision']) throw new CloudException('config_changed');
        $mode = MachineFailoverWorkflow::configured();
        $workflow = MachineFailoverAgentOnly::eligible($policy, $snapshot, $mode) ? $mode : MachineFailoverWorkflow::PROTOCOL;
        return $this->policyBlockers($policy, $snapshot, $workflow, manualPreview: true, warmCatalog: $worker);
    }

    private function policyBlockers(Policy $policy, ?array $dnsScope, ?string $workflow,
        ?Task $task = null, ?Attempt $attempt = null, bool $manualPreview = false, bool $warmCatalog = false): array
    {
        $checks = app(MachineFailoverPolicyService::class)->localChecks($policy, $task, $attempt,
            readOnlyCatalog: $manualPreview && !$warmCatalog, manualPreview: $manualPreview);
        $checks = app(MachineNativeDnsAdmission::class)->policyChecks($policy, $checks, $dnsScope, $workflow);
        $blocked = array_filter($checks, fn ($check) => $check['status'] !== 'passed'
            && !in_array($check['code'], ['execution_disabled', 'provider_not_checked',
                'external_ownership_unverified', 'forwarding_not_verified'], true));
        return CloudException::replacementBlockerCodes(array_column($blocked, 'code'));
    }

    // Called under the provisioning account lock, again immediately before the provider POST.
    public function validate(int $planId, array $input, ?Task $current = null, ?Attempt $attempt = null, ?array $dnsScope = null): array
    {
        $input = ProvisionPlan::normalize($input);
        $plan = Plan::query()->findOrFail($planId);
        $planned = $plan->status === MachineFailoverPlannedReplacement::MODE;
        if ($planned) {
            if (MachineFailoverOperatorPermit::current()?->allowsPlannedPlan($plan) !== true)
                throw new CloudException('operator_scope_changed');
        } elseif (MachineFailoverOperatorPermit::current()?->allowsPlan($planId) !== true) $this->gate($plan->policy_id);
        $policy = Policy::query()->findOrFail($plan->policy_id);
        if ($plan->policy_revision !== $policy->revision) throw new CloudException('config_changed');
        if ($attempt) app(MachineFailoverNativeBridge::class)->assertAttempt($attempt, $current);
        if (!MachineIntentJson::same(ProvisionPlan::normalize($attempt ? $attempt->payload['plan'] : $this->input($policy, $current)), $input)) throw new CloudException('source_changed');
        $workflow = $planned ? MachineFailoverWorkflow::configured() : null;
        if ($attempt) {
            $member = \App\Models\MachineFailoverExecutionMember::query()->findOrFail($attempt->execution_member_id);
            if (($member->payload['planned'] ?? false) !== $planned) throw new CloudException('native_lineage_changed');
            $run = \App\Models\MachineFailoverExecution::query()->findOrFail($member->execution_id);
            if (isset($member->payload['dns_source'])) $dnsScope = $run->payload['snapshot'];
            // Do not change the required acceptance mode of a previously reserved run.
            $workflow = ($member->payload['agent_only'] ?? false) ? MachineFailoverWorkflow::forRun($run) : MachineFailoverWorkflow::PROTOCOL;
            if (($member->payload['agent_only'] ?? false) && !MachineFailoverAgentOnly::eligible($policy, $dnsScope, $workflow))
                throw new CloudException('agent_only_scope_changed');
        }
        $blockers = $this->policyBlockers($policy, $dnsScope, $workflow, $current, $attempt);
        if ($blockers) throw CloudException::replacementGuardFailed($blockers);
        $active = MachineOwnedInstance::query()->where('active_policy_id', $policy->id)->first();
        $manual = $planned ? app(MachineFailoverPlannedReplacement::class)->validate($plan, $dnsScope ?? []) : null;
        $source = $manual['source_installation_id'] ?? $plan->evidence['installation_id'] ?? null;
        $sourceTask = $active ? Task::query()->find($active->task_id) : null;
        if (!$active || (!$planned && $active->status !== 'active') || !$sourceTask || $sourceTask->status !== 'accepted' || $active->installation_id !== $source
            || $active->policy_revision !== $policy->revision) throw new CloudException('ownership_mismatch');
        $this->ownership->assertExclusive($policy);
        $context = $manual['source_context_key'] ?? $this->failureContext($plan, $policy, $source, $current !== null || $attempt !== null);
        $episode = $plan->evidence['episode_key'];
        if (app(MachineFailoverNativeBridge::class)->claimsEpisode($episode, $attempt)) throw new CloudException('replacement_episode_used');
        if ($attempt) {
            $member = \App\Models\MachineFailoverExecutionMember::query()->findOrFail($attempt->execution_member_id);
            if ($member->plan_id !== $plan->id || $member->policy_id !== $policy->id || $member->episode_key !== $episode) throw new CloudException('native_lineage_changed');
        }
        if (Replacement::query()->where('episode_key', $episode)->when($current, fn ($query) => $query->where('task_id', '!=', $current->id))->exists()) {
            throw new CloudException('replacement_episode_used');
        }
        if (app(MachineProvisionLimits::class)->memberDailyLimitBlocksReplacement($policy, $current?->id))
            throw new CloudException($policy->credential_group_id ? 'credential_group_daily_budget' : 'daily_budget');
        $accountId = $input['account_id'];
        $quotaIds = app(MachineCloudCredentialHealth::class)->sameAccountIds(\App\Models\MachineCloudAccount::query()->findOrFail($accountId));
        $history = Task::query()->creationAttempts()->whereIn('account_id', $quotaIds);
        app(MachineProvisionLimits::class)->assertAvailable(\App\Models\MachineCloudAccount::query()->findOrFail($accountId), $current?->id, $attempt?->id);
        $previous = (clone $history)->whereNotIn('id',app(MachineProvisionLimits::class)->absentInEpisode($policy))
            ->whereNotIn('id', array_keys(MachinePlannedRetry::cooled($policy)))
            ->when($current, fn ($query) => $query->where('id', '!=', $current->id))->max('created_at');
        if ($previous !== null && $previous + $policy->cooldown_seconds > time()) throw new CloudException('replacement_cooldown');
        return ['policy_id' => $policy->id, 'policy_revision' => $policy->revision, 'plan_id' => $plan->id,
            'episode_key' => $episode, 'account_id' => $accountId, 'machine_id' => $policy->machine_id,
            'source_installation_id' => $source, 'source_context_key' => $context, 'reserved_monthly_usd' => 0];
    }

    private function failureContext(Plan $plan, Policy $policy, string $source, bool $inProgress): string
    {
        $summary = $this->observer->summary($policy, now()->getTimestamp());
        $context = \App\Models\MachineFailoverObservation::query()->whereKey($plan->observation_id)->value('context_key');
        $contextChecks = ['context_available' => is_string($context), 'context_matches' => ($summary['probe']['context_key'] ?? null) === $context,
            'installation_matches' => ($summary['probe']['installation_id'] ?? null) === $source];
        if (in_array(false, $contextChecks, true)) throw CloudException::replacementEvidence('replacement_context', $contextChecks);
        if (($summary['probe']['state'] ?? null) === 'healthy' && ($summary['probe']['installation_id'] ?? null) === $source)
            throw new CloudException('source_recovered');
        $decision = $summary['plan'] ?? $summary['pending_plan'] ?? null;
        $sameDecision = $inProgress ? ($decision['evidence']['episode_key'] ?? null) === ($plan->evidence['episode_key'] ?? null)
            && in_array($plan->status, ['blocked', 'superseded'], true) : ($decision['id'] ?? null) === $plan->id && $plan->status === 'blocked';
        $checks = ['evidence_current' => $summary['evidence_current'], 'threshold_reached' => $summary['threshold_reached'],
            'probe_failed' => ($summary['probe']['state'] ?? null) === 'failed', 'decision_matches' => $sameDecision,
            'episode_present' => is_string($plan->evidence['episode_key'] ?? null)];
        if (in_array(false, $checks, true)) throw CloudException::replacementEvidence('replacement_decision', $checks,
            ($summary['collection_pending'] ?? false) === true && $sameDecision && $checks['episode_present']);
        return $context;
    }

    public function assertDispatch(Task $task): void
    {
        if (!$task->replacement_id) return;
        $row = Replacement::query()->find($task->replacement_id);
        if (!$row || $row->task_id !== $task->id || $row->account_id !== $task->account_id || $row->machine_id !== $task->machine_id) {
            throw new CloudException('ownership_mismatch');
        }
        $this->gate($row->policy_id);
        $policy = Policy::query()->find($row->policy_id);
        if (!$policy || $policy->revision !== $row->policy_revision) throw new CloudException('config_changed');
        if (!$task->dispatched_at) {
            $validated = $this->validate($row->plan_id, $task->payload['plan'], $task);
            if ($row->policy_revision !== $validated['policy_revision'] || !hash_equals($row->episode_key, $validated['episode_key'])) {
                throw CloudException::replacementEvidence('dispatch_reservation', [
                    'revision_matches' => $row->policy_revision === $validated['policy_revision'],
                    'episode_matches' => hash_equals($row->episode_key, $validated['episode_key'])]);
            }
        }
    }

    public function sync(Task $task): void
    {
        if (!$task->replacement_id || !$this->available()) return;
        try {
            DB::transaction(function () use ($task) {
                $row = Replacement::query()->whereKey($task->replacement_id)->lockForUpdate()->first();
                if (!$row || $row->task_id !== $task->id) return;
                $status = $this->stage($row, $task);
                $reason = $task->reason;
                if ($row->status !== $status || $row->reason !== $reason) {
                    $event = $row->status === $status ? $row->notice_event : (string) Str::uuid();
                    $row->fill(['status' => $status, 'reason' => $reason, 'notice_event' => $event,
                        'steps' => array_slice([...($row->steps ?? []), ['state' => $status, 'reason' => $reason, 'created_at' => time()]], -30)])->save();
                }
                app(MachineOperationNotifier::class)->replacement($row->id);
                $policy = Policy::query()->find($row->policy_id);
                if (!$row->source_recovered_at && $policy && $policy->revision === $row->policy_revision) {
                    $probe = $this->observer->summary($policy, now()->getTimestamp())['probe'];
                    if (($probe['state'] ?? null) === 'healthy' && ($probe['installation_id'] ?? null) === $row->source_installation_id
                        && ($probe['context_key'] ?? null) === $row->source_context_key) {
                        $row->fill(['source_recovered_at' => time(), 'recovery_event' => (string) Str::uuid()])->save();
                        app(MachineOperationNotifier::class)->replacement($row->id, true);
                    }
                }
            });
        } catch (\Throwable) { try { Log::warning('[MachineReplacement] Progress capture unavailable'); } catch (\Throwable) {} }
    }

    private function stage(Replacement $row, Task $task): string
    {
        if ($task->status === 'awaiting_acceptance') {
            $instance = MachineOwnedInstance::query()->where('task_id', $task->id)->first();
            if ($instance && MachineFailoverWorkflow::forTask($task) === MachineFailoverWorkflow::READINESS) {
                try { app(MachineInstanceReadiness::class)->record($instance, Policy::query()->findOrFail($row->policy_id), $task); return 'awaiting_dns'; }
                catch (CloudException) { return 'awaiting_acceptance'; }
            }
            if ($instance && $instance->verified_until > time() && $instance->policy_revision === $row->policy_revision
                && ($instance->verification['cleanup_complete'] ?? false) === true && !empty($instance->verification['receipt_sha256'])) return 'awaiting_dns';
        }
        return match ($task->status) {
            'dispatching', 'waiting_provider' => 'creating', 'waiting_initialization' => 'initializing',
            'waiting_agent', 'waiting_node_reports' => 'waiting_reports', 'waiting_ipv4_probe' => 'waiting_ipv4',
            'accepted' => $this->completed($row, $task) ? 'completed' : 'needs_review', default => $task->status,
        };
    }

    private function completed(Replacement $row, Task $task): bool
    {
        if (isset($task->evidence['native_dns_completion'])) {
            $attempt = \App\Models\MachineFailoverAttempt::query()->find($task->payload['coordinated_attempt'] ?? '');
            $member = $attempt ? \App\Models\MachineFailoverExecutionMember::query()->find($attempt->execution_member_id) : null;
            return $member && $member->policy_id === $row->policy_id && $member->policy_revision === $row->policy_revision
                && app(MachineNativeDnsAdmission::class)->completionCurrent($attempt, $task);
        }
        $instance = MachineOwnedInstance::query()->where('task_id', $task->id)->where('active_policy_id', $row->policy_id)->first();
        $ready = MachineFailoverWorkflow::forTask($task) === MachineFailoverWorkflow::READINESS
            ? ($task->evidence['readiness_verified'] ?? false) === true : ($task->evidence['forwarding_verified'] ?? false) === true;
        return $instance && $ready && ($task->evidence['dns_changed'] ?? false) === true
            && MachineDnsTransition::query()->whereKey($task->evidence['dns_transition_id'] ?? '')->where('state', 'verified')
                ->where('to_instance_id', $instance->id)->exists();
    }

    public function noticeCurrent(Replacement $row, array $snapshot, bool $recovered): bool
    {
        $policy = Policy::query()->find($row->policy_id);
        $task = Task::query()->find($row->task_id);
        $account = $task ? MachineCloudAccount::query()->find($task->account_id) : null;
        $machine = $policy ? ServerMachine::query()->find($policy->machine_id) : null;
        $actor = $task ? User::query()->find($task->admin_id) : null;
        if (!$policy || !$task || !$account || !$machine || !$actor?->is_admin || $actor->banned
            || $policy->revision !== $row->policy_revision || $account->revision !== $task->account_revision
            || !$machine->is_active || !hash_equals($task->machine_authority, hash('sha256', (string) $machine->token))) return false;
        if (!$recovered) return ($snapshot['result'] ?? null) === $row->status && $this->stage($row, $task) === $row->status;
        $probe = $this->observer->summary($policy, now()->getTimestamp())['probe'];
        return $row->source_recovered_at !== null
            && ($probe['state'] ?? null) === 'healthy' && ($probe['installation_id'] ?? null) === $row->source_installation_id
            && ($probe['context_key'] ?? null) === $row->source_context_key;
    }

    public function refreshStatuses(): void
    {
        if (!$this->available()) return;
        $rows = Replacement::query()->where('created_at', '>=', time() - 7 * 86400)->where('status', '!=', 'completed')
            ->whereNull('source_recovered_at')->where('last_checked_at', '<=', time() - 30)->orderBy('last_checked_at')->limit(20)->get();
        foreach ($rows as $row) {
            $row->forceFill(['last_checked_at' => time()])->save();
            if ($task = Task::query()->find($row->task_id)) $this->sync($task);
        }
    }
}
