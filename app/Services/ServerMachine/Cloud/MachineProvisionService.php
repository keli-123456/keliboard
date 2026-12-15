<?php
namespace App\Services\ServerMachine\Cloud;

use App\Jobs\MachineProvisionJob;
use App\Models\MachineCloudAccount;
use App\Models\MachineCloudResource;
use App\Models\MachineFailoverHandoverGrant;
use App\Models\MachineProvisionTask as Task;
use App\Models\MachineReplacementTask;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MachineProvisionService
{
    private const INITIAL_VISIBILITY_SECONDS = 300;
    private const REASONS = ['provisioning_disabled', 'test_machine_not_allowed', 'budget_required', 'permission_revoked',
        'source_changed', 'account_changed', 'provider_mismatch', 'provider_forbidden', 'provider_rate_limited', 'provider_rejected',
        'provider_unavailable', 'provider_invalid', 'bootstrap_unsupported', 'account_backups_enabled', 'budget_exceeded', 'cost_price_unverified',
        'outcome_uncertain', 'reconcile_incomplete', 'duplicate_candidates', 'identity_changed', 'initialization_failed',
        'reports_timeout', 'create_not_resolved', 'deadline', 'queue_unavailable', 'cancelled_by_admin', 'internal_failure',
        'panel_origin_changed', 'resource_missing', 'replacement_disabled', 'replacement_not_allowed',
        'replacement_evidence_changed', 'replacement_evidence_pending', 'replacement_guard_failed', 'replacement_cooldown', 'source_recovered',
        'replacement_episode_used', 'ownership_mismatch', 'config_changed', 'daily_budget', 'task_active',
        'credential_capacity_full', 'capacity_unknown', 'invalid_capacity', 'candidate_cleanup_unconfirmed', 'credential_group_daily_budget',
        'release_changed', 'isolated_context_changed', 'isolated_scope_changed', 'isolation_confirmation_required', 'credential_group_changed',
        'credential_health_blocked', 'credential_health_unavailable', 'credential_identity_changed',
        'orchestration_disabled', 'rotation_disabled', 'native_lineage_changed', 'native_context_changed', 'native_intent_expired', 'budget_released', 'review_hold',
        'bootstrap_too_large', 'invalid_bootstrap_identity', 'bootstrap_compression_unavailable', 'readback_identity_required',
        'initial_source_not_authorized', 'initial_source_scope_changed', 'initial_source_not_empty', 'agent_only_scope_changed',
        'planned_source_changed', 'planned_source_unverified', 'planned_dns_required', 'planned_dns_baseline_changed',
        'planned_dns_baseline_missing', 'dns_inventory_unconfirmed', 'dns_foreign_record', 'dns_orphan_record',
        'dns_ownership_changed', 'dns_credential_changed', 'native_dns_source_unverified',
        'managed_dns_identity_changed', 'managed_dns_single_a_required', 'managed_dns_scope_changed'];

    public function __construct(private MachineProvisionProviders $provider, private ProvisionBootstrap $bootstrap,
        private MachineCloudHealth $health, private MachineAddressInventory $addresses) {}

    public function available(): bool
    {
        return Schema::hasTable('v2_machine_provision_task') && Schema::hasTable('v2_machine_provision_step');
    }

    public function overview(): array
    {
        return ['available' => $this->available(), 'live_enabled' => config('machine_provision.allow_live') === true,
            'automatic' => false, 'dns_cutover' => false, 'delete_strategy' => 'keep',
            'tasks' => $this->available() ? Task::query()->orderByDesc('created_at')->limit(100)->get()->map(fn ($task) => $this->present($task)) : []];
    }

    public function preview(array $input): array
    {
        $plan = ProvisionPlan::normalize($input);
        $this->origin($plan);
        if (isset($plan['credential_pool'])) app(MachineFailoverCredentials::class)->assertPlan($plan);
        $machine = ServerMachine::query()->findOrFail($plan['machine_id']);
        $account = MachineCloudAccount::query()->findOrFail($plan['account_id']);
        if (!$machine->is_active) throw new CloudException('invalid_plan');
        $provider = $this->provider->client($account, $plan); $id = (string) Str::uuid();
        $data = $this->bootstrap->build($machine, $plan['panel_origin'], $id, bin2hex(random_bytes(16)), bin2hex(random_bytes(32)), managedFirstInstall: true);
        $request = $provider->buildRequest($plan, $id, 'keli-create-' . bin2hex(random_bytes(12)), $data);
        if ($account->provider !== 'linode') $data = $account->provider === 'vultr' ? base64_decode($request['user_data'], true) : $request['user_data'];
        return ['plan' => ProvisionPlan::summary($plan), 'bootstrap_bytes' => strlen($data),
            'live_enabled' => config('machine_provision.allow_live') === true, 'provider_checked' => false,
            'monetary_gate' => false, 'script_exported' => false, 'takeover_performed' => false];
    }

    public function queue(array $input, string $requestId, int $admin): array
    {
        return $this->enqueue($input, $requestId, $admin);
    }

    public function queueReplacement(array $input, string $requestId, int $admin, int $planId): array
    {
        return $this->enqueue($input, $requestId, $admin, $planId);
    }

    public function queueIsolated(array $input, string $requestId, int $admin, array $intent): array
    {
        return $this->enqueue($input, $requestId, $admin, null, $intent);
    }

    public function queueCoordinated(array $input, string $requestId, int $admin, string $attemptId): array
    {
        app(MachineFailoverExecutionGate::class)->assertAllowed('queue');
        return $this->enqueue($input, $requestId, $admin, null, null, $attemptId);
    }

    public function queueInitialSource(array $input, string $requestId, int $admin, array $pin): array
    {
        return $this->enqueue($input, $requestId, $admin, initial: $pin);
    }

    public static function pendingRequestId(array $pin, ?string $retryOf = null): string
    {
        $identity = MachineManualChildReplacement::is($pin) ? 'manual-child:'.$pin['execution'] : (MachineFailoverChildReplacement::is($pin)
            ? MachineIntentJson::encode(['replace', $pin['member'], $pin['source'], $pin['generation'], $pin['context'], $pin['first_failure']])
            : 'first:' . $pin['id'] . ':' . $pin['revision'] . (isset($pin['retry_after_task']) ? ':after:'.$pin['retry_after_task'] : ''));
        if ($retryOf !== null) {
            if (!MachineFailoverChildReplacement::is($pin) || !Str::isUuid($retryOf)) throw new CloudException('original_intent_only');
            $identity .= ':after:'.$retryOf;
        }
        if (isset($pin['credential_resume_after'])) $identity .= ':resume:'.$pin['credential_resume_after'];
        return substr(hash('sha256', $identity), 0, 32);
    }

    public function queuePendingSource(array $input, array $pin, ?string $retryOf = null): array
    {
        return $this->enqueue($input, self::pendingRequestId($pin, $retryOf), $pin['admin'], pending: $pin, retryOf: $retryOf);
    }

    private function enqueue(array $input, string $requestId, int $admin, ?int $replacementPlan = null, ?array $isolated = null,
        ?string $attemptId = null, ?array $initial = null, ?array $pending = null, ?string $retryOf = null): array
    {
        if ($pending !== null && MachineFailoverOperatorPermit::current()?->allowsPending($pending) !== true) throw new CloudException('initial_source_not_authorized');
        if ($attemptId === null && $pending === null) $this->gate();
        if (!$this->available()) throw new CloudException('migration_required');
        if (!preg_match('/^[a-f0-9]{32}$/D', $requestId)) throw new CloudException('invalid_request_id');
        $plan = ProvisionPlan::normalize($input);
        $this->origin($plan);
        if ($plan['source_ref']) throw new CloudException('source_review_required');
        if ($pending === null && $attemptId === null && str_starts_with($plan['slot'], MachineFailoverPendingSource::SLOT_PREFIX))
            throw new CloudException('initial_source_not_authorized');
        if (isset($plan['credential_pool']) && $replacementPlan === null && $isolated === null && $attemptId === null && $initial === null && $pending === null) throw new CloudException('invalid_plan');
        return Cache::lock('machine-provision:slot:' . hash('sha256', $plan['machine_id'] . ':' . $plan['slot']), 120)
            ->block(2, fn () => $this->quotaLocked($plan['provider'] ?? 'linode', fn () => $this->locked($plan['account_id'], function () use ($plan, $requestId, $admin, $replacementPlan, $isolated, $attemptId, $initial, $pending, $retryOf) {
            $this->actor($admin);
            $attempt = $attemptId === null ? null : \App\Models\MachineFailoverAttempt::query()->findOrFail($attemptId);
            $permit = MachineFailoverOperatorPermit::current();
            $operator = $permit?->allowsAttempt($attempt) === true || ($pending !== null && $permit?->allowsPending($pending) === true);
            $this->gate($operator);
            if (!$operator) $this->testMachine($plan['machine_id']);
            $key = hash('sha256', $admin . ':' . $requestId);
            $hash = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
            if ($isolated !== null) $hash = hash('sha256', $hash . ':' . json_encode($isolated, JSON_THROW_ON_ERROR));
            if ($initial !== null) $hash = hash('sha256', MachineIntentJson::encode([$hash, 'initial_source', $initial]));
            if ($pending !== null) $hash = hash('sha256', MachineIntentJson::encode([$hash, 'pending_source', $pending]));
            $usdo1 = app()->bound(MachineUsdo1LaunchScope::class) ? app(MachineUsdo1LaunchScope::class) : null;
            if ($usdo1 && (!$attempt || $attempt->ordinal !== 1 || $plan['machine_id'] !== MachineUsdo1HandoverScope::MACHINE
                || ($plan['provider'] ?? 'linode') !== 'linode'))
                throw new CloudException('usdo1_launch_execution_changed');
            if ($usdo1 && !$usdo1->privateCallback) throw new CloudException('usdo1_private_callback_unconfigured');
            if ($attempt) {
                app(MachineFailoverNativeBridge::class)->assertAttempt($attempt);
                $member = \App\Models\MachineFailoverExecutionMember::query()->findOrFail($attempt->execution_member_id);
                $execution = \App\Models\MachineFailoverExecution::query()->findOrFail($member->execution_id);
                if ($attempt->request_id !== $requestId || !MachineIntentJson::same(ProvisionPlan::normalize($attempt->payload['plan']), $plan) || $execution->admin_id !== $admin) throw new CloudException('native_lineage_changed');
                $usdo1?->assertExecution($execution);
                $hash = hash('sha256', MachineIntentJson::encode($plan) . ':' . $attempt->id);
            }
            if ($replacementPlan !== null) {
                $source = \App\Models\MachineFailoverPlan::query()->findOrFail($replacementPlan);
                app(MachineReplacementService::class)->gate($source->policy_id);
                $hash = hash('sha256', $hash . ':' . $replacementPlan);
            }
            if ($existing = Task::query()->where('request_key', $key)->first()) {
                if (!hash_equals($existing->plan_hash, $hash) || ($existing->payload['usdo1_callback_origin'] ?? null) !== $usdo1?->origin
                    || ($existing->payload['usdo1_callback_transport_sha256'] ?? null) !== $usdo1?->privateCallback?->fingerprint())
                    throw new CloudException('request_conflict');
                return $this->present($existing);
            }
            $account = MachineCloudAccount::query()->findOrFail($plan['account_id']);
            if ($retryOf !== null) {
                $replacement = MachineManualChildReplacement::is($pending) ? MachineManualChildReplacement::class : MachineFailoverChildReplacement::class;
                $choice = app($replacement)->retryChoice($pending, Task::query()->findOrFail($retryOf));
                if ($plan['account_id'] !== $choice['account_id'] || !MachineIntentJson::same($plan['credential_pool'],$choice['credential_pool']))
                    throw new CloudException('credential_group_changed');
            }
            $health = app(MachineCloudCredentialHealth::class); $health->assertEligible($account, $plan);
            $machine = ServerMachine::query()->findOrFail($plan['machine_id']);
            if ($account->provider !== ($plan['provider'] ?? 'linode') || !$machine->is_active) throw new CloudException('invalid_plan');
            $provider = $this->provider->client($account, $plan);
            if (isset($plan['credential_pool'])) app(MachineFailoverCredentials::class)->assertPlan($plan);
            $replacement = $replacementPlan === null ? null : app(MachineReplacementService::class)->validate($replacementPlan, $plan);
            if ($attempt) app(MachineReplacementService::class)->validate($member->plan_id, $plan, null, $attempt);
            if ($replacementPlan === null && $attempt === null && !MachineFailoverChildReplacement::is($pending ?? []) && Schema::hasTable('v2_machine_replacement_task')
                && \App\Models\MachineFailoverPolicy::query()->where('slot', $plan['slot'])
                    ->whereIn('id', \App\Models\MachineOwnedInstance::query()->whereNotNull('active_policy_id')->select('active_policy_id'))->exists()) {
                throw new CloudException('replacement_required');
            }
            if (Task::query()->where('machine_id', $machine->id)->where('slot', $plan['slot'])
                ->whereNotIn('status', ['accepted', 'failed', 'cancelled'])->exists()) throw new CloudException('task_active');
            app(MachineProvisionLimits::class)->assertAvailable($account, null, $attempt?->id);
            $id = (string) Str::uuid(); $installation = bin2hex(random_bytes(16)); $secret = bin2hex(random_bytes(32));
            $marker = 'keli-create-' . bin2hex(random_bytes(12));
            $release = null;
            if ($replacementPlan !== null || $initial !== null) {
                $release = MachineFailoverAgentRelease::current();
                if ($initial !== null && !MachineIntentJson::same($initial['release'] ?? [],
                    array_diff_key($release, ['component'=>true, 'platform'=>true]))) throw new CloudException('release_changed');
            } elseif ($operator && !$usdo1) {
                if ($attempt) $release = MachineFailoverAgentRelease::checked($execution->payload['release']);
                elseif (MachineManualChildReplacement::is($pending)) {
                    $run = \App\Models\MachineFailoverExecution::query()->findOrFail($pending['execution']);
                    $release = MachineFailoverAgentRelease::checked($run->payload['release']);
                } else {
                    // Pending automatic builds have no parent execution. A new task takes its own snapshot.
                    $release = MachineFailoverAgentRelease::current();
                }
            }
            $data = $this->bootstrap->build($machine, $plan['panel_origin'], $id, $installation, $secret, $usdo1,
                managedFirstInstall: $isolated === null, release: $release);
            $request = $provider->buildRequest($plan, $id, $marker, $data);
            $task = DB::transaction(function () use ($id, $key, $admin, $account, $machine, $plan, $hash, $installation, $secret, $marker, $request, $replacement, $isolated, $attempt, $usdo1, $initial, $pending, $retryOf, $release) {
                $replacementId = $replacement === null ? null : MachineReplacementTask::query()->create($replacement + [
                    'task_id' => $id, 'status' => 'queued', 'notice_event' => (string) Str::uuid(),
                    'steps' => [['state' => 'queued', 'reason' => null, 'created_at' => time()]],
                ])->id;
                $attributes = ['id' => $id, 'request_key' => $key, 'admin_id' => $admin,
                    'account_id' => $account->id, 'account_revision' => $account->revision, 'machine_id' => $machine->id,
                    'machine_authority' => hash('sha256', (string) $machine->token), 'plan_hash' => $hash, 'slot' => $plan['slot'],
                    'installation_id' => $installation, 'callback_hash' => hash('sha256', $secret), 'marker' => $marker,
                    'payload' => ['plan' => $plan, 'request' => $request] + ($isolated === null ? [] : ['isolated_acceptance' => $isolated])
                        + ($initial === null ? [] : ['initial_source' => $initial])
                        + ($pending === null ? [] : ['pending_source' => $pending])
                        + (($pending['operation'] ?? null) === MachineFailoverChildReplacement::MODE
                            ? ['credential_fingerprint'=>app(MachineCloudCredentialHealth::class)->credentialKey($account)] : [])
                        + ($release === null ? [] : ['agent_release' => $release])
                        + ($release !== null && ($attempt !== null || $pending !== null)
                            ? ['candidate_probe' => true] : [])
                        + ($retryOf === null ? [] : [(MachineManualChildReplacement::is($pending) ? 'manual_child_previous' : 'auto_child_previous') => $retryOf])
                        + ($usdo1 === null ? [] : ['usdo1_callback_origin' => $usdo1->origin,
                            'usdo1_callback_transport_sha256' => $usdo1->privateCallback->fingerprint()])
                        + ($attempt === null ? [] : ['coordinated_attempt' => $attempt->id]), 'status' => 'queued',
                    'deadline_at' => time() + max(120, min(1200, (int) config('machine_provision.timeout_seconds', 1200)))];
                if ($replacementId !== null) $attributes['replacement_id'] = $replacementId;
                $task = Task::query()->create($attributes);
                if (!$task->exists) throw new CloudException('internal_failure');
                if ($pending !== null) {
                    if (!MachineManualChildReplacement::is($pending)) MachineFailoverPool::admitPending($task->id);
                    app(MachineFailoverPendingSource::class)->assertTask($task, $pending, bind: true);
                    DB::table('v2_machine_provision_step')->insert(['task_id' => $id,
                        'state' => MachineFailoverChildReplacement::is($pending) ? 'member_no_dns_replacement' : MachineFailoverPendingSource::STEP,
                        'reason' => '', 'created_at' => time()]);
                }
                if ($isolated !== null) app(MachineIsolatedAcceptance::class)->assertTask($task);
                if ($initial !== null) {
                    app(MachineFailoverInitialSource::class)->assertTask($task);
                    DB::table('v2_machine_provision_step')->insert(['task_id' => $id,
                        'state' => MachineFailoverInitialSource::STEP, 'reason' => '', 'created_at' => time()]);
                }
                if ($attempt) app(MachineFailoverNativeBridge::class)->bind($attempt, $task);
                $this->move($task, 'queued');
                return $task;
            });
            $this->dispatch($task);
            return $this->present($task->fresh());
        })));
    }

    public function readback(string $id): void
    {
        $this->process($id, true);
    }

    public function process(string $id, bool $readbackOnly = false): void
    {
        if (!$this->available() || !($initial = Task::query()->find($id)) || in_array($initial->status, Task::TERMINAL, true)) return;
        if (!app(MachineFailoverRunner::class)->workerOwns($initial)) return;
        $this->quotaLocked($initial->payload['plan']['provider'] ?? 'linode', fn () => $this->locked($initial->account_id, function () use ($id, $readbackOnly) {
            $task = Task::query()->find($id);
            if (!$task || in_array($task->status, Task::TERMINAL, true) || $task->next_check_at > time()) return;
            // Once a delete was journalled even a late healthy report must not promote this candidate.
            $retry = app(MachineCandidateRetry::class);
            if ($retry->pendingChild($task)) return;
            if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
            $phase = 'admission';
            try {
                $permit = MachineFailoverOperatorPermit::current(); $operator = $permit?->allowsTask($task) === true;
                $this->gate($operator); $this->actor($task->admin_id);
                if (!$operator) $this->testMachine($task->machine_id);
                if ($task->deadline_at <= time()) {
                    $reason = !$task->dispatched_at ? 'deadline' : ($task->external_id ? 'reports_timeout' : 'create_not_resolved');
                    $this->move($task, $task->dispatched_at ? 'needs_review' : 'failed', $reason); return;
                }
                if ($retry->preflightDeferred($task->payload['auto_candidate_cleanup'] ?? [])) return;
                if (isset($task->payload['coordinated_attempt'])) app(MachineFailoverNativeBridge::class)->assertTask($task);
                if (isset($task->payload['coordinated_attempt'])) {
                    $attempt = \App\Models\MachineFailoverAttempt::query()->findOrFail($task->payload['coordinated_attempt']);
                    if ($retry->pending($attempt) || $retry->preflightDeferred($attempt->payload['candidate_retry'] ?? [])) return;
                }
                if ($task->replacement_id) app(MachineReplacementService::class)->assertDispatch($task);
                if ($readbackOnly && (!$task->dispatched_at || !$task->external_id || !$task->provider_created_at)) throw new CloudException('readback_identity_required');
                $account = MachineCloudAccount::query()->find($task->account_id);
                $machine = ServerMachine::query()->find($task->machine_id);
                if (!$account || $account->revision !== $task->account_revision) throw new CloudException('account_changed');
                if (!$machine || !$machine->is_active || !hash_equals($task->machine_authority, hash('sha256', (string) $machine->token))) throw new CloudException('source_changed');
                $payload = $task->payload;
                $provider = $this->provider->client($account, $payload['plan']);
                $phase = 'credentials'; $health = app(MachineCloudCredentialHealth::class);
                $credentialState = $health->status($account, $payload['plan'], $task->dispatched_at === null ? null : $task->id);
                $pendingDenial = $operator ? MachineManualCredentialRetry::pending($task) : null;
                // A credential-scoped POST refusal does not forbid an identity-pinned GET.
                $readDeniedPost = $pendingDenial && !array_filter($credentialState['reasons'], fn ($r) => $r['pending']
                    && ($r['kind'] !== $pendingDenial['kind'] || $r['operation'] !== 'create'));
                if (!$credentialState['eligible'] && !$readDeniedPost) {
                    if ($credentialState['state'] === 'cooldown') { $this->wait($task, $credentialState['retry_at']); return; }
                    throw new CloudException('credential_health_blocked');
                }
                $this->origin($payload['plan']);
                if (isset($payload['isolated_acceptance'])) app(MachineIsolatedAcceptance::class)->assertTask($task);
                if (isset($payload['initial_source'])) app(MachineFailoverInitialSource::class)->assertTask($task);
                if (!$task->dispatched_at) {
                    $phase = 'preflight';
                    // Old queued payloads must fail locally, never be silently rewritten or posted again.
                    if ($account->provider === 'linode') LinodeProvisionClient::assertMetadataSize($payload['request']['metadata']['user_data'] ?? null);
                    if (isset($payload['plan']['credential_pool'])) app(MachineFailoverCredentials::class)->assertPlan($payload['plan']);
                    $provider->preflight($account, $payload['plan']);
                    if ($operator) app(MachineFailoverPlannedReplacement::class)->assertBeforeCreate($task);
                    app(MachineProvisionLimits::class)->assertDispatch($account, $task);
                    $health->authenticatedRead($account, 'preflight');
                    $this->gate($operator); $this->actor($task->admin_id);
                    if (!$operator) $this->testMachine($task->machine_id);
                    if ($account->fresh()?->revision !== $task->account_revision) throw new CloudException('account_changed');
                    $current = $machine->fresh();
                    if (!$current || !$current->is_active || !hash_equals($task->machine_authority, hash('sha256', (string) $current->token))) throw new CloudException('source_changed');
                    $this->origin($payload['plan']);
                    if (isset($payload['plan']['credential_pool'])) app(MachineFailoverCredentials::class)->assertPlan($payload['plan']);
                    if (isset($payload['isolated_acceptance'])) app(MachineIsolatedAcceptance::class)->assertTask($task);
                    if ($task->replacement_id) app(MachineReplacementService::class)->assertDispatch($task);
                    if (isset($task->payload['coordinated_attempt'])) app(MachineFailoverNativeBridge::class)->assertTask($task);
                    $health->assertEligible($account, $payload['plan']);
                    $dispatchAt = time();
                    if ($task->deadline_at <= $dispatchAt) throw new CloudException('deadline');
                    // Persist the boundary before POST; retries can only perform reconciliation.
                    $phase = 'dispatch';
                    $claimed = DB::transaction(function () use ($task, $dispatchAt, $permit) {
                        $pending = isset($task->payload['pending_source']);
                        if ($pending) $permit->fencePendingDispatch($task);
                        if (isset($task->payload['agent_release'])) MachineFailoverAgentRelease::checked($task->payload['agent_release']);
                        if (isset($task->payload['coordinated_attempt'])) app(MachineFailoverNativeBridge::class)->assertTask($task);
                        if ($pending || (isset($task->payload['coordinated_attempt']) && $permit?->automaticGeneration !== null)) {
                            // Even an expired Redis lock must not let two stale workers send the same POST.
                            if (!Task::query()->whereKey($task->id)->whereNull('dispatched_at')->where('status', 'queued')
                                ->update(['dispatched_at' => $dispatchAt])) return false;
                        }
                        if (isset($task->payload['initial_source'])) app(MachineFailoverInitialSource::class)->assertTask($task);
                        $task->dispatched_at = $dispatchAt; $this->move($task, 'dispatching');
                        return true;
                    });
                    if (!$claimed) return;
                    try {
                        $phase = 'create';
                        $send = fn () => $provider->create($account, $payload['request'], $task->dispatched_at);
                        $snapshot = $operator ? $permit->create($task, $send) : $send();
                        if (!$this->acceptSnapshot($task, $snapshot)) return;
                        if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                        $health->resolveIntent($account, $task->id);
                    } catch (CloudException $error) {
                        if ($error->getMessage() !== 'outcome_uncertain') throw $error;
                        if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                        app(MachineProvisionDiagnostic::class)->remember($task, $error, $phase);
                        $this->captureFailure($task, $account, $error, 'create');
                        $this->move($task, 'outcome_unknown', 'outcome_uncertain'); $this->wait($task); return;
                    }
                } elseif (!$task->external_id) {
                    $phase = 'reconcile';
                    $snapshot = $provider->reconcile($account, $payload['request'], $task->dispatched_at, $pendingDenial !== null);
                    if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                    if ($snapshot === null && $pendingDenial) { $this->markAbsent($task,'create',$pendingDenial); return; }
                    if (!$snapshot) { $this->move($task, 'outcome_unknown', 'outcome_uncertain'); $this->wait($task); return; }
                    if (!$this->acceptSnapshot($task, $snapshot)) return;
                    $health->resolveIntent($account, $task->id);
                }
                if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                $phase = 'readback';
                $snapshot = $provider->instance($account, $task->external_id);
                if (!$this->acceptSnapshot($task, $snapshot)) return;
                if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                $phase = 'initialization';
                if ($task->bootstrap_state === 'failed') { $this->move($task, 'needs_review', 'initialization_failed'); return; }
                if ($snapshot['status'] !== 'running') { $this->move($task, 'waiting_provider'); $this->wait($task); return; }
                if ($task->bootstrap_state !== 'succeeded') { $this->move($task, 'waiting_initialization'); $this->wait($task); return; }
                $phase = 'reports';
                $resource = new MachineCloudResource(['machine_id' => $machine->id, 'installation_id' => $task->installation_id,
                    'machine_authority' => $task->machine_authority, 'public_ips' => $task->public_ips]);
                $health = $this->health->snapshot($resource, $task->dispatched_at);
                $agentOnly = MachineFailoverAgentOnly::forTask($task);
                if (!$health['ready'] || $health['nodes'] !== ($agentOnly ? 'not_bound' : 'fresh')) {
                    $this->move($task, $health['agent'] === 'fresh' ? 'waiting_node_reports' : 'waiting_agent', null, ['reports' => $health]);
                    $this->wait($task); return;
                }
                $phase = 'ipv4_probe';
                $rows = $this->addresses->snapshots([$machine])[$machine->id] ?? [];
                if (($agentOnly || isset($task->payload['pending_source']) || MachineFailoverAgentOnly::plannedForTask($task))
                    && !MachineFailoverAgentOnly::consecutive($rows[$task->installation_id] ?? [], $task->dispatched_at, time(), $task->public_ips ?? [], $agentOnly)) {
                    $this->move($task, 'waiting_agent', null, ['reports' => $health]); $this->wait($task); return;
                }
                $probe = $this->addresses->probes($rows, time())[$task->installation_id] ?? [];
                $passed = ($probe['status'] ?? null) === 'reachable' && ($probe['checked_at'] ?? 0) > $task->dispatched_at
                    && ($probe['address_installation_id'] ?? null) === $task->installation_id;
                $ips = array_filter($task->public_ips ?? [], fn ($ip) => !str_contains($ip, ':') && ($probe['addresses'][$ip]['status'] ?? null) === 'reachable');
                $state = MachineCandidateProbe::state($task, $rows[$task->installation_id] ?? [], $probe, time());
                if (!$passed || !$ips || ($state !== null && $state !== 'reachable')) {
                    $this->move($task, 'waiting_ipv4_probe', null, ['reports' => $health, 'ipv4_probe' => $state ?? 'pending']);
                    $this->wait($task); return;
                }
                $this->move($task, 'awaiting_acceptance', null, ['reports' => $health, 'ipv4_probe' => 'reachable',
                    'forwarding_verified' => false, 'dns_changed' => false, 'old_resources_changed' => false]);
            } catch (CloudException $error) {
                if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                app(MachineProvisionDiagnostic::class)->remember($task, $error, $phase);
                if ($this->awaitingProviderVisibility($task, $error, $phase)) {
                    $this->move($task, 'waiting_provider', 'resource_missing'); $this->wait($task); return;
                }
                $this->captureReplacementFailure($task, $error);
                $operation = !$task->dispatched_at ? 'preflight' : ($phase === 'create' ? 'create' : 'readback');
                if (isset($account) && $account) $this->captureFailure($task, $account, $error, $operation);
                $reason = $this->reason($error->getMessage());
                if (in_array($reason, ['provider_unavailable', 'provider_rate_limited', 'reconcile_incomplete', 'replacement_evidence_pending'], true)) {
                    $this->move($task, $task->dispatched_at && !$task->external_id ? 'outcome_unknown' : $task->status, $reason);
                    $this->wait($task, $error instanceof CloudRequestFailure ? time() + $error->decision['cooldown_seconds'] : null); return;
                }
                $rejected = $operation !== 'readback' && isset($task->payload['coordinated_attempt']) && app(MachineFailoverNativeBridge::class)->mayFinishRejected($task, $error);
                if (($operator ?? false) && $error instanceof CloudRequestFailure && in_array($phase,['create','preflight'],true)
                    && MachineManualCredentialRetry::denied($error->decision) && MachineManualCredentialRetry::emptyIdentity($task)
                    && ($permit->automaticCandidate($task) || MachineManualChildReplacement::is($task->payload['pending_source'] ?? [])
                        || ($permit->automaticGeneration === null && MachineFailoverAgentOnly::plannedForTask($task)))) {
                    // A missing ID alone is not proof: once POST was sent, reconcile its original marker and credential.
                    if (!$task->dispatched_at) { $this->markAbsent($task,'preflight',$error->decision); return; }
                    if ($phase === 'create') {
                        $e = $task->evidence;
                        $e['manual_denied_post'] = ['failure'=>$error->decision,'seal'=>MachineManualCredentialRetry::seal($task,'create',$error->decision)];
                        $this->move($task,'outcome_unknown',$reason,$e);
                        try {
                            $snapshot = $provider->reconcile($account,$payload['request'],$task->dispatched_at,true);
                            if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                            if ($snapshot === null) $this->markAbsent($task,'create',$error->decision);
                            elseif ($this->acceptSnapshot($task,$snapshot)) { $this->move($task,'waiting_provider'); $this->wait($task); }
                            return;
                        }
                        catch (CloudRequestFailure $check) {
                            if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                            if (in_array($check->decision['kind'],['rate_limited','provider_unavailable'],true)) {
                                $this->captureFailure($task,$account,$check,'readback');
                                $this->move($task,'outcome_unknown',$check->getMessage());
                                $this->wait($task,time()+$check->decision['cooldown_seconds']); return;
                            }
                        } catch (CloudException $check) {
                            if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                            if ($check->getMessage() === 'reconcile_incomplete') {
                                $this->move($task,'outcome_unknown','reconcile_incomplete'); $this->wait($task); return;
                            }
                        }
                    }
                    $rejected = false;
                }
                $this->move($task, $task->dispatched_at && !$rejected ? 'needs_review' : ($reason === 'source_recovered' ? 'cancelled' : 'failed'), $reason);
            } catch (\Throwable $error) {
                if (!app(MachineFailoverRunner::class)->workerOwns($task)) return;
                app(MachineProvisionDiagnostic::class)->remember($task, $error, $phase);
                $this->move($task, $task->dispatched_at ? 'needs_review' : 'failed', 'internal_failure');
            }
        }));
    }

    public function callback(string $id, string $installation, string $secret, string $state, ?MachineUsdo1LaunchScope $usdo1 = null): bool
    {
        if ((config('machine_provision.allow_live') !== true && !MachineFailoverOperatorPermit::enabled()) || !$this->available() || !Str::isUuid($id)
            || !preg_match('/^[a-f0-9]{64}$/D', $secret) || !preg_match('/^[a-f0-9]{32}$/D', $installation)
            || !in_array($state, ['succeeded', 'failed'], true)) throw new CloudException('invalid_callback');
        $task = Task::query()->find($id);
        if (!$task || ($task->payload['usdo1_callback_origin'] ?? null) !== $usdo1?->origin
            || !hash_equals($task->callback_hash, hash('sha256', $secret)) || !hash_equals($task->installation_id, $installation)
            || !$task->dispatched_at || $task->deadline_at < time()) throw new CloudException('invalid_callback');
        $permit = config('machine_provision.allow_live') !== true ? MachineFailoverOperatorPermit::forCallback($task) : null;
        if ($permit) return $permit->within(fn () => $this->recordCallback($task, $installation, $secret, $state, $usdo1));
        return $this->recordCallback($task, $installation, $secret, $state, $usdo1);
    }

    private function recordCallback(Task $initial, string $installation, string $secret, string $state, ?MachineUsdo1LaunchScope $usdo1): bool
    {
        $id = $initial->id;
        return $this->locked($initial->account_id, fn () => DB::transaction(function () use ($id, $installation, $secret, $state, $usdo1) {
            $task = Task::query()->useWritePdo()->findOrFail($id);
            if ((config('machine_provision.allow_live') !== true && MachineFailoverOperatorPermit::current()?->allowsTask($task) !== true)
                || ($task->payload['usdo1_callback_origin'] ?? null) !== $usdo1?->origin
                || !hash_equals($task->callback_hash, hash('sha256', $secret))
                || !hash_equals($task->installation_id, $installation) || !$task->dispatched_at
                || $task->deadline_at <= time()) throw new CloudException('invalid_callback');
            if (in_array($task->status, Task::TERMINAL, true)) return false;
            if (isset($task->payload['coordinated_attempt'])) app(MachineFailoverNativeBridge::class)->assertTask($task, false);
            if (isset($task->payload['initial_source'])) app(MachineFailoverInitialSource::class)->assertTask($task);
            $wake = !isset($task->payload['pending_source']) || app(MachineFailoverPendingSource::class)->assertCallback($task);
            if ($usdo1) {
                $grant = MachineFailoverHandoverGrant::query()->useWritePdo()->lockForUpdate()->find($usdo1->grant);
                if (!$grant || $grant->service_id !== MachineUsdo1LaunchScope::SERVICE || $grant->admin_id !== $usdo1->admin
                    || $grant->admin_id !== $task->admin_id || !$grant->execution_id || $grant->revoked_at !== null
                    || $grant->released_at !== null || $grant->writer_slot === null
                    || now()->timestamp >= $grant->expires_at - MachineUsdo1LaunchScope::RECOVERY_SECONDS
                    || app(MachineFailoverRunner::class)->managed($task) !== $grant->execution_id) throw new CloudException('invalid_callback');
            }
            if ($task->bootstrap_state !== null) {
                if ($task->bootstrap_state !== $state) throw new CloudException('bootstrap_conflict');
                return true;
            }
            $task->fill(['bootstrap_state' => $state, 'bootstrap_at' => time(), 'next_check_at' => 0])->save();
            DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id' => $task->id, 'state' => 'bootstrap_' . $state, 'reason' => '', 'created_at' => time()]);
            if (!$wake) return true;
            if ($usdo1 === null) $this->dispatch($task);
            elseif (!app(MachineFailoverRunner::class)->wakeTask($task)) throw new CloudException('invalid_callback');
            return true;
        }));
    }

    public function cancel(string $id, int $admin): array
    {
        $this->actor($admin);
        $task = Task::query()->findOrFail($id);
        return $this->locked($task->account_id, function () use ($id) {
            $task = Task::query()->findOrFail($id);
            if (!in_array($task->status, Task::TERMINAL, true)) $this->move($task, $task->dispatched_at ? 'needs_review' : 'cancelled', 'cancelled_by_admin');
            return $this->present($task);
        });
    }

    public function advance(): array
    {
        if (config('machine_provision.allow_live') !== true || !$this->available()) return ['queued' => 0];
        $rows = Task::query()->whereNotIn('status', Task::TERMINAL)->where('next_check_at', '<=', time())
            ->whereNotExists(fn ($steps) => $steps->from('v2_machine_provision_step')
                ->whereColumn('task_id', 'v2_machine_provision_task.id')->whereIn('state', [
                    MachineFailoverRunner::PROVISION_ROUTE_BLOCKED, MachineFailoverInitialSource::STEP, MachineFailoverPendingSource::STEP]))
            ->orderBy('created_at')->limit(10)->get();
        foreach ($rows as $task) $this->dispatch($task);
        return ['queued' => $rows->count()];
    }

    private function acceptSnapshot(Task $task, array $snapshot): bool
    {
        $recorded = app(MachineFailoverHandover::class)->withProviderReceipt($task, function () use ($task, $snapshot) {
            $row = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($row->external_id !== null && ($row->external_id !== $snapshot['external_id'] || $row->provider_created_at !== $snapshot['provider_created_at'])) throw new CloudException('identity_changed');
            $row->fill(['external_id' => $snapshot['external_id'], 'provider_created_at' => $snapshot['provider_created_at'], 'public_ips' => $snapshot['public_ips']])->save();
            return true;
        });
        if (!$recorded) return false;
        $task->refresh();
        return true;
    }
    private function awaitingProviderVisibility(Task $task, CloudException $error, string $phase): bool
    {
        // A receipt pins the instance before this short read-only startup grace; never repeat POST.
        $now = time();
        return $phase === 'readback' && $error instanceof CloudRequestFailure
            && ($error->decision['kind'] ?? null) === 'resource_missing' && ($error->decision['http_status'] ?? null) === 404
            && ($error->decision['provider'] ?? null) === ($task->payload['plan']['provider'] ?? 'linode')
            && $task->external_id && $task->provider_created_at && $task->dispatched_at > 0
            && $task->dispatched_at <= $now && $now < $task->dispatched_at + self::INITIAL_VISIBILITY_SECONDS
            && $now < $task->deadline_at && $task->bootstrap_state !== 'failed'
            && in_array($task->status, ['dispatching', 'outcome_unknown', 'waiting_provider'], true);
    }
    private function gate(bool $operator = false): void { if (!$operator && config('machine_provision.allow_live') !== true) throw new CloudException('provisioning_disabled'); }
    private function origin(array $plan): void
    {
        if (!hash_equals($this->bootstrap->configuredOrigin(), $plan['panel_origin'])) throw new CloudException('panel_origin_changed');
    }
    private function testMachine(int $id): void
    {
        if (!in_array($id, config('machine_provision.allowed_test_machine_ids', []), true)) throw new CloudException('test_machine_not_allowed');
    }
    private function actor(int $id): void
    {
        $admin = User::query()->find($id, ['id', 'is_admin', 'banned']);
        if (!$admin || !$admin->is_admin || $admin->banned) throw new CloudException('permission_revoked');
    }
    private function locked(int $account, callable $work): mixed { return Cache::lock('machine-cloud:account:' . $account, 120)->block(2, $work); }
    private function quotaLocked(string $provider, callable $work): mixed
    {
        return Cache::lock('machine-cloud:quota:' . $provider, 120)->block(2, $work);
    }
    private function reason(string $reason): string { return in_array($reason, self::REASONS, true) ? $reason : 'internal_failure'; }
    private function move(Task $task, string $state, ?string $reason = null, ?array $evidence = null): void
    {
        DB::transaction(function () use ($task, $state, $reason, $evidence) {
            if ($id = app(MachineFailoverRunner::class)->managed($task)) app(MachineFailoverRunner::class)->guard($id);
            $task->fill(['status' => $state, 'reason' => $reason]);
            if ($evidence !== null) {
                $current = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail()->evidence ?? [];
                if (array_key_exists(MachineProvisionDiagnostic::KEY, $current)) $evidence[MachineProvisionDiagnostic::KEY] = $current[MachineProvisionDiagnostic::KEY];
                $task->evidence = $evidence;
            }
            if (in_array($state, Task::TERMINAL, true)) $task->finished_at = time();
            $task->save();
            DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id' => $task->id, 'state' => $state, 'reason' => $reason ?? '', 'created_at' => time()]);
        });
        if ($task->replacement_id) app(MachineReplacementService::class)->sync($task);
    }
    private function wait(Task $task, ?int $notBefore = null): void
    {
        $seconds = max(10, min(60, (int) config('machine_provision.poll_seconds', 20)));
        $at = min($task->deadline_at, max(time() + $seconds, $notBefore ?? 0));
        DB::transaction(function () use ($task, $at) {
            if ($id = app(MachineFailoverRunner::class)->managed($task)) app(MachineFailoverRunner::class)->guard($id);
            $task->next_check_at = $at; $task->save();
        });
        $this->dispatch($task, max(1, $at - time()));
    }
    private function captureFailure(Task $task, MachineCloudAccount $account, CloudException $error, string $operation): void
    {
        if (!$error instanceof CloudRequestFailure) return;
        app(MachineCloudCredentialHealth::class)->record($account, $error, $operation, $task->id . ':' . ($task->next_check_at ?? 0), $task->payload['plan'], $task->id);
        $evidence = $task->evidence ?? []; $evidence['credential_failure'] = $error->decision;
        $evidence['credential_failure_operation'] = $operation;
        $evidence['credential_rotation'] = ['automatic' => false, 'dispatch_allowed' => false, 'action' => $error->decision['outcome'] === 'unknown' ? 'reconcile' : 'stop',
            'reason' => $error->decision['outcome'] === 'unknown' ? 'original_intent_only' : 'single_credential', 'next_account_id' => null, 'next_account_revision' => null];
        if ($task->replacement_id) {
            $row = MachineReplacementTask::query()->find($task->replacement_id);
            $policy = $row ? \App\Models\MachineFailoverPolicy::query()->find($row->policy_id) : null;
            if ($policy) {
                try { $evidence['credential_rotation'] = app(MachineFailoverCredentials::class)->rotationPlan($policy, $task, $error->decision); }
                catch (CloudException) { $evidence['credential_rotation']['reason'] = 'credential_context_invalid'; }
            }
        }
        $task->evidence = $evidence; $task->save();
    }

    private function markAbsent(Task $task, string $phase, array $failure): void
    {
        DB::transaction(function () use ($task,$phase,$failure) {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            if (!app(MachineFailoverRunner::class)->workerOwns($task) || in_array($task->status,Task::TERMINAL,true)) return;
            if (!MachineManualCredentialRetry::emptyIdentity($task)
                || ($phase === 'create' && !MachineIntentJson::same(MachineManualCredentialRetry::pending($task) ?? [],$failure))) {
                $this->move($task,'needs_review','original_intent_only'); return;
            }
            $e = $task->evidence ?? [];
            $e['credential_failure'] = $failure;
            $e['credential_failure_operation'] = $phase;
            $e['manual_no_create'] = MachineManualCredentialRetry::seal($task,$phase,$failure);
            $this->move($task,'failed',$this->reason($failure['code']),$e);
        });
    }
    private function captureReplacementFailure(Task $task, CloudException $error): void
    {
        if (!in_array($error->getMessage(), ['replacement_evidence_changed', 'replacement_guard_failed'], true)
            || $error->replacementDiagnostic() === null) return;
        $previous = $task->evidence;
        try {
            $evidence = $previous ?? [];
            $evidence['replacement_diagnostic'] ??= $error->replacementDiagnostic();
            $task->evidence = $evidence; $task->save();
        } catch (\Throwable) {
            // A failed diagnostic save must not contaminate the subsequent terminal-state save.
            $task->evidence = $previous;
        }
    }
    private function dispatch(Task $task, int $delay = 0): void
    {
        // Initial sources are advanced by their scoped failover command, never the shared admin queue.
        if (isset($task->payload['initial_source'])) return;
        if (isset($task->payload['pending_source'])) {
            // Poll an already bound task on the dedicated worker, even for daily service checks.
            if ($task->dispatched_at) \App\Jobs\MachineFailoverFirstInstanceJob::dispatch($task->id)
                ->delay(now()->addSeconds($delay))->afterCommit();
            return;
        }
        if (app(MachineFailoverRunner::class)->wakeTask($task)) return;
        try { MachineProvisionJob::dispatch($task->id)->delay(now()->addSeconds($delay))->afterCommit(); }
        catch (\Throwable) {
            $task->fill(['reason' => 'queue_unavailable'])->save();
            if ($task->replacement_id) app(MachineReplacementService::class)->sync($task);
        }
    }
    private function present(Task $task): array
    {
        $value = $task->toArray();
        if (array_key_exists(MachineProvisionDiagnostic::KEY, $task->evidence ?? [])) {
            $value['evidence'][MachineProvisionDiagnostic::KEY] = MachineProvisionDiagnostic::safe($task->evidence[MachineProvisionDiagnostic::KEY]);
        }
        return $value + ['installation_prefix' => substr($task->installation_id, 0, 8),
            'plan' => ProvisionPlan::summary($task->payload['plan']), 'resource_may_exist' => $task->dispatched_at !== null,
            'steps' => DB::table('v2_machine_provision_step')->where('task_id', $task->id)->orderBy('id')->limit(100)->get()];
    }
}
