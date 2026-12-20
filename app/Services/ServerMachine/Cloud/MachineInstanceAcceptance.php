<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use App\Models\MachineAcceptanceCheck as Check;
use App\Models\MachineCloudResource;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease;
use App\Models\User;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MachineInstanceAcceptance
{
    public function __construct(private MachineProvisionProviders $cloud, private MachineAcceptanceEvidence $evidence,
        private MachineForwardingVerifier $verifier) {}

    public function available(): bool { return Schema::hasTable('v2_machine_owned_instance') && Schema::hasTable('v2_machine_owned_dns') && Schema::hasTable('v2_machine_dns_transition') && Schema::hasTable('v2_machine_acceptance_check'); }

    public function overview(): array
    {
        $dnsReady = app(MachineOwnedDnsService::class)->available();
        return ['available' => $this->available(), 'verification_enabled' => config('machine_acceptance.allow_verification') === true,
            'isolated_wizard_available' => $this->available() && app(MachineProvisionService::class)->available(),
            'dns_enabled' => $dnsReady && config('machine_acceptance.allow_dns') === true, 'automatic' => false, 'delete_strategy' => 'keep',
            'instances' => $this->available() ? Instance::query()->latest('id')->limit(100)->get() : [],
            'checks' => $this->available() ? Check::query()->latest('issued_at')->limit(100)->get() : [],
            'policies' => $this->available() ? Policy::query()->orderBy('id')->limit(100)->get()->map(function ($policy) use ($dnsReady) {
                try { $this->verifier->configuration($policy->id); $ready = true; } catch (CloudException) { $ready = false; }
                $allowed = in_array($policy->id, config('machine_acceptance.allowed_policy_ids', []), true);
                $group = $policy->credential_group_id;
                return $policy->only(['id', 'name', 'revision', 'machine_id', 'account_id', 'dns_hostname', 'dns_credential_id', 'slot', 'failure_threshold'])
                    + ['provider' => app(MachineFailoverCredentials::class)->provider($policy), 'credential_group_id' => $group,
                        'credential_group_name' => $group ? \App\Models\MachineCloudGroup::query()->whereKey($group)->value('name') : null]
                    + ['verification_allowed' => $allowed && config('machine_acceptance.allow_verification') === true,
                        'dns_allowed' => $dnsReady && $allowed && config('machine_acceptance.allow_dns') === true, 'verifier_ready' => $ready];
            }) : [],
            'releases' => $this->available() && Schema::hasTable('v2_server_machine_release') ? ServerMachineRelease::query()
                ->where('component', 'kelinode-rs')->where('status', 'active')->where('platform', 'linux-x86_64')
                ->whereNotNull('binary_sha256')->orderByDesc('id')->limit(100)->get(['id', 'version', 'binary_sha256']) : []];
    }

    public function enroll(int $policyId, int $revision, string $taskId, int $releaseId, string $ip, int $admin): array
    {
        return $this->locked($policyId, function ($policy) use ($revision, $taskId, $releaseId, $ip, $admin) {
            $this->actor($admin); $this->revision($policy, $revision);
            $task = Task::query()->findOrFail($taskId); $this->task($policy, $task);
            if (isset($task->payload['isolated_acceptance'])) {
                app(MachineIsolatedAcceptance::class)->assertTask($task);
                if ($task->payload['isolated_acceptance']['release_id'] !== $releaseId) throw new CloudException('isolated_release_mismatch');
            }
            if ($existing = Instance::query()->where('task_id', $taskId)->first()) {
                if ($existing->policy_id !== $policy->id || $existing->release_id !== $releaseId || $existing->ip !== $ip) throw new CloudException('request_conflict');
                return $existing->toArray();
            }
            if ($task->status !== 'awaiting_acceptance' || $task->bootstrap_state !== 'succeeded') throw new CloudException('candidate_not_ready');
            $release = $this->release($releaseId);
            if (MachineEntryProbe::publicIp($ip) !== $ip || str_contains($ip, ':') || !in_array($ip, $task->public_ips ?? [], true)) throw new CloudException('candidate_address_mismatch');
            $this->exclusive($policy, $task->installation_id);
            return Instance::query()->create(['policy_id' => $policy->id, 'policy_revision' => $policy->revision, 'task_id' => $task->id,
                'installation_id' => $task->installation_id, 'release_id' => $release->id, 'binary_sha256' => strtolower($release->binary_sha256),
                'version' => $release->version, 'ip' => $ip, 'status' => 'candidate'])->fresh()->toArray();
        });
    }

    public function verify(int $id, int $policyRevision, int $revision, int $admin): array
    {
        if (!$this->available()) throw new CloudException('migration_required');
        $initial = Instance::query()->findOrFail($id);
        $task = Task::query()->findOrFail($initial->task_id);
        if (isset($task->payload['initial_source'])) throw new CloudException('invalid_node_group');
        if (MachineFailoverWorkflow::forTask($task) === MachineFailoverWorkflow::READINESS)
            return $this->diagnose($initial, $policyRevision, $revision, $admin);
        return $this->locked($initial->policy_id, function ($policy) use ($id, $policyRevision, $revision, $admin) {
            $this->gate($policy->id, 'allow_verification'); $instance = Instance::query()->findOrFail($id);
            if ($instance->revision !== $revision) throw new CloudException('config_changed');
            [$task, $account] = $this->scope($instance, $policy, $policyRevision, $admin);
            if (Check::query()->where('instance_id', $instance->id)->where('state', 'running')->where('deadline_at', '>', time())->exists()) throw new CloudException('acceptance_pending');
            $configuration = $this->verifier->configuration($policy->id);
            $this->remote($instance, $task, $account);
            $before = $this->evidence->capture($instance, $policy);
            $challenge = $this->challenge($instance, $task, $configuration, $before); $id = $challenge['challenge_id'];
            Check::query()->create(['id' => $id, 'instance_id' => $instance->id, 'policy_revision' => $policy->revision,
                'request_sha256' => hash('sha256', json_encode($challenge, JSON_THROW_ON_ERROR)), 'state' => 'running',
                'issued_at' => $challenge['issued_at'], 'deadline_at' => $challenge['deadline_at']]);
            $instance->fill(['challenge_id' => $id, 'challenge_deadline' => $challenge['deadline_at'], 'verification' => null,
                'verified_until' => null, 'revision' => $instance->revision + 1, 'policy_revision' => $policy->revision])->save();
            try {
                $receipt = $this->verifier->verify($challenge, $configuration);
                $this->gate($policy->id, 'allow_verification'); $this->scope($instance, $policy->fresh(), $policyRevision, $admin);
                if ($this->verifier->configuration($policy->id)['fingerprint'] !== $configuration['fingerprint']) throw new CloudException('verifier_changed');
                if ($this->evidence->capture($instance, $policy) !== $before || time() > $challenge['deadline_at']) throw new CloudException('acceptance_evidence_changed');
                $this->remote($instance, $task, $account);
                if (time() > $challenge['deadline_at']) throw new CloudException('acceptance_expired');
                $this->scope($instance, $policy->fresh(), $policyRevision, $admin);
                if ($this->evidence->capture($instance, $policy) !== $before) throw new CloudException('acceptance_evidence_changed');
                DB::transaction(function () use ($instance, $policy, $task, $receipt, $before, $id, $admin, $policyRevision, $configuration) {
                    $current = Instance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
                    if ($current->challenge_id !== $id || $current->revision !== $instance->revision) throw new CloudException('acceptance_evidence_changed');
                    $this->scope($instance, $policy->fresh(), $policyRevision, $admin);
                    $this->gate($policy->id, 'allow_verification');
                    if (time() > $instance->challenge_deadline || $this->evidence->capture($instance, $policy) !== $before
                        || $this->verifier->configuration($policy->id)['fingerprint'] !== $configuration['fingerprint']) throw new CloudException('acceptance_evidence_changed');
                    $resource = app(MachineInstanceOwnership::class)->register($policy, $instance, $task);
                    $instance->fill(['resource_id' => $resource->id, 'verification' => $receipt + ['context' => $before],
                        'verified_until' => time() + 120, 'reason' => null, 'challenge_id' => null, 'challenge_deadline' => null,
                        'status' => in_array($instance->status, ['active', 'retained'], true) ? $instance->status : 'verified'])->save();
                    Check::query()->whereKey($id)->update(['state' => 'passed', 'finished_at' => time(), 'receipt_sha256' => $receipt['receipt_sha256']]);
                });
            } catch (\Throwable $error) {
                $reason = $error instanceof CloudException ? $error->getMessage() : 'acceptance_failed';
                Instance::query()->whereKey($instance->id)->where('challenge_id', $id)->where('revision', $instance->revision)
                    ->update(['reason' => $reason, 'challenge_id' => null, 'challenge_deadline' => null, 'verification' => null, 'verified_until' => null]);
                Check::query()->whereKey($id)->update(['state' => 'failed', 'finished_at' => time(), 'reason' => $reason]);
            }
            $this->pruneChecks($instance->id, $id);
            if ($task->replacement_id) app(MachineReplacementService::class)->sync($task->fresh());
            return $instance->fresh()->toArray();
        });
    }

    private function diagnose(Instance $initial, int $policyRevision, int $revision, int $admin): array
    {
        return $this->locked($initial->policy_id, function ($policy) use ($initial, $policyRevision, $revision, $admin) {
            $this->gate($policy->id, 'allow_verification'); $instance = $initial->fresh();
            if ($instance->revision !== $revision) throw new CloudException('config_changed');
            [$task, $account] = $this->diagnosticScope($instance, $policy, $policyRevision, $admin);
            if (Check::query()->where('instance_id', $instance->id)->where('state', 'running')->where('deadline_at', '>', time())->exists())
                throw new CloudException('acceptance_pending');
            $configuration = $this->verifier->configuration($policy->id);
            $this->remote($instance, $task, $account); $before = $this->evidence->capture($instance, $policy);
            $challenge = $this->challenge($instance, $task, $configuration, $before);
            $check = Check::query()->create(['id' => $challenge['challenge_id'], 'instance_id' => $instance->id,
                'policy_revision' => $policy->revision, 'request_sha256' => hash('sha256', json_encode($challenge, JSON_THROW_ON_ERROR)),
                'state' => 'running', 'issued_at' => $challenge['issued_at'], 'deadline_at' => $challenge['deadline_at']]);
            try {
                $receipt = $this->verifier->verify($challenge, $configuration);
                $this->gate($policy->id, 'allow_verification'); $this->diagnosticScope($instance, $policy->fresh(), $policyRevision, $admin);
                $this->remote($instance, $task, $account);
                if (time() > $challenge['deadline_at'] || $this->verifier->configuration($policy->id)['fingerprint'] !== $configuration['fingerprint']
                    || !MachineIntentJson::same($before, $this->evidence->capture($instance, $policy))) throw new CloudException('acceptance_evidence_changed');
                DB::transaction(function () use ($check, $instance, $policy, $policyRevision, $admin, $before, $receipt, $configuration) {
                    $current = Check::query()->whereKey($check->id)->lockForUpdate()->firstOrFail();
                    $this->gate($policy->id, 'allow_verification'); $this->diagnosticScope($instance, $policy->fresh(), $policyRevision, $admin);
                    if ($current->state !== 'running' || time() > $current->deadline_at
                        || $this->verifier->configuration($policy->id)['fingerprint'] !== $configuration['fingerprint']
                        || !MachineIntentJson::same($before, $this->evidence->capture($instance, $policy))) throw new CloudException('acceptance_evidence_changed');
                    $current->fill(['state' => 'passed', 'finished_at' => time(), 'receipt_sha256' => $receipt['receipt_sha256']])->save();
                });
            } catch (\Throwable $error) {
                $reason = $error instanceof CloudException && preg_match('/^[a-z_]{1,60}$/D', $error->getMessage()) ? $error->getMessage() : 'acceptance_failed';
                Check::query()->whereKey($check->id)->where('state', 'running')->update(['state' => 'failed', 'finished_at' => time(), 'reason' => $reason]);
            }
            $this->pruneChecks($instance->id, $check->id);
            return $instance->fresh()->toArray() + ['protocol_diagnostic' => $check->fresh()->only(['id', 'state', 'issued_at', 'finished_at', 'reason'])];
        });
    }

    private function pruneChecks(int $instance, string $current): void
    {
        $old = Check::query()->where('instance_id', $instance)->where('id', '!=', $current)->latest('issued_at')->orderByDesc('id')->skip(99)->take(100)->pluck('id');
        Check::query()->whereIn('id', $old)->delete();
    }

    private function challenge(Instance $instance, Task $task, array $configuration, array $before): array
    {
        $frames = [random_bytes(32), random_bytes(32), random_bytes(32)];
        return ['schema' => 1, 'challenge_id' => bin2hex(random_bytes(16)), 'issued_at' => time(), 'deadline_at' => time() + 45,
            'profile' => $configuration['profile'], 'task_id' => $task->id, 'installation_id' => $instance->installation_id,
            'target_ip' => $instance->ip, 'configuration_fingerprint' => $before['configuration_fingerprint'], 'session' => $before['session'],
            'binary_sha256' => $instance->binary_sha256, 'nodes' => $before['nodes'], 'echo_frames' => array_map('base64_encode', $frames),
            'echo_sha256' => hash('sha256', implode('', $frames))];
    }

    public function scope(Instance $instance, Policy $policy, int $revision, int $admin): array
    {
        return $this->checkedScope($instance, $policy, $revision, $admin, false);
    }

    private function diagnosticScope(Instance $instance, Policy $policy, int $revision, int $admin): array
    {
        return $this->checkedScope($instance, $policy, $revision, $admin, true);
    }

    private function checkedScope(Instance $instance, Policy $policy, int $revision, int $admin, bool $diagnostic): array
    {
        $this->actor($admin); $this->revision($policy, $revision);
        $fields = ['revision', 'policy_id', 'policy_revision', 'task_id', 'installation_id', 'release_id', 'binary_sha256', 'version',
            'ip', 'resource_id', 'active_policy_id', 'status', 'verification', 'verified_until', 'challenge_id', 'challenge_deadline'];
        $stored = $instance->fresh();
        if (!$stored || !MachineIntentJson::same($stored->only($fields), $instance->only($fields))) throw new CloudException('acceptance_evidence_changed');
        if ($instance->policy_id !== $policy->id) throw new CloudException('ownership_mismatch');
        $task = Task::query()->findOrFail($instance->task_id);
        if ($diagnostic && MachineFailoverAgentOnly::forTask($task)) throw new CloudException('invalid_node_group');
        $completedDiagnostic = $diagnostic && $task->status === 'accepted';
        if ($completedDiagnostic) $this->completedDiagnostic($instance, $policy, $task, $admin);
        $account = $this->task($policy, $task, !$completedDiagnostic);
        if (isset($task->payload['isolated_acceptance'])) {
            app(MachineIsolatedAcceptance::class)->assertTask($task);
            if ($task->payload['isolated_acceptance']['release_id'] !== $instance->release_id) throw new CloudException('isolated_release_mismatch');
        }
        $release = $this->release($instance->release_id);
        if (strtolower($release->binary_sha256) !== $instance->binary_sha256 || $release->version !== $instance->version) throw new CloudException('release_changed');
        $this->exclusive($policy, $instance->installation_id);
        return [$task, $account];
    }

    private function completedDiagnostic(Instance $instance, Policy $policy, Task $task, int $admin): void
    {
        if (MachineFailoverWorkflow::forTask($task) !== MachineFailoverWorkflow::READINESS) throw new CloudException('native_lineage_changed');
        $attempt = \App\Models\MachineFailoverAttempt::query()->findOrFail($task->payload['coordinated_attempt']);
        $member = \App\Models\MachineFailoverExecutionMember::query()->findOrFail($attempt->execution_member_id);
        $run = \App\Models\MachineFailoverExecution::query()->findOrFail($member->execution_id);
        $bridge = app(MachineFailoverNativeBridge::class);
        if ($run->admin_id !== $admin || $member->phase !== 'completed' || $attempt->status !== 'completed'
            || !$bridge->bindingCurrent($attempt, $task) || $instance->active_policy_id !== $policy->id || $instance->status !== 'active'
            || ($task->evidence['dns_changed'] ?? null) !== true || ($task->evidence['acceptance_instance_id'] ?? null) !== $instance->id)
            throw new CloudException('native_lineage_changed');
        app(MachineInstanceReadiness::class)->record($instance, $policy, $task, true);
        if (isset($member->payload['dns_source'])) {
            if (!app(MachineNativeDnsAdmission::class)->completionCurrent($attempt, $task)) throw new CloudException('native_receipt_mismatch');
            return;
        }
        $transition = \App\Models\MachineDnsTransition::query()->find($task->evidence['dns_transition_id'] ?? '');
        $record = $transition ? \App\Models\MachineOwnedDns::query()->find($transition->dns_id) : null;
        if (!$transition || $transition->state !== 'verified' || !$bridge->transitionCurrent($attempt, $task, $transition)
            || !$record || $record->active_instance_id !== $instance->id || $record->ip !== $instance->ip || $record->status !== 'live'
            || $record->revision !== $transition->dns_revision + 1 || $record->marker !== ($member->payload['dns']['marker'] ?? null)
            || $record->record_id !== ($member->payload['dns']['record_id'] ?? null) || $record->zone !== ($member->payload['dns']['zone'] ?? null)
            || $record->hostname !== $policy->dns_hostname || $record->credential_id !== $policy->dns_credential_id
            || $record->credential_revision !== $policy->dns_credential_revision)
            throw new CloudException('native_receipt_mismatch');
    }

    public function requireDnsReady(Instance $instance, Policy $policy, int $admin): void
    {
        $task = Task::query()->findOrFail($instance->task_id);
        if (MachineFailoverWorkflow::forTask($task) === MachineFailoverWorkflow::READINESS) {
            app(MachineInstanceReadiness::class)->requireReady($instance, $policy, $admin);
        } else $this->requireVerified($instance, $policy, $admin);
    }

    public function requireVerified(Instance $instance, Policy $policy, int $admin): void
    {
        [$task, $account] = $this->scope($instance, $policy, $policy->revision, $admin);
        if (MachineFailoverAgentOnly::forTask($task)) throw new CloudException('invalid_node_group');
        if ($instance->policy_revision !== $policy->revision || !$instance->resource_id || $instance->verified_until <= time()
            || empty($instance->verification['cleanup_complete']) || empty($instance->verification['context'])
            || ($instance->verification['verifier_fingerprint'] ?? null) !== $this->verifier->configuration($policy->id)['fingerprint']
            || !MachineIntentJson::same($this->evidence->capture($instance, $policy), $instance->verification['context'])) throw new CloudException('acceptance_expired');
        $this->remote($instance, $task, $account);
        $resource = MachineCloudResource::query()->find($instance->resource_id);
        if (!$resource || $resource->provider !== $account->provider || $resource->account_id !== $task->account_id || $resource->external_id !== $task->external_id
            || $resource->provider_created_at !== $task->provider_created_at || $resource->machine_id !== $policy->machine_id
            || $resource->installation_id !== $instance->installation_id || $resource->auto_boot || $resource->armed || $resource->active_task_id
            || $instance->verified_until <= time() || !MachineIntentJson::same($this->evidence->capture($instance, $policy), $instance->verification['context'])) throw new CloudException('acceptance_expired');
        $this->scope($instance, $policy->fresh(), $policy->revision, $admin);
    }

    public function gate(int $policy, string $key): void
    {
        if (in_array($key, ['allow_readiness', 'allow_dns'], true) && MachineFailoverOperatorPermit::current()?->allowsPolicy($policy)) return;
        if (config('machine_acceptance.' . $key) !== true || !in_array($policy, config('machine_acceptance.allowed_policy_ids', []), true)) throw new CloudException('acceptance_disabled');
    }

    public function locked(int $policyId, callable $work): mixed
    {
        if (!$this->available()) throw new CloudException('migration_required');
        return MachineFailoverDomainState::lock('machine-failover:write', 120)->block(2, function () use ($policyId, $work) {
            $policy = Policy::query()->findOrFail($policyId);
            if ($policy->credential_group_id !== null) return app(MachineCloudGroupService::class)->withGroup($policy->credential_group_id, fn () => $work($policy->fresh()));
            return MachineFailoverDomainState::lock('machine-cloud:account:' . $policy->account_id, 120)->block(2, fn () => $work($policy->fresh()));
        });
    }

    private function task(Policy $policy, Task $task, bool $assertNative = true): MachineCloudAccount
    {
        if ($assertNative && isset($task->payload['coordinated_attempt'])) app(MachineFailoverNativeBridge::class)->assertTask($task);
        $credentials = app(MachineFailoverCredentials::class);
        $machine = ServerMachine::query()->find($policy->machine_id); $account = MachineCloudAccount::query()->find($task->account_id);
        $plan = $task->payload['plan'];
        if (!$policy->isolation_confirmed || !$machine || !$machine->is_active || !$account || $account->provider !== ($plan['provider'] ?? 'linode')
            || !$credentials->owns($policy, $task) || $task->machine_id !== $policy->machine_id || $task->slot !== $policy->slot
            || $account->revision !== $task->account_revision || (!$credentials->grouped($policy) && $policy->account_revision !== $account->revision)
            || !hash_equals($task->machine_authority, hash('sha256', (string) $machine->token))
            || !hash_equals($policy->machine_authority, $task->machine_authority)) throw new CloudException('ownership_mismatch');
        $request = $task->payload['request'];
        if ($credentials->grouped($policy)) $credentials->assertPlan($plan, false);
        foreach (array_merge(['machine_id', 'slot', 'region', 'size', 'image'], $credentials->grouped($policy) ? [] : ['account_id']) as $key) if (($plan[$key] ?? null) !== $policy->{$key}) throw new CloudException('ownership_mismatch');
        if (!in_array($task->status, ['awaiting_acceptance', 'accepted'], true) || !$task->dispatched_at || !$task->external_id || !$task->provider_created_at
            || $task->bootstrap_state !== 'succeeded' || ($plan['source_ref'] ?? null) !== []
            || !in_array($task->marker, $request['tags'] ?? [], true)
            || ($plan['panel_origin'] ?? null) !== app(ProvisionBootstrap::class)->configuredOrigin()) throw new CloudException('candidate_not_ready');
        return $account;
    }

    private function remote(Instance $instance, Task $task, MachineCloudAccount $account): void
    {
        $snapshot = $this->cloud->client($account, $task->payload['plan'])->reconcile($account, $task->payload['request'], $task->dispatched_at);
        if (!$snapshot || $snapshot['external_id'] !== $task->external_id || $snapshot['provider_created_at'] !== $task->provider_created_at
            || $snapshot['status'] !== 'running' || !in_array($instance->ip, $snapshot['public_ips'], true)) throw new CloudException('provider_identity_changed');
    }

    private function release(int $id): ServerMachineRelease
    {
        if (!Schema::hasTable('v2_server_machine_release')) throw new CloudException('release_unavailable');
        $release = ServerMachineRelease::query()->find($id);
        if (!$release || $release->component !== 'kelinode-rs' || $release->status !== 'active' || $release->platform !== 'linux-x86_64'
            || !preg_match('/^[a-f0-9]{64}$/Di', $release->binary_sha256 ?? '')) throw new CloudException('release_unavailable');
        return $release;
    }

    private function exclusive(Policy $policy, string $candidate): void
    {
        app(MachineInstanceOwnership::class)->assertExclusive($policy, $candidate);
    }
    private function revision(Policy $policy, int $revision): void { if ($policy->revision !== $revision) throw new CloudException('config_changed'); }
    public function actor(int $admin): void
    {
        $user = User::query()->find($admin, ['id', 'is_admin', 'banned']);
        if (!$user || !$user->is_admin || $user->banned) throw new CloudException('permission_revoked');
    }
}
