<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudResource;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverHandoverGrant;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedDns;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Provision the first instance into an explicitly authorized empty member, without DNS authority. */
final class MachineFailoverInitialSource
{
    public const STEP = 'initial_source_owned';

    public function __construct(private MachineFailoverServiceRegistry $registry, private MachineAddressInventory $reports) {}

    public function advance(int $service): array
    {
        $grant = $this->grant($service);
        $intent = $this->registry->locked(function () use ($grant) {
            [$policy, $pin] = $this->context($grant);
            $request = substr(hash('sha256', MachineIntentJson::encode(['initial-source-v1', $pin])), 0, 32);
            $found = Task::query()->where('machine_id', $policy->machine_id)->orderBy('id')->limit(2)->get();
            if ($found->isNotEmpty()) {
                if ($found->count() !== 1 || !MachineIntentJson::same($found[0]->payload['initial_source'] ?? null, $pin))
                    throw new CloudException('initial_source_not_empty');
                return ['task' => $found[0]];
            }
            $this->emptySlot($policy);
            return ['plan' => $this->plan($policy), 'request' => $request, 'pin' => $pin];
        });
        // The provisioner rechecks the pin inside its slot and account locks; do not hold the registry lock across it.
        $task = $intent['task'] ?? Task::query()->findOrFail(app(MachineProvisionService::class)
            ->queueInitialSource($intent['plan'], $intent['request'], $grant['admin_id'], $intent['pin'])['id']);
        if (!in_array($task->status, Task::TERMINAL, true)) app(MachineProvisionService::class)->process($task->id);
        $task->refresh();
        if ($task->status === 'awaiting_acceptance') $this->accept($task);
        return ['task_id' => $task->id, 'status' => $task->fresh()->status, 'dns_changed' => false];
    }

    public function assertTask(Task $task): Policy
    {
        $pin = $task->payload['initial_source'];
        $grant = $this->grant($pin['grant']['service_id']);
        [$policy, $expected] = $this->context($grant);
        if (!MachineIntentJson::same($pin, $expected) || $grant['admin_id'] !== $task->admin_id
            || !MachineIntentJson::same($task->payload['plan'], $this->plan($policy, $task)))
            throw new CloudException('initial_source_scope_changed');
        $this->emptySlot($policy, $task);
        return $policy;
    }

    private function accept(Task $task): void
    {
        $this->assertTask($task);
        $account = app(MachineFailoverCredentials::class)->assertPlan($task->payload['plan'], false, false);
        $observed = app(MachineProvisionProviders::class)->client($account, $task->payload['plan'])
            ->reconcile($account, $task->payload['request'], $task->dispatched_at);
        if (!$observed || $observed['external_id'] !== $task->external_id || $observed['provider_created_at'] !== $task->provider_created_at
            || $observed['status'] !== 'running') throw new CloudException('provider_identity_changed');
        $this->registry->locked(fn () => DB::transaction(function () use ($task, $observed) {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($task->status === 'accepted') return;
            if ($task->status !== 'awaiting_acceptance' || time() >= $task->deadline_at || $task->bootstrap_state !== 'succeeded'
                || $task->external_id !== $observed['external_id'] || $task->provider_created_at !== $observed['provider_created_at'])
                throw new CloudException('candidate_not_ready');
            $policy = $this->assertTask($task); $pin = $task->payload['initial_source'];
            $ips = $task->public_ips ?? [];
            if (array_diff($ips, $observed['public_ips']) || array_diff($observed['public_ips'], $ips))
                throw new CloudException('provider_identity_changed');
            $ips = array_values(array_filter($ips, fn ($ip) => MachineEntryProbe::publicIp($ip) === $ip && !str_contains($ip, ':')));
            if (count($ips) !== 1) throw new CloudException('candidate_address_mismatch');
            $instance = new Instance(['policy_id' => $policy->id, 'policy_revision' => $policy->revision,
                'task_id' => $task->id, 'installation_id' => $task->installation_id, 'release_id' => $pin['release']['id'],
                'binary_sha256' => $pin['release']['binary_sha256'], 'version' => $pin['release']['version'], 'ip' => $ips[0]]);
            $evidence = app(MachineAcceptanceEvidence::class)->capture($instance, $policy);
            $ownership = app(MachineInstanceOwnership::class);
            $resource = $ownership->register($policy, $instance, $task);
            $instance->fill(['resource_id' => $resource->id, 'active_policy_id' => $policy->id, 'status' => 'active'])->save();
            $ownership->assertExclusive($policy);
            $task->fill(['status' => 'accepted', 'reason' => null, 'finished_at' => time(),
                'evidence' => array_replace($task->evidence ?? [], ['initial_source_verified' => true, 'initial_source_session' => $evidence['session']])])->save();
            DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id' => $task->id, 'state' => 'accepted', 'reason' => '', 'created_at' => time()]);
        }));
    }

