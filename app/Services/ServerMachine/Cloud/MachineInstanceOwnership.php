<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudResource;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverMember;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Node\NodeInstanceRegistry;
use App\Services\Node\NodeMachineBinding;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MachineInstanceOwnership
{
    public function register(Policy $policy, Instance $instance, MachineProvisionTask $task): MachineCloudResource
    {
        $provider = $task->payload['plan']['provider'] ?? 'linode';
        $resource = MachineCloudResource::query()->where('provider', $provider)->where('external_id', $task->external_id)->first();
        if ($resource && ($resource->account_id !== $task->account_id || $resource->provider_created_at !== $task->provider_created_at
            || ($resource->machine_id && ($resource->machine_id !== $policy->machine_id || $resource->installation_id !== $instance->installation_id))
            || $resource->auto_boot || $resource->armed || $resource->active_task_id)) throw new CloudException('resource_already_owned');
        $resource ??= new MachineCloudResource();
        $resource->fill(['account_id' => $task->account_id, 'provider' => $provider, 'external_id' => $task->external_id,
            'provider_created_at' => $task->provider_created_at, 'label' => MachineProvisionProviders::requestIdentity($provider, $task->payload['request'])['label'],
            'region' => $policy->region, 'size' => $policy->size, 'status' => 'running', 'public_ips' => $task->public_ips,
            'machine_id' => $policy->machine_id, 'installation_id' => $instance->installation_id, 'machine_authority' => $task->machine_authority,
            'observed_at' => time(), 'auto_boot' => false, 'armed' => false, 'manual_hold' => true, 'dns_hold' => true])->save();
        return $resource;
    }

    public function canUse(Policy $policy): bool
    {
        if (!Schema::hasTable('v2_machine_owned_instance') || !Instance::query()->where('policy_id', $policy->id)->exists()) return false;
        try { $this->assertExclusive($policy); return true; } catch (\Throwable) { return false; }
    }

    public function assertExclusive(Policy $policy, ?string $candidate = null): void
    {
        $machine = ServerMachine::query()->findOrFail($policy->machine_id);
        $owned = $this->verifiedInstances($policy, $machine);
        if ($owned->whereIn('status', ['detached','unbound','dns_pending'])->isNotEmpty()) throw new CloudException('ownership_mismatch');
        // Siblings share panel credentials, never ownership of each other's cloud resources.
        $peers = $this->siblings($machine, $policy->id);
        $known = $owned->concat($peers);
        $allowed = $known->pluck('installation_id')->all(); if ($candidate !== null) $allowed[] = $candidate;
        if (Schema::hasColumn('v2_machine_failover_service', 'pending_members')) {
            $staged = MachineFailoverPendingSource::siblingInstallations($policy, $machine);
            if ($candidate !== null && in_array($candidate, $staged, true)) throw new CloudException('ownership_mismatch');
            $allowed = array_merge($allowed, $staged);
        }
        if ($candidate !== null && $peers->contains('installation_id', $candidate)) throw new CloudException('ownership_mismatch');
        if (MachineCloudResource::query()->where('machine_id', $policy->machine_id)->whereNotIn('id', $known->pluck('resource_id')->filter())->exists()) throw new CloudException('machine_in_use');
        if (Schema::hasTable('v2_machine_dns_binding') && DB::table('v2_machine_dns_binding')->where('machine_id', $policy->machine_id)->exists()) throw new CloudException('machine_in_use');
        foreach ((app(MachineAddressInventory::class)->snapshots([$machine], true)[$machine->id] ?? []) as $id => $row) {
            if (($row['at'] ?? 0) >= time() - 300 && !in_array($id, $allowed, true)
                && !MachinePlannedRetry::staleReport($policy, (string) $id, (int) $row['at'])) throw new CloudException('machine_in_use');
        }
        $this->assertNodeScope($machine, $allowed, $policy);
    }

    public function siblings(ServerMachine $machine, ?int $policyId, ?int $service = null): \Illuminate\Support\Collection
    {
        if (!Schema::hasTable('v2_machine_failover_member')) return collect();
        $service ??= $policyId ? MachineFailoverMember::query()->where('policy_id', $policyId)->value('service_id') : null;
        if (!$service) return collect();
        $others = Policy::query()->where('machine_id', $machine->id)->when($policyId, fn ($q) => $q->where('id', '!=', $policyId))->get();
        if ($others->isEmpty()) return collect();
        if (!Schema::hasIndex('v2_machine_failover_member', 'failover_member_machine_policy')) throw new CloudException('machine_in_use');
        $members = MachineFailoverMember::query()->where('service_id', $service)->where('machine_id', $machine->id)->get()->keyBy('policy_id');
        $peers = collect();
        foreach ($others as $other) {
            $instances = $this->verifiedInstances($other, $machine);
            if ($members->get($other->id)?->policy_revision !== $other->revision) {
                // A former source can still report alongside a sibling. Recognize it, never make it active.
                $live = $instances->where('status', '!=', 'absent');
                $former = $live->first();
                $receipt = $former?->verification['rebind'] ?? [];
                if ($live->count() !== 1 || $former->status !== 'detached' || $former->active_policy_id !== null
                    || !$former->resource_id || $former->policy_revision !== $other->revision
                    || ($receipt['service_id'] ?? null) !== $service || !isset($receipt['member_id'])
                    || MachineFailoverMember::query()->where('policy_id', $other->id)->exists()
                    || !MachineFailoverMember::query()->where('service_id', $service)->whereKey($receipt['member_id'])->exists())
                    throw new CloudException('machine_in_use');
            }
            $peers = $peers->concat($instances);
        }
        return $peers;
    }

    private function verifiedInstances(Policy $policy, ServerMachine $machine): \Illuminate\Support\Collection
    {
        $owned = Instance::query()->where('policy_id', $policy->id)->get();
        foreach ($owned as $instance) {
            $task = MachineProvisionTask::query()->find($instance->task_id);
            if (!$task || $task->installation_id !== $instance->installation_id || $task->machine_id !== $policy->machine_id
                || !app(MachineFailoverCredentials::class)->owns($policy, $task) || $task->slot !== $policy->slot
                || !hash_equals($task->machine_authority, hash('sha256', (string) $machine->token))) throw new CloudException('ownership_mismatch');
            if ($instance->resource_id !== null) {
                $resource = MachineCloudResource::query()->find($instance->resource_id);
                if (!$resource || $resource->account_id !== $task->account_id || $resource->external_id !== $task->external_id
                    || $resource->machine_id !== $policy->machine_id || $resource->installation_id !== $instance->installation_id
                    || $resource->provider_created_at !== $task->provider_created_at) throw new CloudException('ownership_mismatch');
            }
        }
        return $owned;
    }

    private function assertNodeScope(ServerMachine $machine, array $allowed, Policy $policy): void
    {
        $bindings = NodeMachineBinding::available() ? DB::table('v2_server_machine_binding')->where('machine_id', $machine->id)->pluck('server_id') : [];
        $nodes = Server::query()->where('enabled', true)->where(fn ($query) => $query->where('machine_id', $machine->id)->orWhereIn('id', $bindings))->get(['id', 'machine_id']);
        foreach ($nodes as $node) {
            if ($node->machine_id !== $machine->id || (NodeMachineBinding::available()
                && DB::table('v2_server_machine_binding')->where('server_id', $node->id)->where('machine_id', '!=', $machine->id)->exists())) throw new CloudException('shared_node_group');
            foreach (app(NodeInstanceRegistry::class)->snapshot($node->id) as $report) {
                $seen = $report['last_seen_at'] ?? 0;
                if ($seen < time() - 300) continue;
                $id = $report['installation_id'] ?? null;
                if (($report['machine_id'] ?? null) !== $machine->id || !is_string($id)) throw new CloudException('shared_node_group');
                if (!in_array($id, $allowed, true) && (!is_int($seen) || !MachinePlannedRetry::staleReport($policy, $id, $seen)))
                    throw new CloudException('shared_node_group');
            }
        }
    }
}
