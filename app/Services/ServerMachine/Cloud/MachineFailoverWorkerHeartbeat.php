<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use Illuminate\Support\Facades\Redis;

final class MachineFailoverWorkerHeartbeat
{
    public const CONNECTION = 'failover_operator';
    public const ROLE = 'operator-worker';
    public const SOCKET = '/run/keli-failover-operator/redis.sock';
    public const PREFIX = 'keli:failover:manual:';

    public static function requireReady(): void
    {
        $profile = config('database.redis.'.self::CONNECTION);
        $queue = config('queue.connections.'.MachineFailoverQueue::OPERATOR_CONNECTION);
        $options = config('database.redis.options', []);
        if (!app()->runningInConsole() || !is_array($profile) || !is_array($options)
            || config('database.redis.client') !== 'phpredis'
            || ($queue['driver'] ?? null) !== 'redis' || ($queue['connection'] ?? null) !== self::CONNECTION
            || ($queue['queue'] ?? null) !== MachineFailoverQueue::OPERATOR_NAME
            || ($profile['username'] ?? null) !== self::ROLE || ($profile['host'] ?? null) !== self::SOCKET
            || ($profile['port'] ?? null) !== 0 || ($profile['prefix'] ?? null) !== self::PREFIX
            || ($profile['persistent'] ?? null) !== false || !is_string($profile['password'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $profile['password'])
            || array_diff_key($options, array_flip(['cluster','prefix']))
            || array_intersect_key($profile, array_flip(['url','database','options','scheme','context','ssl'])))
            throw new CloudException('runner_disabled');

        try {
            $redis = Redis::connection(self::CONNECTION);
            $value = $redis->get(MachineFailoverQueue::OPERATOR_HEARTBEAT);
            $ttl = $redis->pttl(MachineFailoverQueue::OPERATOR_HEARTBEAT);
        } catch (\Throwable) { throw new CloudException('runner_disabled'); }
        if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D', $value) || !is_int($ttl)
            || $ttl <= 0 || $ttl > 1000 * MachineFailoverQueue::OPERATOR_HEARTBEAT_SECONDS)
            throw new CloudException('runner_disabled');
    }
}