    private function grant(int $service): array
    {
        $grant = config('machine_failover.initial_sources.' . $service);
        if (config('machine_failover.admission_enabled') !== true || config('machine_provision.allow_live') !== true
            || !is_array($grant) || count($grant) !== 6) throw new CloudException('initial_source_not_authorized');
        foreach (['service_id', 'service_revision', 'member_id', 'release_id', 'admin_id', 'expires_at'] as $name)
            if (!is_int($grant[$name] ?? null) || $grant[$name] < 1) throw new CloudException('initial_source_not_authorized');
        if ($grant['service_id'] !== $service || $grant['expires_at'] <= time() || $grant['expires_at'] > time() + 7200)
            throw new CloudException('initial_source_not_authorized');
        return $grant;
    }

    private function context(array $grant): array
    {
        $this->registry->actor($grant['admin_id']);
        $scope = $this->registry->snapshot($grant['service_id'], $grant['service_revision']);
        $member = collect($scope['members'])->firstWhere('id', $grant['member_id']);
        if (!$member || !str_starts_with($member['policy']['slot'], 'independent:') || !$member['policy']['isolation_confirmed']
            || !in_array($member['machine_id'], config('machine_provision.allowed_test_machine_ids', []), true)
            || !MachineFailoverAgentOnly::unbound($member['machine_id'])
            || MachineFailoverExecution::query()->where('service_id', $grant['service_id'])->where('status', 'running')->exists()
            || (Schema::hasTable(MachineFailoverHandoverGrant::TABLE) && MachineFailoverHandoverGrant::query()->where('service_id', $grant['service_id'])
                ->whereNotNull('writer_slot')->whereNull('revoked_at')->where('expires_at', '>', time())->exists()))
            throw new CloudException('initial_source_scope_changed');
        $policy = Policy::query()->findOrFail($member['policy_id']);
        $release = ServerMachineRelease::query()->find($grant['release_id']);
        if (!$release || $release->status !== 'active' || $release->component !== 'kelinode-rs' || $release->platform !== 'linux-x86_64'
            || !preg_match('/^[a-f0-9]{64}$/D', $release->binary_sha256 ?? '')) throw new CloudException('release_unavailable');
        return [$policy, ['grant' => $grant, 'context' => $this->registry->fingerprint($scope),
            'policy_id' => $policy->id, 'policy_revision' => $policy->revision, 'release' => $release->only(['id', 'version', 'binary_sha256', 'sha256'])]];
    }

    private function emptySlot(Policy $policy, ?Task $own = null): void
    {
        $machine = ServerMachine::query()->findOrFail($policy->machine_id);
        $rows = $this->reports->snapshots([$machine], true)[$machine->id] ?? [];
        if ($own?->dispatched_at) unset($rows[$own->installation_id]);
        if ($rows || Instance::query()->where('policy_id', $policy->id)->exists()
            || (Schema::hasTable('v2_machine_owned_dns') && MachineOwnedDns::query()->where('policy_id', $policy->id)->exists())
            || MachineCloudResource::query()->where('machine_id', $machine->id)->exists()
            || Task::query()->where('machine_id', $machine->id)->when($own, fn ($q) => $q->where('id', '!=', $own->id))->exists()
            || (Schema::hasTable('v2_machine_dns_binding') && DB::table('v2_machine_dns_binding')->where('machine_id', $machine->id)->exists()))
            throw new CloudException('initial_source_not_empty');
    }

    private function plan(Policy $policy, ?Task $task = null): array
    {
        if ($policy->credential_group_id && !$task?->dispatched_at) app(MachineCloudCatalog::class)->validateSavedTemplate($policy);
        if (!$task && app(MachineProvisionLimits::class)->policyReached($policy)) throw new CloudException('daily_budget');
        return ProvisionPlan::normalize(app(MachineFailoverCredentials::class)->context($policy, $task)
            + $policy->only(['machine_id', 'slot', 'region', 'size', 'image', 'monthly_limit_usd'])
            + ['panel_origin' => app(ProvisionBootstrap::class)->configuredOrigin(), 'authorized_keys' => []]);
    }
}
