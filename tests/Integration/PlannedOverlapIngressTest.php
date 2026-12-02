<?php

namespace Tests\Integration;

use App\Http\Controllers\V2\Server\MachineController;
use App\Services\ServerMachine\Cloud\{MachineFailoverAgentOnly,MachineFailoverDomainState,MachineFailoverOperatorPermit,MachineFailoverOperatorRedis};
use App\Services\ServerMachine\{MachineAddressInventory,MachineEntryProbe,MachineIdentityGuard};
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;
use Tests\Unit\Services\MachineFailoverNativeBridgeTest;

// Only run against a locally assembled private overlay. No transport or Redis fallback.
final class ReportFixtureRedis
{
    public const PRODUCER = 'operator-producer', WORKER = 'operator-worker';
    public static Connection $store;
    public static function connection(?string $role = null): Connection { return self::$store; }
}

final class PlannedOverlapIngressTest extends MachineFailoverNativeBridgeTest
{
    public function test_private_overlap_ingress_from_http_status_and_telemetry(): void
    {
        self::assertTrue(class_exists(MachineFailoverDomainState::class), 'Load the assembled private runtime before running this test');
        self::assertFalse(class_exists(MachineFailoverOperatorRedis::class, false));
        class_alias(ReportFixtureRedis::class, MachineFailoverOperatorRedis::class);
        [$source, $machine, $task, $run, , $release] = $this->plannedOverlapFixture();
        ReportFixtureRedis::$store = new class extends Connection {
            public array $kv = [];
            public function createSubscription($channels, \Closure $callback, $method = 'subscribe') {}
            public function command($method, array $p = []) {
                if ($method === 'eval') {
                    if (($this->kv[$p[2]] ?? null) !== $p[3]) return 0;
                    unset($this->kv[$p[2]]);
                    return 1;
                }
                return match ($method) {
                    'get' => $this->kv[$p[0]] ?? false,
                    'setex' => $this->kv[$p[0]] = $p[2],
                    'set' => !isset($this->kv[$p[0]]) && (bool) ($this->kv[$p[0]] = $p[1]),
                    default => throw new \LogicException($method),
                };
            }
        };
        config(['machine_failover.operator_private_state' => true]);
        $old = $source['source']->installation_id;
        $next = $task->installation_id;
        $ip = $task->public_ips[0];
        $now = time();
        $task->fill(['dispatched_at' => $now - 40])->save();
        $controller = app(MachineController::class);
        $request = fn ($id, $fields) => Request::create('/fixture', 'POST',
            $fields + ['machine_id' => $machine->id, 'token' => $machine->token], [], [], ['HTTP_X_KELI_INSTANCE_ID' => $id]);
        $workerRead = fn () => MachineFailoverOperatorPermit::worker($run,
            fn () => app(MachineAddressInventory::class)->snapshots([$machine], true)[$machine->id]);
        $status = function ($id, $addr, $at) use ($controller, $request, $release, $now, $old) {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($at));
            try {
                $payload = ['ip' => ['public_ipv4' => $addr], 'version' => $release->version,
                    'runtime' => ['binary_sha256' => $release->binary_sha256, 'node_statuses' => [],
                        'observation' => ['schema' => 1, 'session' => str_repeat($id === $old ? 'e' : 'c', 32), 'pid' => 1,
                            'started_at' => 1, 'uptime_seconds' => 100 + $at - $now]]];
                $res = $controller->status($request($id, ['status' => $payload]));
                self::assertSame(true, $res->getData(true)['identity_conflict'] ?? null);
            } finally { Carbon::setTestNow(); }
        };
        app(MachineIdentityGuard::class)->observeInstallation($machine->id, $old);
        foreach ([-6, -5] as $i) $status($next, $ip, $now + $i);
        self::assertFalse(MachineFailoverAgentOnly::consecutive($workerRead()[$next] ?? [], $task->dispatched_at, $now, [$ip]));
        self::assertSame('waiting_reports', $this->operatorTick(['id'=>$run->id])['members'][0]['phase']);
        $status($next, $ip, $now - 4);
        $status($old, $source['sourceIp'], $now);
        $rows = $workerRead();
        self::assertEqualsCanonicalizing([$old,$next], array_keys($rows));
        self::assertSame([$now-6,$now-5,$now-4], $rows[$next]['report_streak']['at']);
        self::assertTrue(MachineFailoverAgentOnly::consecutive($rows[$next], $task->dispatched_at, $now, [$ip]));
        $status($next, $ip, $now - 5);
        self::assertSame($rows, $workerRead(), 'An older full report must not change the streak');

        $config = app(MachineEntryProbe::class)->configuration();
        $probe = ['schema'=>1, 'revision'=>$config['revision'], 'state'=>'ready', 'checked_at'=>$now-2,
            'targets'=>array_map(fn ($t) => ['id'=>$t['id'], 'status'=>'reachable', 'source_ip'=>$ip], $config['targets'])];
        $tick = ['session'=>'1-' . ($now-20) . '000000000', 'sequence'=>1,
            'status'=>['cpu'=>0,'mem'=>['total'=>1,'used'=>0],'swap'=>['total'=>0,'used'=>0],'net'=>null,'uptime'=>100],
            'entry_probe'=>$probe];
        $res = $controller->telemetry($request($next, $tick));
        self::assertSame(200, $res->getStatusCode(), $res->getContent());
        self::assertSame(true, $res->getData(true)['identity_conflict'] ?? null);
        $rows = $workerRead();
        self::assertSame($now-2, $rows[$next]['entry_probe']['checked_at']);
        self::assertSame('reachable', app(MachineAddressInventory::class)->probes($rows, $now)[$next]['status']);
        $tick['entry_probe']['checked_at']--;
        $controller->telemetry($request($next, $tick));
        self::assertSame($rows, $workerRead(), 'An older fast report must not replace the probe');
        $tick['entry_probe']['checked_at'] = $now;
        foreach ($tick['entry_probe']['targets'] as $i => $target) $tick['entry_probe']['targets'][$i]['source_ip'] = $source['sourceIp'];
        self::assertSame(200, $controller->telemetry($request($old, $tick))->getStatusCode());
        $advanced = $this->operatorTick(['id'=>$run->id])['members'][0];
        self::assertSame('awaiting_dns', $advanced['phase'], ($advanced['reason'] ?? '-') . ':' . $task->fresh()->status . ':' . $task->fresh()->reason);
        $key = 'state:machine:' . $machine->id . ':' . hash('sha256', $machine->token);
        $retained = ReportFixtureRedis::$store->get($key);
        $status(str_repeat('7', 32), $ip, $now - 1);
        self::assertSame($retained, ReportFixtureRedis::$store->get($key));
        self::assertSame([], $workerRead(), 'An unexpected third installation must block even earlier evidence');
    }
}
