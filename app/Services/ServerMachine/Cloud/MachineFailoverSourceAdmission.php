<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverHandoverGrant;
use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverPolicy;
use App\Models\MachineFailoverRun;
use App\Models\MachineFailoverService;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease;
use App\Services\ServerMachine\MachineFailoverSourceReports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Local, service-scoped source registration. Never provisions or changes DNS. */
final class MachineFailoverSourceAdmission
{
    private const SLOT = 'adopted-operator:';

    public function __construct(private MachineFailoverServiceRegistry $registry, private MachineFailoverExistingSource $sources) {}

    public static function managed(MachineFailoverPolicy $policy): bool
    {
        return str_starts_with((string) $policy->slot, self::SLOT);
    }

    public static function sourceReleaseMatches(MachineOwnedInstance $instance, MachineProvisionTask $task, ?ServerMachineRelease $release): bool
    {
        if ($release) return $release->component === 'kelinode-rs' && $release->binary_sha256 === $instance->binary_sha256
            && $release->version === $instance->version;
        $seal = $task->evidence['operator_source_artifact'] ?? null;
        return $instance->release_id === 0 && str_starts_with((string) $task->slot, self::SLOT)
            && $task->reason === MachineProvisionTask::EXISTING_SOURCE_ADOPTED && $task->dispatched_at === null
            && is_string($seal) && hash_equals($seal, self::seal($task, $instance->resource_id, $instance->version, $instance->binary_sha256));
    }

    private static function seal(MachineProvisionTask $task, int $resource, string $version, string $binary): string
    {
        $key = config('app.key');
        if (!is_string($key) || strlen($key) < 32) throw new CloudException('source_release_unverified');
        $identity = [$task->id, $task->machine_id, $task->installation_id, $task->account_id, $task->external_id,
            $task->provider_created_at, $resource, $version, $binary];
        return hash_hmac('sha256', 'operator-source-only:' . MachineIntentJson::encode($identity), $key);
    }

    public function review(array $scope): array
    {
        [$identity, $member, $policy, , , , $ip] = $this->context($scope);
        $remote = $this->sources->inspect($policy->machine_id, $policy->id, $ip);
        if (!hash_equals($identity['source_proof'], $remote['proof'])) throw new CloudException('source_identity_changed');
        return ['service_id' => $member->service_id, 'service_revision' => $scope['service_revision'],
            'member_id' => $member->id, 'machine_id' => $member->machine_id, 'provider' => $remote['provider'],
            'scope_sha256' => MachineFailoverHandoverEvidence::hash($identity)];
    }

    public function admit(array $scope, string $expected): array
    {
        $checked = $this->review($scope);
        if (!hash_equals($checked['scope_sha256'], $expected)) throw new CloudException('source_identity_changed');
        return $this->admitReviewed($scope, $expected);
    }

    public function admitConfigured(array $scope): array
    {
        return $this->admitReviewed($scope, $this->review($scope)['scope_sha256']);
    }

    public function rebind(array $input, int $admin): array
    {
        $keys = ['service_id', 'expected_revision', 'member_id', 'policy_id', 'policy_revision', 'machine_id', 'generation'];
        foreach ($keys as $key) {
            if (!is_int($input[$key] ?? null) || $input[$key] < ($key === 'generation' ? 0 : 1))
                throw new CloudException('invalid_members');
        }
        $proof = $input['existing_source_proof'] ?? null;
        if (array_diff(array_keys($input), [...$keys, 'mode', 'existing_source_proof'])
            || !is_string($proof) || !preg_match('/^[a-f0-9]{64}$/D', $proof)) throw new CloudException('source_identity_unverified');
        $scope = ['service_id' => $input['service_id'], 'service_revision' => $input['expected_revision'],
            'admin_id' => $admin, 'member_id' => $input['member_id'], 'machine_id' => $input['machine_id']];
        $this->registry->actor($admin);
        $this->rebindTarget($input, false);
        // Never hold the writer lock over the provider read. Recheck the proof and both revisions under lock.
        $this->sources->verifyRebind($input['machine_id'], $input['service_id'], $proof);
        return $this->admitReviewed($scope, $proof, $input);
    }

