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

    private ?int $checkingUntil = null;
    private int $lastPulse = 0;

    public function __construct(private readonly string $owner) {}

    public function duringCheck(int $deadline, callable $work): mixed
    {
        if ($this->checkingUntil !== null) throw new CloudException('operator_start_busy');
        $this->checkingUntil = $deadline;
        try {
            $this->pulse();
            return $work();
        } finally {
            $this->checkingUntil = null;
            $this->lastPulse = 0;
        }
    }

    public static function progress(): void
    {
        if (app()->bound(self::class)) app(self::class)->pulse();
    }

    // Only the queue daemon owns a publisher. A blocked/dead worker must still expire.
    public function pulse(): void
    {
        if ($this->checkingUntil === null) return;
        $now = now()->getTimestamp();
        if ($now >= $this->checkingUntil) throw new CloudException('operator_confirmation_expired');
        if ($now - $this->lastPulse < 3) return;
        self::requireReady($this->owner);
        $this->publish();
        $this->lastPulse = $now;
    }

    private static function assertWorker(): void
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
    }

    public function publish(): void
    {
        self::assertWorker();
        try {
            $ok = Redis::connection(self::CONNECTION)->setex(MachineFailoverQueue::OPERATOR_HEARTBEAT,
                MachineFailoverQueue::OPERATOR_HEARTBEAT_SECONDS, $this->owner);
        } catch (\Throwable) { throw new CloudException('runner_disabled'); }
        if (!$ok) throw new CloudException('runner_disabled');
    }

    public static function requireReady(?string $owner = null): void
    {
        self::assertWorker();
        self::readReady($owner);
    }

    public static function requirePrivateReady(): void
    {
        MachineFailoverOperatorRedis::assertTransport();
        if (config('database.redis.'.self::CONNECTION.'.username') === self::ROLE) {
            self::requireReady();
            return;
        }
        self::readReady(null);
    }

    private static function readReady(?string $owner): void
    {
        try {
            $redis = Redis::connection(self::CONNECTION);
            $value = $redis->get(MachineFailoverQueue::OPERATOR_HEARTBEAT);
            $ttl = $redis->pttl(MachineFailoverQueue::OPERATOR_HEARTBEAT);
        } catch (\Throwable) { throw new CloudException('runner_disabled'); }
        if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D', $value) || !is_int($ttl)
            || ($owner !== null && !hash_equals($owner, $value))
            || $ttl <= 0 || $ttl > 1000 * MachineFailoverQueue::OPERATOR_HEARTBEAT_SECONDS)
            throw new CloudException('runner_disabled');
    }
}
