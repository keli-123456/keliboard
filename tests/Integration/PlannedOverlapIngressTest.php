<?php

namespace Tests\Integration;

use App\Http\Controllers\V2\Server\MachineController;
use App\Services\Node\{NodeInstanceRegistry,NodeReportSource};
use App\Services\ServerMachine\Cloud\MachineFailoverReportConflict;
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
    private function privateStore(): void
    {
        self::assertTrue(class_exists(MachineFailoverDomainState::class), 'Load the assembled private runtime before running this test');
        if (!class_exists(MachineFailoverOperatorRedis::class, false)) class_alias(ReportFixtureRedis::class, MachineFailoverOperatorRedis::class);
        self::assertTrue(is_a(MachineFailoverOperatorRedis::class, ReportFixtureRedis::class, true));
        ReportFixtureRedis::$store = new class extends Connection {
            public array $kv = [];
            public ?string $busyKey = null;
            public int $busyAttempts = 0;
            public int $misses = 0;
            public function createSubscription($channels, \Closure $callback, $method = 'subscribe') {}
            public function command($method, array $p = []) {
                if ($method === 'set' && $p[0] === $this->busyKey && $this->busyAttempts > 0) {
                    $this->busyAttempts--;
                    $this->misses++;
                    return false;
                }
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
    }

    public function test_private_candidate_error_survives_full_reports_without_replacing_the_probe(): void
    {
        $this->privateStore();
        [, $machine, $task] = $this->plannedOverlapFixture();
        config(['machine_failover.operator_private_state' => true]);
        $now = time();
        $session = str_repeat('c', 32);
        $ip = $task->public_ips[0];
        $id = $task->installation_id;
        $row = ['installation_id'=>$id, 'runtime'=>['binary_sha256'=>str_repeat('e',64), 'observation_session'=>$session]];
        $full = fn ($at) => MachineFailoverDomainState::full($machine, ['at'=>$now+$at] + $row);
        $read = fn () => MachineFailoverDomainState::machine($machine)[$id];
        $full(-16);
        $probe = ['schema'=>1,'revision'=>str_repeat('a',64),'state'=>'ready','candidate_session'=>$session,
            'candidate_elapsed_seconds'=>100,'consecutive_failures'=>2,'failed_target_attempts'=>3,'source_failures'=>[$ip=>2],
            'targets'=>array_map(fn ($t)=>['id'=>$t['id'],'status'=>'unreachable','source_ip'=>$ip],app(MachineEntryProbe::class)->configuration()['targets'])];
        $send = fn ($at, $state) => MachineFailoverDomainState::fast($machine, $id,
            ['state'=>$state,'checked_at'=>$now+$at] + $probe, '1-'.($now-30).'000000000');
        $send(-15, 'ready'); $send(-10, 'error');
        self::assertSame($now-15, $read()['entry_probe']['checked_at']);
        self::assertSame($now-10, $read()['candidate_failure_break_at']);
        $full(-9); $send(-5, 'ready'); $send(0, 'ready');
        self::assertSame($now-10, $read()['candidate_failure_break_at']);
        self::assertSame($now, $read()['entry_probe']['checked_at']);
    }

    private function nodeReport(int $machine, string $id, int $node = 56): void
    {
        $request = Request::create('/fixture', 'POST', [], [], [], ['HTTP_X_KELI_INSTANCE_ID' => $id]);
        $request->attributes->set('node_report_source', NodeReportSource::resolve($request, $machine));
        self::assertTrue(app(NodeInstanceRegistry::class)->record((object) ['id'=>$node], $request, ['last_status_at'=>time()]));
    }

    public function test_private_overlap_ingress_keeps_all_identities_and_never_clears_an_ambiguous_report(): void
    {
        $this->privateStore();
        \App\Models\MachineFailoverMember::create(['machine_id'=>21,'name'=>'123','policy_id'=>4,'service_id'=>1,
            'policy_revision'=>2,'priority'=>1,'enabled'=>true]);
        config(['machine_failover.operator_private_state'=>true]);
        $guard = app(MachineIdentityGuard::class);
        $redis = ReportFixtureRedis::$store;
        $ids = [str_repeat('a',32), str_repeat('b',32)];
        $this->nodeReport(21, $ids[0]);
        $this->nodeReport(22, str_repeat('c',32));
        $this->nodeReport(21, $ids[1]);
        self::assertTrue($guard->conflicted(21));
        self::assertFalse($guard->conflicted(22));
        self::assertSame($ids, MachineFailoverReportConflict::pair($redis,21));
        $reports = MachineFailoverDomainState::withEvidence(fn () => app(NodeInstanceRegistry::class)->snapshot(56));
        self::assertSame($ids, array_column($reports, 'installation_id'));
        self::assertSame([21,21], array_column($reports, 'machine_id'));
        self::assertCount(2, array_column($reports, 'last_status_at'));
        self::assertTrue($guard->observeInstallation(21,$ids[0]));
        self::assertSame($ids, MachineFailoverReportConflict::pair($redis,21));
        $this->nodeReport(21, '');
        self::assertNull(MachineFailoverReportConflict::pair($redis,21));
        $this->nodeReport(21, $ids[0],57);
        $this->nodeReport(21, $ids[1],57);
        self::assertTrue($guard->observeInstallation(21,$ids[1]));
        self::assertNull(MachineFailoverReportConflict::pair($redis,21));
    }

    public function test_private_overlap_ingress_from_http_status_and_telemetry(): void
    {
        $this->privateStore();
        [$source, $machine, $task, $run, , $release] = $this->plannedOverlapFixture();
        (require base_path('database/migrations/2026_12_10_090000_track_failover_source_presence.php'))->up();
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
        $this->nodeReport($machine->id, $old);
        $this->nodeReport($machine->id, $next);
        self::assertSame([$old,$next], MachineFailoverReportConflict::pair(ReportFixtureRedis::$store,$machine->id));
        self::assertSame([], $workerRead(), 'Node overlap alone is not machine evidence');
        $store = ReportFixtureRedis::$store;
        $key = 'state:machine:' . $machine->id . ':' . hash('sha256', $machine->token);
        $store->busyKey = MachineFailoverDomainState::lockKey($key);
        // A sibling is publishing when the first full status arrives.
        $store->busyAttempts = 2;
        foreach ([-6, -5] as $i) $status($next, $ip, $now + $i);
        self::assertSame(2, $store->misses);
        self::assertSame([$now-6,$now-5], $workerRead()[$next]['report_streak']['at']);
        self::assertFalse(MachineFailoverAgentOnly::consecutive($workerRead()[$next] ?? [], $task->dispatched_at, $now, [$ip]));
        self::assertSame('waiting_reports', $this->operatorTick(['id'=>$run->id])['members'][0]['phase']);
        $status($next, $ip, $now - 4);
        $status($old, $source['sourceIp'], $now);
        self::assertSame($now,(int)\App\Models\MachineOwnedInstance::where('installation_id',$old)->value('agent_seen_at'));
        $rows = $workerRead();
        self::assertEqualsCanonicalizing([$old,$next], array_keys($rows));
        self::assertSame([$now-6,$now-5,$now-4], $rows[$next]['report_streak']['at']);
        self::assertTrue(MachineFailoverAgentOnly::consecutive($rows[$next], $task->dispatched_at, $now, [$ip]));
        $status($next, $ip, $now - 5);
        self::assertSame($rows, $workerRead(), 'An older full report must not change the streak');

        $config = app(MachineEntryProbe::class)->configuration();
        $probe = ['schema'=>1, 'revision'=>$config['revision'], 'state'=>'ready', 'checked_at'=>$now-2,
            'candidate_session'=>str_repeat('c',32), 'candidate_elapsed_seconds'=>98,
            'targets'=>array_map(fn ($t) => ['id'=>$t['id'], 'status'=>'reachable', 'source_ip'=>$ip], $config['targets'])];
        $tick = ['session'=>'1-' . ($now-20) . '000000000', 'sequence'=>1,
            'status'=>['cpu'=>0,'mem'=>['total'=>1,'used'=>0],'swap'=>['total'=>0,'used'=>0],'net'=>null,'uptime'=>100],
            'entry_probe'=>$probe];
        $store->busyAttempts = 3;
        $res = $controller->telemetry($request($next, $tick));
        self::assertSame(5, $store->misses);
        self::assertSame(200, $res->getStatusCode(), $res->getContent());
        self::assertSame(true, $res->getData(true)['identity_conflict'] ?? null);
        $rows = $workerRead();
        self::assertSame($now-2, $rows[$next]['entry_probe']['checked_at']);
        self::assertSame([$now-2], array_keys($rows[$next]['sampling_trace']['times']));
        self::assertSame('reachable', app(MachineAddressInventory::class)->probes($rows, $now)[$next]['status']);
        $store->busyAttempts = 1;
        $tick['entry_probe']['checked_at']--;
        $controller->telemetry($request($next, $tick));
        self::assertSame($rows, $workerRead(), 'An older fast report must not replace the probe');
        $store->busyAttempts = 100;
        $held = $tick;
        $held['entry_probe']['checked_at'] = $now;
        self::assertSame(200, $controller->telemetry($request($next, $held))->getStatusCode());
        self::assertGreaterThan(0, $store->busyAttempts);
        self::assertSame($rows, $workerRead(), 'A held lock must not be bypassed');
        $store->busyAttempts = 1;
        $tick['entry_probe']['checked_at'] = $now;
        unset($tick['entry_probe']['candidate_session'], $tick['entry_probe']['candidate_elapsed_seconds']);
        foreach ($tick['entry_probe']['targets'] as $i => $target) $tick['entry_probe']['targets'][$i]['source_ip'] = $source['sourceIp'];
        self::assertSame(200, $controller->telemetry($request($old, $tick))->getStatusCode());
        $both = $workerRead();
        self::assertArrayHasKey($now, $both[$old]['sampling_trace']['times']);
        self::assertArrayNotHasKey($now, $both[$next]['sampling_trace']['times']);
        $advanced = $this->operatorTick(['id'=>$run->id])['members'][0];
        self::assertSame('awaiting_dns', $advanced['phase'], ($advanced['reason'] ?? '-') . ':' . $task->fresh()->status . ':' . $task->fresh()->reason);
        $retained = $store->get($key);
        $status(str_repeat('7', 32), $ip, $now - 1);
        self::assertSame($retained, ReportFixtureRedis::$store->get($key));
        self::assertSame([], $workerRead(), 'An unexpected third installation must block even earlier evidence');
    }
}
