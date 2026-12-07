<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsTransition;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverRuntime as Runtime;
use App\Models\MachineOwnedDns;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachineRelease;
use App\Services\ServerMachine\Dns\DnsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Internal, deliberately unarmed adapter. Simulation facts are never accepted as native receipts.
class MachineFailoverNativeBridge
{
    private const FINISHED = ['completed', 'cancelled', 'retained', 'needs_review'];

    public function __construct(private MachineFailoverServiceRegistry $registry, private MachineFailoverExecutionGate $gate) {}

    public function available(): bool
    {
        foreach (['execution', 'execution_member', 'attempt'] as $name) if (!Schema::hasTable('v2_machine_failover_' . $name)) return false;
        return $this->registry->available() && app(MachineCloudCredentialHealth::class)->available()
            && app(MachineInstanceAcceptance::class)->available() && app(MachineReplacementService::class)->available()
            && app(MachineOwnedDnsService::class)->available();
    }

    public function start(int $service, int $revision, array $planIds, int $releaseId, string $request, int $admin, ?array $admission = null,
        ?string $handoverGrantId = null, ?array $planned = null, ?int $confirmationExpiry = null): array
    {
        $this->gate->assertAllowed('start');
        $operator = MachineFailoverOperatorPermit::current() !== null;
        $result = $this->registry->lockedStart($confirmationExpiry, fn () => $this->persistStart(
            $service, $revision, $planIds, $releaseId, $request, $admin, $admission, $handoverGrantId, $planned));
        return $this->enroll($result, $operator);
    }

