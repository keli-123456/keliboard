<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsBinding;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;

final class MachineFailoverOperatorRedis
{
    public const REDIS_CONNECTION = MachineFailoverWorkerHeartbeat::CONNECTION;
    public const PREFIX = MachineFailoverWorkerHeartbeat::PREFIX;
    public const SOCKET = MachineFailoverWorkerHeartbeat::SOCKET;
    public const PRODUCER = 'operator-producer';
    public const WORKER = MachineFailoverWorkerHeartbeat::ROLE;

    public static function assertTransport(?string $expectedRole = null): void
    {
        $queue = config('queue.connections.' . MachineFailoverQueue::OPERATOR_CONNECTION, []);
        $redis = config('database.redis.' . self::REDIS_CONNECTION, []);
        $role = $redis['username'] ?? null;
        $password = $redis['password'] ?? null;
        $options = config('database.redis.options', []);
        if (!MachineFailoverDomainState::enabled() || !is_array($queue) || !is_array($redis)
            || ($queue['driver'] ?? null) !== 'redis' || ($queue['connection'] ?? null) !== self::REDIS_CONNECTION
            || ($queue['queue'] ?? null) !== MachineFailoverQueue::OPERATOR_NAME
            || ($queue['retry_after'] ?? null) !== MachineFailoverQueue::RETRY_AFTER
            || ($queue['block_for'] ?? null) !== null || config('database.redis.client') !== 'phpredis'
            || ($redis['host'] ?? null) !== self::SOCKET || ($redis['port'] ?? null) !== 0
            || ($redis['prefix'] ?? null) !== self::PREFIX || ($redis['persistent'] ?? null) !== false
            || !is_array($options) || array_diff_key($options, array_flip(['cluster','prefix']))
            || array_diff_key($redis, array_flip(['host','port','prefix','persistent','username','password','timeout','read_timeout']))
            || in_array(self::SOCKET, [config('database.redis.default.host'), config('database.redis.cache.host')], true)
            || !in_array($role, [self::PRODUCER, self::WORKER], true) || ($expectedRole !== null && $role !== $expectedRole)
            || !is_string($password) || !preg_match('/^[a-f0-9]{64}$/D', $password)) {
            throw new CloudException('operator_redis_isolation_unverified');
        }
    }

    public static function assertCoordination(): void
    {
        // Neither Web nor the worker may give themselves permission to replace a competing writer.
        self::assertTransport();
        try { $cohort = Redis::connection(self::REDIS_CONNECTION)->get('state:verified-writer-cohort'); }
        catch (\Throwable) { throw new CloudException('operator_writer_cohort_unverified'); }
        if ($cohort !== 'machine-domain-v1') throw new CloudException('operator_writer_cohort_unverified');
        // Old Horizon never reads this Redis. Its legacy DNS job may only write for an enabled binding.
        try { $legacyDns = MachineDnsBinding::query()->useWritePdo()->where('enabled', true)->exists(); }
        catch (\Throwable) { throw new CloudException('operator_writer_cohort_unverified'); }
        if ($legacyDns) throw new CloudException('legacy_dns_writer_active');
    }

    public static function connection(?string $role = null): Connection
    {
        self::assertTransport($role);
        return Redis::connection(self::REDIS_CONNECTION);
    }
}
