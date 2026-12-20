<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\ServerMachine\Cloud\MachineFailoverOperatorRedis as ManualRedis;
use App\Services\ServerMachine\Cloud\MachineFailoverQueue as Queue;
use Closure;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use LogicException;

final class MachineFailoverOperatorRedisFixture extends Connection
{
    public bool $ready = true;
    public int $remaining = 8000;
    public array $calls = [];

    public static function install(string $role = ManualRedis::PRODUCER): self
    {
        $env = \Illuminate\Support\Env::getRepository();
        $key = 'MACHINE_FAILOVER_OPERATOR_PRIVATE_STATE';
        $before = $env->get($key);
        $env->set($key, 'true');
        try {
            $queue = require base_path('config/queue.php');
            $db = require base_path('config/database.php');
        } finally {
            if ($before === null) $env->clear($key);
            else $env->set($key, $before);
        }
        $redis = $db['redis'][ManualRedis::REDIS_CONNECTION];
        $redis['username'] = $role;
        $redis['password'] = str_repeat('a', 64);
        config([
            'machine_failover.operator_private_state' => true,
            'queue.connections.' . Queue::OPERATOR_CONNECTION => $queue['connections'][Queue::OPERATOR_CONNECTION],
            'database.redis.client' => 'phpredis',
            'database.redis.' . ManualRedis::REDIS_CONNECTION => $redis,
            'database.redis.default.host' => '/data/redis.sock',
        ]);
        $fixture = new self();
        Redis::swap(new class($fixture) {
            public function __construct(private readonly MachineFailoverOperatorRedisFixture $fixture) {}
            public function connection(string $name): Connection
            {
                if ($name !== ManualRedis::REDIS_CONNECTION) throw new LogicException('Unexpected Redis connection');
                return $this->fixture;
            }
        });
        return $fixture;
    }

    public function createSubscription($channels, Closure $callback, $method = 'subscribe')
    {
        throw new LogicException('No Pub/Sub on the manual lane');
    }

    public function command($method, array $parameters = [])
    {
        if (($parameters[0] ?? null) !== Queue::OPERATOR_HEARTBEAT) throw new LogicException('Unexpected Redis key');
        $this->calls[] = $method;
        return match ($method) {
            'get' => $this->ready ? str_repeat('c', 32) : false,
            'pttl' => $this->ready ? $this->remaining : -2,
            'setex' => $parameters[1] === Queue::OPERATOR_HEARTBEAT_SECONDS && preg_match('/^[a-f0-9]{32}$/D', $parameters[2]) === 1,
            default => throw new LogicException('Unexpected Redis command'),
        };
    }
}
