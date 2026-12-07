<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineProvisionTask as Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverPool
{
    public const TABLE = 'v2_machine_failover_pool';
    public const MAX = 10;

    public static function settings(bool $lock = false): ?array
    {
        if (!Schema::hasTable(self::TABLE)) return null;
        $row = DB::table(self::TABLE)->useWritePdo()->where('id', 1)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (!$row || $row->parallelism < 1 || $row->parallelism > self::MAX)
            throw new CloudException('invalid_pool_settings');
        return ['parallelism'=>(int)$row->parallelism, 'revision'=>(int)$row->revision];
    }

    public static function configure(int $limit, int $revision, int $admin): void
    {
        if ($limit < 1 || $limit > self::MAX || $admin < 1) throw new CloudException('invalid_pool_settings');
        if (!self::settings() || DB::table(self::TABLE)->where('id',1)->where('revision',$revision)
            ->update(['parallelism'=>$limit, 'revision'=>$revision+1, 'admin_id'=>$admin, 'changed_at'=>time()]) !== 1)
            throw new CloudException('config_changed');
    }

    // First machines and automatic child replacements do not have a writer grant.
    // Count their durable task IDs across worker yields. Never age out an unknown POST.
    private static function pending(): array
    {
        $json = DB::table(self::TABLE)->where('id',1)->lockForUpdate()->value('pending_tasks');
        $ids = json_decode($json ?? '[]', true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > self::MAX)
            throw new CloudException('invalid_pool_settings');
        if (!$ids) return [];
        $active = [];
        $tasks = Task::query()->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
        if ($tasks->count() !== count($ids)) throw new CloudException('candidate_cleanup_unconfirmed');
        foreach ($tasks as $task) {
            if ($task->status === 'accepted') continue;
            if (in_array($task->status, ['failed','cancelled'], true)) {
                if (!$task->dispatched_at && !$task->external_id) continue;
                if ($task->reason === 'candidate_ipv4_unreachable') {
                    app(MachineCandidateRetry::class)->confirmedChild($task);
                    continue;
                }
                if (!$task->external_id && MachineManualCredentialRetry::proven($task)) continue;
            }
            $active[] = $task->id;
        }
        return $active;
    }

    public static function admitPending(string $id): void
    {
        if (DB::transactionLevel() < 1) throw new CloudException('operator_scope_changed');
        if (!$settings = self::settings(true)) return;
        $pending = self::pending();
        if (in_array($id, $pending, true)) return;
        $held = Grant::query()->whereNotNull('writer_slot')->lockForUpdate()->get(['writer_slot']);
        if ($held->contains('writer_slot',1) || count($pending) + $held->count() >= $settings['parallelism'])
            throw new CloudException('parallel_budget');
        $pending[] = $id;
        DB::table(self::TABLE)->where('id',1)->update(['pending_tasks'=>json_encode($pending,JSON_THROW_ON_ERROR)]);
    }

    public static function assertExclusive(): void
    {
        if (self::settings(true) && self::pending()) throw new CloudException('handover_slot_held');
        if (Grant::query()->useWritePdo()->whereNotNull('writer_slot')->lockForUpdate()->first())
            throw new CloudException('handover_slot_held');
    }

    // Slot 1 is reserved for pre-pool and externally issued exclusive grants.
    // The encrypted receipt binds a pooled grant to its slot and exact DNS name.
    public static function valid(Grant $grant): bool
    {
        $scope = $grant->stop_receipt['pool'] ?? null;
        if ($scope === null) return $grant->writer_slot === 1;
        return $grant->writer_slot > 1 && $grant->writer_slot <= self::MAX + 1
            && ($scope['slot'] ?? null) === $grant->writer_slot
            && ($scope['service'] ?? null) === $grant->service_id
            && !empty($grant->stop_receipt['managed_record_id']) && !empty($scope['hostname']);
    }

    public static function conflicts(int $service, string $hostname, ?string $except = null): bool
    {
        return self::slots($service, $hostname, $except, false) === null;
    }

    private static function slots(int $service, string $hostname, ?string $except, bool $reserve): ?array
    {
        $hostname = strtolower(rtrim($hostname, '.'));
        $settings = self::settings($reserve);
        $held = Grant::query()->useWritePdo()->whereNotNull('writer_slot')
            ->when($reserve, fn ($q) => $q->lockForUpdate())->get();
        $used = [];
        foreach ($held as $grant) {
            if ($except !== null && $grant->execution_id === $except && $grant->service_id === $service) continue;
            if (!$settings || !$hostname || !self::valid($grant) || $grant->writer_slot === 1
                || $grant->service_id === $service || $grant->stop_receipt['pool']['hostname'] === $hostname) return null;
            $used[] = $grant->writer_slot;
        }
        if (!$settings) return ['slot'=>1];
        if (!$hostname || ($reserve && count($used) + count(self::pending()) >= $settings['parallelism'])) return null;
        $free = array_diff(range(2, self::MAX+1), $used);
        return ['slot'=>reset($free), 'service'=>$service, 'hostname'=>$hostname];
    }

    public static function reserve(int $service, string $hostname): array
    {
        if (DB::transactionLevel() < 1) throw new CloudException('operator_scope_changed');
        return self::slots($service, $hostname, null, true) ?? throw new CloudException('handover_slot_held');
    }
}
