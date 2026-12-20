<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Models\MachineCloudTask as Task;
use App\Models\MachineFailoverAttempt;
use App\Models\MachineProvisionTask;
use App\Services\Node\NodeReportSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MachineCloudService
{
    private const PROVIDERS = ['linode', 'digitalocean', 'vultr'];
    public function __construct(private LinodeClient $linode, private MachineCloudHealth $health) {}
    public function provider(Account $account): CloudClient
    {
        return match ($account->provider) { 'linode' => $this->linode, 'digitalocean' => app(DigitalOceanClient::class),
            'vultr' => app(VultrClient::class), default => throw new CloudException('unsupported_provider') };
    }
    public function available(): bool
    {
        return Schema::hasTable('v2_machine_cloud_account') && Schema::hasTable('v2_machine_cloud_resource') && Schema::hasTable('v2_machine_cloud_task')
            && Schema::hasColumn('v2_machine_cloud_resource', 'provider') && Schema::hasColumn('v2_machine_cloud_task', 'provider');
    }
    private function lock(string $key, callable $work): mixed { return MachineFailoverDomainState::lock('machine-cloud:' . $key, 120)->block(2, $work); }
    public function withResource(int $id, callable $work): mixed
    {
        $initial = Resource::query()->findOrFail($id);
        return $this->lock('account:' . $initial->account_id, fn () => MachineFailoverDomainState::lock(
            MachineCandidateCleanupClient::lockKey($initial->provider, $initial->external_id), 120)->block(2,
            fn () => $this->lock('resource:' . $id, function () use ($id, $initial, $work) {
            $resource = Resource::query()->findOrFail($id);
            if ($resource->account_id !== $initial->account_id || $resource->provider !== $initial->provider
                || $resource->external_id !== $initial->external_id) throw new CloudException('identity_changed');
            $account = Account::query()->findOrFail($resource->account_id);
            if ($resource->provider !== $account->provider) throw new CloudException('identity_changed');
            return $work($resource, $account);
        })));
    }

    public function overview(): array
    {
        if (!$this->available()) return ['available' => false, 'providers' => [], 'accounts' => [], 'resources' => [], 'tasks' => []];
        $resources = Resource::inventoryQuery()->orderBy('account_id')->orderBy('id')->limit(500)->get();
        $latest = Task::query()->whereIn('id', $resources->pluck('last_task_id')->filter())->get()->keyBy('id');
        $groups = app(MachineCloudGroupService::class);
        $credentialHealth = app(MachineCloudCredentialHealth::class);
        $counts = Resource::inventoryQuery()->selectRaw('account_id, COUNT(*) AS n')->groupBy('account_id')->pluck('n', 'account_id');
        return ['available' => true, 'providers' => self::PROVIDERS, 'accounts' => Account::query()->orderBy('id')->get()->map(fn ($account) => $account->toArray()
                + ['instance_count' => (int) ($counts[$account->id] ?? 0)]
                + ($credentialHealth->available() ? ['credential_health' => $credentialHealth->status($account)] : [])),
            'cleanup_policy' => MachineCloudCleanup::policy(),
            'failover_pool' => MachineFailoverPool::settings(),
            'credential_health_available' => $credentialHealth->available(),
            'provision_limits_available' => Schema::hasColumn('v2_machine_cloud_account', 'provision_limits'),
            'groups_available' => $groups->available(), 'groups' => $groups->overview(),
            'failover_available' => app(MachineFailoverPolicyService::class)->available(),
            'orchestration_available' => app(MachineFailoverServiceRegistry::class)->available(),
            'acceptance_available' => app(MachineInstanceAcceptance::class)->available(),
            'resources' => $resources->map(fn ($resource) => $resource->toArray() + ['health' => $this->health->snapshot($resource,
                $resource->dns_hold ? (int) ($latest->get($resource->last_task_id)?->dispatched_at ?? 0) : 0)]),
            'tasks' => Task::query()->orderByDesc('id')->limit(100)->get()];
    }

    public function listSummaries(iterable $machines): array
    {
        if (!$this->available()) return [];
        $authorities = [];
        foreach ($machines as $machine) $authorities[$machine->id] = hash('sha256', (string) $machine->token);
        if (!$authorities) return [];
        $resources = Resource::query()->whereIn('machine_id', array_keys($authorities))->whereNotNull('installation_id')->get();
        $tasks = Task::query()->whereIn('id', $resources->pluck('last_task_id')->filter())->get()->keyBy('id');
        $result = [];
        foreach ($resources as $resource) {
            if (!NodeReportSource::installation($resource->installation_id)
                || !hash_equals($authorities[$resource->machine_id], (string) $resource->machine_authority)) continue;
            $task = $tasks->get($resource->last_task_id);
            // Only local, explicitly selected fields; a list read must never contact the provider.
            $result[$resource->machine_id][] = [
                'id' => $resource->id, 'installation_id' => $resource->installation_id, 'provider' => $resource->provider,
                'external_id' => $resource->external_id, 'label' => $resource->label, 'region' => $resource->region,
                'status' => $resource->status, 'observed_at' => $resource->observed_at,
                'auto_boot' => $resource->auto_boot, 'dns_hold' => $resource->dns_hold,
                'recovery_status' => $resource->recovery_status,
                'task' => $task && $task->resource_id === $resource->id ? $task->only(['id', 'action', 'status', 'reason', 'created_at']) : null,
            ];
        }
        return $result;
    }

    public function saveAccount(array $input): Account
    {
        if (array_key_exists('provision_limits', $input)) {
            if (!Schema::hasColumn('v2_machine_cloud_account', 'provision_limits')) throw new CloudException('migration_required');
            $input['provision_limits'] = MachineProvisionLimits::normalize($input['provision_limits']);
        }
        if (isset($input['id']) && array_key_exists('group_id', $input)) throw new CloudException('group_assignment_required');
        $work = fn () => $this->lock('account:' . ($input['id'] ?? 'new'), function () use ($input) {
            $row = isset($input['id']) ? Account::query()->findOrFail($input['id']) : new Account();
            $provider = $input['provider'] ?? ($row->exists ? $row->provider : 'linode');
            if (!in_array($provider, self::PROVIDERS, true)) throw new CloudException('unsupported_provider');
            if ($row->exists && $row->provider !== $provider) throw new CloudException('provider_immutable');
            if ($row->exists && $row->revision !== $input['expected_revision']) throw new CloudException('config_changed');
            if ($row->exists && (Resource::query()->where('account_id', $row->id)->whereNotNull('active_task_id')->exists()
                || $this->provisioningUsesAccount($row->id))) throw new CloudException('task_active');
            if ($row->exists && array_key_exists('provision_limits', $input)) {
                $usage = app(MachineProvisionLimits::class)->usage($row);
                if ($usage['active'] || $usage['power_active']) throw new CloudException('task_active');
            }
            if (!$row->exists && Account::query()->count() >= 50) throw new CloudException('limit_reached');
            $keys = $row->exists ? $row->credentials : [];
            if (trim((string) ($input['api_token'] ?? '')) !== '') $keys['api_token'] = trim($input['api_token']);
            if (empty($keys['api_token'])) throw new CloudException('credentials_required');
            DB::transaction(function () use ($row, $keys, $input, $provider) {
                if ($row->exists) Resource::query()->where('account_id', $row->id)->update(['auto_boot' => false, 'armed' => false,
                    'manual_hold' => true, 'recovery_status' => 'account_changed', 'revision' => DB::raw('revision + 1')]);
                $row->fill(['name' => $input['name'], 'provider' => $provider, 'credentials' => $keys, 'revision' => ($row->revision ?? 0) + 1]
                    + (array_key_exists('group_id', $input) ? ['group_id' => $input['group_id']] : [])
                    + (array_key_exists('provision_limits', $input) ? ['provision_limits' => $input['provision_limits']] : []))->save();
            });
            return $row;
        });
        $provider = isset($input['id']) ? Account::query()->findOrFail($input['id'])->provider : ($input['provider'] ?? 'linode');
        if (!in_array($provider, self::PROVIDERS, true)) throw new CloudException('unsupported_provider');
        $serialized = fn () => MachineFailoverDomainState::lock('machine-cloud:quota:' . $provider, 120)->block(2, $work);
        return array_key_exists('group_id', $input) ? app(MachineCloudGroupService::class)->withGroup($input['group_id'], $serialized) : $serialized();
    }

    public function deleteAccount(int $id, int $revision): void
    {
        $this->lock('account:' . $id, function () use ($id, $revision) {
            $account = Account::query()->findOrFail($id);
            if ($account->revision !== $revision) throw new CloudException('config_changed');
            if (Schema::hasColumn('v2_machine_cloud_resource', 'cleanup_state') && Resource::query()->where('account_id', $id)
                ->whereNotNull('cleanup_meta->sent_at')->whereNull('cleanup_archived_at')->exists()) throw new CloudException('account_in_use');
            if ($this->provisioningUsesAccount($id, true)) throw new CloudException('account_in_use');
            if (Schema::hasTable('v2_machine_failover_policy') && \App\Models\MachineFailoverPolicy::query()->where('account_id', $id)->exists()) throw new CloudException('account_in_use');
            if (Resource::query()->where('account_id', $id)->where(fn ($q) => $q->whereNotNull('machine_id')->orWhereNotNull('active_task_id'))->exists()) throw new CloudException('account_in_use');
            DB::transaction(function () use ($account) { Resource::query()->where('account_id', $account->id)->delete(); $account->delete(); });
        });
    }

    public function refreshAccount(int $id, int $page): void
    {
        $this->lock('account:' . $id, function () use ($id, $page) {
            $account = Account::query()->findOrFail($id);
            try {
                $data = $this->provider($account)->inventory($account, $page);
                $keys = array_unique(array_map(fn ($snapshot) => MachineCandidateCleanupClient::lockKey(
                    $account->provider, $snapshot['external_id']), $data['resources']));
                sort($keys, SORT_STRING); $locks = [];
                // Acquire before SQL, release after commit: cleanup must not miss an uncommitted import.
                try {
                    foreach ($keys as $key) {
                        $lock = MachineFailoverDomainState::lock($key, 120); $lock->block(2); $locks[] = $lock;
                    }
                    foreach ($data['resources'] as $snapshot) $this->assertImportable($account->provider, $snapshot['external_id']);
                    DB::transaction(function () use ($account, $data, $page) {
                        foreach ($data['resources'] as $snapshot) {
                            $row = Resource::query()->where('provider', $account->provider)->where('external_id', $snapshot['external_id'])->first();
                            if ($row && (int) $row->account_id !== $account->id) throw new CloudException('resource_in_use');
                            if (!$row && Resource::inventoryQuery()->count() >= 500) throw new CloudException('limit_reached');
                            $row ??= new Resource(['account_id' => $account->id, 'provider' => $account->provider]);
                            $this->applySnapshot($row, $snapshot);
                            MachineCloudCleanup::seen($row);
                            $row->save();
                        }
                        $account->fill(['last_sync_at' => time(), 'last_page' => $page, 'pages' => $data['pages'], 'last_error' => null])->save();
                    });
                } finally {
                    foreach (array_reverse($locks) as $lock) $lock->release();
                }
                app(MachineCloudCredentialHealth::class)->authenticatedRead($account, 'inventory');
            } catch (CloudException $error) {
                if ($error instanceof CloudRequestFailure) app(MachineCloudCredentialHealth::class)->record($account, $error, 'inventory', $account->id . ':' . $page . ':' . intdiv(time(), 60));
                $account->last_error = $error->getMessage(); $account->save(); throw $error;
            }
        });
    }

    private function assertImportable(string $provider, string $externalId): void
    {
        if (!Schema::hasTable('v2_machine_provision_task') || !Schema::hasTable('v2_machine_failover_attempt')) return;
        // Inventory may predate DELETE. Retained intent/history reserves the identity across account aliases.
        foreach (MachineProvisionTask::query()->where('external_id', $externalId)->get(['id', 'payload']) as $task) {
            if (($task->payload['plan']['provider'] ?? 'linode') !== $provider) continue;
            $attempt = MachineFailoverAttempt::query()->where('task_id', $task->id)->first(['status', 'payload']);
            if ($attempt && ($attempt->status === 'cleaned' || app(MachineCandidateRetry::class)->pending($attempt)))
                throw new CloudException('candidate_cleanup_reserved');
        }
    }

    private function applySnapshot(Resource $resource, array $snapshot): void
    {
        if ($resource->exists && $resource->provider_created_at !== $snapshot['provider_created_at']) throw new CloudException('identity_changed');
        $resource->fill($snapshot);
    }

    public function binding(int $id, int $revision, ?int $machineId, ?string $installation): void
    {
        $this->withResource($id, function ($resource, $account) use ($revision, $machineId, $installation) {
            if (Schema::hasTable('v2_machine_owned_instance') && \App\Models\MachineOwnedInstance::query()->where('resource_id', $resource->id)->exists()) throw new CloudException('owned_identity_locked');
            $this->editable($resource, $revision);
            $this->applySnapshot($resource, $this->provider($account)->instance($account, $resource->external_id));
            $resource->save();
            if ($machineId !== null && !NodeReportSource::installation($installation)) throw new CloudException('invalid_binding');
            if ($machineId !== null && Resource::query()->where('machine_id', $machineId)->where('installation_id', $installation)->where('id', '!=', $resource->id)->exists()) throw new CloudException('instance_in_use');
            $machine = $machineId === null ? null : \App\Models\ServerMachine::query()->findOrFail($machineId);
            $resource->fill(['machine_id' => $machineId, 'installation_id' => $machineId ? $installation : null,
                'machine_authority' => $machine ? hash('sha256', (string) $machine->token) : null]);
            if ($machine && $this->health->snapshot($resource)['agent'] !== 'fresh') throw new CloudException('source_unavailable');
            $resource->fill(['auto_boot' => false, 'armed' => false, 'manual_hold' => true, 'recovery_status' => 'disabled', 'revision' => $resource->revision + 1])->save();
        });
    }

    private function editable(Resource $resource, int $revision): void
    {
        if (isset($resource->cleanup_meta['sent_at']) || $resource->cleanup_archived_at) throw new CloudException('resource_in_use');
        if ($resource->revision !== $revision) throw new CloudException('config_changed');
        if ($resource->active_task_id !== null) throw new CloudException('task_active');
    }

    public function verifyRecovery(int $id, int $revision): void
    {
        $this->withResource($id, function ($resource, $account) use ($revision) {
            $this->editable($resource, $revision);
            if (!$resource->dns_hold) return;
            $task = Task::query()->whereKey($resource->last_task_id)->where('resource_id', $resource->id)->first();
            if (!$task?->dispatched_at) throw new CloudException('reports_pending');
            $this->applySnapshot($resource, $this->provider($account)->instance($account, $resource->external_id));
            $resource->save();
            if ($resource->status !== 'running' || !$this->health->snapshot($resource, $task->dispatched_at)['ready']) throw new CloudException('reports_pending');
            $resource->fill(['dns_hold' => false, 'revision' => $resource->revision + 1])->save();
            app(\App\Services\ServerMachine\MachineOperationNotifier::class)->cloud((int) $task->id, true);
        });
    }

    private function provisioningUsesAccount(int $id, bool $includeDispatched = false): bool
    {
        if (!Schema::hasTable('v2_machine_provision_task')) return false;
        return \App\Models\MachineProvisionTask::query()->where('account_id', $id)->where(function ($query) use ($includeDispatched) {
            $query->whereNotIn('status', \App\Models\MachineProvisionTask::TERMINAL);
            if ($includeDispatched) $query->orWhereNotNull('dispatched_at');
        })->exists();
    }
}
