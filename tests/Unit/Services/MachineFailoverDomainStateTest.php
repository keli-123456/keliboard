<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\ServerMachine;
use App\Services\Node\NodeInstanceRegistry;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverDomainState as Domain;
use App\Services\ServerMachine\Cloud\MachineFailoverExecutionGate;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorRedis as ManualRedis;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetHttpTransport;
use App\Services\ServerMachine\MachineAddressInventory;
use Closure;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use LogicException;
use Tests\Support\MachineFailoverOperatorRedisFixture;
use Tests\TestCase;

final class MachineFailoverDomainStateTest extends TestCase
{
    private ServerMachine $machine;
    private string $installation;

    protected function setUp(): void
    {
        parent::setUp();
        $db = new Manager(app());
        $db->addConnection(['driver'=>'sqlite', 'database'=>':memory:', 'prefix'=>'']);
        $db->bootEloquent();
        app()->instance('db', $db->getDatabaseManager());
        $connection = $db->getConnection();
        app()->instance('db.schema', $connection->getSchemaBuilder());
        $connection->getSchemaBuilder()->create('v2_machine_failover_member', function (Blueprint $table) {
            $table->integer('machine_id');
            $table->boolean('enabled');
        });
        $connection->table('v2_machine_failover_member')->insert(['machine_id'=>41, 'enabled'=>true]);
        $connection->getSchemaBuilder()->create('v2_machine_dns_credential', function (Blueprint $table) {
            $table->id();
            $table->string('provider');
            $table->integer('revision');
        });
        $connection->table('v2_machine_dns_credential')->insert(['id'=>31, 'provider'=>'aliyun', 'revision'=>4]);
        $connection->getSchemaBuilder()->create('v2_machine_dns_binding', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled');
        });
        $this->machine = (new ServerMachine())->forceFill(['id'=>41, 'token'=>'fixture', 'is_active'=>true]);
        $this->installation = str_repeat('a', 32);
        MachineFailoverOperatorRedisFixture::install();
        config(['machine_failover.operator_private_state' => true]);

