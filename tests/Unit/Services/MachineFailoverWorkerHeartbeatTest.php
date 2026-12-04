<?php

namespace Tests\Unit\Services;

use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit;
use App\Services\ServerMachine\Cloud\MachineFailoverQueue as Queue;
use App\Services\ServerMachine\Cloud\MachineFailoverWorkerHeartbeat as Heartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestsWorkerHeartbeat;
use Tests\TestCase;

final class MachineFailoverWorkerHeartbeatTest extends TestCase
{
    use TestsWorkerHeartbeat;

    public function test_worker_checks_only_its_dedicated_key_and_selector(): void
    {
        $this->workerHeartbeat(str_repeat('b',32),15000);
        MachineFailoverOperatorPermit::requireConsumer();
        self::assertSame('(+get +pttl %R~'.Heartbeat::PREFIX.Queue::OPERATOR_HEARTBEAT.')',
            trim(file_get_contents(base_path('deploy/failover/operator-worker-heartbeat.selector'))));
        Redis::shouldHaveReceived('connection')->with(Heartbeat::CONNECTION)->once();
    }

    public static function invalidReads(): array
    {
        return [[false,100], ['bad',100], [str_repeat('f',32),0], [str_repeat('f',32),-1],
            [str_repeat('f',32),-2], [str_repeat('f',32),15001], [str_repeat('f',32),'200']];
    }

    #[DataProvider('invalidReads')]
    public function test_invalid_or_expired_heartbeat_is_not_ready($value,$ttl): void
    {
        $this->workerHeartbeat($value,$ttl);
        $this->expectExceptionMessage('runner_disabled');
        Heartbeat::requireReady();
    }

    public static function wrongProfiles(): array
    {
        return [['username','operator-producer'],['username','default'],['host','localhost'],['prefix','other:'],['url','redis://localhost']];
    }

    #[DataProvider('wrongProfiles')]
    public function test_wrong_role_or_transport_fails_before_connecting($field,$value): void
    {
        $this->workerProfile();
        config(['database.redis.failover_operator.'.$field=>$value]);
        Redis::shouldReceive('connection')->never();
        $this->expectExceptionMessage('runner_disabled');
        Heartbeat::requireReady();
    }

    public function test_acl_denial_does_not_fall_back_to_cache_or_producer(): void
    {
        $this->workerProfile();
        $redis=\Mockery::mock();
        $redis->shouldReceive('get')->once()->with(Queue::OPERATOR_HEARTBEAT)->andThrow(new \RuntimeException('NOPERM'));
        Redis::shouldReceive('connection')->once()->with(Heartbeat::CONNECTION)->andReturn($redis);
        Cache::shouldReceive('get')->never();
        $this->expectException(CloudException::class);
        $this->expectExceptionMessage('runner_disabled');
        MachineFailoverOperatorPermit::requireConsumer();
    }
}
