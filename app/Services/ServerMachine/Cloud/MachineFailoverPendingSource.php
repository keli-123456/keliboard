<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** First instance for a saved child. This scope cannot replace a sibling or write DNS. */
final class MachineFailoverPendingSource
{
    public const STEP = 'pending_member_first_instance';
    public const SLOT_PREFIX = 'adopted-operator:first:';

    public function advance(object $auto): ?string
    {
        $service = Service::query()->useWritePdo()->findOrFail($auto->service_id);
        $reason = null;
        foreach ($service->pending_members ?? [] as $row) {
            $pin = ['service' => $service->id, 'service_revision' => $service->revision, 'generation' => (int) $auto->generation,
                'admin' => (int) $auto->admin_id, 'id' => $row['id'], 'revision' => $row['revision'],
                'template' => hash('sha256', MachineIntentJson::encode($row['policy']))];
            try {
                MachineFailoverOperatorPermit::pending($pin, function () use ($row, $pin) {
                    $task = isset($row['first_task_id']) ? Task::query()->useWritePdo()->findOrFail($row['first_task_id']) : null;
                    if ($task && self::reviewActive($task, $pin)) {
                        $this->assertTask($task, $pin);
                        $this->ready($task, $pin, true);
                        return;
                    }
                    if ($task && in_array($task->status, Task::TERMINAL, true) && $task->status !== 'awaiting_acceptance')
                        throw new CloudException($task->reason ?: 'candidate_not_ready');
                    $provision = app(MachineProvisionService::class);
                    if (!$task) {
                        $this->entry($pin);
                        if (!Schema::hasTable('v2_machine_owned_instance') || !Schema::hasColumn('v2_server_machine_release', 'binary_sha256')
                            || !ServerMachineRelease::query()->where('status', ServerMachineRelease::STATUS_ACTIVE)->where('component', 'kelinode-rs')
                                ->where('platform', 'linux-x86_64')->whereNotNull('binary_sha256')->exists()) throw new CloudException('release_unavailable');
                        $policy = new Policy($row['policy'] + ['slot' => self::slot($pin)]);
                        $catalog = app(MachineCloudCatalog::class);
                        $fresh = $catalog->read($policy->credential_group_id, $policy->provider);
                        $catalog->validate($row['policy'] + ['catalog_fingerprint' => $fresh['fingerprint']]);
                        $plan = app(MachineFailoverCredentials::class)->selection($policy)
                            + $policy->only(['machine_id', 'slot', 'region', 'size', 'image', 'monthly_limit_usd'])
                            + ['panel_origin' => app(ProvisionBootstrap::class)->configuredOrigin(), 'authorized_keys' => []];
                        $id = $provision->queuePendingSource($plan, $pin)['id'];
                        $task = Task::query()->findOrFail($id);
                    }
                    $this->progress($task, $pin);
                });
            } catch (CloudException $error) {
                $reason ??= preg_match('/^[a-z0-9_]{1,64}$/D', $error->getMessage()) ? $error->getMessage() : 'automatic_check_failed';
            }
        }
        return $reason;
    }

