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
use App\Models\ServerMachineRelease;
use Illuminate\Support\Facades\DB;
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

    private function admitReviewed(array $scope, string $expected): array
    {
        return $this->registry->locked(function () use ($scope, $expected) {
            return DB::transaction(function () use ($scope, $expected) {
                MachineFailoverService::query()->whereKey($scope['service_id'])->lockForUpdate()->firstOrFail();
                [$identity, $member, $policy, $resource, $account, $release, $ip, $plan] = $this->context($scope, true);
                if (!hash_equals(MachineFailoverHandoverEvidence::hash($identity), $expected))
                    throw new CloudException('source_identity_changed');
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
                return ['service_id' => $service->id, 'service_revision' => $service->revision, 'member_id' => $member->id,
                    'machine_id' => $policy->machine_id, 'admitted' => true, 'dispatched' => false];
            });
        });
    }

    private function context(array $scope, bool $lock = false): array
    {
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $this->registry->actor($scope['admin_id']);
        $snapshot = $this->registry->snapshot($scope['service_id'], $scope['service_revision']);
        $member = MachineFailoverMember::query()->where('service_id', $scope['service_id'])->where('enabled', true)->find($scope['member_id']);
        if (!$member || $member->machine_id !== $scope['machine_id']
            || MachineFailoverRun::query()->where('service_id', $scope['service_id'])->where('status', 'running')->exists()
            || MachineFailoverHandoverGrant::query()->whereNotNull('writer_slot')->exists())
            throw new CloudException('operator_scope_changed');
        if (MachineFailoverExecution::query()->where('service_id', $scope['service_id'])->exists()) {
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
