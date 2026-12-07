<?php

namespace Tests\Unit\Services;

use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit;
use App\Services\ServerMachine\Cloud\MachineFailoverQueue as Queue;
use App\Services\ServerMachine\Cloud\MachineFailoverWorkerHeartbeat as Heartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Carbon;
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

    public function test_only_progress_in_a_live_check_can_refresh_the_worker_key(): void
    {
        $this->workerProfile();
        $owner = str_repeat('a', 32);
        $worker = new Heartbeat($owner);
        $redis = \Mockery::mock();
        Redis::shouldReceive('connection')->with(Heartbeat::CONNECTION)->andReturn($redis);
        $redis->shouldReceive('get')->with(Queue::OPERATOR_HEARTBEAT)->times(3)->andReturn($owner);
        $redis->shouldReceive('pttl')->with(Queue::OPERATOR_HEARTBEAT)->times(3)->andReturn(4000);
        $redis->shouldReceive('setex')->with(Queue::OPERATOR_HEARTBEAT, 15, $owner)->times(3)->andReturn(true);
        $start = time();
        $worker->pulse();
        try {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($start));
            $this->expectExceptionMessage('operator_confirmation_expired');
            $worker->duringCheck($start + 60, function () use ($start, $worker) {
                foreach ([1, 10, 20, 60] as $elapsed) {
                    Carbon::setTestNow(Carbon::createFromTimestampUTC($start + $elapsed));
                    $worker->pulse();
                }
            });
        } finally {
            Carbon::setTestNow();
            $worker->pulse();
        }
    }

    public function test_worker_cannot_renew_a_replaced_or_expired_heartbeat(): void
    {
        $this->workerProfile();
        $owner = str_repeat('a', 32);
        $redis = \Mockery::mock();
        Redis::shouldReceive('connection')->with(Heartbeat::CONNECTION)->andReturn($redis);
        $redis->shouldReceive('get')->with(Queue::OPERATOR_HEARTBEAT)->andReturn(str_repeat('b', 32), $owner);
        $redis->shouldReceive('pttl')->with(Queue::OPERATOR_HEARTBEAT)->andReturn(12000, -2);
        $redis->shouldReceive('setex')->never();
        $worker = new Heartbeat($owner);
        for ($i = 0; $i < 2; $i++) {
            try {
                $worker->duringCheck(time() + 60, fn () => self::fail('Lost worker entered the check'));
                self::fail('Missing heartbeat accepted');
            } catch (CloudException $error) {
                self::assertSame('runner_disabled', $error->getMessage());
            }
        }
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