    public function startManaged(string $bindingId, int $service, int $revision, int $release, string $request, int $admin, array $planned, string $confirmedContext, int $confirmationExpiry): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $this->registry->actor($admin);
        $managed = app(MachineFailoverManagedDns::class);
        $prior = $managed->find($service);
        if (!$prior || $prior->id !== $bindingId || !is_int($planned['member_id'] ?? null)) throw new CloudException('managed_dns_scope_changed');
        $review = $managed->reviewSettingsChange($prior, $this->registry->snapshot($service, $revision), $admin, $planned['member_id']);
        $result = $this->registry->lockedStart($confirmationExpiry, fn () => DB::transaction(function () use ($bindingId, $service, $revision, $release, $request, $admin, $planned, $review, $confirmedContext) {
            $key = $this->hash([$admin, $request]);
            if ($existing = Execution::query()->useWritePdo()->where('request_key', $key)->where('service_id', $service)->first())
                return $this->report($existing->id, $admin);
            $binding = app(MachineFailoverManagedDns::class)->find($service);
            if (!$binding || $binding->id !== $bindingId || ($binding->payload['release']['id'] ?? null) !== $release
                || !is_int($planned['member_id'] ?? null)) throw new CloudException('managed_dns_scope_changed');
            $snapshot = $this->registry->snapshot($service, $revision);
            if (!hash_equals($confirmedContext, $this->registry->fingerprint($snapshot))) throw new CloudException('operator_scope_changed');
            $grant = app(MachineFailoverHandover::class)->openManaged($binding, $snapshot,
                $admin, $planned['member_id'], $request, $review);
            return MachineFailoverOperatorPermit::start($grant->id, $service, $revision, $release, $admin, [],
                fn () => $this->persistStart($service, $revision, [], $release, $request, $admin, null, $grant->id, $planned),
                $planned['member_id']);
        }));
        return $this->enroll($result, true);
    }

    public function startAutomatic(int $service, int $generation, int $planId): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $result = $this->registry->locked(fn () => DB::transaction(function () use ($service, $generation, $planId) {
            $row = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $service)->lockForUpdate()->first();
            if (!$row || !$row->enabled || (int) $row->generation !== $generation) throw new CloudException('automatic_disabled');
            $admin = (int) $row->admin_id; $revision = (int) $row->service_revision;
            $this->registry->actor($admin);
            $snapshot = $this->registry->snapshot($service, $revision);
            if (!hash_equals($row->context_hash, $this->registry->fingerprint($snapshot))) throw new CloudException('config_changed');
            $plan = Plan::query()->findOrFail($planId);
            $member = collect($snapshot['members'])->firstWhere('policy_id', $plan->policy_id);
            if (!$member || $plan->status !== 'blocked' || $member['policy_revision'] !== $plan->policy_revision
                || !app(MachineFailoverServiceAuto::class)->freshEpisode($plan, $row, $member['policy']['failure_threshold']))
                throw new CloudException('replacement_evidence_changed');
            $episode = $plan->evidence['episode_key'] ?? null;
            if (!is_string($episode) || $this->claimsEpisode($episode)) throw new CloudException('replacement_episode_used');
            $request = substr($this->hash(['service_auto', $service, $generation, $episode]), 0, 32);
            $managed = app(MachineFailoverManagedDns::class)->find($service);
            if ($managed?->id !== $row->binding_id) throw new CloudException('managed_dns_scope_changed');
            if ($managed) {
                $grant = app(MachineFailoverHandover::class)->openManaged($managed, $snapshot, $admin, $member['id'], $request, null, $generation);
                $release = $grant->release['id'];
            } else {
                [$grant, $release] = app(MachineFailoverOperator::class)->grant($service, $revision, $admin, $row->context_hash);
            }
            $grant->fill(['stop_receipt' => $grant->stop_receipt + ['automatic_generation' => $generation]])->save();
            return MachineFailoverOperatorPermit::start($grant->id, $service, $revision, $release, $admin, [$planId],
                fn () => $this->persistStart($service, $revision, [$planId], $release, $request, $admin, null, $grant->id, null),
                automaticGeneration: $generation);
        }));
        return $this->enroll($result, true);
    }

    private function persistStart(int $service, int $revision, array $planIds, int $releaseId, string $request, int $admin,
        ?array $admission, ?string $handoverGrantId, ?array $planned): array
    {
        $this->gate->assertAllowed('start'); $this->registry->actor($admin);
        $operator = MachineFailoverOperatorPermit::current();
        $selected = $planned['member_id'] ?? null;
        if (($planned !== null && (!$operator || !is_int($selected) || $planIds || $handoverGrantId === null))
            || ($operator && (!$operator->allowsStart($handoverGrantId, $planIds, $selected) || $admission !== null)))
            throw new CloudException('operator_scope_changed');
        if ($handoverGrantId !== null && ($admission !== null || !$operator && config('machine_failover.runner_enabled') !== true
            || !app(MachineFailoverRunner::class)->available())) throw new CloudException('handover_scope_invalid');
        if (!$this->available()) throw new CloudException('migration_required');
        if (!preg_match('/^[a-f0-9]{32}$/D', $request) || !array_is_list($planIds) || (!$planIds && $planned === null) || count($planIds) > 10
            || count(array_unique($planIds, SORT_REGULAR)) !== count($planIds)) throw new CloudException('invalid_native_intent');
        foreach ($planIds as $id) if (!is_int($id) || $id < 1) throw new CloudException('invalid_native_intent');
        sort($planIds);
        return DB::transaction(function () use ($service, $revision, $planIds, $releaseId, $request, $admin, $admission, $handoverGrantId, $operator, $planned) {
            $this->gate->assertAllowed('start'); $this->registry->actor($admin);
            $snapshot = $this->registry->snapshot($service, $revision);
            foreach ($snapshot['members'] as $member) {
                if (($planned === null || $member['id'] === $planned['member_id']) && MachineFailoverExistingSource::isDraftSlot($member['policy']['slot'])) {
                    throw new CloudException('existing_source_draft_only');
                }
            }
            $release = $this->release($releaseId);
            $key = $this->hash([$admin, $request]);
            $old = Execution::query()->where('request_key', $key)->first();
            $workflow = $old ? MachineFailoverWorkflow::forRun($old) : MachineFailoverWorkflow::configured();
            $intentData = [$service, $revision, $planIds, $release];
            if ($workflow === MachineFailoverWorkflow::READINESS) $intentData[] = ['workflow' => $workflow];
            if ($admission !== null) $intentData[] = $admission;
            if ($handoverGrantId !== null) $intentData[] = ['handover_grant_id' => $handoverGrantId];
            if ($operator) $intentData[] = ['launch_mode' => MachineFailoverOperatorPermit::MODE];
            if ($planned !== null) $intentData[] = ['planned' => $planned];
            $intent = $admission === null ? $this->hash($intentData) : hash('sha256', MachineIntentJson::encode($intentData));
            if ($old) {
                if (!hash_equals($old->intent_hash, $intent)) throw new CloudException('request_conflict');
                if ($admission !== null) app(MachineFailoverAdmission::class)->assertRun($old);
                if ($handoverGrantId !== null) {
                    // Keep the runtime-first lock order used by DNS completion and the dispatcher.
                    Runtime::query()->whereKey($old->id)->lockForUpdate()->first();
                    app(MachineFailoverHandover::class)->assertNewWork($old->id);
                }
                return $this->report($old->id, $admin);
            }
            $handoverExpiry = $handoverGrantId === null ? null
                : app(MachineFailoverHandover::class)->assertStart($handoverGrantId, $service, $revision, $releaseId, $admin);
            if (Schema::hasColumn('v2_machine_failover_member','auto_task_id')) {
                \App\Models\MachineFailoverService::query()->whereKey($service)->lockForUpdate()->firstOrFail();
                if (\App\Models\MachineFailoverMember::query()->where('service_id',$service)->whereNotNull('auto_task_id')->lockForUpdate()->first())
                    throw new CloudException('run_active');
            }
            if (Execution::query()->where('service_id', $service)->where('status', 'running')->exists()) throw new CloudException('run_active');
            $sources = [];
            if (!empty($snapshot['dns_sets'])) {
                $sources = app(MachineNativeDnsAdmission::class)->pinSources($snapshot);
                if (\App\Models\MachineFailoverDnsRun::query()->where('service_id', $service)->where('status', 'running')->exists()) throw new CloudException('dns_set_busy');
            }
            if ($planned !== null) $planIds = [app(MachineFailoverPlannedReplacement::class)->issue($snapshot, $planned, $handoverGrantId)->id];
            $rows = []; $seen = [];
            foreach ($planIds as $id) {
                $plan = Plan::query()->findOrFail($id);
                $match = array_values(array_filter($snapshot['members'], fn ($row) => $row['policy_id'] === $plan->policy_id));
                if (count($match) !== 1 || !in_array($match[0]['provider'], MachineProvisionProviders::SUPPORTED, true)) throw new CloudException('native_provider_unsupported');
                if (isset($seen[$match[0]['id']])) throw new CloudException('duplicate_member');
                $seen[$match[0]['id']] = true;
                $policy = Policy::query()->findOrFail($plan->policy_id);
                if ($workflow === MachineFailoverWorkflow::READINESS) app(MachineInstanceAcceptance::class)->gate($policy->id, 'allow_readiness');
                $input = $this->input($policy, app(MachineFailoverCredentials::class)->context($policy));
                $source = app(MachineReplacementService::class)->validate($id, $input, null, null, $sources ? $snapshot : null);
                $active = MachineOwnedInstance::query()->where('active_policy_id', $policy->id)->firstOrFail();
                if ($sources) {
                    app(MachineNativeDnsAdmission::class)->families($snapshot, $match[0]['id']);
                    $dnsPayload = ['dns_source' => $sources[$match[0]['id']]];
                } else {
                    $dns = MachineOwnedDns::query()->where('policy_id', $policy->id)->first();
                    if (!$dns || $dns->status !== 'live' || !$dns->record_id || $dns->active_instance_id !== $active->id || $dns->ip !== $active->ip
                        || $dns->credential_id !== $policy->dns_credential_id || $dns->credential_revision !== $policy->dns_credential_revision
                        || $dns->hostname !== $policy->dns_hostname) throw new CloudException('dns_ownership_changed');
                    $dnsPayload = ['dns' => $dns->only(['id', 'revision', 'zone', 'record_id', 'marker', 'ip', 'active_instance_id'])];
                }
                if (Member::query()->where('episode_key', $source['episode_key'])->exists()) throw new CloudException('replacement_episode_used');
                $agentOnly = MachineFailoverAgentOnly::eligible($policy, $snapshot, $workflow);
                $retry = $planned === null || ($operator && $agentOnly) ? app(MachineCandidateRetry::class)->pin($policy, $workflow) : null;
                $rows[] = ['member_id' => $match[0]['id'], 'policy_id' => $policy->id, 'policy_revision' => $policy->revision, 'plan_id' => $id,
                    'episode_key' => $source['episode_key'], 'payload' => ['source' => $source, 'priority' => $match[0]['priority'],
                        'source_instance_id' => $active->id] + $dnsPayload
                        + ($agentOnly ? ['agent_only' => true] : [])
                        + ($planned !== null ? ['planned' => true] : [])
                        + ($retry === null ? [] : ['candidate_retry' => $retry])];
            }
            if ($admission !== null) app(MachineFailoverAdmission::class)->assertStart($admission, $snapshot, $release, array_column($rows, 'episode_key', 'plan_id'));
            $run = Execution::query()->create(['id' => (string) Str::uuid(), 'service_id' => $service, 'service_revision' => $revision,
                'admin_id' => $admin, 'request_key' => $key, 'intent_hash' => $intent, 'context_hash' => $this->registry->fingerprint($snapshot),
                'payload' => ['snapshot' => $snapshot, 'release' => $release]
                    + ($workflow === MachineFailoverWorkflow::READINESS ? ['workflow' => $workflow] : []) + ($sources ? ['dns_sources' => $sources] : [])
                    + ($admission === null ? [] : ['admission' => $admission])
                    + ($operator ? ['launch_mode' => MachineFailoverOperatorPermit::MODE] : [])
                    + ($operator?->automaticGeneration !== null ? ['automatic_generation' => $operator->automaticGeneration] : [])
                    + ($handoverGrantId === null ? [] : ['handover_grant_id' => $handoverGrantId]),
                'deadline_at' => min(time() + 1200, $handoverExpiry ?? PHP_INT_MAX)]);
            foreach ($rows as $row) Member::query()->create($row + ['execution_id' => $run->id]);
            if ($handoverGrantId !== null) app(MachineFailoverHandover::class)->bindExecution($handoverGrantId, $run->id);
            if ($operator) Runtime::query()->firstOrCreate(['execution_id' => $run->id]);
            return $this->report($run->id, $admin);
        });
    }

    private function enroll(array $result, bool $operator): array
    {
        app(\App\Services\ServerMachine\MachineOperationNotifier::class)->failoverRun($result['id']);
        app(MachineFailoverRunner::class)->enroll($result['id'], operator: $operator);
        return $result;
    }

    public function advance(string $id, int $admin, bool $singleMember = false): array
    {
        $this->gate->assertAllowed('advance'); $this->registry->actor($admin);
        $run = Execution::query()->findOrFail($id);
        if ($run->admin_id !== $admin) throw new CloudException('permission_revoked');
        if ($run->status !== 'running') return $this->report($id, $admin);
        $runner = app(MachineFailoverRunner::class); $runner->guard($id);
        $members = Member::query()->where('execution_id', $id)->get();
        // Turning off admission must not strand an already committed run waiting for source evidence.
        if (isset($run->payload['automatic_generation'])) {
            foreach ($members as $member) app(MachineFailoverObserver::class)->observeRegistered($member->policy_id);
        }
        $members = $singleMember ? $runner->order($id, $members) : $members->sortBy(fn ($row) => [$row->payload['priority'], $row->id]);
        foreach ($members as $row) {
            if (in_array($row->phase, self::FINISHED, true)) continue;
            Cache::lock('machine-native:member:' . $row->id, 300)->block(2, function () use ($row, $run) {
                $current = $row->fresh();
                if (in_array($current->phase, self::FINISHED, true)) return;
                try { $this->step($current, $run->fresh()); }
                catch (\Illuminate\Contracts\Cache\LockTimeoutException) { return; }
                catch (CloudException|DnsException $error) {
                    $reason = $error->getMessage();
                    if (in_array($reason, ['native_lease_lost', 'native_stop_requested', 'runner_disabled'], true)) throw $error;
                    if (in_array($reason, ['parallel_budget', 'account_reserved', 'dns_set_busy'], true)) return;
                    if ($reason === 'replacement_evidence_pending') return;
                    if (($run->payload['workflow'] ?? null) === MachineFailoverWorkflow::READINESS
                        && in_array($reason, ['reports_not_ready', 'ipv4_not_verified', 'candidate_probe_pending'], true)) {
                        $this->phase($row, $reason === 'reports_not_ready' ? 'waiting_reports' : 'checking_ipv4', $reason); return;
                    }
                    if ($error instanceof CloudException && $error->replacementDiagnostic() !== null) {
                        try {
                            $current = $row->fresh(); $payload = $current->payload;
                            $payload['replacement_diagnostic'] ??= $error->replacementDiagnostic();
                            $current->fill(['payload' => $payload])->save();
                        } catch (\Throwable) { /* Preserve the original failure even if diagnostics cannot be stored. */ }
                    }
                    $attempt = $row->fresh()->attempt_id ? Attempt::query()->find($row->fresh()->attempt_id) : null;
                    $task = $attempt?->task_id ? Task::query()->find($attempt->task_id) : null;
                    $partial = $attempt && !empty($attempt->payload['dns_set_runs'])
                        ? DB::transaction(fn () => app(MachineNativeDnsAdmission::class)->stopForAttempt($attempt)) : false;
                    if ($reason === 'source_recovered') {
                        if ($attempt?->status === 'cleaned' && $task) {
                            app(MachineCandidateRetry::class)->confirmed($attempt, $task);
                            $this->phase($row, 'cancelled', $reason); return;
                        }
                        if ($task && !$task->dispatched_at) { app(MachineProvisionService::class)->cancel($task->id, $run->admin_id); $task->refresh(); }
                        if ($attempt) $this->attemptStatus($attempt, $task?->dispatched_at ? 'retained' : 'cancelled');
                        $this->phase($row, $partial ? 'needs_review' : ($task?->dispatched_at ? 'retained' : 'cancelled'), $reason);
                    } else $this->phase($row, 'needs_review', preg_match('/^[a-z_]{1,60}$/D', $reason) ? $reason : 'internal_failure');
                } catch (\Throwable) { $this->phase($row, 'needs_review', 'internal_failure'); }
            });
            if ($singleMember) { $runner->cursor($id, $row->id); break; }
        }
        DB::transaction(function () use ($runner, $id, $run) {
            $runner->guard($id);
            $phases = Member::query()->where('execution_id', $id)->pluck('phase')->all();
            if (!array_diff($phases, self::FINISHED)) $run->fill(['status' => in_array('needs_review', $phases, true) ? 'needs_review'
                : (count(array_unique($phases)) === 1 ? $phases[0] : 'stopped')])->save();
        });
        app(\App\Services\ServerMachine\MachineOperationNotifier::class)->failoverRun($id);
        return $this->report($id, $admin);
    }

    private function step(Member $member, Execution $run): void
    {
        $this->context($run); $policy = Policy::query()->findOrFail($member->policy_id);
        $attempt = $member->attempt_id ? Attempt::query()->findOrFail($member->attempt_id) : $this->reserve($member, $run, $policy);
        if ($attempt->status === 'rejected') {
            $attempt = $this->reserve($member->fresh(), $run, $policy, $attempt);
        }
        $closeout = MachineCandidateRetry::closeoutKey($run, $member);
        if ($attempt->status === 'cleaned') {
            if ($closeout !== null) {
                $this->finishCleanup($attempt, $member, $closeout);
                return;
            }
            $retry = app(MachineCandidateRetry::class); $retry->assertEnabled($member);
            if (!$retry->ready($attempt, Task::query()->findOrFail($attempt->task_id))) {
                $this->phase($member, 'candidate_retry_cooldown', 'candidate_ipv4_unreachable'); return;
            }
            $attempt = $this->reserve($member->fresh(), $run, $policy, $attempt);
        }
        $this->assertAttempt($attempt);
        $provision = app(MachineProvisionService::class);
        if (!$attempt->task_id) $provision->queueCoordinated($attempt->payload['plan'], $attempt->request_id, $run->admin_id, $attempt->id);
        $attempt->refresh(); $task = Task::query()->findOrFail($attempt->task_id);
        $this->assertTask($task);
        $retry = app(MachineCandidateRetry::class);
        if ($retry->pending($attempt)) {
            $phase = $retry->advance($attempt, $task, $member, $run, $policy);
            if ($phase === 'candidate_retry_cooldown' && $closeout !== null) {
                $this->finishCleanup($attempt, $member, $closeout);
                return;
            }
            $this->phase($member, $phase, 'candidate_ipv4_unreachable'); return;
        }
        if (!in_array($task->status, Task::TERMINAL, true)) {
            if ($task->dispatched_at && $task->external_id && $task->provider_created_at) $provision->readback($task->id);
            else $provision->process($task->id);
        }
        $task->refresh();
        app(MachineFailoverRunner::class)->guard($run->id);
        if (!in_array($task->status, Task::TERMINAL, true)
            && ($phase = $retry->advance($attempt->fresh(), $task, $member, $run, $policy)) !== null) {
            $this->phase($member, $phase, 'candidate_ipv4_unreachable'); return;
        }
        if ($task->status === 'failed' && $this->definitelyRejected($task)) {
            $this->attemptStatus($attempt, 'rejected');
            $planned = $member->payload['planned'] ?? false;
            $auto = isset($run->payload['automatic_generation']);
            if ($auto) {
                $again = MachineFailoverOperatorPermit::current()?->automaticCandidate($task) && MachineManualCredentialRetry::proven($task)
                    && $this->nextCredential($member,$policy,$task,false)['action'] === 'rotate';
            } else {
                $again = !$planned || ($this->plannedRotation($run,$member) && MachineManualCredentialRetry::proven($task)
                    && $attempt->ordinal < $this->plannedAttemptLimit($run,$member) && $this->nextCredential($member,$policy,$task,true)['action'] === 'rotate');
            }
            $this->phase($member, $again ? 'retry_ready' : 'needs_review', $task->reason);
            return;
        }
        if (in_array($task->status, ['failed', 'cancelled', 'needs_review'], true)) {
            $this->attemptStatus($attempt, $task->status);
            $this->phase($member, $task->status === 'cancelled' ? 'cancelled' : 'needs_review', $task->reason); return;
        }
        if (!in_array($task->status, ['awaiting_acceptance', 'accepted'], true)) {
            $this->attemptStatus($attempt, $task->dispatched_at ? 'dispatched' : 'bound');
            $phase = match ($task->status) {
                'outcome_unknown' => 'reconciling_create', 'waiting_initialization' => 'waiting_initialization',
                'waiting_agent', 'waiting_node_reports' => 'waiting_reports', 'waiting_ipv4_probe' => 'checking_ipv4', default => 'creating',
            };
            $this->phase($member, $phase, $task->reason); return;
        }
        $payload = $attempt->payload;
        $transition = isset($payload['transition_id']) ? MachineDnsTransition::query()->findOrFail($payload['transition_id']) : null;
        $sets = isset($member->payload['dns_source']);
        if ($sets) foreach ($payload['dns_set_runs'] ?? [] as $id) {
            $child = \App\Models\MachineFailoverDnsRun::query()->findOrFail($id);
            if ($child->status === 'completed') continue;
            $runtime = \App\Models\MachineDnsSetRuntime::query()->findOrFail($id);
            if ($child->status === 'running' && $runtime->next_check_at > time()) {
                $this->phase($member, 'reconciling_dns', 'original_intent_only'); return;
            }
            break;
        }
        if (!$transition?->dispatched_at && (!$sets || empty($payload['dns_set_runs']))) $this->source($member, $policy);
        if ($transition && $transition->state !== 'verified') {
            if (!$transition->dispatched_at && $transition->deadline_at <= time()) throw new CloudException('dns_intent_expired');
            if ($transition->next_check_at > time()) {
                $this->phase($member, $transition->dispatched_at ? 'reconciling_dns' : 'awaiting_dns', $transition->reason); return;
            }
            if ($transition->dispatched_at && $transition->state === 'needs_review' && !$transition->next_check_at && $transition->reason)
                throw new CloudException($transition->reason);
        }
        $acceptance = app(MachineInstanceAcceptance::class);
        $instance = MachineOwnedInstance::query()->where('task_id', $task->id)->first();
        if (!$instance) {
            $ip = $this->candidateIp($task);
            $row = $acceptance->enroll($policy->id, $policy->revision, $task->id, $run->payload['release']['id'], $ip, $run->admin_id);
            $instance = MachineOwnedInstance::query()->findOrFail($row['id']);
        }
        $this->identity($attempt, $task, $instance);
        if ($sets) app(MachineNativeDnsAdmission::class)->assertTurn($attempt->fresh());
        if ($transition?->state === 'verified') {
            $this->receipt($attempt, 'dns', $task->fresh(), $instance->fresh(), $transition);
            $this->attemptStatus($attempt, 'completed'); $this->phase($member, 'completed'); return;
        }
        $basic = MachineFailoverWorkflow::forRun($run) === MachineFailoverWorkflow::READINESS;
        if ($basic) {
            app(MachineInstanceReadiness::class)->prepare($instance, $policy, $run->admin_id);
            $instance->refresh();
        } elseif (!$instance->verification || $instance->verified_until <= time()) {
            if (isset($payload['verification_started_at'])) throw new CloudException('verification_requires_review');
            $this->checkpoint($attempt, 'verification_started_at', time());
            $acceptance->verify($instance->id, $policy->revision, $instance->revision, $run->admin_id);
            $instance->refresh();
            if (!$instance->verification || $instance->verified_until <= time()) throw new CloudException('forwarding_not_verified');
        }
        $acceptance->requireDnsReady($instance, $policy, $run->admin_id);
        if ($basic) $this->receipt($attempt, 'readiness', $task->fresh(), $instance);
        if ($sets) {
            $this->recordSets($member, $attempt->fresh(), $instance, $run); return;
        }
        if (!$basic) $this->receipt($attempt, 'forwarding', $task->fresh(), $instance);
        $this->assertDns($task, $transition?->dispatched_at !== null);
        if (!$transition) {
            $dns = $member->payload['dns'];
            $result = app(MachineOwnedDnsService::class)->prepare($instance->id, $policy->revision, $instance->revision, $dns['zone'],
                substr($this->hash([$attempt->id, 'dns']), 0, 32), null, $run->admin_id);
            $this->checkpoint($attempt, 'transition_id', $result['id']);
            $this->phase($member, 'awaiting_dns'); return;
        }
        app(MachineOwnedDnsService::class)->execute($transition->id, $run->admin_id);
        $transition->refresh();
        if ($transition->state === 'verified') {
            $this->receipt($attempt, 'dns', $task->fresh(), $instance->fresh(), $transition);
            $this->attemptStatus($attempt, 'completed'); $this->phase($member, 'completed');
        } elseif ($transition->state === 'needs_review' && !$transition->next_check_at) {
            $this->phase($member, 'needs_review', $transition->reason);
        } else $this->phase($member, $transition->dispatched_at ? 'reconciling_dns' : 'awaiting_dns', $transition->reason ?: 'original_intent_only');
    }

    private function recordSets(Member $member, Attempt $attempt, MachineOwnedInstance $instance, Execution $run): void
    {
        $admission = app(MachineNativeDnsAdmission::class);
        if (empty($attempt->payload['dns_set_runs'])) {
            app(MachineNativeAddressProofs::class)->ensure($attempt, $instance);
            $admission->prepare($attempt->fresh(), $instance); $this->phase($member, 'awaiting_dns'); return;
        }
        foreach ($admission->prepare($attempt, $instance) as $id) {
            $dns = \App\Models\MachineFailoverDnsRun::query()->findOrFail($id);
            if ($dns->status === 'completed') continue;
            if ($dns->status !== 'running') throw new CloudException($dns->reason ?: 'native_dns_receipt_required');
            app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetExecution::class)->tick($id, $run->admin_id);
            $dns->refresh();
            if (!in_array($dns->status, ['running', 'completed'], true)) throw new CloudException($dns->reason ?: 'native_dns_receipt_required');
            $this->phase($member, 'reconciling_dns', 'original_intent_only'); return;
        }
        $admission->complete($attempt->fresh(), $instance);
    }

    private function reserve(Member $member, Execution $run, Policy $policy, ?Attempt $previous = null): Attempt
    {
        $provider = app(MachineFailoverCredentials::class)->provider($policy);
        return Cache::lock('machine-cloud:quota:' . $provider, 120)->block(2,
            fn () => $this->registry->locked(fn () => DB::transaction(function () use ($member, $run, $policy, $previous) {
            $this->context($run->fresh()); $member = $member->fresh();
            if (isset($run->payload['automatic_generation'])) app(MachineCandidateRetry::class)->assertCleanupClear($run->service_id);
            if (MachineFailoverWorkflow::forRun($run) === MachineFailoverWorkflow::READINESS)
                app(MachineInstanceAcceptance::class)->gate($policy->id, 'allow_readiness');
            if ($member->attempt_id !== $previous?->id) {
                if ($previous === null && $member->attempt_id) return Attempt::query()->findOrFail($member->attempt_id);
                throw new CloudException('native_lineage_changed');
            }
            $planned = $member->payload['planned'] ?? false;
            if ($previous && $planned && ($previous->status !== 'rejected' || !$this->plannedRotation($run,$member)))
                throw new CloudException('original_intent_only');
            $this->source($member, $policy);
            $credentials = app(MachineFailoverCredentials::class);
            $rotation = null; $replacement = null;
            if ($previous?->status === 'cleaned') {
                $retry = app(MachineCandidateRetry::class); $retry->assertEnabled($member);
                $task = Task::query()->findOrFail($previous->task_id);
                if (!$retry->ready($previous, $task)) throw new CloudException('replacement_cooldown');
                $proof = $retry->confirmed($previous, $task);
                $this->assertDns($task, false);
                $choice = $credentials->context($policy, $task);
                $replacement = ['from_attempt_id' => $previous->id, 'cleanup_seal' => $proof['seal']];
            } elseif ($previous) {
                $task = Task::query()->findOrFail($previous->task_id);
                $automatic = isset($run->payload['automatic_generation']);
                if ($automatic) $this->requireAutomaticRetry($run,$task);
                elseif (!$planned) { $this->gate->assertAllowed('rotate'); $this->rotationGate($policy->id); }
                if (!$this->bindingCurrent($previous,$task) || !$this->definitelyRejected($task)
                    || ($planned && !MachineManualCredentialRetry::proven($task))) throw new CloudException('original_intent_only');
                $credentials->assertPlan($task->payload['plan']);
                $decision = $this->nextCredential($member,$policy,$task,$planned);
                if ($decision['action'] !== 'rotate' || !$decision['next_account_id']) throw new CloudException('credential_group_exhausted');
                $choice = $credentials->context($policy, $task);
                $choice['account_id'] = $decision['next_account_id']; $choice['credential_pool']['account_revision'] = $decision['next_account_revision'];
                $rotation = ['from_attempt_id' => $previous->id, 'from_account_id' => $task->account_id,
                    'failure_kind' => $task->evidence['credential_failure']['kind'], 'reason' => $decision['reason'],
                    'failure_sha256' => hash('sha256', MachineIntentJson::encode($task->evidence['credential_failure']))];
            } else $choice = $credentials->context($policy);
            $plan = $this->input($policy, $choice); $account = $credentials->assertPlan($plan);
            app(MachineCloudCredentialHealth::class)->assertEligible($account, $plan);
            $service = $run->payload['snapshot']['service'];
            $members = Member::query()->whereIn('execution_id', Execution::query()->where('service_id', $run->service_id)->select('id'))->pluck('id');
            $currentMembers = Member::query()->where('execution_id', $run->id)->pluck('id');
            $charged = Attempt::query()->whereIn('execution_member_id', $currentMembers);
            $auto = isset($run->payload['automatic_generation']);
            if ($auto) {
                // Keep every credential attempt in the journal, but charge only possible or confirmed machines.
                $absent = app(MachineProvisionLimits::class)->absentInEpisode($policy);
                $charged->where(fn ($q) => $q->where('status','!=','rejected')->orWhereNull('task_id')->orWhereNotIn('task_id',$absent));
            }
            if ((clone $charged)->count() >= ($auto ? 1 : $service['attempt_limit'])) throw new CloudException('attempt_budget');
            $memberConfig = collect($run->payload['snapshot']['members'])->firstWhere('policy_id', $member->policy_id);
            if ($charged->where('execution_member_id', $member->id)->count() >= ($memberConfig['attempt_limit'] ?? $service['attempt_limit']))
                throw new CloudException('member_attempt_limit');
            $active = Attempt::query()->whereNotIn('status', ['rejected', 'failed', 'cancelled', 'completed', 'retained', 'released', 'cleaned'])->get();
            if ($active->whereIn('execution_member_id', $members->all())->count() >= $service['max_parallel']) throw new CloudException('parallel_budget');
            $ids = app(MachineCloudCredentialHealth::class)->sameAccountIds($account);
            $capacity = app(MachineProvisionLimits::class);
            if ($active->whereIn('account_id', $ids)->count() >= $capacity->settings($account)['max_parallel']) throw new CloudException('account_reserved');
            $capacity->assertAvailable($account);
            $attempt = Attempt::query()->create(['id' => (string) Str::uuid(), 'execution_member_id' => $member->id,
                'ordinal' => Attempt::query()->where('execution_member_id', $member->id)->count() + 1, 'request_id' => bin2hex(random_bytes(16)),
                'account_id' => $account->id, 'account_revision' => $account->revision, 'reserved_cents' => 0,
                'payload' => ['plan' => $plan, 'previous_attempt_id' => $previous?->id] + ($rotation === null ? [] : ['rotation' => $rotation])
                    + ($replacement === null ? [] : ['candidate_replacement' => $replacement])]);
            $member->fill(['attempt_id' => $attempt->id, 'phase' => 'creating', 'reason' => null])->save();
            return $attempt;
        })));
    }

    public function assertAttempt(Attempt $attempt, ?Task $task = null, bool $requireLease = true): void
    {
        $this->gate->assertAllowed('native_task');
        if (\Illuminate\Support\Facades\Schema::hasTable('v2_machine_failover_budget_release')
            && \App\Models\MachineFailoverBudgetRelease::query()->where('attempt_id', $attempt->id)->exists()) throw new CloudException('budget_released');
        if (app(MachineFailoverReview::class)->available() && \App\Models\MachineFailoverReviewAction::query()
            ->where('attempt_id', $attempt->id)->whereIn('operation', ['claim', 'close'])->exists()) throw new CloudException('review_hold');
        $current = Attempt::query()->find($attempt->id);
        if (!$current || !MachineIntentJson::same($current->only(['task_id', 'account_id', 'account_revision', 'payload']), $attempt->only(['task_id', 'account_id', 'account_revision', 'payload']))) throw new CloudException('native_lineage_changed');
        if ($task === null && $attempt->task_id) $task = Task::query()->findOrFail($attempt->task_id);
        $member = Member::query()->findOrFail($attempt->execution_member_id); $run = Execution::query()->findOrFail($member->execution_id);
        $this->context($run, $requireLease);
        if ($member->attempt_id !== $attempt->id || in_array($member->phase, self::FINISHED, true)) throw new CloudException('native_lineage_changed');
        $policy = Policy::query()->findOrFail($member->policy_id); $plan = ProvisionPlan::normalize($attempt->payload['plan']);
        if ($attempt->ordinal > 1) {
            if (isset($attempt->payload['candidate_replacement'])) {
                app(MachineCandidateRetry::class)->proof($attempt);
                if (!$task?->dispatched_at) app(MachineCandidateRetry::class)->assertEnabled($member);
            } else {
                $this->rotationProof($attempt,isset($run->payload['automatic_generation']));
                if (!$task?->dispatched_at) {
                    if ($member->payload['planned'] ?? false) {
                        if (!$this->plannedRotation($run,$member)) throw new CloudException('operator_scope_changed');
                    } elseif (isset($run->payload['automatic_generation'])) {
                        $this->requireAutomaticRetry($run,Task::query()->findOrFail(Attempt::query()->findOrFail($attempt->payload['previous_attempt_id'])->task_id));
                    } else $this->rotationGate($policy->id);
                }
            }
        }
        $credential = app(MachineFailoverCredentials::class); $account = $credential->assertPlan($plan);
        if ($account->id !== $attempt->account_id || $account->revision !== $attempt->account_revision || $account->provider !== ($plan['provider'] ?? 'linode')
            || !MachineIntentJson::same($plan, $this->input($policy, array_intersect_key($plan, array_flip(['account_id', 'provider', 'credential_pool']))))) throw new CloudException('native_lineage_changed');
        if ($task && ($task->admin_id !== $run->admin_id || !$this->bindingCurrent($attempt, $task))) throw new CloudException('native_lineage_changed');
        if (!$task?->dispatched_at) {
            if (($member->payload['agent_only'] ?? false)
                && !MachineFailoverAgentOnly::eligible($policy, $run->payload['snapshot'], MachineFailoverWorkflow::forRun($run)))
                throw new CloudException('agent_only_scope_changed');
            if (MachineFailoverWorkflow::forRun($run) === MachineFailoverWorkflow::READINESS)
                app(MachineInstanceAcceptance::class)->gate($policy->id, 'allow_readiness');
            $this->source($member, $policy);
        }
    }

    private function requireAutomaticRetry(Execution $run, Task $previous): void
    {
        if (MachineFailoverOperatorPermit::current()?->automaticCandidate($previous) !== true || !MachineManualCredentialRetry::proven($previous))
            throw new CloudException('original_intent_only');
        $switch = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id',$run->service_id)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first(['enabled','generation','service_revision']);
        if (!$switch || !$switch->enabled || (int)$switch->generation !== $run->payload['automatic_generation']
            || (int)$switch->service_revision !== $run->service_revision)
            throw new CloudException('automatic_disabled');
    }

    private function rotationGate(int $policy): void
    {
        if (config('machine_failover.allow_rotation') !== true || !in_array($policy, config('machine_failover.allowed_rotation_policy_ids', []), true))
            throw new CloudException('rotation_disabled');
    }

    private function plannedAttemptLimit(Execution $run, Member $member): int
    {
        $snapshot = $run->payload['snapshot'];
        $entry = collect($snapshot['members'])->firstWhere('id',$member->member_id);
        return min($snapshot['service']['attempt_limit'],$entry['attempt_limit'] ?? $snapshot['service']['attempt_limit']);
    }

    private function plannedRotation(Execution $run, Member $member): bool
    {
        $permit = MachineFailoverOperatorPermit::current();
        return $permit && $permit->automaticGeneration === null && MachineFailoverOperatorPermit::matches($run)
            && ($member->payload['planned'] ?? false) === true
            && $permit->allowsPlannedPlan(Plan::query()->findOrFail($member->plan_id));
    }

    private function nextCredential(Member $member, Policy $policy, Task $task, bool $planned): array
    {
        $tried = Attempt::query()->where('execution_member_id',$member->id)->orderBy('ordinal')->pluck('account_id')->all();
        return app(MachineFailoverCredentials::class)->rotationPlan($policy,$task,$task->evidence['credential_failure'],$tried,$planned);
    }

    private function rotationProof(Attempt $attempt, bool $automatic): void
    {
        $proof = $attempt->payload['rotation'] ?? []; $previous = Attempt::query()->find($attempt->payload['previous_attempt_id'] ?? '');
        $task = $previous?->task_id ? Task::query()->find($previous->task_id) : null;
        if (!$previous || !$task || $previous->execution_member_id !== $attempt->execution_member_id || $previous->ordinal + 1 !== $attempt->ordinal
            || $previous->status !== 'rejected' || !$this->bindingCurrent($previous, $task) || !$this->definitelyRejected($task)
            || (($automatic || MachineFailoverAgentOnly::plannedForTask($task)) && !MachineManualCredentialRetry::proven($task))
            || ($proof['from_attempt_id'] ?? null) !== $previous->id || ($proof['from_account_id'] ?? null) !== $previous->account_id
            || ($proof['failure_kind'] ?? null) !== ($task->evidence['credential_failure']['kind'] ?? null)
            || ($proof['reason'] ?? null) !== 'definite_rejection_next_credential'
            || !hash_equals($proof['failure_sha256'] ?? '', hash('sha256', MachineIntentJson::encode($task->evidence['credential_failure'] ?? []))))
            throw new CloudException('native_lineage_changed');
    }

    public function bind(Attempt $attempt, Task $task): void
    {
        $row = Attempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
        if ($row->task_id && $row->task_id !== $task->id) throw new CloudException('native_lineage_changed');
        $payload = $row->payload; $identity = $this->taskIdentity($task);
        if (isset($payload['task_identity']) && !hash_equals($payload['task_identity'], $identity)) throw new CloudException('native_lineage_changed');
        $payload['task_identity'] = $identity;
        $row->task_id = $task->id; $row->status = 'bound'; $row->payload = $payload; $row->save();
        $this->assertAttempt($row, $task);
    }

    public function assertTask(Task $task, bool $requireLease = true): void
    {
        $id = $task->payload['coordinated_attempt'] ?? null;
        if ($id === null) return;
        if (!is_string($id)) throw new CloudException('native_lineage_changed');
        $attempt = Attempt::query()->findOrFail($id); $this->assertAttempt($attempt, $task, $requireLease);
        if (!$task->dispatched_at) {
            if (isset($attempt->payload['candidate_replacement'])) $this->assertDns($task, false);
            $member = Member::query()->findOrFail($attempt->execution_member_id);
            $run = Execution::query()->findOrFail($member->execution_id);
            if (isset($run->payload['automatic_generation'])) app(MachineCandidateRetry::class)->assertCleanupClear($run->service_id);
            app(MachineReplacementService::class)->validate($member->plan_id, $task->payload['plan'], $task, $attempt);
        }
    }

    public function assertDns(Task $task, bool $reconcile): void
    {
        $id = $task->payload['coordinated_attempt'] ?? null;
        if ($id === null) return;
        $this->gate->assertAllowed($reconcile ? 'dns_readback' : 'dns_write');
        $attempt = Attempt::query()->findOrFail($id); $this->assertAttempt($attempt, $task);
        $member = Member::query()->findOrFail($attempt->execution_member_id); $policy = Policy::query()->findOrFail($member->policy_id);
        if (isset($member->payload['dns_source'])) {
            app(MachineNativeDnsAdmission::class)->sourceForMember($member);
            if (!$reconcile) $this->source($member, $policy);
            return;
        }
        if (!$reconcile) {
            $this->source($member, $policy); $expected = $member->payload['dns'];
            $dns = MachineOwnedDns::query()->find($expected['id']);
            if (!$dns || $dns->only(array_keys($expected)) !== $expected) throw new CloudException('dns_ownership_changed');
        }
    }

    public function assertDnsIntent(Task $task, string $zone, string $request, ?string $recovery): void
    {
        $id = $task->payload['coordinated_attempt'] ?? null;
        if ($id === null) return;
        $this->assertDns($task, false); $attempt = Attempt::query()->findOrFail($id);
        $member = Member::query()->findOrFail($attempt->execution_member_id);
        if (isset($member->payload['dns_source'])) throw new CloudException('native_receipt_mismatch');
        if ($recovery !== null || $zone !== $member->payload['dns']['zone'] || $request !== substr($this->hash([$id, 'dns']), 0, 32)) throw new CloudException('native_receipt_mismatch');
    }

    public function assertDnsTransition(Task $task, MachineDnsTransition $transition): void
    {
        $id = $task->payload['coordinated_attempt'] ?? null;
        if ($id === null) return;
        if (!$this->transitionCurrent(Attempt::query()->findOrFail($id), $task, $transition)) throw new CloudException('native_receipt_mismatch');
        $this->assertDns($task, $transition->dispatched_at !== null);
    }

    public function transitionCurrent(Attempt $attempt, Task $task, MachineDnsTransition $transition): bool
    {
        try {
            $member = Member::query()->findOrFail($attempt->execution_member_id); $run = Execution::query()->findOrFail($member->execution_id);
            if (isset($member->payload['dns_source'])) return false;
            $expected = $member->payload['dns']; $instance = MachineOwnedInstance::query()->where('task_id', $task->id)->firstOrFail();
            return $this->bindingCurrent($attempt, $task)
                && $transition->request_key === $this->dnsRequestKey($attempt, $run->admin_id)
                && $transition->admin_id === $run->admin_id && $transition->recovery_of === null && $transition->dns_id === $expected['id']
                && $transition->dns_revision === $expected['revision'] && $transition->from_instance_id === $member->payload['source_instance_id']
                && $transition->from_ip === $expected['ip'] && $transition->to_instance_id === $instance->id && $transition->to_ip === $instance->ip
                && $transition->policy_revision === $member->policy_revision
                && (!isset($attempt->payload['transition_id']) || $attempt->payload['transition_id'] === $transition->id);
        } catch (\Throwable) { return false; }
    }

    public function dnsRequestKey(Attempt $attempt, int $admin): string
    {
        return hash('sha256', $admin . ':' . substr($this->hash([$attempt->id, 'dns']), 0, 32));
    }

    public function definitelyRejected(Task $task): bool
    {
        $failure = $task->evidence['credential_failure'] ?? [];
        return $task->status === 'failed' && !$task->external_id && $task->bootstrap_state === null
            && ($task->payload['coordinated_attempt'] ?? null) !== null
            && in_array($task->evidence['credential_failure_operation'] ?? null, ['create', 'preflight'], true)
            && ($failure['outcome'] ?? null) === 'rejected' && ($failure['rotation_candidate'] ?? false) === true
            && ($failure['requires_review'] ?? true) === false;
    }

    public function bindingCurrent(Attempt $attempt, Task $task): bool
    {
        try {
            return $attempt->task_id === $task->id && $task->account_id === $attempt->account_id && $task->account_revision === $attempt->account_revision
                && ($task->payload['coordinated_attempt'] ?? null) === $attempt->id
                && MachineIntentJson::same(ProvisionPlan::normalize($task->payload['plan']), ProvisionPlan::normalize($attempt->payload['plan']))
                && hash_equals($attempt->payload['task_identity'] ?? '', $this->taskIdentity($task));
        } catch (\Throwable) { return false; }
    }

    public function mayFinishRejected(Task $task, CloudException $error): bool
    {
        if (!$error instanceof CloudRequestFailure || !isset($task->payload['coordinated_attempt']) || $task->external_id || $task->bootstrap_state !== null) return false;
        try { $this->assertAttempt(Attempt::query()->findOrFail($task->payload['coordinated_attempt']), $task); }
        catch (\Throwable) { return false; }
        return $error->decision['outcome'] === 'rejected' && $error->decision['rotation_candidate'] && !$error->decision['requires_review'];
    }

    private function finishCleanup(Attempt $attempt, Member $member, string $scope): void
    {
        $proof = app(MachineCandidateRetry::class)->confirmed($attempt->fresh(), Task::query()->findOrFail($attempt->task_id));
        if (($proof[$scope] ?? null) !== $member->policy_id) throw new CloudException('candidate_cleanup_unconfirmed');
        $this->phase($member, 'cancelled', 'candidate_ipv4_unreachable');
    }

    public function claimsEpisode(string $episode, ?Attempt $attempt = null): bool
    {
        if (!Schema::hasTable('v2_machine_failover_execution_member')) return false;
        return Member::query()->where('episode_key', $episode)->when($attempt, fn ($query) => $query->where('id', '!=', $attempt->execution_member_id))->exists();
    }

    private function context(Execution $run, bool $requireLease = true): void
    {
        MachineFailoverWorkflow::forRun($run);
        $operator = MachineFailoverOperatorPermit::current();
        if ($operator || MachineFailoverOperatorPermit::matches($run)) {
            if (!$operator) throw new CloudException('orchestration_disabled');
            $operator->requireRun($run, $requireLease);
        }
        $this->gate->assertAllowed('context'); app(MachineFailoverRunner::class)->guard($run->id, $requireLease); $this->registry->actor($run->admin_id);
        if ($run->status !== 'running' || $run->deadline_at <= time()) throw new CloudException('native_intent_expired');
        if (!hash_equals($run->context_hash, $this->registry->fingerprint($this->registry->snapshot($run->service_id, $run->service_revision)))) throw new CloudException('native_context_changed');
        if (!MachineIntentJson::same($this->release($run->payload['release']['id']), $run->payload['release'])) throw new CloudException('release_changed');
        if (array_key_exists('admission', $run->payload)) app(MachineFailoverAdmission::class)->assertRun($run);
    }

    private function source(Member $member, Policy $policy): void
    {
        if (($member->payload['planned'] ?? false) === true) {
            $run = Execution::query()->findOrFail($member->execution_id);
            $plan = Plan::query()->findOrFail($member->plan_id);
            if (!MachineFailoverOperatorPermit::matches($run) || ($plan->evidence['grant_id'] ?? null) !== ($run->payload['handover_grant_id'] ?? null)
                || ($plan->evidence['episode_key'] ?? null) !== $member->episode_key || $plan->policy_id !== $policy->id)
                throw new CloudException('operator_scope_changed');
            app(MachineFailoverPlannedReplacement::class)->validate($plan, $run->payload['snapshot']);
            return;
        }
        $summary = app(MachineFailoverObserver::class)->summary($policy, time()); $probe = $summary['probe']; $source = $member->payload['source'];
        $checks = ['installation_matches' => ($probe['installation_id'] ?? null) === $source['source_installation_id'],
            'context_matches' => ($probe['context_key'] ?? null) === $source['source_context_key'],
            'evidence_current' => $summary['evidence_current'], 'threshold_reached' => $summary['threshold_reached'],
            'probe_failed' => ($probe['state'] ?? null) === 'failed',
            'episode_matches' => (($summary['plan'] ?? $summary['pending_plan'] ?? null)['evidence']['episode_key'] ?? null) === $member->episode_key];
        if (!$checks['installation_matches'] || !$checks['context_matches']) throw CloudException::replacementEvidence('native_source', $checks);
        if (($probe['state'] ?? null) === 'healthy') throw new CloudException('source_recovered');
        if (in_array(false, $checks, true)) throw CloudException::replacementEvidence('native_source', $checks,
            ($summary['collection_pending'] ?? false) === true && $checks['episode_matches']);
    }

    private function input(Policy $policy, array $credential): array
    {
        return ProvisionPlan::normalize(($policy->provider !== 'linode' && $policy->create_ipv6 === false ? ['create_ipv6'=>false] : [])
            + $credential + ['machine_id' => $policy->machine_id, 'slot' => $policy->slot,
            'panel_origin' => app(ProvisionBootstrap::class)->configuredOrigin(), 'region' => $policy->region, 'size' => $policy->size,
            'image' => $policy->image, 'authorized_keys' => [], 'monthly_limit_usd' => $policy->monthly_limit_usd]);
    }

    private function release(int $id): array
    {
        $row = ServerMachineRelease::query()->find($id);
        if (!$row || $row->component !== 'kelinode-rs' || $row->status !== 'active' || $row->platform !== 'linux-x86_64'
            || !preg_match('/^[a-f0-9]{64}$/D', $row->binary_sha256 ?? '')
            || !preg_match('/^[a-f0-9]{64}$/D', $row->sha256 ?? '')) throw new CloudException('release_unavailable');
        return $row->only(['id', 'component', 'platform', 'version', 'sha256', 'binary_sha256']);
    }

    private function candidateIp(Task $task): string
    {
        $inventory = app(\App\Services\ServerMachine\MachineAddressInventory::class);
        $machine = \App\Models\ServerMachine::query()->findOrFail($task->machine_id);
        $rows = $inventory->snapshots([$machine])[$machine->id] ?? [];
        $probe = $inventory->probes($rows, time())[$task->installation_id] ?? [];
        foreach ($task->public_ips ?? [] as $ip) if (!str_contains($ip, ':') && ($probe['addresses'][$ip]['status'] ?? null) === 'reachable') return $ip;
        throw new CloudException(MachineFailoverWorkflow::forTask($task) === MachineFailoverWorkflow::READINESS ? 'candidate_probe_pending' : 'candidate_address_mismatch');
    }

    private function identity(Attempt $attempt, Task $task, MachineOwnedInstance $instance): void
    {
        $this->assertAttempt($attempt->fresh(), $task);
        $member = Member::query()->findOrFail($attempt->execution_member_id); $run = Execution::query()->findOrFail($member->execution_id);
        $release = $run->payload['release'];
        if ($instance->task_id !== $task->id || $instance->policy_id !== $member->policy_id || $instance->policy_revision !== $member->policy_revision
            || $instance->installation_id !== $task->installation_id || $instance->release_id !== $release['id'] || $instance->binary_sha256 !== $release['binary_sha256']
            || $instance->version !== $release['version'] || !in_array($instance->ip, $task->public_ips ?? [], true)) throw new CloudException('native_receipt_mismatch');
    }

    private function taskIdentity(Task $task): string
    {
        $identity = [$task->id, $task->admin_id, $task->account_id, $task->account_revision, $task->machine_id, $task->machine_authority,
            $task->slot, $task->installation_id, $task->callback_hash, $task->marker, $task->plan_hash, hash('sha256', MachineIntentJson::encode($task->payload['request']))];
        if (isset($task->payload['usdo1_callback_origin'])) $identity[] = $task->payload['usdo1_callback_origin'];
        return $this->hash($identity);
    }

    private function receipt(Attempt $attempt, string $stage, Task $task, MachineOwnedInstance $instance, ?MachineDnsTransition $dns = null): void
    {
        $this->identity($attempt->fresh(), $task, $instance); $member = Member::query()->findOrFail($attempt->execution_member_id);
        $basic = MachineFailoverWorkflow::forTask($task) === MachineFailoverWorkflow::READINESS;
        if ($basic) {
            $policy = Policy::query()->findOrFail($member->policy_id);
            if ($dns?->state === 'verified') {
                // A confirmed publication is acknowledged from its original sealed evidence, not a new admission.
                app(MachineInstanceAcceptance::class)->scope($instance, $policy, $policy->revision, $task->admin_id);
                $ready = app(MachineInstanceReadiness::class)->record($instance, $policy, $task, true);
            } else $ready = app(MachineInstanceReadiness::class)->requireReady($instance, $policy, $task->admin_id);
            $proof = ['kind' => MachineFailoverWorkflow::READINESS, 'instance_id' => $instance->id, 'task_id' => $task->id,
                'attempt_id' => $attempt->id, 'readiness_seal' => $ready['seal']];
        } else {
            $check = \App\Models\MachineAcceptanceCheck::query()->where('instance_id', $instance->id)->where('state', 'passed')
                ->where('receipt_sha256', $instance->verification['receipt_sha256'] ?? '')->latest('issued_at')->first();
            if (!$check || $check->policy_revision !== $member->policy_revision || ($instance->verification['cleanup_complete'] ?? false) !== true
                || !$instance->verification['context']) throw new CloudException('native_receipt_mismatch');
            $proof = ['context' => $this->hash([$member->execution_id, $member->id, $attempt->id, $task->id, $task->account_id, $task->account_revision,
                $task->installation_id, $task->marker, $task->external_id, $task->provider_created_at, $instance->id, $instance->ip, $instance->binary_sha256]),
                'configuration' => $instance->verification['context']['configuration_fingerprint'], 'check_id' => $check->id,
                'receipt' => $check->receipt_sha256];
        }
        if ($dns) {
            $this->assertDnsTransition($task, $dns);
            if (!hash_equals($attempt->fresh()->payload[$basic ? 'readiness_receipt' : 'forwarding_receipt'] ?? '', $this->hash($proof))) throw new CloudException('native_receipt_mismatch');
            $expected = $member->payload['dns'];
            $record = MachineOwnedDns::query()->find($dns->dns_id);
            if ($dns->state !== 'verified' || !$dns->dispatched_at || !$dns->confirmed_at || $dns->readback_attempts < 1 || $dns->recovery_of !== null || $dns->dns_id !== $expected['id']
                || $dns->dns_revision !== $expected['revision'] || $dns->policy_revision !== $member->policy_revision
                || $dns->from_instance_id !== $member->payload['source_instance_id'] || $dns->from_ip !== $expected['ip']
                || $dns->to_instance_id !== $instance->id || $dns->to_ip !== $instance->ip || $record?->active_instance_id !== $instance->id
                || $record?->record_id !== $expected['record_id'] || $task->status !== 'accepted' || $instance->active_policy_id !== $member->policy_id
                || ($task->evidence['dns_transition_id'] ?? null) !== $dns->id) throw new CloudException('native_receipt_mismatch');
            $proof['dns'] = $dns->id;
        } elseif (!$basic && $instance->verified_until <= time()) throw new CloudException('acceptance_expired');
        $this->checkpoint($attempt, $stage . '_receipt', $this->hash($proof));
    }

    private function checkpoint(Attempt $attempt, string $key, mixed $value): void
    {
        DB::transaction(function () use ($attempt, $key, $value) {
            app(MachineFailoverRunner::class)->guard(Member::query()->findOrFail($attempt->execution_member_id)->execution_id);
            $row = Attempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail(); $payload = $row->payload;
            if (array_key_exists($key, $payload) && $payload[$key] !== $value) throw new CloudException('native_receipt_mismatch');
            $payload[$key] = $value; $row->payload = $payload; $row->save();
        });
        $attempt->refresh();
    }

    private function phase(Member $member, string $phase, ?string $reason = null): void
    {
        DB::transaction(function () use ($member, $phase, $reason) {
            app(MachineFailoverRunner::class)->guard($member->execution_id);
            $member->fill(['phase' => $phase, 'reason' => $reason])->save();
        });
    }
    private function attemptStatus(Attempt $attempt, string $status): void
    {
        DB::transaction(function () use ($attempt, $status) {
            app(MachineFailoverRunner::class)->guard(Member::query()->findOrFail($attempt->execution_member_id)->execution_id);
            $attempt->fill(['status' => $status])->save();
        });
    }
    private function hash(mixed $data): string { return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)); }

    public function report(string $id, int $admin): array
    {
        $this->registry->actor($admin); $run = Execution::query()->findOrFail($id);
        if ($run->admin_id !== $admin) throw new CloudException('permission_revoked');
        $members = Member::query()->where('execution_id', $id)->get(); $attempts = Attempt::query()->whereIn('execution_member_id', $members->pluck('id'))->get();
        return ['id' => $run->id, 'status' => $run->status, 'workflow' => MachineFailoverWorkflow::forRun($run),
            'protocol_verification_required' => MachineFailoverWorkflow::forRun($run) === MachineFailoverWorkflow::PROTOCOL,
            'execution_enabled' => false, 'automatic_rotation' => false, 'dns_cutover' => false,
            'attempts' => $attempts->count(), 'reserved_cents' => $attempts->sum('reserved_cents'), 'reservations_released' => false,
            'price_verified' => false, 'baseline_cost_included' => false,
            'members' => $members->map(fn ($row) => $row->only(['id', 'member_id', 'policy_id', 'phase', 'reason'])
                + ['replacement_diagnostic' => CloudException::safeReplacementDiagnostic($row->payload['replacement_diagnostic'] ?? null)] + ['attempts' => $attempts
                ->where('execution_member_id', $row->id)->map(fn ($attempt) => $attempt->only(['id', 'ordinal', 'task_id', 'status', 'reserved_cents'])
                    + ['candidate_retry' => app(MachineCandidateRetry::class)->summary($attempt)])->values()->all()])->all()];
    }
}
