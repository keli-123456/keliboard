<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Jobs\MachineFailoverOperatorRunJob as ManualJob;
use App\Jobs\MachineFailoverOperatorStartJob;
use App\Jobs\MachineMemberIpv6CheckJob;
use App\Jobs\MachineFailoverRunJob as LegacyJob;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit as Permit;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorRedis as ManualRedis;
use App\Services\ServerMachine\Cloud\MachineFailoverQueue as Queue;
use App\Services\ServerMachine\Cloud\MachineFailoverRunner;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MachineFailoverOperatorRedisFixture as Fixture;
use Tests\TestCase;

final class MachineFailoverOperatorRedisTest extends TestCase
{
    public function test_native_and_manual_jobs_do_not_share_connections(): void
    {
        Fixture::install();
        $manual = new ManualJob('fixture', 1, 'fixture');
        $native = new LegacyJob('fixture', 1, 'fixture');
        self::assertSame(Queue::OPERATOR_CONNECTION, $manual->connection);
        self::assertSame(Queue::OPERATOR_NAME, $manual->queue);
        self::assertSame(Queue::CONNECTION, $native->connection);
        $config = require base_path('config/queue.php');
        self::assertSame('default', $config['connections'][$native->connection]['connection']);
        self::assertSame(ManualRedis::REDIS_CONNECTION, config('queue.connections.'.$manual->connection.'.connection'));

        $runner = $this->createMock(MachineFailoverRunner::class);
        $runner->expects(self::once())->method('processOperator')->with('fixture', 1, 'fixture');
        foreach (['redis', Queue::CONNECTION, Queue::OPERATOR_CONNECTION] as $connection) {
            $delivery = $this->createMock(Job::class);
            $delivery->method('getConnectionName')->willReturn($connection);
            $delivery->method('getQueue')->willReturn(Queue::OPERATOR_NAME);
            $manual->setJob($delivery)->handle($runner);
        }
    }

    #[DataProvider('unsafeProfiles')]
    public function test_no_default_or_nonlocal_transport_can_pass(string $key, mixed $value): void
    {
        Fixture::install();
        config([$key => $value]);
        $this->expectException(CloudException::class);
        $this->expectExceptionMessage('operator_redis_isolation_unverified');
        ManualRedis::connection(ManualRedis::PRODUCER);
    }

    public static function unsafeProfiles(): array
    {
        return [
            ['queue.connections.redis_failover_operator.connection', 'default'],
            ['database.redis.failover_operator.username', 'default'],
            ['database.redis.failover_operator.username', ManualRedis::WORKER],
            ['database.redis.failover_operator.host', '127.0.0.1'],
            ['database.redis.failover_operator.url', 'redis://fixture'],
            ['database.redis.failover_operator.database', 0],
            ['database.redis.options.password', 'fixture'],
            ['database.redis.default.host', ManualRedis::SOCKET],
            ['queue.connections.redis_failover_operator.retry_after', Queue::JOB_TIMEOUT],
            ['database.redis.failover_operator.persistent', true],
        ];
    }

    public function test_missing_queue_profile_does_not_send_a_private_job_to_the_legacy_queue(): void
    {
        Fixture::install();
        config(['queue.connections' => [Queue::CONNECTION => ['driver' => 'redis']]]);
        $this->expectExceptionMessage('operator_redis_isolation_unverified');
        new ManualJob('fixture', 1, 'fixture');
    }

    public static function dedicatedJobs(): array
    {
        return [
            'deferred start' => [MachineFailoverOperatorStartJob::class, [1, 2, 'confirmation']],
            'member IPv6' => [MachineMemberIpv6CheckJob::class, [1, 2]],
        ];
    }

    #[DataProvider('dedicatedJobs')]
    public function test_dedicated_jobs_reject_a_shared_backend_even_with_the_right_queue_name(string $job, array $args): void
    {
        Fixture::install();
        self::assertSame(Queue::OPERATOR_CONNECTION, (new $job(...$args))->connection);
        config(['queue.connections.'.Queue::OPERATOR_CONNECTION.'.connection' => 'default']);
        $this->expectException(CloudException::class);
        $this->expectExceptionMessage('operator_redis_isolation_unverified');
        new $job(...$args);
    }

    public function test_shared_heartbeat_cannot_ready_the_manual_lane(): void
    {
        $fixture = Fixture::install();
        Cache::put(Queue::OPERATOR_HEARTBEAT, str_repeat('e', 32), 15);
        $fixture->ready = false;
        $this->expectException(CloudException::class);
        $this->expectExceptionMessage('runner_disabled');
        Permit::requireConsumer();
    }

    public function test_manual_worker_heartbeat_must_be_fresh_in_the_private_lane(): void
    {
        $fixture = Fixture::install();
        Permit::requireConsumer();
        self::assertSame(['get','pttl'], $fixture->calls);
        $fixture->remaining = 16_000;
        $this->expectException(CloudException::class);
        $this->expectExceptionMessage('runner_disabled');
        Permit::requireConsumer();
    }

    public function test_example_keeps_producer_and_consumer_permissions_separate(): void
    {
        $acl = file(base_path('deploy/failover/operator-users.acl.example'), FILE_IGNORE_NEW_LINES);
        self::assertCount(3, $acl);
        self::assertStringContainsString(trim(file_get_contents(base_path('deploy/failover/operator-worker-heartbeat.selector'))), $acl[2]);
        self::assertStringNotContainsString(':reserved', $acl[1]);
        self::assertStringNotContainsString('+lpop', $acl[1]);
        self::assertStringNotContainsString('(+setex ~keli:failover:manual:machine-failover:operator-worker:ready)', $acl[1]);
        foreach (array_slice($acl, 1) as $rule) {
            self::assertStringContainsString('-@all', $rule);
            foreach (['+select','+acl','+@all','queues:stat','queues:traffic_fetch','keli:failover:standby:'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $rule);
            }
            self::assertStringContainsString('(+get +set +eval +del ~keli:failover:manual:state:lock:*)', $rule);
            self::assertStringContainsString('(+get ~keli:failover:manual:state:verified-writer-cohort)', $rule);
        }
        self::assertStringNotContainsString('(+get +setex ~keli:failover:manual:state:machine:', $acl[2]);
    }
}