    private function rebindTarget(array $input, bool $lock): array
    {
        $id = $input['service_id'];
        $service = MachineFailoverService::query()->useWritePdo()->findOrFail($id);
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $id);
        $state = ($lock ? $auto->lockForUpdate() : $auto)->first();
        if ($state?->enabled) throw new CloudException('rebind_auto_enabled');
        if ($service->revision !== $input['expected_revision'] || (int) ($state->generation ?? 0) !== $input['generation'])
            throw new CloudException('config_changed');
        $members = MachineFailoverMember::query()->useWritePdo()->where('service_id', $id);
        $member = ($lock ? $members->lockForUpdate() : $members)->find($input['member_id']);
        $policies = MachineFailoverPolicy::query()->useWritePdo();
        $old = ($lock ? $policies->lockForUpdate() : $policies)->find($input['policy_id']);
        if (!$member?->enabled || !$old || $member->policy_id !== $old->id || $member->policy_revision !== $old->revision
            || $old->revision !== $input['policy_revision'] || $member->machine_id !== $old->machine_id
            || $member->machine_id === $input['machine_id']) throw new CloudException('member_policy_changed');
        // A deployment may dedicate a source to a separate, installation-pinned report channel.
        if (class_exists(MachineFailoverSourceReports::class)) {
            $reports = app(MachineFailoverSourceReports::class);
            if ($reports->targetsMachine($old->machine_id) || $reports->targetsMachine($input['machine_id']))
                throw new CloudException('machine_in_use');
        }
        $first = array_column($service->pending_members ?? [], 'first_task_id');
        if ($state?->scan_ticket !== null || $member->auto_task_id !== null || $member->credential_wait_task_id !== null
            || MachineFailoverOperatorRequests::pendingForService($id, $lock)
            || ($first && MachineProvisionTask::query()->whereIn('id', $first)->whereNull('dispatched_at')
                ->whereIn('status', ['failed','cancelled'])->count() !== count($first))
            || MachineFailoverRun::query()->where('service_id', $id)->where('status', 'running')->exists()
            || MachineFailoverHandoverGrant::query()->where('service_id', $id)->whereNotNull('writer_slot')->exists()
            || MachineProvisionTask::query()->whereIn('machine_id', [$old->machine_id, $input['machine_id']])
                ->whereNotIn('status', ['accepted', 'failed', 'cancelled'])->exists()
            || (Schema::hasTable('v2_machine_failover_dns_run') && DB::table('v2_machine_failover_dns_run')
                ->where('service_id', $id)->where('status', 'running')->exists())) throw new CloudException('task_active');
        if (MachineFailoverExecution::query()->where('service_id', $id)->exists())
            app(MachineFailoverHandover::class)->assertSettledForManaged($id);
        if ($old->dns_scope || $old->dns_credential_id || app(MachineFailoverManagedDns::class)->find($id)
            || (Schema::hasTable('v2_machine_failover_dns_slot') && DB::table('v2_machine_failover_dns_slot')
                ->where('member_id', $member->id)->exists())) throw new CloudException('rebind_dns_bound');
        if (MachineFailoverMember::query()->where('machine_id', $input['machine_id'])->where('service_id', '!=', $id)->exists())
            throw new CloudException('member_in_use');
        if (MachineFailoverMember::query()->where('machine_id', $input['machine_id'])->where('name', $member->name)->exists()
            || collect($service->pending_members ?? [])->contains(fn ($row) => $row['policy']['machine_id'] === $input['machine_id']
                && $row['policy']['name'] === $member->name)) throw new CloudException('duplicate_member');
        if (collect($service->pending_members ?? [])->contains(fn ($row) => $row['policy']['machine_id'] === $old->machine_id)
            && !MachineFailoverMember::query()->where('machine_id', $old->machine_id)->where('id', '!=', $member->id)->exists())
            throw new CloudException('rebind_pending_peer');
        return [$member, $old];
    }

    private function stageRebind(array $input, int $admin): void
    {
        [$member, $old] = $this->rebindTarget($input, true);
        $machine = ServerMachine::query()->lockForUpdate()->findOrFail($input['machine_id']);
        $instances = MachineOwnedInstance::query()->where('policy_id', $old->id)->lockForUpdate()->get();
        $active = $instances->where('status', 'active')->first();
        if ($instances->isEmpty() && MachineFailoverExistingSource::isDraft($old)) {
            $next = $old;
        } else {
            if (!$active || $active->active_policy_id !== $old->id || $active->policy_revision !== $old->revision
                || !$active->resource_id || $instances->where('status', '!=', 'absent')->count() !== 1)
                throw new CloudException('source_ownership_unverified');
            app(MachineInstanceOwnership::class)->assertExclusive($old);
            // A new policy keeps old task IDs, observations and ownership receipts scoped to the original installation.
            $next = $old->replicate();
        }
        $next->fill(['revision' => $next->exists ? $old->revision + 1 : 1, 'machine_id' => $machine->id,
            'machine_authority' => hash('sha256', (string) $machine->token), 'isolation_confirmed' => false,
            'slot' => MachineFailoverExistingSource::slot($input['existing_source_proof']), 'updated_by' => $admin])->save();
        if ($active) {
            $receipt = ['service_id' => $member->service_id, 'member_id' => $member->id, 'to_policy_id' => $next->id,
                'admin_id' => $admin, 'at' => time()];
            $active->fill(['status' => 'detached', 'active_policy_id' => null, 'revision' => $active->revision + 1,
                'verification' => array_merge($active->verification ?? [], ['rebind' => $receipt])])->save();
        }
        // The replacement is an admitted source, not a continuation of the old first-instance task.
        if ($member->auto_joined_at !== null) $member->auto_joined_at = null;
        $member->fill(['machine_id' => $machine->id, 'policy_id' => $next->id, 'policy_revision' => $next->revision])->save();
    }

    private function admitReviewed(array $scope, string $expected, ?array $change = null): array
    {
        return $this->registry->locked(function () use ($scope, $expected, $change) {
            return DB::transaction(function () use ($scope, $expected, $change) {
                MachineFailoverService::query()->whereKey($scope['service_id'])->lockForUpdate()->firstOrFail();
                if ($change) $this->stageRebind($change, $scope['admin_id']);
                [$identity, $member, $policy, $resource, $account, $release, $ip, $plan] = $this->context($scope, true, $change !== null);
                $hash = MachineFailoverHandoverEvidence::hash($identity);
                if (!hash_equals($change ? $identity['source_proof'] : $hash, $expected))
                    throw new CloudException('source_identity_changed');
                $expected = $hash;
                $id = (string) Str::uuid();
                $slot = self::SLOT . $id;
                $policy->fill(['slot' => $slot, 'revision' => $policy->revision + 1,
                    'updated_by' => $scope['admin_id'], 'isolation_confirmed' => true])->save();
                $member->fill(['policy_revision' => $policy->revision])->save();
                $service = MachineFailoverService::query()->findOrFail($member->service_id);
                $service->fill(['revision' => $service->revision + 1, 'updated_by' => $scope['admin_id']])->save();
                $plan += ['machine_id' => $policy->machine_id, 'slot' => $slot, 'region' => $resource->region,
                    'size' => $resource->size, 'image' => $policy->image];
                $task = MachineProvisionTask::query()->create(['id' => $id, 'request_key' => $expected, 'admin_id' => $scope['admin_id'],
                    'account_id' => $account->id, 'account_revision' => $account->revision, 'machine_id' => $policy->machine_id,
                    'machine_authority' => $policy->machine_authority, 'slot' => $slot, 'installation_id' => $resource->installation_id,
                    'callback_hash' => hash('sha256', random_bytes(32)), 'marker' => $slot,
                    'plan_hash' => MachineFailoverHandoverEvidence::hash($plan), 'payload' => ['plan' => $plan],
                    'external_id' => $resource->external_id, 'provider_created_at' => $resource->provider_created_at, 'public_ips' => [$ip],
                    'status' => 'accepted', 'reason' => MachineProvisionTask::EXISTING_SOURCE_ADOPTED,
                    'deadline_at' => time(), 'finished_at' => time(), 'evidence' => ['operator_source_scope' => $expected, 'retained_source' => true]]);
                if ($release['id'] === 0) {
                    $task->fill(['evidence' => $task->evidence + ['operator_source_artifact' =>
                        self::seal($task, $resource->id, $release['version'], $release['binary_sha256'])]])->save();
                }
                // A private source artifact is identity evidence, never an installable release.
                MachineOwnedInstance::query()->create(['policy_id' => $policy->id, 'policy_revision' => $policy->revision,
                    'task_id' => $task->id, 'installation_id' => $resource->installation_id, 'resource_id' => $resource->id,
                    'release_id' => $release['id'], 'binary_sha256' => $release['binary_sha256'], 'version' => $release['version'],
                    'ip' => $ip, 'active_policy_id' => $policy->id, 'status' => 'active']);
                app(MachineInstanceOwnership::class)->assertExclusive($policy);
                if ($change) return $this->registry->present($service);
                return ['service_id' => $service->id, 'service_revision' => $service->revision, 'member_id' => $member->id,
                    'machine_id' => $policy->machine_id, 'admitted' => true, 'dispatched' => false];
            });
        });
    }

    private function context(array $scope, bool $lock = false, bool $rebinding = false): array
    {
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $this->registry->actor($scope['admin_id']);
        $snapshot = $this->registry->snapshot($scope['service_id'], $scope['service_revision']);
        $member = MachineFailoverMember::query()->where('service_id', $scope['service_id'])->where('enabled', true)->find($scope['member_id']);
        if (!$member || $member->machine_id !== $scope['machine_id']
            || MachineFailoverRun::query()->where('service_id', $scope['service_id'])->where('status', 'running')->exists()
            || MachineFailoverHandoverGrant::query()->whereNotNull('writer_slot')->exists())
            throw new CloudException('operator_scope_changed');
        // A rebind already checked settlement under this transaction before moving the member.
        if (!$rebinding && MachineFailoverExecution::query()->where('service_id', $scope['service_id'])->exists()) {
            if (!MachineFailoverMember::query()->where('service_id', $member->service_id)->where('machine_id', $member->machine_id)
                ->where('id', '!=', $member->id)->exists()) throw new CloudException('operator_scope_changed');
            app(MachineFailoverHandover::class)->assertSettledForManaged($member->service_id);
        }
        $policy = MachineFailoverPolicy::query()->findOrFail($member->policy_id);
        if (!MachineFailoverExistingSource::isDraft($policy) || MachineOwnedInstance::query()->where('policy_id', $policy->id)->exists())
            throw new CloudException('source_admission_not_pending');
        [$resource, $account, $proof, $ips, $runtime] = $this->sources->admissionEvidence($policy, $lock);
        $addresses = array_values(array_filter($ips, fn ($ip) => !str_contains($ip, ':')));
        if (count($addresses) !== 1 || MachineProvisionTask::query()->where('installation_id', $resource->installation_id)->exists())
            throw new CloudException('source_identity_unverified');
        $binary = $runtime['binary_sha256'] ?? null; $version = $runtime['version'] ?? null;
        $session = $runtime['observation_session'] ?? null;
        if (!is_string($version) || !is_string($binary) || !preg_match('/^[a-f0-9]{64}$/D', $binary)
            || !is_string($session) || !preg_match('/^[a-f0-9]{32}$/D', $session))
            throw new CloudException('source_release_unverified');
        $release = ServerMachineRelease::query()->where('component', 'kelinode-rs')->where('platform', 'linux-x86_64')
            ->where('status', ServerMachineRelease::STATUS_ACTIVE)->where('version', $version)->where('binary_sha256', $binary)->first();
        $trusted = $scope['source_binary_sha256'] ?? null;
        if ($trusted !== null && !hash_equals($trusted, $binary) || !$release && $trusted === null)
            throw new CloudException('source_release_unverified');
        $artifact = $release?->only(['id', 'sha256', 'binary_sha256', 'version']) ?? ['id' => 0, 'version' => $version, 'binary_sha256' => $binary];
        $credentials = app(MachineFailoverCredentials::class);
        $plan = ['account_id' => $account->id, 'provider' => $account->provider];
        if ($credentials->grouped($policy)) {
            $pool = $credentials->pool($policy->credential_group_id, $policy->provider);
            if (!$pool['accounts']->contains('id', $account->id)) throw new CloudException('ownership_mismatch');
            $plan['credential_pool'] = ['group_id' => $pool['id'], 'provider' => $account->provider,
                'fingerprint' => $pool['fingerprint'], 'account_revision' => $account->revision];
        } elseif ($policy->account_id !== $account->id || $policy->account_revision !== $account->revision) {
            throw new CloudException('ownership_mismatch');
        }
        $identity = ['scope' => $scope, 'service' => $this->registry->fingerprint($snapshot), 'source_proof' => $proof,
            'source_release' => $artifact, 'session' => $session, 'plan' => $plan];
        return [$identity, $member, $policy, $resource, $account, $artifact, $addresses[0], $plan];
    }
}
