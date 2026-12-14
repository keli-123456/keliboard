<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Jobs\MachineFailoverOperatorStartJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The inbox is not a write grant. Only a live, signed confirmation can start a run. */
final class MachineFailoverOperatorRequests
{
    public const TABLE = 'v2_failover_operator_request';
    // Leave headroom for rollback/rejection before the worker's 75-second hard timeout.
    public const CHECK_SECONDS = MachineFailoverQueue::JOB_TIMEOUT - 15;

    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    public static function pendingForService(int $service, bool $lock): bool
    {
        if (!self::available()) return false;
        $query = DB::table(self::TABLE)->useWritePdo()->where('active_service_id', $service);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$row) return false;
        return match ($row->status) {
            'queued' => $row->expires_at > time(),
            'checking' => !$row->started_at || $row->started_at + MachineFailoverQueue::RETRY_AFTER > time(),
            default => true,
        };
    }

    private static function key(int $admin, string $request): string
    {
        return hash('sha256', json_encode([$admin, $request], JSON_THROW_ON_ERROR));
    }

    private static function row(int $service, int $admin, string $request)
    {
        return DB::table(self::TABLE)->useWritePdo()->where('request_key', self::key($admin, $request))
            ->where('service_id', $service)->where('admin_id', $admin);
    }

    public static function receipt(int $service, int $admin, string $request): ?array
    {
        if (!self::available()) return null;
        $row = self::row($service, $admin, $request)->first();
        if (!$row) return null;
        $expired = static fn ($r) => ($r->status === 'queued' && $r->expires_at <= time())
            || ($r->status === 'checking' && $r->started_at + MachineFailoverQueue::RETRY_AFTER <= time());
        if ($expired($row)) {
            // Wait for any in-flight registration to commit before reporting rejection.
            // register() rejects a late worker even if no subsequent request arrives.
            $row = DB::transaction(fn () => self::row($service, $admin, $request)->sharedLock()->first());
            if ($expired($row)) {
                $row->reason = $row->status === 'queued' ? 'operator_confirmation_expired' : 'operator_start_busy';
                $row->status = 'rejected';
            }
        }
        return ['execution_id' => null, 'status' => $row->status, 'request_id' => $request, 'reason' => $row->reason];
    }

    public static function submit(array $token, string $confirmation): array
    {
        $service = $token['service'];
        $admin = $token['admin'];
        $request = $token['request'];
        MachineFailoverOperatorPermit::requireEnabled();
        MachineFailoverOperatorPermit::requireConsumer();
        $queue = config('queue.connections.'.MachineFailoverQueue::OPERATOR_CONNECTION);
        if (($queue['driver'] ?? null) !== 'redis' || ($queue['connection'] ?? null) !== MachineFailoverWorkerHeartbeat::CONNECTION
            || ($queue['queue'] ?? null) !== MachineFailoverQueue::OPERATOR_NAME
            || ($queue['retry_after'] ?? 0) <= MachineFailoverQueue::JOB_TIMEOUT || ($queue['block_for'] ?? null) !== null)
            throw new CloudException('runner_disabled');

        $now = time();
        if ($now >= $token['expires_at']) throw new CloudException('operator_confirmation_expired');
        // Never requeue a missing delivery. A late ticket cannot claim an expired slot.
        DB::table(self::TABLE)->where('active_service_id', $service)->where('status', 'queued')
            ->where('expires_at', '<=', $now)->update(['active_service_id' => null, 'status' => 'rejected',
                'reason' => 'operator_confirmation_expired', 'finished_at' => $now]);
        DB::table(self::TABLE)->where('active_service_id', $service)->where('status', 'checking')
            ->where('started_at', '<=', $now - MachineFailoverQueue::RETRY_AFTER)
            ->update(['active_service_id' => null, 'status' => 'rejected', 'reason' => 'operator_start_busy', 'finished_at' => $now]);
        try {
            DB::table(self::TABLE)->insert(['request_key' => self::key($admin, $request),
                'confirmation_hash' => hash('sha256', $confirmation), 'service_id' => $service,
                'active_service_id' => $service, 'admin_id' => $admin, 'status' => 'queued',
                'created_at' => $now, 'expires_at' => $token['expires_at']]);
        } catch (UniqueConstraintViolationException) {
            return self::receipt($service, $admin, $request) ?? throw new CloudException('run_active');
        }
        try {
            Bus::dispatch(new MachineFailoverOperatorStartJob($service, $admin, $confirmation));
        } catch (\Throwable) {
            // A lost Redis reply does not prove failure. Cancel only an unclaimed ticket.
            self::row($service, $admin, $request)->where('status', 'queued')
                ->update(['active_service_id' => null, 'status' => 'rejected', 'reason' => 'runner_disabled', 'finished_at' => time()]);
        }
        return self::receipt($service, $admin, $request);
    }

    public static function claim(array $token, string $confirmation): ?int
    {
        $started = time();
        $claimed = self::row($token['service'], $token['admin'], $token['request'])
            ->where('active_service_id', $token['service'])->where('status', 'queued')
            ->where('expires_at', $token['expires_at'])->where('expires_at', '>', $started)
            ->where('confirmation_hash', hash('sha256', $confirmation))
            ->update(['status' => 'checking', 'started_at' => $started]);
        return $claimed === 1 ? $started : null;
    }

    // Fence late deliveries and commit the receipt in the same transaction as the
    // execution. Confirmations issued before the migration have no inbox row.
    public static function register(string $key): void
    {
        if (!self::available()) return;
        $row = DB::table(self::TABLE)->where('request_key', $key);
        $claim = (clone $row)->lockForUpdate()->first();
        if (!$claim) return;
        $now = now()->getTimestamp();
        if ($claim->status !== 'checking' || !$claim->started_at || $claim->started_at >= $claim->expires_at
            || $claim->started_at + MachineFailoverQueue::RETRY_AFTER <= $now)
            throw new CloudException('operator_scope_changed');
        if ($claim->started_at + self::CHECK_SECONDS <= $now) throw new CloudException('operator_confirmation_expired');
        MachineFailoverWorkerHeartbeat::progress();
        if ($row->where('status', 'checking')->whereColumn('active_service_id', 'service_id')
            ->where('started_at', '>', time() - self::CHECK_SECONDS)
            ->update(['status' => 'registered', 'active_service_id' => null, 'finished_at' => time()]) !== 1)
            throw new CloudException('operator_scope_changed');
    }

    public static function reject(array $token, string $reason): void
    {
        self::row($token['service'], $token['admin'], $token['request'])->where('status', 'checking')
            ->update(['status' => 'rejected', 'reason' => $reason, 'active_service_id' => null, 'finished_at' => time()]);
    }
}