    public function resume(string $id): void
    {
        $task = Task::query()->useWritePdo()->find($id);
        $pin = $task?->payload['pending_source'] ?? null;
        if (!$pin || !$task->dispatched_at || (in_array($task->status, Task::TERMINAL, true) && $task->status !== 'awaiting_acceptance')) return;
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $pin['service'])->first();
        if (!$auto || !$auto->enabled) return;
        $pin = $this->currentPin($pin, $auto);
        MachineFailoverOperatorPermit::pending($pin, fn () => $this->progress($task, $pin));
    }

    private function progress(Task $task, array $pin): void
    {
        $this->assertTask($task, $pin);
        app(MachineProvisionService::class)->process($task->id);
        if ($task->refresh()->status === 'awaiting_acceptance') $this->ready($task, $pin);
    }

    public static function slot(array $pin): string { return self::SLOT_PREFIX . $pin['id']; }

    /** Recheck under the service row lock at both intent creation and the durable POST boundary. */
    private function entry(array $pin, bool $lock = false): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $svc = Service::query()->useWritePdo()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($pin['service']);
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $svc->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $row = collect($svc->pending_members ?? [])->firstWhere('id', $pin['id']);
        if (!$auto || !$auto->enabled || (int) $auto->generation !== $pin['generation'] || (int) $auto->admin_id !== $pin['admin']
            || (int) $auto->service_revision !== $pin['service_revision'] || $svc->revision !== $pin['service_revision'] || !$row
            || $row['revision'] !== $pin['revision'] || !hash_equals($pin['template'], hash('sha256', MachineIntentJson::encode($row['policy']))))
            throw new CloudException('config_changed');
        $template = $row['policy'];
        if (!empty($template['dns_hostname']) || !empty($template['dns_credential_id']) || empty($template['credential_group_id'])
            || !MachineProvisionProviders::templateSupported($template['provider'], $template['region'], $template['size'], $template['image'])
            || !MachineFailoverMember::query()->where('service_id', $svc->id)->where('machine_id', $template['machine_id'])->exists()
            || MachineFailoverMember::query()->where('machine_id', $template['machine_id'])->where('service_id', '!=', $svc->id)->exists())
            throw new CloudException('initial_source_scope_changed');
        app(MachineFailoverServiceRegistry::class)->actor($pin['admin']);
        return [$svc, $row];
    }

    public function assertTask(Task $task, array $pin, bool $bind = false, bool $lock = false): void
    {
        [$svc, $row] = $this->entry($pin, $bind || $lock);
        $template = $row['policy']; $plan = $task->payload['plan'];
        $stored = $task->payload['pending_source'] ?? [];
        // A fresh scan may resume the same bound task across a disable/enable; its template and identity cannot change.
        if (!$bind) $stored = array_replace($stored, array_intersect_key($pin, array_flip(['admin','generation','service_revision'])));
        if (!MachineIntentJson::same($pin, $stored) || $task->slot !== self::slot($pin)
            || $task->machine_id !== $template['machine_id'] || (!$task->dispatched_at && $task->admin_id !== $pin['admin'])
            || ($bind ? isset($row['first_task_id']) : ($row['first_task_id'] ?? null) !== $task->id)
            || ($plan['credential_pool']['group_id'] ?? null) !== $template['credential_group_id']
            || $plan['account_id'] !== $task->account_id || $plan['machine_id'] !== $task->machine_id || $plan['slot'] !== $task->slot
            || $plan['authorized_keys'] !== [] || $plan['source_ref'] !== []) throw new CloudException('initial_source_scope_changed');
        foreach (['provider','region','size','image'] as $key)
            if ($plan[$key] !== $template[$key]) throw new CloudException('initial_source_scope_changed');
        if ($bind || ($lock && !$task->dispatched_at)) {
            $others = array_diff(array_column($svc->pending_members, 'first_task_id'), [$task->id]);
            if (Task::query()->whereIn('id', $others)->whereNotIn('status', ['accepted','failed','cancelled'])->count() >= $svc->max_parallel
                || (Schema::hasTable('v2_machine_failover_execution') && MachineFailoverExecution::query()
                    ->where('service_id', $svc->id)->where('status', 'running')->exists())) throw new CloudException('task_active');
        }
        if ($bind) {
            $rows = $svc->pending_members;
            foreach ($rows as &$item) if ($item['id'] === $row['id']) $item['first_task_id'] = $task->id;
            $svc->pending_members = $rows;
            $svc->save();
        }
    }

    public function assertCallback(Task $task): void
    {
        $pin = $task->payload['pending_source'];
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $pin['service'])->first();
        if (!$task->dispatched_at || !$auto || !$auto->enabled) throw new CloudException('invalid_callback');
        $this->assertTask($task, $this->currentPin($pin, $auto));
    }

    private function currentPin(array $pin, object $auto): array
    {
        return array_replace($pin, ['admin' => (int) $auto->admin_id, 'generation' => (int) $auto->generation,
            'service_revision' => (int) $auto->service_revision]);
    }

    // The operator may grant one evidence-only review of the original timed-out task.
    // Its terminal state and provisioning deadline remain intact; process() is never called.
    public function openReceiptReview(string $taskId, string $externalId, int $serviceId, string $child, int $admin): void
    {
        if (!app()->runningInConsole()) throw new CloudException('initial_source_not_authorized');
        DB::transaction(function () use ($taskId, $externalId, $serviceId, $child, $admin) {
            Service::query()->lockForUpdate()->findOrFail($serviceId);
            $task = Task::query()->lockForUpdate()->findOrFail($taskId);
            $pin = $task->payload['pending_source'] ?? [];
            if (($pin['service'] ?? null) !== $serviceId || ($pin['id'] ?? null) !== $child || ($pin['admin'] ?? null) !== $admin
                || $externalId === '' || $task->external_id !== $externalId || !self::timedOut($task)
                || isset($task->evidence['first_receipt_review'])) throw new CloudException('initial_source_scope_changed');
            $this->assertTask($task, $pin, lock: true);
            $task->evidence = ($task->evidence ?? []) + ['first_receipt_review' => ['task' => $task->id, 'external' => $externalId,
                'installation' => $task->installation_id, 'pin' => hash('sha256', MachineIntentJson::encode($pin)),
                'old_reason' => $task->reason, 'old_finished_at' => $task->finished_at, 'opened_at' => time(), 'until' => time() + 600]];
            $task->save();
        });
    }

    private static function timedOut(Task $task): bool
    {
        return $task->status === 'needs_review' && $task->reason === 'reports_timeout' && $task->deadline_at <= time()
            && $task->finished_at && $task->dispatched_at && $task->external_id && $task->provider_created_at
            && $task->bootstrap_state === 'succeeded' && $task->bootstrap_at >= $task->dispatched_at
            && $task->bootstrap_at <= $task->deadline_at && $task->deadline_at <= $task->finished_at;
    }

    public static function reviewActive(Task $task, array $pin): bool
    {
        $grant = $task->evidence['first_receipt_review'] ?? [];
        return self::timedOut($task) && ($grant['task'] ?? null) === $task->id && ($grant['external'] ?? null) === $task->external_id
            && ($grant['installation'] ?? null) === $task->installation_id && ($grant['opened_at'] ?? PHP_INT_MAX) <= time()
            && ($grant['until'] ?? 0) > time() && $grant['until'] <= $grant['opened_at'] + 600
            && hash_equals(hash('sha256', MachineIntentJson::encode($pin)), $grant['pin'] ?? '');
    }

    private function ready(Task $task, array $pin, bool $review = false): void
    {
        if ($review) {
            if (!self::reviewActive($task, $pin)) throw new CloudException('deadline');
            $machine = ServerMachine::query()->findOrFail($task->machine_id);
            $row = app(MachineAddressInventory::class)->snapshots([$machine], true)[$machine->id][$task->installation_id] ?? [];
            if (!MachineFailoverAgentOnly::consecutive($row, $task->dispatched_at, time(), $task->public_ips ?? [], MachineFailoverAgentOnly::forTask($task)))
                throw new CloudException('reports_not_ready');
        } elseif ($task->deadline_at <= time()) {
            Task::query()->whereKey($task->id)->where('status', 'awaiting_acceptance')
                ->update(['status' => 'needs_review', 'reason' => 'deadline', 'finished_at' => time()]);
            throw new CloudException('deadline');
        }
        $account = app(MachineFailoverCredentials::class)->assertPlan($task->payload['plan']);
        $snapshot = app(MachineProvisionProviders::class)->client($account)->reconcile($account, $task->payload['request'], $task->dispatched_at);
        if (!$snapshot || $snapshot['external_id'] !== $task->external_id || $snapshot['provider_created_at'] !== $task->provider_created_at
            || $snapshot['status'] !== 'running' || !$task->public_ips || array_diff($snapshot['public_ips'], $task->public_ips)
            || array_diff($task->public_ips, $snapshot['public_ips'])) throw new CloudException('identity_changed');
        DB::transaction(function () use ($task, $pin, $review) {
            Service::query()->whereKey($pin['service'])->lockForUpdate()->firstOrFail();
            $row = Task::query()->lockForUpdate()->findOrFail($task->id);
            if ($row->status === 'accepted') return;
            $this->assertTask($row, $pin, lock: true);
            if (($review ? !self::reviewActive($row, $pin) : ($row->status !== 'awaiting_acceptance' || time() >= $row->deadline_at)) || $row->bootstrap_state !== 'succeeded')
                throw new CloudException('candidate_not_ready');
            [$svc, $entry] = $this->entry($pin);
            $machine = ServerMachine::query()->findOrFail($row->machine_id);
            $report = app(MachineAddressInventory::class)->snapshots([$machine], true)[$machine->id][$row->installation_id] ?? [];
            $runtime = $report['runtime'] ?? [];
            $release = ServerMachineRelease::query()->where('status', ServerMachineRelease::STATUS_ACTIVE)->where('component', 'kelinode-rs')
                ->where('platform', 'linux-x86_64')->where('version', $runtime['version'] ?? '')->where('binary_sha256', $runtime['binary_sha256'] ?? '')->first();
            $ips = array_values(array_filter($row->public_ips, fn ($ip) => MachineEntryProbe::publicIp($ip) === $ip && !str_contains($ip, ':')));
            if (!$release || count($ips) !== 1) throw new CloudException('source_identity_unverified');
            $policy = new Policy($entry['policy'] + ['slot' => $row->slot, 'machine_authority' => $row->machine_authority,
                'updated_by' => $pin['admin'], 'revision' => 1, 'monthly_limit_usd' => 0]);
            $policy->isolation_confirmed = true;
            $instance = new MachineOwnedInstance(['task_id' => $row->id, 'installation_id' => $row->installation_id, 'policy_revision' => 1,
                'release_id' => $release->id, 'binary_sha256' => $release->binary_sha256, 'version' => $release->version, 'ip' => $ips[0]]);
            $acceptance = app(MachineAcceptanceEvidence::class)->capture($instance, $policy);
            if ($review && !self::reviewActive($row, $pin)) throw new CloudException('deadline');
            $policy->save();
            // This is a new source, not a grant to expand the existing DNS/execution scope.
            MachineFailoverMember::query()->create(['service_id' => $svc->id, 'policy_id' => $policy->id, 'policy_revision' => 1,
                'machine_id' => $machine->id, 'name' => $policy->name, 'enabled' => false,
                'priority' => min(100, 1 + (int) MachineFailoverMember::query()->where('service_id', $svc->id)->max('priority'))]);
            $ownership = app(MachineInstanceOwnership::class);
            $resource = $ownership->register($policy, $instance, $row);
            $instance->fill(['resource_id' => $resource->id, 'policy_id' => $policy->id, 'active_policy_id' => $policy->id, 'status' => 'active'])->save();
            $svc->pending_members = array_values(array_filter($svc->pending_members, fn ($item) => $item['id'] !== $pin['id'])) ?: null;
            $svc->save();
            $ownership->assertExclusive($policy);
            $row->fill(['status' => 'accepted', 'reason' => null, 'finished_at' => time(), 'evidence' => array_replace($row->evidence ?? [],
                ['first_resource_id' => $resource->id, 'ipv4_probe' => 'reachable', 'first_report_times' => $acceptance['first_report_times'],
                    'first_ipv4_checked_at' => $acceptance['first_ipv4_checked_at'],
                    'reports' => ['ready' => true, 'agent' => 'fresh', 'nodes' => ($acceptance['mode'] ?? null) === 'agent_only' ? 'not_bound' : 'fresh']])])->save();
            DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id' => $row->id, 'state' => 'accepted', 'reason' => '', 'created_at' => time()]);
        });
    }

    // Only ignore installations issued to another child of this very service, never arbitrary traffic on this machine.
    public static function siblingInstallations(Policy $policy, ServerMachine $machine): array
    {
        $service = Service::query()->whereIn('id', MachineFailoverMember::query()->select('service_id')->where('policy_id', $policy->id))
            ->whereNotNull('pending_members')->first(['id','pending_members']);
        $pending = array_filter($service?->pending_members ?? [], fn ($child) =>
            isset($child['first_task_id']) && $child['policy']['machine_id'] === $machine->id);
        if (!$pending) return [];
        $tasks = Task::query()->where('machine_id', $machine->id)->whereNotNull('external_id')->whereNotNull('dispatched_at')
            ->whereIn('id', array_column($pending, 'first_task_id'))->get()->keyBy('id');
        $ids = [];
        foreach ($pending as $child) {
            $task = $tasks->get($child['first_task_id']);
            if ($task && ($task->payload['pending_source']['id'] ?? null) === $child['id']
                && ($task->payload['pending_source']['service'] ?? null) === $service->id
                && $task->slot === self::slot($child) && hash_equals($task->machine_authority, hash('sha256', (string) $machine->token)))
                $ids[] = $task->installation_id;
        }
        return $ids;
    }
}
