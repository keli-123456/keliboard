<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\UserOnlineService;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class UserOnlineServiceTest extends TestCase
{
    public function test_calculate_device_count_deduplicates_repeated_ip_within_one_node_in_strict_mode(): void
    {
        $ipsArray = [
            'hysteria21' => [
                'aliveips' => ['1.1.1.1_1', '1.1.1.1_2', '2.2.2.2_1'],
                'lastupdateAt' => time(),
            ],
            'alive_ip' => 99,
        ];

        $count = UserOnlineService::calculateDeviceCount($ipsArray, 0);

        $this->assertSame(2, $count);
    }

    public function test_calculate_device_count_counts_same_ip_once_per_node_in_strict_mode(): void
    {
        $ipsArray = [
            'hysteria21' => [
                'aliveips' => ['1.1.1.1', '1.1.1.1'],
                'lastupdateAt' => time(),
            ],
            'vless2' => [
                'aliveips' => ['1.1.1.1', '::ffff:1.1.1.1'],
                'lastupdateAt' => time(),
            ],
        ];

        $count = UserOnlineService::calculateDeviceCount($ipsArray, 0);

        $this->assertSame(2, $count);
    }

    public function test_calculate_device_count_deduplicates_ips_in_loose_mode(): void
    {
        $ipsArray = [
            'hysteria21' => [
                'aliveips' => ['1.1.1.1_1', '2.2.2.2_1'],
                'lastupdateAt' => time(),
            ],
            'vless2' => [
                'aliveips' => ['1.1.1.1_2', '3.3.3.3_1'],
                'lastupdateAt' => time(),
            ],
        ];

        $count = UserOnlineService::calculateDeviceCount($ipsArray, 1);

        $this->assertSame(3, $count);
    }

    public function test_normalize_hmset_parameters_converts_flat_arguments_to_hash_map(): void
    {
        $method = new \ReflectionMethod(UserOnlineService::class, 'normalizeHmsetParameters');
        $method->setAccessible(true);

        $normalized = $method->invoke(null, ['ALIVE_IP_ACTIVE_COUNTS', '104875', '2', '120220', '1']);

        $this->assertSame([
            'ALIVE_IP_ACTIVE_COUNTS',
            [
                '104875' => '2',
                '120220' => '1',
            ],
        ], $normalized);
    }

    public function test_normalize_hmset_parameters_keeps_hash_map_shape_unchanged(): void
    {
        $method = new \ReflectionMethod(UserOnlineService::class, 'normalizeHmsetParameters');
        $method->setAccessible(true);

        $normalized = $method->invoke(null, [
            'ALIVE_IP_ACTIVE_COUNTS',
            [
                '104875' => '2',
                '120220' => '1',
            ],
        ]);

        $this->assertSame([
            'ALIVE_IP_ACTIVE_COUNTS',
            [
                '104875' => '2',
                '120220' => '1',
            ],
        ], $normalized);
    }

    public function test_normalize_hmget_parameters_converts_flat_arguments_to_field_list(): void
    {
        $method = new \ReflectionMethod(UserOnlineService::class, 'normalizeHmgetParameters');
        $method->setAccessible(true);

        $normalized = $method->invoke(null, ['ALIVE_IP_ACTIVE_COUNTS', '104875', '120220']);

        $this->assertSame([
            'ALIVE_IP_ACTIVE_COUNTS',
            ['104875', '120220'],
        ], $normalized);
    }

    public function test_normalize_hmget_parameters_keeps_field_list_shape_unchanged(): void
    {
        $method = new \ReflectionMethod(UserOnlineService::class, 'normalizeHmgetParameters');
        $method->setAccessible(true);

        $normalized = $method->invoke(null, [
            'ALIVE_IP_ACTIVE_COUNTS',
            ['104875', '120220'],
        ]);

        $this->assertSame([
            'ALIVE_IP_ACTIVE_COUNTS',
            ['104875', '120220'],
        ], $normalized);
    }

    private function realtimeRedis(): Connection
    {
        config([
            'cache.default' => 'redis',
            'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache'],
        ]);
        UserOnlineService::markRealtimeIndexReady();

        $connection = $this->createMock(Connection::class);
        $redis = $this->createStub(Factory::class);
        $redis->method('connection')->willReturn($connection);
        app()->instance('redis', $redis);

        return $connection;
    }

    public function test_realtime_summary_sums_id_keyed_device_counts_across_batches_without_changing_users(): void
    {
        $ids = array_map('strval', [1, ...range(10001, 15035)]);
        $batches = array_chunk($ids, 1000);
        $this->realtimeRedis()->expects($this->exactly(7))->method('command')
            ->willReturnCallback(function (string $command, array $parameters) use ($ids, &$batches): array {
                if ($command === 'zrangebyscore') {
                    $this->assertSame('ALIVE_IP_ACTIVE_USERS', $parameters[0]);
                    return $ids;
                }

                $this->assertSame('hmget', $command);
                $fields = array_shift($batches);
                $this->assertSame(['ALIVE_IP_ACTIVE_COUNTS', $fields], $parameters);
                $counts = [];
                foreach ($fields as $id) {
                    $counts[$id] = $id >= 10001 && $id <= 11020 ? '2' : '1';
                }

                return $counts;
            });

        $summary = UserOnlineService::getRealtimeSummary();
        $this->assertSame(5036, $summary['online_users']);
        $this->assertSame(6056, $summary['online_devices']);
        $this->assertSame($summary, UserOnlineService::getRealtimeSummary());
    }

    public static function deviceCountReplies(): array
    {
        return [
            'by user ID, out of order' => [[8 => null, 2 => '4', 9 => false, 1 => '0', 99 => '3', 7 => '-1']],
            'missing field must not fall back to another user ID' => [[99 => '3', 1 => '0', 2 => '4', 7 => '-1']],
            'by position' => [['3', null, '4', '0', false, '-1']],
        ];
    }

    #[DataProvider('deviceCountReplies')]
    public function test_device_counts_respect_reply_shape_and_missing_fields(array $reply): void
    {
        $this->realtimeRedis()->expects($this->once())->method('command')
            ->with('hmget', ['ALIVE_IP_ACTIVE_COUNTS', ['99', '8', '2', '1', '9', '7']])
            ->willReturn($reply);

        $method = new \ReflectionMethod(UserOnlineService::class, 'getRealtimeCountsForUserIds');
        $this->assertSame(
            [99 => 3, 2 => 4, 1 => 0, 7 => 0],
            $method->invoke(null, [99, 8, 2, 1, 9, 7, '99', 0])
        );
    }

    public function test_extract_alive_ips_deduplicates_same_ip_across_nodes(): void
    {
        $method = new \ReflectionMethod(UserOnlineService::class, 'extractAliveIps');
        $method->setAccessible(true);

        $ips = $method->invoke(null, [
            'vless28' => [
                'aliveips' => ['1.1.1.1', '2.2.2.2'],
                'lastupdateAt' => time(),
            ],
            'tuic31' => [
                'aliveips' => ['1.1.1.1', '3.3.3.3'],
                'lastupdateAt' => time(),
            ],
            'alive_ip' => 3,
        ]);

        $this->assertSame(['1.1.1.1', '2.2.2.2', '3.3.3.3'], $ips);
    }

    public function test_summarize_alive_cache_ignores_stale_node_entries(): void
    {
        $method = new \ReflectionMethod(UserOnlineService::class, 'summarizeAliveCache');
        $method->setAccessible(true);

        $now = time();
        $summary = $method->invoke(null, [
            'vless8' => [
                'aliveips' => ['1.1.1.1', '2.2.2.2'],
                'lastupdateAt' => $now - 10,
            ],
            'tuic9' => [
                'aliveips' => ['3.3.3.3'],
                'lastupdateAt' => $now - 200,
            ],
            'alive_ip' => 99,
        ], 1, $now);

        $this->assertSame(2, $summary['alive_ip']);
        $this->assertSame(['1.1.1.1', '2.2.2.2'], $summary['ips']);
        $this->assertArrayHasKey('vless8', $summary['nodes']);
        $this->assertArrayNotHasKey('tuic9', $summary['nodes']);
    }

    public function test_calculate_device_count_normalizes_same_ip_variants_in_loose_mode(): void
    {
        $ipsArray = [
            'vless8' => [
                'aliveips' => ['27.37.83.78', '27.37.83.78 ', '::ffff:27.37.83.78'],
                'lastupdateAt' => time(),
            ],
            'tuic9' => [
                'aliveips' => ['27.37.83.78'],
                'lastupdateAt' => time(),
            ],
        ];

        $count = UserOnlineService::calculateDeviceCount($ipsArray, 1);

        $this->assertSame(1, $count);
    }

    public function test_extract_alive_ips_normalizes_same_ip_variants(): void
    {
        $method = new \ReflectionMethod(UserOnlineService::class, 'extractAliveIps');
        $method->setAccessible(true);

        $ips = $method->invoke(null, [
            'vless8' => [
                'aliveips' => ['27.37.83.78', '27.37.83.78 ', '::ffff:27.37.83.78'],
                'lastupdateAt' => time(),
            ],
            'tuic9' => [
                'aliveips' => ['27.37.83.78'],
                'lastupdateAt' => time(),
            ],
        ]);

        $this->assertSame(['27.37.83.78'], $ips);
    }

    public function test_display_summary_always_deduplicates_same_ip_across_nodes(): void
    {
        $method = new \ReflectionMethod(UserOnlineService::class, 'summarizeAliveDisplayCache');
        $method->setAccessible(true);

        $summary = $method->invoke(null, [
            'vless8' => [
                'aliveips' => ['211.158.12.8', '211.158.12.8', '123.147.236.68'],
                'lastupdateAt' => time(),
            ],
            'tuic9' => [
                'aliveips' => ['211.158.12.8', '::ffff:211.158.12.8', '211.158.12.8 '],
                'lastupdateAt' => time(),
            ],
        ]);

        $this->assertSame(2, $summary['alive_ip']);
        $this->assertSame(['123.147.236.68', '211.158.12.8'], $summary['ips']);
    }

    public function test_online_and_risk_count_deduplicates_all_node_latency_test(): void
    {
        $ipsArray = [
            'trojan53' => [
                'aliveips' => ['211.158.12.8'],
                'lastupdateAt' => time(),
            ],
            'vless54' => [
                'aliveips' => ['211.158.12.8'],
                'lastupdateAt' => time(),
            ],
            'hysteria255' => [
                'aliveips' => ['::ffff:211.158.12.8'],
                'lastupdateAt' => time(),
            ],
        ];

        $this->assertSame(1, UserOnlineService::calculateOnlineDeviceCount($ipsArray));
        $this->assertSame(3, UserOnlineService::calculateDeviceCount($ipsArray, 0));
    }

    public function test_node_users_cache_key_is_stable_and_namespaced(): void
    {
        $this->assertSame(
            'ALIVE_IP_NODE_USERS_HYSTERIA2_7',
            UserOnlineService::nodeUsersCacheKey('hysteria2', 7)
        );
    }
}