        $redis = new class extends Connection {
            private array $rows = [];
            public function createSubscription($channels, Closure $callback, $method = 'subscribe') { throw new LogicException(); }
            public function command($method, array $parameters = [])
            {
                $key = $parameters[$method === 'eval' ? 2 : 0];
                return match ($method) {
                    'get' => $this->rows[$key] ?? false,
                    'set' => isset($this->rows[$key]) ? false : (bool) ($this->rows[$key] = $parameters[1]),
                    'setex' => (bool) ($this->rows[$key] = $parameters[2]),
                    'eval' => ($this->rows[$key] ?? null) === $parameters[3] ? $this->remove($key) : 0,
                    default => throw new LogicException('Test requires an explicitly allowed Redis primitive'),
                };
            }
            private function remove(string $key): int { unset($this->rows[$key]); return 1; }
        };
        Redis::swap(new class($redis) {
            public function __construct(private readonly Connection $redis) {}
            public function connection(string $name): Connection
            {
                if ($name !== ManualRedis::REDIS_CONNECTION) throw new LogicException('Unexpected shared Redis connection');
                return $this->redis;
            }
        });
    }

    private function frame(int $at, string $session = 'd'): array
    {
        return ['installation_id'=>$this->installation, 'at'=>$at, 'ips'=>[['ip'=>'8.8.4.4', 'observed'=>false]],
            'runtime'=>['version'=>'v0.1.fixture','binary_sha256'=>str_repeat('b',64),'observation_session'=>str_repeat($session,32)]];
    }

    public function test_same_domain_key_mutually_excludes_web_and_worker(): void
    {
        foreach (['machine-cloud:account:17', 'machine-dns:credential:31', 'machine-dns:hostname:' . str_repeat('1', 64)] as $key) {
            config(['database.redis.failover_operator.username'=>ManualRedis::PRODUCER]);
            $web = Domain::lock($key, 120);
            self::assertTrue($web->get());
            config(['database.redis.failover_operator.username'=>ManualRedis::WORKER]);
            $worker = Domain::lock($key, 120);
            self::assertFalse($worker->get());
            self::assertTrue($web->release());
            self::assertTrue($worker->get());
            self::assertTrue($worker->release());
        }
    }

    public function test_domain_profile_does_not_self_authorize_mixed_writer_cutover(): void
    {
        $this->expectException(CloudException::class);
        $this->expectExceptionMessage('operator_writer_cohort_unverified');
        ManualRedis::assertCoordination();
    }

    public function test_live_legacy_dns_binding_blocks_the_manual_lane_even_with_a_cohort_marker(): void
    {
        ManualRedis::connection()->setex('state:verified-writer-cohort', 60, 'machine-domain-v1');
        DB::table('v2_machine_dns_binding')->insert(['enabled'=>false]);
        ManualRedis::assertCoordination();
        DB::table('v2_machine_dns_binding')->insert(['enabled'=>true]);

        $this->expectExceptionMessage('legacy_dns_writer_active');
        ManualRedis::assertCoordination();
    }

    public function test_dns_provider_call_holds_the_same_hostname_and_credential_locks_as_web(): void
    {
        config(['database.redis.failover_operator.username'=>ManualRedis::WORKER]);
        $gate = $this->createMock(MachineFailoverExecutionGate::class);
        $gate->expects(self::exactly(2))->method('assertAllowed')->with('dns_set_write');
        $client = $this->createMock(DnsProviderClient::class);
        $client->expects(self::once())->method('recordSetWrite')->willReturnCallback(function (): string {
            config(['database.redis.failover_operator.username'=>ManualRedis::PRODUCER]);
            self::assertFalse(Domain::lock('machine-dns:credential:31', 120)->get());
            self::assertFalse(Domain::lock('machine-dns:hostname:' . hash('sha256', 'edge.example.net'), 120)->get());
            return 'fixture-record';
        });
        $transport = new MachineDnsRecordSetHttpTransport($client, $gate);
        self::assertSame('fixture-record', $transport->write('fixture', [
            'hostname'=>'EDGE.example.net.', 'credential_id'=>31, 'credential_revision'=>4, 'provider'=>'aliyun',
        ], []));
        self::assertTrue(Domain::lock('machine-dns:credential:31', 120)->get());
    }

    public function test_scoped_read_never_falls_back_to_shared_evidence(): void
    {
        $key = 'machine_addresses:41:' . hash('sha256', 'fixture');
        Cache::put($key, [$this->installation=>$this->frame(time())], 120);
        $inventory = app(MachineAddressInventory::class);
        self::assertNotEmpty($inventory->snapshots([$this->machine])[41]);
        self::assertSame([], Domain::withEvidence(fn () => $inventory->snapshots([$this->machine], true))[41]);
        self::assertFalse(Domain::reading());

        $now = time();
        Domain::full($this->machine, $this->frame($now - 1));
        $probe = ['schema'=>1, 'state'=>'ready', 'checked_at'=>$now - 1, 'revision'=>str_repeat('c', 64), 'targets'=>[]];
        Domain::fast($this->machine, $this->installation, $probe, '123-' . ($now - 2) . '000000000');
        $row = Domain::withEvidence(fn () => $inventory->snapshots([$this->machine], true))[41][$this->installation];
        self::assertSame($probe, $row['entry_probe']);
        Domain::full($this->machine, $this->frame($now, 'e'));
        self::assertArrayNotHasKey('entry_probe', Domain::machine($this->machine)[$this->installation]);
        Domain::conflict(41);
        self::assertSame([], Domain::withEvidence(fn () => $inventory->snapshots([$this->machine], true))[41]);
        self::assertNotEmpty($inventory->snapshots([$this->machine])[41]);
    }

    public function test_private_inventory_counts_only_fresh_explicit_reports_and_does_not_replay_probes(): void
    {
        $inventory = app(MachineAddressInventory::class);
        $at = time() - 12;
        $runtime = $this->frame($at)['runtime'] + ['configured_nodes'=>[], 'private_note'=>'not-for-worker'];
        $probe = ['schema'=>1, 'state'=>'ready', 'revision'=>str_repeat('c', 64), 'targets'=>[]];
        foreach ([$at, $at+2, $at+4] as $t) {
            $inventory->record($this->machine, $this->installation, ['public_ipv4'=>'8.8.4.4'], $t,
                $runtime + ['observation_uptime'=>$t-$at], $probe + ['checked_at'=>$t]);
        }
        $row = fn () => Domain::withEvidence(fn () => $inventory->snapshots([$this->machine])[41][$this->installation]);
        self::assertSame([$at, $at+2, $at+4], $row()['report_streak']['at']);
        self::assertArrayNotHasKey('private_note', $row()['runtime']);
        $tick = ['session'=>'123-'.($at-1).'000000000', 'sequence'=>1];
        $inventory->record($this->machine, $this->installation, null, $at+6, [], $probe + ['checked_at'=>$at+6], null, $tick);
        $tick['sequence']++;
        $inventory->record($this->machine, $this->installation, null, $at+8, [], $probe + ['checked_at'=>$at+1], null, $tick);
        self::assertSame($at+6, $row()['entry_probe']['checked_at']);
        self::assertCount(3, $row()['report_streak']['at']);
        $inventory->record($this->machine, $this->installation, [], $at+10, $runtime + ['observation_uptime'=>10]);
        self::assertSame([], $row()['report_streak']);
        self::assertArrayNotHasKey('entry_probe', $row());
        $this->machine->token = 'rotated';
        self::assertSame([], Domain::machine($this->machine));
    }

    public function test_bad_profile_cannot_hide_shared_reports_from_web_or_supply_them_to_the_worker(): void
    {
        config(['database.redis.failover_operator.username'=>'default']);
        $inventory = app(MachineAddressInventory::class);
        $inventory->record($this->machine, $this->installation, ['public_ipv4'=>'8.8.4.4'], time(), $this->frame(time())['runtime']);
        self::assertArrayHasKey($this->installation, $inventory->snapshots([$this->machine])[41]);
        try {
            Domain::withEvidence(fn () => $inventory->snapshots([$this->machine]));
            self::fail('A private read must not fall through to the shared cache.');
        } catch (CloudException $e) {
            self::assertSame('operator_redis_isolation_unverified', $e->getMessage());
        }
        self::assertFalse(Domain::reading());
    }

    public function test_private_node_reports_admit_only_scoped_authenticated_observations(): void
    {
        $now = time();
        $source = ['machine_id'=>41, 'installation_id'=>$this->installation];
        Domain::node(4, ['machine_id'=>42]+$source, ['last_status_at'=>$now], $now);
        Domain::node(4, $source, ['online_users'=>1200], $now);
        self::assertSame([], Domain::nodeReports(4));
        Domain::node(4, $source, ['last_status_at'=>$now, 'online_users'=>1200], $now);
        $rows = Domain::withEvidence(fn () => app(NodeInstanceRegistry::class)->snapshot(4));
        self::assertSame([$source+['last_seen_at'=>$now, 'last_status_at'=>$now]], $rows);
    }
}
