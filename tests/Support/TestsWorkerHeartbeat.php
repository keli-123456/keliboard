<?php

namespace Tests\Support;

use App\Services\ServerMachine\Cloud\MachineFailoverQueue as Queue;
use App\Services\ServerMachine\Cloud\MachineFailoverWorkerHeartbeat as Heartbeat;
use Illuminate\Support\Facades\Redis;

trait TestsWorkerHeartbeat
{
    private function workerProfile(): void
    {
        Redis::swap(\Mockery::mock());
        config(['database.redis.client'=>'phpredis','database.redis.options'=>[],
            'database.redis.failover_operator'=>['username'=>'operator-worker','password'=>str_repeat('c',64),
                'host'=>Heartbeat::SOCKET,'port'=>0,'prefix'=>Heartbeat::PREFIX,'persistent'=>false],
            'queue.connections.'.Queue::OPERATOR_CONNECTION=>['driver'=>'redis','connection'=>'failover_operator',
                'queue'=>Queue::OPERATOR_NAME,'retry_after'=>Queue::RETRY_AFTER]]);
    }

    private function workerHeartbeat($value, $ttl): void
    {
        $this->workerProfile();
        $redis = \Mockery::mock();
        $redis->shouldReceive('get')->with(Queue::OPERATOR_HEARTBEAT)->andReturn($value);
        $redis->shouldReceive('pttl')->with(Queue::OPERATOR_HEARTBEAT)->andReturn($ttl);
        Redis::shouldReceive('connection')->with(Heartbeat::CONNECTION)->andReturn($redis);
    }
}
