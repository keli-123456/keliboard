<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Http\Controllers\V2\Admin\MachineRiskController;
use App\Jobs\AnalyzeMachineRiskEventJob;
use App\Jobs\RecordMachineRiskEventJob;
use App\Models\MachineRiskEvent;
use App\Models\MachineRiskInvestigation;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\SubscriptionControlCaseReview;
use App\Models\User;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use App\Services\ServerMachine\MachineIdentityGuard;
use App\Services\ServerMachine\MachineRiskActivity;
use App\Services\ServerMachine\MachineRiskAnalysis;
use App\Services\ServerMachine\MachineRiskComparison;
use App\Services\ServerMachine\MachineRiskCredentialActions;
use App\Services\ServerMachine\MachineRiskNodeSync;
use App\Services\ServerMachine\MachineRiskEventService;
use App\Services\ServerMachine\MachineRiskOverlap;
use App\Services\ServerMachine\MachineRiskSettings;
use App\Services\ServerMachine\MachineRiskInvestigationService;
use App\Services\ServerMachine\MachineRiskUuidReview;
use App\Services\SubscriptionAiBehaviorService;
use App\Services\TicketAiProviderClient;
use App\Services\NodeRealtime\NodeRealtimePublisher;
use App\Services\UserSyncService;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class MachineRiskTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private ServerMachine $machine;
    private Server $node;

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpInMemoryDatabase(); $this->createUserTable(); $this->bindJsonResponseFactory();
        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app())); Bus::fake();
        config(['app.key' => 'synthetic-risk-key']);
        $this->bindTestSettings(['server_entry_probe_enable' => true, 'server_entry_probe_interval' => 5,
            'server_entry_probe_targets' => ['223.5.5.5', '119.29.29.29']]);
        (require base_path('database/migrations/2026_11_03_000001_create_machine_risk_events.php'))->up();
        (require base_path('database/migrations/2026_11_03_000003_create_machine_risk_investigations.php'))->up();
        Schema::create('v2_server_machine', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('token'); $table->boolean('is_active');
            $table->text('load_status'); $table->timestamp('created_at')->nullable(); $table->timestamp('updated_at')->nullable();
        });
        Schema::create('v2_server', function (Blueprint $table): void {
            $table->boolean('show')->default(true);
            $table->id(); $table->string('type'); $table->string('runtime')->default('generic'); $table->integer('machine_id'); $table->text('group_ids');
            $table->boolean('enabled'); $table->timestamp('created_at')->nullable(); $table->timestamp('updated_at')->nullable();
        });
        $this->machine = ServerMachine::query()->create(['name' => 'Synthetic server', 'token' => 'private-machine-token', 'is_active' => true, 'load_status' => []]);
        $this->node = Server::query()->create(['machine_id' => $this->machine->id, 'type' => 'hysteria', 'enabled' => true, 'group_ids' => ['1']]);
    }

    private function enable(array $overrides = []): void
    {
        $policy = app(MachineRiskSettings::class);
        $policy->save(array_replace(MachineRiskSettings::DEFAULTS, ['enabled' => true], $overrides), $policy->snapshot()['revision'], 1, true);
    }

    private function report(int $at, array $states, ?int $failures = 2, ?string $revision = null, ?string $installation = null): void
    {
        $config = app(MachineEntryProbe::class)->configuration();
        $probe = ['schema' => 1, 'revision' => $revision ?? $config['revision'], 'checked_at' => $at, 'state' => 'ready',
            'targets' => array_map(fn ($target, $state) => ['id' => $target['id'], 'status' => $state], $config['targets'], $states)];
        if ($failures !== null) $probe['consecutive_failures'] = $failures;
        $this->machine->forceFill(['load_status' => ['updated_at' => time(), 'entry_probe' => $probe, 'entry_probe_installation_id' => $installation]])->save();
        app(MachineRiskEventService::class)->observe($this->machine, $probe, $installation);
    }

    public function test_shared_machine_17_members_123_and_1231_only_open_and_recover_their_own_events(): void
    {
        $this->enable();
        $this->machine->forceFill(['id' => 17])->save();
        $member123 = str_repeat('a', 32); $member1231 = str_repeat('b', 32);
        $fail = ['unreachable', 'unreachable']; $ok = ['reachable', 'unreachable'];
        $at = time() - 24; $risk = app(MachineRiskEventService::class);
        $loop = app(MachineRiskInvestigationService::class);
        foreach ([$member123, $member1231] as $id) $this->report($at, $ok, 0, installation: $id);
        foreach ([$member123, $member1231, $member123] as $id) $this->report($at + 4, $fail, 2, installation: $id);
        Bus::assertNothingDispatched();
        $this->report($at + 8, $fail, 2, str_repeat('0', 64), $member123);
        $risk->observe($this->machine, null, $member1231);
        Bus::assertNothingDispatched();
        foreach ([$member123, $member1231] as $id) $this->report($at + 10, $fail, 2, installation: $id);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 2);
        [$ea, $eb] = Bus::dispatched(RecordMachineRiskEventJob::class)->map(fn ($j) => $risk->persist($j->episode))->all();
        $this->assertNotSame($ea->id, $eb->id);
        $this->assertSame(17, $eb->machine_id);
        $this->assertSame($at, $ea->last_reachable_at);
        $this->assertSame($at + 4, $eb->first_failure_at);
        // Partial, stale, out-of-order and missing probes must not close either event.
        $this->report($at + 13, ['reachable', 'error'], 0, installation: $member1231);
        $this->report($at + 9, $ok, 0, installation: $member1231);
        $this->report($at - 300, $ok, 0, installation: $member1231);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 2);
        $this->report($at + 16, $ok, 0, installation: $member123);
        $this->report($at + 16, $ok, 0, installation: $member123);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 3);
        $this->assertSame($ea->episode_key, Bus::dispatched(RecordMachineRiskEventJob::class)->last()->episode['episode_key']);
        // Leave the recovery job pending; the scheduler must independently read the right source.
        $loop->advance();
        $this->assertSame($at + 16, $ea->fresh()->recovered_at);
        $this->assertNull($eb->fresh()->recovered_at);
        $this->assertSame('unknown', $risk->snapshotForEvent($this->machine, $eb)['entry_probe']['status']);
        $risk->observe($this->machine, null, $member1231);
        $this->report($at + 20, $ok, 0, installation: $member1231);
        $job = Bus::dispatched(RecordMachineRiskEventJob::class)->last();
        $this->assertSame($eb->episode_key, $job->episode['episode_key']);
        $job->handle($risk); $job->handle($risk);
        $this->assertSame($at + 20, $eb->fresh()->recovered_at);
        $this->assertSame(2, MachineRiskEvent::count());
    }

    public function test_stale_scoped_sample_and_replay_cannot_recover_from_a_healthy_machine_snapshot(): void
    {
        $this->enable(); $a = str_repeat('a', 32); $b = str_repeat('b', 32); $at = time() - 12;
        $risk = app(MachineRiskEventService::class);
        $this->report($at, ['unreachable', 'unreachable'], 1, installation: $a);
        $this->report($at + 4, ['unreachable', 'unreachable'], 2, installation: $a);
        $episode = Bus::dispatched(RecordMachineRiskEventJob::class)->sole()->episode;
        $event = $risk->persist($episode);
        $key = 'machine_risk:edge:v2:' . $episode['authority_hash'] . ':' . $episode['probe_revision'] . ':' . $episode['installation_ref'];
        $expired = Cache::get($key); $expired['probe']['valid_until'] = time() - 1;
        Cache::put($key, $expired, 60);
        $this->report($at + 4, ['unreachable', 'unreachable'], 2, installation: $a);
        $this->report($at + 8, ['reachable', 'reachable'], 0, installation: $b);
        $this->assertSame($expired, Cache::get($key));
        $this->assertSame('unknown', $risk->snapshotForEvent($this->machine, $event)['entry_probe']['status']);
        app(MachineRiskInvestigationService::class)->advance();
        $this->assertNull($event->fresh()->recovered_at);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
    }

    public function test_expired_investigation_only_archives_missing_evidence_and_never_marks_it_recovered(): void
    {
        $this->enable();
        $at = time() - 15;
        $a = str_repeat('a',32);
        $b = str_repeat('b',32);
        foreach ([$a,$b] as $ref) {
            $this->report($at, ['unreachable','unreachable'], 1, installation: $ref);
            $this->report($at+5, ['unreachable','unreachable'], 2, installation: $ref);
        }
        $jobs = Bus::dispatched(RecordMachineRiskEventJob::class);
        [$first,$second] = $jobs->map(fn ($job) => app(MachineRiskEventService::class)->persist($job->episode))->all();
        foreach ([$first,$second] as $event) $event->investigation()->update(['state'=>'expired']);
        $ep = $jobs->first()->episode;
        $key = 'machine_risk:edge:v2:'.$ep['authority_hash'].':'.$ep['probe_revision'].':'.$ep['installation_ref'];
        $state = Cache::get($key);
        $state['probe']['valid_until'] = time()-1;
        Cache::put($key, $state, 60);
        $controller = new MachineRiskController();
        $list = fn ($status) => $controller->overview(Request::create('/risk/node-events','GET',['status'=>$status]),
            app(MachineRiskSettings::class))->getData(true)['data'];
        $open = $list('open');
        self::assertSame(1,$open['summary']['open']);
        self::assertSame(1,$open['summary']['archived']);
        self::assertSame([$second->id],array_column($open['events'],'id'));
        self::assertSame('still_failing',$open['events'][0]['history_state']);
        self::assertSame([$first->id],array_column($list('archived')['events'],'id'));
        self::assertSame('stale',$controller->detail($first->id)->getData(true)['data']['history_state']);
        self::assertNull($first->fresh()->recovered_at);
        self::assertSame('open',$first->fresh()->status);
        $this->report($at+10, ['unreachable','unreachable'], 2, installation: $a);
        self::assertSame(2,$list('open')['summary']['open']);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class,2);
    }

    public function test_installation_requires_new_rounds_after_a_config_change_or_tool_error(): void
    {
        $this->enable(); $id = str_repeat('c', 32); $at = time() - 24; $fail = ['unreachable', 'unreachable'];
        $risk = app(MachineRiskEventService::class);
        $this->report($at, $fail, 2, installation: $id);
        $this->bindTestSettings(['server_entry_probe_enable' => true, 'server_entry_probe_interval' => 6,
            'server_entry_probe_targets' => ['223.5.5.5', '119.29.29.29']]);
        $this->report($at + 4, $fail, 2, installation: $id);
        Bus::assertNothingDispatched();
        $error = $this->machine->load_status['entry_probe'];
        $risk->observe($this->machine, array_replace($error, ['state' => 'error', 'checked_at' => $at + 8]), $id);
        $this->report($at + 12, $fail, 2, installation: $id);
        Bus::assertNothingDispatched();
        $this->report($at + 16, $fail, 2, installation: $id);
        $episode = Bus::dispatched(RecordMachineRiskEventJob::class)->sole()->episode;
        $this->assertSame($at + 12, $episode['first_failure_at']);
        $event = $risk->persist($episode);
        $this->bindTestSettings(['server_entry_probe_enable' => true, 'server_entry_probe_interval' => 5,
            'server_entry_probe_targets' => ['223.5.5.5', '119.29.29.29']]);
        $this->report($at + 20, ['reachable', 'reachable'], 0, installation: $id);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
        $this->assertSame('unknown', $risk->snapshotForEvent($this->machine, $event)['entry_probe']['status']);
        $this->assertNull($event->fresh()->recovered_at);
    }

    public function test_scoped_activity_does_not_borrow_sibling_or_unidentified_users_at_the_same_time(): void
    {
        $this->enable(); $activity = app(MachineRiskActivity::class); $at = time() - 1;
        $m = (int) $this->machine->id; $a = str_repeat('a', 32); $b = str_repeat('b', 32);
        foreach ([[$a, 11], [$b, 22], [null, 33]] as [$id, $user]) {
            $activity->record('hysteria', $this->node->id, ['users' => [$user => 1]], $at, $m, $id !== null, $id ? "machine:$m:$id" : null);
        }
        foreach ([[$a, 11], [$b, 22]] as [$id, $user]) {
            $rows = $activity->forMachine($m, $at, installationRef: MachineRiskActivity::installationRef($m, $id));
            $this->assertSame([$user], array_keys($rows['users']));
        }
    }

    private function sharedReporters(int $machineId, int $nodeId, string $protocol = 'hysteria'): array
    {
        $this->enable();
        $this->machine->forceFill(['id' => $machineId])->save();
        $this->node->forceFill(['id' => $nodeId, 'machine_id' => $machineId, 'type' => $protocol])->save();
        $ids = [str_repeat('a', 32), str_repeat('b', 32)];
        foreach ($ids as $id) {
            app(MachineIdentityGuard::class)->observeInstallation($machineId, $id);
            $this->runtimeFor($id, $nodeId);
        }
        self::assertTrue(app(MachineIdentityGuard::class)->conflicted($machineId));
        return $ids;
    }

    private function runtimeFor(string $id, int $nodeId, int $ttl = 90): void
    {
        app(MachineAddressInventory::class)->record($this->machine, $id, [], time(), [
            'valid_until' => time() + $ttl, 'configured_nodes' => [['id' => $nodeId, 'protocol' => $this->node->type, 'port' => 443]],
        ]);
    }

    private function recordProof(string $id, int $at, int $user, int $revision, ?string $proofId = null): void
    {
        $node = (int) $this->node->id;
        $machine = (int) $this->machine->id;
        $proof = app(MachineRiskNodeSync::class)->capture($this->machine, $proofId ?? $id, $node,
            'v1.' . str_repeat('c', 32) . ".$at.$revision.$node.$user", time());
        self::assertNotNull($proof);
        app(MachineRiskActivity::class)->record('hysteria', $node, ['users' => [$user => 1], 'core_online_proof' => $proof],
            $at, $machine, true, "machine:$machine:$id");
    }

    public function test_shared_21_only_accepts_each_installations_own_online_proof_and_not_the_machine_rollup(): void
    {
        [$a, $b] = $this->sharedReporters(21, 56);
        $at = time() - 2;
        $activity = app(MachineRiskActivity::class);
        foreach ([$at - 95, $at] as $when) {
            $this->recordProof($a, $when, 11, 42);
            $this->recordProof($b, $when, 22, 43);
        }
        $this->recordProof($a, $at, 33, 99);
        foreach ([[$a, 11, 42], [$b, 22, 43]] as [$id, $user, $revision]) {
            $sample = $activity->forMachine(21, $at + 10, failureAt: $at + 6, failureWindow: 180,
                installationRef: MachineRiskActivity::installationRef(21, $id));
            self::assertSame([$user], array_keys($sample['users']));
            self::assertSame(2, $sample['sample_count']);
            self::assertSame($revision, $sample['users'][$user]['failure_window_by_node'][56]['node_sync']['revision']);
            self::assertTrue($sample['action_coverage']);
        }
        $all = $activity->forMachine(21, $at + 10, failureAt: $at + 6, failureWindow: 180);
        self::assertFalse($all['action_coverage']);
        self::assertNull($all['users'][11]['failure_window_by_node'][56]['node_sync']);
        self::assertTrue(app(MachineIdentityGuard::class)->conflicted(21));
    }

    public function test_shared_21_partial_or_absent_core_proof_never_authorizes_the_whole_sample(): void
    {
        [$a, $b] = $this->sharedReporters(21, 56);
        $activity = app(MachineRiskActivity::class);
        $at = time() - 3;
        $proof = app(MachineRiskNodeSync::class)->capture($this->machine, $a, 56,
            'v1.' . str_repeat('c', 32) . ".$at.42.56.11", time());
        foreach ([$a, $b] as $id) {
            $activity->record('hysteria', 56, ['users' => [11 => 1, 12 => 1], 'core_online_proof' => $id === $a ? $proof : null],
                $at, 21, true, "machine:21:$id");
            $rows = $activity->forMachine(21, $at + 12, failureAt: $at + 10, failureWindow: 60,
                installationRef: MachineRiskActivity::installationRef(21, $id));
            self::assertFalse($rows['action_coverage']);
            self::assertSame($id === $a ? 42 : null, $rows['users'][11]['failure_window_by_node'][56]['node_sync']['revision'] ?? null);
            self::assertNull($rows['users'][12]['failure_window_by_node'][56]['node_sync']);
        }
    }

    public function test_shared_22_rejects_mismatched_unknown_expired_and_ambiguous_evidence(): void
    {
        [$a, $b] = $this->sharedReporters(22, 55);
        $at = time() - 20;
        $bad = function (string $id, int $when, ?string $proofId = null): void {
            $this->recordProof($id, $when, 11, 42, $proofId);
            $sample = app(MachineRiskActivity::class)->forMachine(22, $when + 2, failureAt: $when + 1,
                failureWindow: 2, installationRef: MachineRiskActivity::installationRef(22, $id));
            self::assertNull($sample['users'][11]['failure_window_by_node'][55]['node_sync']);
            self::assertFalse($sample['action_coverage']);
        };
        $bad($a, $at, $b);
        $bad(str_repeat('d', 32), $at + 2);
        $this->runtimeFor($a, 56);
        $bad($a, $at + 4);
        $this->runtimeFor($a, 55, -1);
        $bad($a, $at + 6);
        $this->runtimeFor($a, 55);
        Cache::put('machine_report_overlap:22', true, 180);
        $bad($a, $at + 8);
    }

    private function bitmapHeader(int $machine, int $node, string $installation, int $at, array $ids, int|array|null $missing = null, ?int $closed = null): string
    {
        sort($ids, SORT_NUMERIC);
        $bits = array_fill(0, intdiv(count($ids) + 7, 8), 0);
        foreach ($ids as $i => $user) {
            if (!in_array($user, (array) $missing, true)) $bits[intdiv($i, 8)] |= 1 << ($i % 8);
        }
        $mask = rtrim(strtr(base64_encode(pack('C*', ...$bits)), '+/', '-_'), '=');
        $prefix = ($closed === null ? 'v2.' : 'v3.') . str_repeat('a', 32) . ".$at.42.$node." . count($ids)
            . ($closed === null ? '' : ".$closed") . ".$mask";
        return $prefix . '.' . hash('sha256', "$machine:$installation:$prefix:" . pack('N*', ...$ids));
    }

    private function submitBitmap(int $machine, int $node, string $installation, int $at, array $ids, string $wire): void
    {
        $proof = app(MachineRiskNodeSync::class)->capture($this->machine, $installation, $node, $wire, time());
        self::assertNotNull($proof);
        $job = new \App\Jobs\UpdateAliveDataJob(array_fill_keys(array_reverse($ids), ['192.0.2.42']), $this->node->type,
            $node, $at, "machine:$machine:$installation", $machine, $node, $proof);
        unserialize(serialize($job))->handle();
    }

    private function bitmapWindow(int $machine, string $installation, int $onset, int $seconds = 100): array
    {
        return app(MachineRiskActivity::class)->forMachine($machine, $onset, failureAt: $onset,
            failureWindow: $seconds, installationRef: MachineRiskActivity::installationRef($machine, $installation));
    }

    public function test_shared_21_and_22_large_reports_use_exact_installations_not_rotating_slices(): void
    {
        $this->enable();
        Schema::table('v2_user', function (Blueprint $table): void {
            $table->integer('online_count')->default(0); $table->timestamp('last_online_at')->nullable();
        });
        foreach ([[21, 56, 65], [22, 55, 257]] as [$machine, $node, $size]) {
            [$a, $b] = $this->sharedReporters($machine, $node);
            $when = time() - 3;
            foreach ([[$a, 1], [$b, 1000]] as [$installation, $first]) {
                $ids = range($first, $first + $size - 1);
                foreach ([$when - 60, $when] as $at) {
                    $wire = $this->bitmapHeader($machine, $node, $installation, $at - 1, $ids);
                    $this->submitBitmap($machine, $node, $installation, $at, $ids, $wire);
                }
            }
            foreach ([[$a, 1], [$b, 1000]] as [$installation, $first]) {
                $rows = $this->bitmapWindow($machine, $installation, time() + 1);
                self::assertTrue($rows['action_coverage']);
                self::assertFalse($rows['capped']);
                self::assertSame(['online_bitmap_v2'], $rows['sampling_methods']);
                self::assertSame(2, $rows['sample_count']);
                $keys = array_keys($rows['users']); sort($keys);
                self::assertSame(range($first, $first + $size - 1), $keys);
                foreach ($rows['users'] as $row) {
                    self::assertSame(2, $row['samples']);
                    self::assertSame(42, $row['failure_window_by_node'][$node]['node_sync']['revision']);
                }
            }
            $all = app(MachineRiskActivity::class)->forMachine($machine, time(), failureAt: time()+1, failureWindow: 100);
            self::assertFalse($all['action_coverage']);
            self::assertTrue($all['capped']);
        }
    }

    public function test_shared_21_wire_vector_is_bound_to_exact_ids_installation_and_node(): void
    {
        [$a, $b] = $this->sharedReporters(21, 56);
        $sync = app(MachineRiskNodeSync::class);
        $ids = range(1, 128);
        $wire = 'v2.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.60.42.56.128._____________________w.02efbab1b6a45fde2351c1b8b6b546992e1d8626adeac2cd5ea0846703046d68';
        self::assertSame($wire, $this->bitmapHeader(21, 56, $b, 60, $ids));
        $proof = $sync->capture($this->machine, $b, 56, $wire, 61);
        self::assertSame($ids, $sync->forActivity(21, "machine:21:$b", 56, 121, $proof, true, array_reverse($ids))['users']);
        foreach ([range(2, 129), range(1, 127), [...range(1, 127), 127], [...range(1,127), 4294967296]] as $wrong) {
            self::assertNull($sync->forActivity(21, "machine:21:$b", 56, 61, $proof, true, $wrong));
        }
        $replay = $sync->capture($this->machine, $a, 56, $wire, 61);
        self::assertNull($sync->forActivity(21, "machine:21:$a", 56, 61, $replay, true, $ids));
        self::assertNull($sync->capture($this->machine, $b, 55, $wire, 61));
        self::assertNull($sync->capture($this->machine, $b, 56, $wire, 181));
        self::assertNull($sync->capture($this->machine, $b, 56, str_replace('.128.', '.4097.', $wire), 61));
        self::assertNull($sync->forActivity(21, "machine:21:$b", 56, 61, array_replace($proof,['bitmap'=>'AA']), true, $ids));
        $this->runtimeFor($b, 56, -1);
        self::assertNull($sync->forActivity(21, "machine:21:$b", 56, 61, $proof, true, $ids));
    }

    public function test_shared_21_keeps_152_online_but_only_live_accounts_in_each_installation_window(): void
    {
        [$a, $b] = $this->sharedReporters(21, 56);
        Schema::table('v2_user', function (Blueprint $table): void {
            $table->integer('online_count')->default(0); $table->timestamp('last_online_at')->nullable();
        });
        $ids = range(1, 152);
        self::assertSame('v3.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.60.42.56.152.17._____________________38AAA.9dfc8e60827d2c13f2c2b8fe430a1005a2de0d58f566b9e7bbe6963ae6673265',
            $this->bitmapHeader(21, 56, $b, 60, $ids, range(136, 152), 17));
        $at = time() - 10;
        foreach ([[$b, range(136, 152)], [$a, range(1, 14)]] as [$installation, $closed]) {
            $wire = $this->bitmapHeader(21, 56, $installation, $at, $ids, $closed, count($closed));
            $this->submitBitmap(21, 56, $installation, $at, $ids, $wire);
        }
        foreach ([[$b, range(1, 135)], [$a, range(15, 152)]] as [$installation, $expected]) {
            $key = \App\Services\UserOnlineService::nodeUsersCacheKey('hysteria', 56, "machine:21:$installation");
            self::assertSame($ids, Cache::get($key));
            $rows = $this->bitmapWindow(21, $installation, time() + 1);
            self::assertSame(['online_bitmap_v3'], $rows['sampling_methods']);
            self::assertTrue($rows['action_coverage']);
            self::assertFalse($rows['capped']);
            $actual = array_keys($rows['users']); sort($actual);
            self::assertSame($expected, $actual);
            foreach ($rows['users'] as $user) {
                self::assertSame(42, $user['failure_window_by_node'][56]['node_sync']['revision']);
            }
        }
        $at += 6;
        $this->submitBitmap(21, 56, $b, $at, $ids, $this->bitmapHeader(21, 56, $b, $at, $ids, range(139, 152), 14));
        $onset = time() + 1;
        $latest = $this->bitmapWindow(21, $b, $onset, $onset - $at);
        self::assertCount(138, $latest['users']);
        self::assertArrayHasKey(138, $latest['users']);
        self::assertArrayNotHasKey(139, $latest['users']);
        self::assertTrue($latest['action_coverage']);
    }

    public function test_us3do_agent_mixed_wire_vector_keeps_third_account_unknown(): void
    {
        [, $installation] = $this->sharedReporters(19, 32, 'vless');
        $sync = app(MachineRiskNodeSync::class);
        $wire = 'v4.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.100.42.32.3.1.AQ.Ag.3b1eedb4b8937eb6e50efca72a040b2a62ad2771c67aa3f4e32bf6fb7d958ebe';
        $proof = $sync->capture($this->machine, $installation, 32, $wire, 101);
        $verified = $sync->forActivity(19, "machine:19:$installation", 32, 101, $proof, true, [3, 1, 2]);
        self::assertSame([1], $verified['users']);
        self::assertSame([2], $verified['closed_users']);
        self::assertNull($sync->capture($this->machine, $installation, 32, $wire, 221));
        self::assertNull($sync->capture($this->machine, $installation, 10, $wire, 101));
        foreach (['AQ.AQ', 'AQ.AgA', 'AQ.CA'] as $invalid) {
            self::assertNull($sync->capture($this->machine, $installation, 32, str_replace('AQ.Ag', $invalid, $wire), 101));
        }
    }

    public static function mixedBatches(): iterable
    {
        // First two: observed #19 batch sizes, synthetic live/closed partitions.
        yield 'HY2 single installation' => [10, 487, 450, false];
        yield 'VLESS single installation' => [32, 565, 230, false];
        yield 'HY2 shared' => [10, 458, 422, true];
        yield 'VLESS shared' => [32, 535, 200, true];
        yield 'maximum wire' => [32, 4096, 200, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedBatches')]
    public function test_us3do_keeps_only_live_and_unknown_in_review_without_changing_online_counts(
        int $node, int $total, int $live, bool $shared
    ): void
    {
        Schema::table('v2_user', function (Blueprint $table): void {
            $table->integer('online_count')->default(0); $table->timestamp('last_online_at')->nullable();
        });
        $sync = app(MachineRiskNodeSync::class);
        $at = time() - 3;
        $protocol = $node === 32 ? 'vless' : 'hysteria';
        if (!$shared) {
            $this->enable();
            $this->machine->forceFill(['id' => 19])->save();
            $this->node->forceFill(['id' => $node, 'machine_id' => 19, 'type' => $protocol])->save();
            $a = str_repeat('a', 32); $b = str_repeat('b', 32);
            app(MachineIdentityGuard::class)->observeInstallation(19, $b);
            $this->runtimeFor($b, $node);
        } else {
            [$a, $b] = $this->sharedReporters(19, $node, $protocol);
        }
        $ids = range(1, $total);
        // Simulate one missing close, not an inference about the original traffic.
        $encode = function (array $selected) use ($total): string {
            $bytes = array_fill(0, intdiv($total + 7, 8), 0);
            foreach ($selected as $id) $bytes[intdiv($id - 1, 8)] |= 1 << (($id - 1) % 8);
            return rtrim(strtr(base64_encode(pack('C*', ...$bytes)), '+/', '-_'), '=');
        };
        $make = function (array $closed, int $count, ?int $sampledAt = null) use ($encode, $ids, $node, $total, $live, $b, $at): string {
            $prefix = 'v4.' . str_repeat('a', 32) . '.' . ($sampledAt ?? $at) . ".42.$node.$total.$count."
                . $encode(range(1, $live)) . '.' . $encode($closed);
            return $prefix . '.' . hash('sha256', "19:$b:$prefix:" . pack('N*', ...$ids));
        };
        $closed = range($live + 1, $total - 1);
        if (!$shared) {
            // Same timestamp, masks and big-endian IDs as the Rust Agent vectors.
            $digest = match ($total) {
                487 => '85c636d26d0c29d3231a40358a34c29720cd9de9926f059aca618528c94aabb2',
                565 => 'd52787909f4bad83897bc9c6c6108b4d9ca1db4bd73ff9335ba1b5851fc8ee4d',
            };
            self::assertStringEndsWith('.' . $digest, $make($closed, count($closed), 100));
        }
        $wire = $make($closed, count($closed));
        if ($total === 4096) self::assertGreaterThan(850, strlen($wire));
        $this->submitBitmap(19, $node, $b, $at, $ids, $wire);
        $key = \App\Services\UserOnlineService::nodeUsersCacheKey($protocol, $node, "machine:19:$b");
        self::assertSame($ids, Cache::get($key));
        $window = $this->bitmapWindow(19, $b, time() + 1);
        self::assertSame(['online_bitmap_v4'], $window['sampling_methods']);
        self::assertFalse($window['action_coverage']);
        self::assertFalse($window['capped']);
        self::assertCount($live + 1, $window['users']);
        $remaining = array_keys($window['users']); sort($remaining);
        self::assertSame([...range(1, $live), $total], $remaining);
        self::assertNull($window['users'][$total]['failure_window_by_node'][$node]['node_sync']);
        self::assertSame(42, $window['users'][1]['failure_window_by_node'][$node]['node_sync']['revision']);
        foreach ([$make([1], 1), $make($closed, 1), $make([...$closed, $total], count($closed) + 1),
            substr($wire, 0, -1) . (str_ends_with($wire, '0') ? '1' : '0')] as $bad) {
            $proof = $sync->capture($this->machine, $b, $node, $bad, $at);
            self::assertNull($sync->forActivity(19, "machine:19:$b", $node, $at, $proof, true, $ids));
        }
        $replay = $sync->capture($this->machine, $a, $node, $wire, $at);
        self::assertNull($sync->forActivity(19, "machine:19:$a", $node, $at, $replay, true, $ids));
        $proof = $sync->capture($this->machine, $b, $node, $wire, $at);
        self::assertNull($sync->forActivity(19, "machine:19:$b", $node, $at, $proof, true, range(2, $total + 1)));
    }

    public function test_shared_21_unknown_accounts_are_not_closed_and_mismatched_partitions_block_actions(): void
    {
        [$a, $b] = $this->sharedReporters(21, 56);
        Schema::table('v2_user', function (Blueprint $table): void {
            $table->integer('online_count')->default(0); $table->timestamp('last_online_at')->nullable();
        });
        $at = time() - 30; $ids = range(1, 152); $closed = range(136, 152);
        $sync = app(MachineRiskNodeSync::class);
        foreach ([
            $this->bitmapHeader(21, 56, $a, $at, $ids, $closed),
            $this->bitmapHeader(21, 56, $a, $at, $ids, $closed, 16),
            $this->bitmapHeader(21, 56, $b, $at, $ids, $closed, 17),
            $this->bitmapHeader(21, 56, $a, $at, range(2, 153), range(137, 153), 17),
            $this->bitmapHeader(21, 56, $a, $at, $ids, range(135, 152), 17),
        ] as $wire) {
            $this->submitBitmap(21, 56, $a, $at, $ids, $wire);
            $onset = time() + 1;
            $window = $this->bitmapWindow(21, $a, $onset, $onset - $at);
            self::assertSame(1, $window['sample_count']);
            self::assertFalse($window['action_coverage']);
            $at += 3;
        }
        foreach ([0, 152, 153] as $count) {
            $invalid = $this->bitmapHeader(21, 56, $a, $at, $ids, $closed, $count);
            self::assertNull($sync->capture($this->machine, $a, 56, $invalid, time()));
        }
        $small = range(1, 6);
        $this->submitBitmap(21, 56, $a, $at, $small, $this->bitmapHeader(21, 56, $a, $at, $small, [2, 5], 2));
        $onset = time() + 1;
        $window = $this->bitmapWindow(21, $a, $onset, $onset - $at);
        self::assertTrue($window['action_coverage']);
        self::assertEqualsCanonicalizing([1, 3, 4, 6], array_keys($window['users']));
        self::assertFalse($this->bitmapWindow(21, $a, time() + 1)['action_coverage']);
    }

    public function test_full_size_partition_binds_installation_count_node_and_every_reported_id(): void
    {
        [$a, $b] = $this->sharedReporters(21, 56);
        $ids = range(1, 4096);
        $wire = $this->bitmapHeader(21, 56, $a, 60, $ids, [4096], 1);
        self::assertLessThanOrEqual(850, strlen($wire));
        $sync = app(MachineRiskNodeSync::class);
        $proof = $sync->capture($this->machine, $a, 56, $wire, 61);
        self::assertSame(range(1, 4095), $sync->forActivity(21, "machine:21:$a", 56, 61, $proof, true, array_reverse($ids))['users']);
        self::assertNull($sync->forActivity(21, "machine:21:$b", 56, 61, $proof, true, $ids));
        self::assertNull($sync->forActivity(21, "machine:21:$a", 56, 61, $proof, true, range(1,4095)));
        self::assertNull($sync->capture($this->machine, $a, 55, $wire, 61));
        self::assertNull($sync->capture($this->machine, $a, 56, $wire, 181));
        $this->runtimeFor($a, 56, -1);
        self::assertNull($sync->forActivity(21, "machine:21:$a", 56, 61, $proof, true, $ids));
    }

    public function test_last_reporting_installation_still_needs_its_own_complete_live_proof(): void
    {
        [$a, $b] = $this->sharedReporters(21, 56);
        Cache::put('machine_installations:21', [$a => time()], 180);
        self::assertSame([$a], app(MachineIdentityGuard::class)->knownInstallations(21));
        $at = time() - 10;
        $sync = app(MachineRiskNodeSync::class);
        $ids = range(1, 152);
        $valid = $this->bitmapHeader(21, 56, $a, $at, $ids, range(136, 152), 17);
        $wire = 'v1.' . str_repeat('a', 32) . ".$at.42.56.1";
        foreach ([
            null,
            $sync->capture($this->machine, $a, 56, $wire, time()),
            $sync->capture($this->machine, $b, 56, $valid, time()),
        ] as $proof) {
            $users = isset($proof['bitmap']) ? array_fill_keys($ids, 1) : [1 => 1, 2 => 1];
            app(MachineRiskActivity::class)->record('hysteria', 56, ['users' => $users, 'core_online_proof' => $proof],
                $at, 21, true, "machine:21:$a");
            $onset = time() + 1;
            self::assertFalse($this->bitmapWindow(21, $a, $onset, $onset - $at)['action_coverage']);
            $at += 2;
        }
    }

    public function test_shared_22_partial_tampered_or_lost_evidence_never_allows_automatic_action(): void
    {
        [$a, $b] = $this->sharedReporters(22, 55);
        Schema::table('v2_user', function (Blueprint $table): void {
            $table->integer('online_count')->default(0); $table->timestamp('last_online_at')->nullable();
        });
        $ids = range(1, 4096); $at = time() - 20;
        $partial = $this->bitmapHeader(22, 55, $a, $at, $ids, 65);
        self::assertLessThanOrEqual(850, strlen($partial));
        $this->submitBitmap(22, 55, $a, $at, $ids, $partial);
        $this->submitBitmap(22, 55, $b, $at, $ids, $partial);
        $rows = $this->bitmapWindow(22, $a, time() + 1);
        self::assertCount(4096, $rows['users']);
        self::assertFalse($rows['action_coverage']);
        self::assertNull($rows['users'][65]['failure_window_by_node'][55]['node_sync']);
        self::assertSame(42, $rows['users'][4096]['failure_window_by_node'][55]['node_sync']['revision']);
        $other = $this->bitmapWindow(22, $b, time() + 1);
        self::assertFalse($other['action_coverage']);
        self::assertTrue($other['capped']);
        self::assertCount(MachineRiskActivity::USERS, $other['users']);
        foreach ($other['users'] as $row) self::assertNull($row['failure_window_by_node'][55]['node_sync']);
        $at += 15;
        $this->submitBitmap(22, 55, $a, $at, $ids, $this->bitmapHeader(22, 55, $a, $at, $ids));
        $onset = time() + 1;
        self::assertTrue($this->bitmapWindow(22, $a, $onset, $onset - $at)['action_coverage']);
        self::assertFalse($this->bitmapWindow(22, $a, $onset)['action_coverage']);
        $key = app(MachineRiskActivity::class)->key(22, 55) . ':' . MachineRiskActivity::installationRef(22, $a);
        $index = json_decode(Cache::get($key), true);
        $name = $key . ':online:' . $index['samples'][1]['online_digest'];
        self::assertStringNotContainsString('192.0.2.', Cache::get($name));
        Cache::put($name, '{}', 100);
        self::assertFalse($this->bitmapWindow(22, $a, $onset, $onset - $at)['action_coverage']);
        Cache::forget($name);
        self::assertFalse($this->bitmapWindow(22, $a, $onset, $onset - $at)['action_coverage']);
    }

    public function test_shared_22_large_window_retains_60_samples_and_fails_closed_if_a_middle_payload_is_missing(): void
    {
        [$a] = $this->sharedReporters(22, 55);
        $activity = app(MachineRiskActivity::class);
        $key = $activity->key(22, 55) . ':' . MachineRiskActivity::installationRef(22, $a);
        $ids = range(1, MachineRiskNodeSync::MAX_ONLINE_USERS);
        $users = array_fill_keys($ids, 1);
        $start = time() - 70;
        for ($i = 0; $i <= 60; $i++) {
            $at = $start + $i;
            $proof = app(MachineRiskNodeSync::class)->capture($this->machine, $a, 55, $this->bitmapHeader(22, 55, $a, $at, $ids), time());
            $activity->record('hysteria', 55, ['users' => $users, 'core_online_proof' => $proof], $at, 22, true, "machine:22:$a");
            if (!$i) $first = json_decode(Cache::get($key), true)['samples'][0]['online_digest'];
        }
        $index = json_decode(Cache::get($key), true);
        self::assertCount(60, $index['samples']);
        self::assertSame($start, $index['truncated_through']);
        self::assertFalse(Cache::has($key . ':online:' . $first));
        $onset = time() + 1;
        $seconds = $onset - $start - 1;
        $window = $this->bitmapWindow(22, $a, $onset, $seconds);
        self::assertTrue($window['action_coverage']);
        self::assertSame(60, $window['users'][4096]['samples']);
        self::assertFalse($this->bitmapWindow(22, $a, $onset, $seconds + 1)['action_coverage']);
        Cache::forget($key . ':online:' . $index['samples'][29]['online_digest']);
        self::assertFalse($this->bitmapWindow(22, $a, $onset, $seconds)['action_coverage']);
    }

    public function test_shared_21_incident_keeps_verified_accounts_beyond_128_but_never_treats_a_shortlist_as_complete(): void
    {
        [$a, $b] = $this->sharedReporters(21, 56);
        $at = time() - 20;
        // The only eligible users are beyond the old candidate query limit.
        foreach (range(1, 21) as $i) {
            $this->user(['email' => "test-$i@example.test", 'token' => "token-$i"]);
        }
        $ids = range(1, 200);
        $proof = app(MachineRiskNodeSync::class)->capture($this->machine, $a, 56,
            $this->bitmapHeader(21, 56, $a, $at, $ids), time());
        app(MachineRiskActivity::class)->record('hysteria', 56,
            ['users' => array_fill_keys(array_reverse($ids), 1), 'core_online_proof' => $proof],
            $at, 21, true, "machine:21:$a");
        $this->report($at + 2, ['reachable', 'reachable'], 0, installation: $a);
        $this->report($at + 7, ['unreachable', 'unreachable'], 1, installation: $a);
        $this->report($at + 12, ['unreachable', 'unreachable'], 2, installation: $a);
        $this->report($at + 14, ['reachable', 'reachable'], 0, installation: $b);
        $event = app(MachineRiskEventService::class)->persist(Bus::dispatched(RecordMachineRiskEventJob::class)->sole()->episode);
        self::assertSame(21, $event->evidence['activity']['related_users_lower_bound']);
        self::assertTrue($event->evidence['activity']['users_capped']);
        self::assertCount(20, $event->evidence['users']);
        self::assertSame(42, $event->evidence['users'][0]['failure_window_node_sync']['revision']);
        self::assertStringNotContainsString('online_digest', json_encode($event->evidence));
        self::assertStringNotContainsString('bitmap', json_encode($event->evidence['users']));
    }

    public function test_shared_22_controls_and_incident_recheck_use_only_the_reporting_installation(): void
    {
        [$a, $b] = $this->sharedReporters(22, 55);
        $first = $this->user();
        $second = $this->user(['email' => 'another@example.test', 'token' => 'different']);
        $at = time() - 17;
        $this->recordProof($a, $at, $first->id, 42);
        $this->recordProof($b, $at, $second->id, 43);
        $risk = app(MachineRiskEventService::class);
        $comparison = app(MachineRiskComparison::class);
        $revision = app(MachineRiskSettings::class)->snapshot()['revision'];
        $ok = ['reachable', 'reachable'];
        $bad = ['unreachable', 'unreachable'];
        $this->report($at + 2, $ok, 0, installation: $a);
        $this->report($at + 2, $ok, 0, installation: $b);
        self::assertTrue($comparison->collectHealthy($this->machine, $revision));
        self::assertFalse($comparison->collectHealthy($this->machine, $revision));
        $controls = Cache::store('redis')->get($comparison->key($this->machine, $revision));
        self::assertCount(2, $controls['samples']);
        $byId = array_column($controls['samples'], 'users', 'installation_ref');
        self::assertSame([$comparison->identity($first)], array_keys($byId[MachineRiskActivity::installationRef(22, $a)]));
        self::assertSame([$comparison->identity($second)], array_keys($byId[MachineRiskActivity::installationRef(22, $b)]));

        $this->report($at + 6, $bad, 1, installation: $a);
        $this->report($at + 11, $bad, 2, installation: $a);
        $this->report($at + 14, $ok, 0, installation: $b);
        $episode = Bus::dispatched(RecordMachineRiskEventJob::class)->sole()->episode;
        $event = $risk->persist($episode);
        self::assertSame([$first->id], array_column($event->evidence['users'], 'user_id'));
        self::assertSame(42, $event->evidence['users'][0]['failure_window_node_sync']['revision']);
        $recheck = fn () => $risk->snapshotForEvent($this->machine, $event, forAction: true)['entry_probe']['status'];
        self::assertSame('suspected_blocked', $recheck());
        $this->runtimeFor($a, 55, -1);
        self::assertSame('unknown', $recheck());
        $this->runtimeFor($a, 55);
        $key = 'machine_risk:edge:v2:' . $episode['authority_hash'] . ':' . $episode['probe_revision'] . ':' . $episode['installation_ref'];
        $state = Cache::get($key);
        Cache::put($key, array_replace_recursive($state, ['episode' => ['episode_key' => 'another-event']]), 180);
        self::assertSame('unknown', $recheck());
        Cache::put($key, $state, 180);
        Cache::put('machine_report_overlap:22', true, 180);
        self::assertSame('unknown', $recheck());
        Cache::forget('machine_report_overlap:22');
        Cache::put('machine_installations:22', [$b => time()], 180);
        self::assertSame('unknown', $recheck());
    }

    public function test_installation_incident_links_only_its_observed_accounts_to_matching_subscription_receipts(): void
    {
        $this->enable();
        (require base_path('database/migrations/2026_11_03_000002_create_subscription_render_evidence.php'))->up();
        $this->machine->forceFill(['id' => 17])->save();
        $this->node->forceFill(['machine_id' => 17])->save();
        $sibling = $this->user(['email' => 'sibling@example.test', 'token' => 'sibling']);
        $actual = $this->user();
        $pullOnly = $this->user(['email' => 'pull@example.test', 'token' => 'pull']);
        $nodeOnly = $this->user(['email' => 'node@example.test', 'token' => 'node']);
        $node = (int) $this->node->id; $at = time() - 24;
        $a = str_repeat('a', 32); $b = str_repeat('b', 32);
        $activity = app(MachineRiskActivity::class);
        foreach ([$a => [$sibling->id => 1], $b => [$actual->id => 1, $nodeOnly->id => 1]] as $installation => $users) {
            $activity->record('hysteria', $node, ['users' => $users], $at, 17, true, 'machine:17:' . $installation);
        }
        $generation = app(\App\Services\ServerMachine\SubscriptionRenderEvidence::class);
        foreach ([[$actual, $node, $at], [$actual, $node + 99, $at], [$actual, $node, $at + 8],
            [$sibling, $node, $at], [$pullOnly, $node, $at]] as $i => [$user, $emitted, $when]) {
            $receipt = ['receipt_key' => hash('sha256', (string) $i), 'user_id' => $user->id, 'site_id' => 2,
                'credential_hash' => app(SubscriptionAiBehaviorService::class)->credential($user),
                'policy_revision' => app(MachineRiskSettings::class)->snapshot()['revision'], 'generated_at' => $when,
                'format' => 'General', 'capped' => false, 'nodes' => [['node_id' => $emitted, 'machine_id' => 17, 'version' => str_repeat('a', 64)]]];
            $generation->persist($receipt); $generation->persist($receipt);
        }
        $this->report($at + 2, ['reachable', 'reachable'], 0, installation: $b);
        $this->report($at + 8, ['unreachable', 'unreachable'], 1, installation: $b);
        $this->report($at + 13, ['unreachable', 'unreachable'], 2, installation: $b);
        $job = Bus::dispatched(RecordMachineRiskEventJob::class)->sole();
        $risk = app(MachineRiskEventService::class);
        $event = $risk->persist($job->episode);
        $eventUsers = array_column($event->evidence['users'], null, 'user_id');
        $this->assertEqualsCanonicalizing([$actual->id, $nodeOnly->id], array_keys($eventUsers));
        $render = $event->evidence['subscription_generation'];
        $this->assertSame([$actual->id], array_column($render['users'], 'user_id'));
        $this->assertSame($eventUsers[$actual->id]['ref'], $render['users'][0]['ref']);
        $this->assertSame(1, $render['matched_receipts']);
        $this->assertSame([$node], array_column($render['users'][0]['versions'], 'node_id'));
        $this->assertFalse($render['installation_delivery_proven']);
        $this->assertArrayNotHasKey('credential_action', $event->evidence);
        $this->assertSame($event->id, $risk->persist($job->episode)->id);
        $this->assertSame('private-sub-token', $actual->fresh()->token);

        // The sibling has a real outage too, but no reachable baseline for a new failure window.
        $this->report($at + 15, ['unreachable', 'unreachable'], 1, installation: $a);
        $this->report($at + 20, ['unreachable', 'unreachable'], 2, installation: $a);
        $withoutBaseline = $risk->persist(Bus::dispatched(RecordMachineRiskEventJob::class)->last()->episode)->evidence;
        $this->assertSame([], $withoutBaseline['users']);
        $this->assertSame('no_scoped_activity', $withoutBaseline['subscription_generation']['state']);
        $this->assertSame([], $withoutBaseline['subscription_generation']['users']);
    }

    private function episode(): array
    {
        $this->report(time() - 10, ['reachable', 'unreachable'], 0);
        $this->report(time() - 5, ['unreachable', 'unreachable'], 1);
        $this->report(time(), ['unreachable', 'unreachable']);
        return Bus::dispatched(RecordMachineRiskEventJob::class)->last()->episode;
    }

    private function event(): MachineRiskEvent
    {
        return app(MachineRiskEventService::class)->persist($this->episode())->fresh();
    }

    private function user(array $extra = []): User
    {
        return User::query()->create(array_replace(['site_id' => 2, 'group_id' => 1, 'token' => 'private-sub-token',
            'uuid' => 'private-node-uuid', 'email' => 'private@example.test'], $extra));
    }

    private function sample(array $users, ?int $at = null): void
    {
        app(MachineRiskActivity::class)->record('hysteria', $this->node->id, ['users' => $users, 'total_users' => count($users)], $at ?? time() - 10);
    }

    private function analysis(?\Closure $reply = null): MachineRiskAnalysis
    {
        $provider = new class($reply) extends TicketAiProviderClient {
            public int $calls = 0;
            public array $messages = [];
            public function __construct(private ?\Closure $reply) {}
            public function complete(array $settings, array $messages, bool $validateStructuredContent = true): array
            {
                $this->calls++; $this->messages = $messages;
                return ['content' => json_encode($this->reply ? ($this->reply)() : [
                    'classification' => 'insufficient_evidence', 'summary' => 'Evidence is insufficient.',
                    'evidence_ids' => ['probe', 'coverage'], 'limitations' => ['Sampling is incomplete.'], 'related_users' => [],
                ]), 'input_tokens' => 100, 'output_tokens' => 20];
            }
        };
        app()->instance(TicketAiProviderClient::class, $provider);
        $analysis = new class($provider) extends MachineRiskAnalysis {
            public function providerSettings(): array { return ['enabled' => true, 'api_key' => 'synthetic-key', 'base_url' => 'https://synthetic-provider.example.test/v1', 'model' => 'synthetic-risk', 'timeout' => 30]; }
        };
        app()->instance(MachineRiskAnalysis::class, $analysis);
        return $analysis;
    }

    private function copyEvent(MachineRiskEvent $event): MachineRiskEvent
    {
        $copy = $event->replicate();
        $copy->forceFill(['episode_key' => hash('sha256', random_bytes(16)), 'ai_status' => 'not_requested', 'ai_attempt' => null])->save();
        app(MachineRiskInvestigationService::class)->register($copy, app(MachineRiskSettings::class)->snapshot()['revision']);
        return $copy->fresh();
    }

    private function fullBudget(): void
    {
        DB::table('v2_machine_risk_ai_attempt')->insert(['attempt' => bin2hex(random_bytes(16)), 'event_id' => 0,
            'policy_revision' => app(MachineRiskSettings::class)->snapshot()['revision'], 'created_at' => time()]);
    }

    private function due(MachineRiskEvent $event): void
    {
        MachineRiskInvestigation::query()->whereKey($event->id)->update(['next_check_at' => time() - 1]);
    }

    private function uuidReviewSource(MachineRiskEvent $template, User $user, string $ref): MachineRiskEvent
    {
        $source = $this->copyEvent($template);
        $source->forceFill(['status' => 'recovered', 'detected_at' => time() - 3600, 'evidence' => [
            'kind' => 'outbound_probe_failure',
            'users' => [['ref' => $ref, 'user_id' => $user->id, 'site_id' => (int) $user->site_id,
                'identity_epoch' => app(MachineRiskComparison::class)->identity($user)]],
            'priority_review' => ['kind' => 'cross_machine_presence', 'state' => 'matched',
                'accounts' => [['ref' => $ref, 'needs_review' => true, 'matched' => false]]],
        ]])->save();
        return $source;
    }

    private function reviewRejection(string $message, callable $operation): void
    {
        try { $operation(); $this->fail('Credential review should have been rejected'); }
        catch (\RuntimeException $error) { $this->assertSame($message, $error->getMessage()); }
    }

    private function directUuidFixture(): array
    {
        (require base_path('database/migrations/2026_11_20_000001_create_machine_risk_credential_actions.php'))->up();
        (require base_path('database/migrations/2026_08_16_000001_create_subscription_control_case_reviews.php'))->up();
        (require base_path('database/migrations/2025_12_30_000001_create_user_sync_tables.php'))->up();
        DB::connection()->setTransactionManager(new DatabaseTransactionsManager());
        $publish = new class extends NodeRealtimePublisher {
            public array $notices = [];
            public bool $fail = false;
            public function __construct() {}
            public function invalidateUsersForGroups(array $groupIds, string $reason = 'users.updated', array $payload = []): void
            {
                if ($this->fail) throw new \RuntimeException('synthetic callback failure after database commit');
                $this->notices[] = [$groupIds, $reason, $payload];
            }
        };
        app()->instance(NodeRealtimePublisher::class, $publish);
        $policy = app(MachineRiskSettings::class);
        $settings = array_replace(MachineRiskSettings::DEFAULTS, ['enabled' => true,
            'overlap' => array_replace(MachineRiskSettings::OVERLAP_DEFAULTS, ['action' => 'reset_both'])]);
        $policy->save($settings, $policy->snapshot()['revision'], 1, true, true);
        $user = $this->user(['uuid' => '7fb18642-a326-4e55-bc01-0ed830a9e5be', 'plan_id' => 1, 'transfer_enable' => 100]);
        $ref = str_repeat('3', 16);
        $event = $this->uuidReviewSource($this->event(), $user, $ref);
        return [$policy, $settings, $user, $event, $ref, $publish];
    }

    private function uuidDigest(string $challenge, User $user): string
    {
        return hash('sha256', 'node-uuid-review:v1|' . $challenge . '|' . $user->uuid);
    }

    public function test_explicit_verified_uuid_reset_is_immediate_atomic_and_not_replayed(): void
    {
        [, , $user, $event, $ref, $publish] = $this->directUuidFixture();
        $service = app(MachineRiskUuidReview::class);
        $this->assertFalse(Schema::hasTable('v2_subscription_control_event'));
        $this->assertSame('recovered', $event->status);
        ['challenge' => $challenge, 'action' => $action] = $service->challenge($event->id, $ref, 11);
        $this->assertSame('reset_both', $action);
        $oldClient = $service->confirm($event->id, $ref, 11, $challenge, $this->uuidDigest($challenge, $user), 'IR-42');
        $this->assertNull($oldClient['credential_action']);
        $this->assertSame($user->uuid, $user->fresh()->uuid);
        $this->assertSame(0, DB::table('v2_machine_risk_credential_action')->count());

        $challenge = $service->challenge($event->id, $ref, 11)['challenge'];
        $digest = $this->uuidDigest($challenge, $user);
        $saved = $service->confirm($event->id, $ref, 11, $challenge, $digest, 'IR-42', $action);
        $receipt = $saved['credential_action'];
        $this->assertSame('applied', $receipt['state']);
        $this->assertSame('verified_uuid_review', $receipt['trigger']);
        $this->assertSame($receipt, $event->fresh()->evidence['credential_action']);
        $updated = $user->fresh();
        $this->assertNotSame($user->uuid, $updated->uuid);
        $this->assertNotSame($user->token, $updated->token);
        $this->assertFalse($updated->banned);
        $this->assertSame($updated->uuid, DB::table('user_sync_states')->where('user_id', $user->id)->value('uuid'));
        $delta = DB::table('user_sync_events')->where('id', $receipt['sync_revision'])->first();
        $this->assertSame($user->uuid, $delta->old_uuid);
        $this->assertSame($updated->uuid, $delta->uuid);
        $this->assertSame([[[1], 'user.delta', ['revision' => $receipt['sync_revision']]]], $publish->notices);

        $this->reviewRejection('case_evidence_changed', fn () =>
            $service->confirm($event->id, $ref, 11, $challenge, $digest, 'IR-42', $action));
        app(MachineRiskCredentialActions::class)->reconcilePending();
        $ledger = DB::table('v2_machine_risk_credential_action');
        $this->assertSame(1, $ledger->count());
        $this->assertSame($saved['review_id'], (int) $ledger->value('leak_review_id'));
        $this->assertSame(1, DB::table('user_sync_events')->count());
        $this->assertSame($updated->token, $user->fresh()->token);
    }

    public function test_uuid_reset_respects_policy_revision_and_shared_rotation_limits(): void
    {
        [$policy, $settings, $user, $event, $ref, $publish] = $this->directUuidFixture();
        $service = app(MachineRiskUuidReview::class);
        $issue = fn () => $service->challenge($event->id, $ref, 11)['challenge'];
        $submit = fn (string $challenge) => $service->confirm($event->id, $ref, 11, $challenge, $this->uuidDigest($challenge, $user), 'IR-42', 'reset_both');
        $stale = $issue();
        $policy->save(array_replace($settings, ['hourly_budget' => 3]), $policy->snapshot()['revision'], 1, true, true);
        $this->reviewRejection('case_evidence_changed', fn () => $submit($stale));
        $this->assertSame(0, SubscriptionControlCaseReview::query()->count());

        $ledger = DB::table('v2_machine_risk_credential_action');
        $seed = ['site_id' => 2, 'policy_revision' => $policy->snapshot()['revision'], 'leak_review_id' => 1,
            'action' => 'reset_uuid', 'pre_epoch' => str_repeat('a', 64), 'post_epoch' => str_repeat('b', 64)];
        $ledger->insert($seed + ['user_id' => $user->id, 'event_id' => 10000, 'rotated_at' => time() - 20]);
        $this->assertSame('reset_cooldown', $submit($issue())['credential_action']['state']);
        DB::table('v2_machine_risk_credential_action')->where('event_id', 10000)->update(['rotated_at' => time() - 600]);
        $ledger->insert($seed + ['user_id' => 222, 'event_id' => 10001, 'rotated_at' => time() - 600]);
        $ledger->insert($seed + ['user_id' => 333, 'event_id' => 10002, 'rotated_at' => time() - 600]);
        $this->assertSame('daily_limit', $submit($issue())['credential_action']['state']);
        $this->assertSame(MachineRiskCredentialActions::DAILY_LIMIT, $ledger->count());
        $this->assertSame($user->uuid, $user->fresh()->uuid);
        $this->assertSame($user->token, $user->fresh()->token);
        $this->assertSame([], $publish->notices);

        $stale = $issue();
        $policy->save(MachineRiskSettings::DEFAULTS, $policy->snapshot()['revision'], 1, true, true);
        $this->reviewRejection('case_evidence_changed', fn () => $submit($stale));
        $this->assertNull($service->challenge($event->id, $ref, 11)['action']);
    }

    public function test_uuid_sync_error_rolls_back_review_reset_and_delta_without_exposing_error_bindings(): void
    {
        [, , $user, $event, $ref, $publish] = $this->directUuidFixture();
        $service = app(MachineRiskUuidReview::class);
        app()->instance(UserSyncService::class, new class extends UserSyncService {
            public function syncUser(User $user, string $reason = 'user_sync'): void
            {
                parent::syncUser($user, $reason);
                if ($reason === 'node_risk_reset') throw new \RuntimeException('private fixture credential binding');
            }
        });
        $challenge = $service->challenge($event->id, $ref, 11)['challenge'];
        $request = Request::create('/risk/node-events/1/uuid-review', 'POST', ['ref' => $ref, 'challenge' => $challenge,
            'digest' => $this->uuidDigest($challenge, $user), 'reference' => 'IR-42', 'confirmed' => true, 'apply_action' => 'reset_both']);
        $request->setUserResolver(fn () => (object) ['id' => 11, 'is_admin' => true]);
        $response = (new MachineRiskController())->confirmUuidReview($request, $event->id, $service);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('credential_review_write_failed', $response->getData(true)['message']);
        $this->assertSame($user->uuid, $user->fresh()->uuid);
        $this->assertSame($user->token, $user->fresh()->token);
        $this->assertSame(0, SubscriptionControlCaseReview::query()->count());
        $this->assertSame(0, DB::table('user_sync_states')->count());
        $this->assertSame(0, DB::table('user_sync_events')->count());
        $this->assertSame(0, DB::table('v2_machine_risk_credential_action')->count());
        $this->assertSame([], $publish->notices);
    }

    public function test_uuid_only_reset_keeps_link_and_returns_committed_receipt_if_notification_fails(): void
    {
        [$policy, $settings, $user, $event, $ref, $publish] = $this->directUuidFixture();
        $settings['overlap']['action'] = 'reset_uuid';
        $policy->save($settings, $policy->snapshot()['revision'], 1, true, true);
        $service = app(MachineRiskUuidReview::class);
        ['challenge' => $challenge, 'action' => $action] = $service->challenge($event->id, $ref, 11);
        $this->assertSame('reset_uuid', $action);
        $digest = $this->uuidDigest($challenge, $user);
        $this->reviewRejection('case_evidence_changed', fn () =>
            $service->confirm($event->id, $ref, 11, $challenge, $digest, 'IR-42', 'reset_both'));
        $publish->fail = true;
        $ack = $service->confirm($event->id, $ref, 11, $challenge, $digest, 'IR-42', $action);
        $this->assertTrue($ack['notification_unconfirmed']);
        $this->assertSame('applied', $ack['credential_action']['state']);
        $this->assertSame($user->token, $user->fresh()->token);
        $this->assertNotSame($user->uuid, $user->fresh()->uuid);
        $this->assertSame(1, DB::table('v2_machine_risk_credential_action')->count());
    }

    public function test_node_uuid_review_rejects_wrong_credential_stale_view_and_other_reviewer_without_writes(): void
    {
        (require base_path('database/migrations/2026_08_16_000001_create_subscription_control_case_reviews.php'))->up();
        $this->enable();
        $uuid = '7fb18642-a326-4e55-bc01-0ed830a9e5be';
        $ref = str_repeat('1', 16);
        $user = $this->user(['uuid' => $uuid, 'plan_id' => 1]);
        $event = $this->uuidReviewSource($this->event(), $user, $ref);
        $service = app(MachineRiskUuidReview::class);
        $challenge = $service->challenge($event->id, $ref, 11)['challenge'];
        $digest = hash('sha256', 'node-uuid-review:v1|' . $challenge . '|' . $uuid);

        $this->reviewRejection('node_uuid_not_matched', fn () =>
            $service->confirm($event->id, $ref, 11, $challenge, str_repeat('0', 64), 'IR-42'));
        $this->reviewRejection('case_evidence_changed', fn () =>
            $service->confirm($event->id, $ref, 12, $challenge, $digest, 'IR-42'));
        $this->reviewRejection('case_evidence_changed', fn () =>
            $service->confirm($event->id, $ref, 11, $challenge, $digest, $uuid));
        $expired = preg_replace('/^[0-9]+/', (string) (time() - 1), $challenge);
        $this->reviewRejection('case_evidence_changed', fn () =>
            $service->confirm($event->id, $ref, 11, $expired, $digest, 'IR-42'));
        $event->forceFill(['review_verdict' => 'uncertain', 'reviewed_at' => time()])->save();
        $this->reviewRejection('case_evidence_changed', fn () =>
            $service->confirm($event->id, $ref, 11, $challenge, $digest, 'IR-42'));

        $freshChallenge = $service->challenge($event->id, $ref, 11)['challenge'];
        $freshDigest = hash('sha256', 'node-uuid-review:v1|' . $freshChallenge . '|' . $uuid);
        $user->forceFill(['uuid' => str_repeat('e', 32)])->save();
        $this->reviewRejection('case_evidence_changed', fn () =>
            $service->confirm($event->id, $ref, 11, $freshChallenge, $freshDigest, 'IR-42'));
        $this->assertSame(0, SubscriptionControlCaseReview::query()->count());
        $this->assertSame($user->token, $user->fresh()->token);
    }

    public function test_node_uuid_review_can_authorize_a_later_qualified_event_without_subscription_anomalies(): void
    {
        (require base_path('database/migrations/2026_11_20_000001_create_machine_risk_credential_actions.php'))->up();
        (require base_path('database/migrations/2026_08_16_000001_create_subscription_control_case_reviews.php'))->up();
        $this->assertFalse(Schema::hasTable('v2_subscription_control_event'));
        $policy = app(MachineRiskSettings::class);
        $settings = array_replace(MachineRiskSettings::DEFAULTS, ['enabled' => true,
            'overlap' => array_replace(MachineRiskSettings::OVERLAP_DEFAULTS, ['action' => 'reset_subscription'])]);
        $policy->save($settings, $policy->snapshot()['revision'], 1, true, true);
        $uuid = 'f73f1e62-3bbc-462c-9f73-2dad3649be4a';
        $ref = str_repeat('2', 16);
        $user = $this->user(['uuid' => $uuid, 'plan_id' => 1, 'transfer_enable' => 100]);
        $event = $this->event();
        $source = $this->uuidReviewSource($event, $user, $ref);
        $service = app(MachineRiskUuidReview::class);
        $save = function () use ($service, $source, $ref, $uuid): array {
            ['challenge' => $challenge, 'action' => $action] = $service->challenge($source->id, $ref, 11);
            $this->assertNull($action);
            $digest = hash('sha256', 'node-uuid-review:v1|' . $challenge . '|' . $uuid);
            $result = $service->confirm($source->id, $ref, 11, $challenge, $digest, 'IR-42');
            $this->reviewRejection('case_evidence_changed', fn () =>
                $service->confirm($source->id, $ref, 11, $challenge, $digest, 'IR-42'));
            $audit = json_encode(SubscriptionControlCaseReview::query()->findOrFail($result['review_id'])->evidence_snapshot, JSON_THROW_ON_ERROR);
            foreach ([$uuid, $challenge, $digest] as $secret) $this->assertStringNotContainsString($secret, $audit);
            return $result;
        };
        $confirmed = $save();
        $this->assertSame($user->token, $user->fresh()->token);
        $this->assertSame($uuid, $user->fresh()->uuid);
        $this->assertSame(0, DB::table('v2_machine_risk_credential_action')->count());

        $coverage = ['action_coverage' => true, 'capped' => false, 'users_capped' => false];
        $prior = [$this->copyEvent($event), $this->copyEvent($event)];
        foreach ($prior as $row) $row->forceFill(['evidence' => ['activity' => $coverage]])->save();
        $evidence = $event->evidence;
        $evidence['activity'] = $coverage;
        $evidence['comparison']['prior_events_capped'] = false;
        $evidence['users'] = $source->evidence['users'];
        $evidence['priority_review'] = ['kind' => 'cross_machine_presence', 'state' => 'matched', 'accounts' => [[
            'ref' => $ref, 'matched' => true, 'occurrences' => [['event_id' => null], ['event_id' => $prior[0]->id], ['event_id' => $prior[1]->id]],
        ]]];
        $evidence['credential_action'] = ['action' => 'reset_subscription', 'state' => 'pending'];
        $actions = app(MachineRiskCredentialActions::class);
        $historical = $this->copyEvent($event);
        // A queued incident with the same second as the review must not become authorized.
        $historical->forceFill(['evidence' => $evidence, 'detected_at' => $confirmed['reviewed_at']])->save();
        $actions->reconcilePending();
        $this->assertSame('leak_review_required', $historical->fresh()->evidence['credential_action']['state']);

        sleep(1);
        $source->forceFill(['review_verdict' => 'false_positive', 'reviewed_at' => time()])->save();
        $revoked = $this->copyEvent($event);
        $revoked->forceFill(['evidence' => $evidence, 'detected_at' => time()])->save();
        $actions->reconcilePending();
        $this->assertSame('leak_review_required', $revoked->fresh()->evidence['credential_action']['state']);
        $this->assertSame($user->token, $user->fresh()->token);

        $source->forceFill(['review_verdict' => 'uncertain', 'reviewed_at' => time()])->save();
        $confirmed = $save();
        sleep(1);
        $new = $this->copyEvent($event);
        $new->forceFill(['evidence' => $evidence, 'detected_at' => $confirmed['reviewed_at'] + 1])->save();
        $this->report($confirmed['reviewed_at'] + 1, ['unreachable', 'unreachable']);
        $actions->reconcilePending();
        $this->assertSame('applied', $new->fresh()->evidence['credential_action']['state']);
        $this->assertNotSame($user->token, $user->fresh()->token);
        $this->assertSame($uuid, $user->fresh()->uuid);
        $this->assertSame($confirmed['review_id'], (int) DB::table('v2_machine_risk_credential_action')->value('leak_review_id'));
    }

    public function test_receipt_belongs_to_the_authenticated_online_sample_not_the_installation_cache(): void
    {
        $this->enable();
        $now = time(); $installation = str_repeat('a', 32); $service = app(MachineRiskNodeSync::class);
        $source = 'machine:' . $this->machine->id . ':' . $installation;
        $run = str_repeat('c', 32);
        $header = 'v1.' . $run . '.' . ($now - 12) . '.42.' . $this->node->id . '.11';
        $proof = $service->capture($this->machine, $installation, (int) $this->node->id, $header, $now);
        $this->assertNotNull($proof);
        $this->assertEquals(['revision' => 42, 'sampled_at' => $now - 12, 'run_id' => $run, 'users' => [11]],
            $service->forActivity($this->machine->id, $source, $this->node->id, $now, $proof));
        Cache::put('machine_risk:node_sync:v1:' . $this->machine->id . ':' . $installation, $proof, 300);
        $this->assertNull($service->forActivity($this->machine->id, $source, $this->node->id, $now + 1, null));
        $this->assertNull($service->capture($this->machine, $installation, $this->node->id, $header . ',11', $now));
        $this->assertNull($service->capture($this->machine, $installation, $this->node->id + 1, $header, $now));
        $this->assertNull($service->forActivity($this->machine->id, $source, $this->node->id, $now + 120, $proof));
        $this->assertNull($service->forActivity($this->machine->id, 'machine:' . $this->machine->id . ':' . str_repeat('b', 32), $this->node->id, $now, $proof));
        $activity = app(MachineRiskActivity::class);
        $activity->record($this->node->type, $this->node->id, ['users' => [11 => 1, 12 => 1], 'core_online_proof' => $proof],
            $now - 2, $this->machine->id, true, $source);
        $sampled = $activity->forMachine($this->machine->id, $now, failureAt: $now);
        $this->assertSame($run, $sampled['users'][11]['failure_window_by_node'][$this->node->id]['node_sync']['run_id']);
        $this->assertNull($sampled['users'][12]['failure_window_by_node'][$this->node->id]['node_sync']);
        $this->machine->forceFill(['token' => 'synthetic-new-machine-token'])->save();
        $this->assertNull($service->forActivity($this->machine->id, $source, $this->node->id, $now, $proof));
    }

    public function test_observation_online_requires_hidden_node_authenticated_installation_and_matching_users(): void
    {
        $this->enable();
        (require database_path('migrations/2026_12_12_180000_create_ipv4_observation_rounds.php'))->up();
        (require database_path('migrations/2026_12_12_230000_add_ipv4_observation_evidence.php'))->up();
        $now = time(); $installation = str_repeat('a',32);
        $source = 'machine:'.$this->machine->id.':'.$installation;
        $header = 'v1.'.str_repeat('c',32).'.'.($now-12).'.42.'.$this->node->id.'.11';
        $proof = app(MachineRiskNodeSync::class)->capture($this->machine,$installation,(int)$this->node->id,$header,$now);
        self::assertNotNull($proof);
        DB::table('v2_risk_observer')->insert(['node_id'=>$this->node->id,'machine_id'=>$this->machine->id,
            'member_id'=>1,'service_id'=>1,'policy_id'=>1,'enabled'=>true,'state'=>'healthy','round_id'=>1,'valid_until'=>$now+60]);
        DB::table('v2_risk_observer_round')->insert(['observer_id'=>1,'instance_id'=>1,'installation_id'=>$installation,
            'ip'=>'8.8.8.8','seed'=>str_repeat('a',64),'opened_at'=>$now-120,'ready_at'=>$now-60]);
        $deliveries = DB::table('v2_risk_observer_delivery');
        foreach ([11,12] as $user) $deliveries->insert(['user_id'=>$user,'round_id'=>1,'first_at'=>$now-30]);
        $record = fn ($at,$key) => app(MachineRiskActivity::class)->record($this->node->type,$this->node->id,
            ['users'=>[11=>1,12=>1],'core_online_proof'=>$proof],$at,$this->machine->id,true,$key);
        $record($now-3,$source);
        self::assertSame(0,(clone $deliveries)->whereNotNull('online_at')->count());
        DB::table('v2_server')->where('id',$this->node->id)->update(['show'=>false]);
        $record($now-2,'machine:'.$this->machine->id.':'.str_repeat('b',32));
        self::assertSame(0,(clone $deliveries)->whereNotNull('online_at')->count());
        $record($now-1,$source);
        self::assertSame([11],$deliveries->whereNotNull('online_at')->pluck('user_id')->all());
    }

    public function test_pending_actions_stop_on_capped_coverage_or_missing_confirmation_and_reconcile_with_no_duplicate(): void
    {
        (require base_path('database/migrations/2026_11_20_000001_create_machine_risk_credential_actions.php'))->up();
        (require base_path('database/migrations/2026_08_16_000001_create_subscription_control_case_reviews.php'))->up();
        $policy = app(MachineRiskSettings::class);
        $settings = array_replace(MachineRiskSettings::DEFAULTS, ['enabled' => true,
            'overlap' => array_replace(MachineRiskSettings::OVERLAP_DEFAULTS, ['action' => 'reset_subscription'])]);
        $policy->save($settings, $policy->snapshot()['revision'], 1, true, true);
        $user = $this->user(['plan_id' => 1, 'transfer_enable' => 100]);
        $epoch = app(MachineRiskComparison::class)->identity($user);
        $event = $this->event();
        $coverage = ['action_coverage' => true, 'capped' => false, 'users_capped' => false];
        $prior = [$this->copyEvent($event), $this->copyEvent($event)];
        foreach ($prior as $seen) $seen->forceFill(['evidence' => ['activity' => $coverage]])->save();
        $evidence = $event->evidence;
        $evidence['comparison']['prior_events_capped'] = false;
        $evidence['users'] = [['ref' => 'synthetic-ref', 'user_id' => $user->id, 'site_id' => 2, 'identity_epoch' => $epoch]];
        $evidence['priority_review'] = ['kind' => 'cross_machine_presence', 'state' => 'matched', 'accounts' => [[
            'ref' => 'synthetic-ref', 'matched' => true, 'occurrences' => [['event_id' => null], ['event_id' => $prior[0]->id], ['event_id' => $prior[1]->id]],
        ]]];
        $evidence['credential_action'] = ['action' => 'reset_subscription', 'state' => 'pending'];
        $service = app(MachineRiskCredentialActions::class);
        $attempt = $this->copyEvent($event);
        $attempt->forceFill(['evidence' => array_replace($evidence, ['activity' => array_replace($coverage, ['users_capped' => true])])])->save();
        $service->reconcilePending();
        $this->assertSame('incomplete_coverage', $attempt->fresh()->evidence['credential_action']['state']);
        $evidence['activity'] = $coverage;
        $unconfirmed = $this->copyEvent($event);
        $unconfirmed->forceFill(['evidence' => $evidence])->save();
        $service->reconcilePending();
        $this->assertSame('leak_review_required', $unconfirmed->fresh()->evidence['credential_action']['state']);
        $this->assertSame($user->token, $user->fresh()->token);

        SubscriptionControlCaseReview::query()->create(['user_id' => $user->id, 'status' => 'confirmed_leak', 'admin_id' => 1,
            'reviewed_at' => $event->detected_at, 'note' => 'Synthetic independent evidence', 'evidence_snapshot' => ['confirmed_credential_epoch' => $epoch,
                'confirmed_credential_event' => ['id' => 101, 'created_at' => $event->detected_at - 30]]]);
        $activity = app(MachineRiskActivity::class);
        $at = (int) $event->detected_at;
        $rows = array_map(fn ($offset) => ['at' => $at + $offset, 'received_at' => $at + $offset,
            'verified_source' => true, 'capped' => false, 'users' => [$user->id => 1]], [-295, -225, -10]);
        Cache::put($activity->key($this->machine->id, $this->node->id), json_encode(['samples' => $rows]), 300);
        $gap = $activity->forMachine($this->machine->id, $at, failureAt: $at);
        $missing = $this->copyEvent($event);
        $missing->forceFill(['evidence' => array_replace($evidence, ['activity' => $gap + ['users_capped' => false]])])->save();
        $service->reconcilePending();
        $this->assertSame('incomplete_coverage', $missing->fresh()->evidence['credential_action']['state']);
        $this->assertFalse(DB::table('v2_machine_risk_credential_action')->where('event_id', $missing->id)->exists());
        $this->assertSame([$user->uuid, $user->token], [$user->fresh()->uuid, $user->fresh()->token]);
        $event->forceFill(['evidence' => $evidence])->save();
        $service->reconcilePending();
        $this->assertSame('applied', $event->fresh()->evidence['credential_action']['state']);
        $rotated = $user->fresh();
        $this->assertNotSame($user->token, $rotated->token);
        $this->assertSame($user->uuid, $rotated->uuid);
        $service->reconcilePending();
        $service->onIncident($event, $policy->snapshot()['revision']);
        $this->assertSame($rotated->token, $user->fresh()->token);
        $this->assertSame(1, DB::table('v2_machine_risk_credential_action')->count());

        // Exercise an earlier UUID reset receipt and the repeat threshold on the current credential epoch.
        $ledger = DB::table('v2_machine_risk_credential_action')->first();
        DB::table('v2_machine_risk_credential_action')->where('id', $ledger->id)
            ->update(['action' => 'reset_uuid', 'user_sync_revision' => 42, 'rotated_at' => $event->detected_at - 3600]);
        $postEpoch = app(MachineRiskComparison::class)->identity($rotated);
        SubscriptionControlCaseReview::query()->create(['user_id' => $user->id, 'status' => 'confirmed_leak', 'admin_id' => 1,
            'reviewed_at' => $event->detected_at, 'note' => 'Synthetic repeat evidence', 'evidence_snapshot' => ['confirmed_credential_epoch' => $postEpoch,
                'confirmed_credential_event' => ['id' => 102, 'created_at' => $event->detected_at - 30]]]);
        $evidence['users'][0]['identity_epoch'] = $postEpoch;
        $evidence['priority_review']['repeated'] = 'after_reset';
        $candidate = &$evidence['priority_review']['accounts'][0];
        $candidate['after_reset'] = true;
        $candidate['reset_receipt_id'] = (int) $ledger->id;
        foreach ($candidate['occurrences'] as $index => &$hit) {
            $hit['active_at'] = $event->detected_at - 15 - 900 * $index;
            $hit['first_failure_at'] = $hit['active_at'] + 5;
            $hit['node_sync'] = ['revision' => 42, 'at' => $hit['active_at'] - 5, 'core_at' => $hit['active_at'] - 6];
        }
        unset($hit);
        $repeat = $this->copyEvent($event);
        $repeat->forceFill(['evidence' => $evidence])->save();
        $service->reconcilePending();
        $this->assertSame('node_sync_unconfirmed', $repeat->fresh()->evidence['credential_action']['state']);
        $this->assertSame($rotated->token, $user->fresh()->token);
        $this->assertSame($repeat->id, $service->repeatedAccounts()[0]['repeat_event_id']);

        foreach ($candidate['occurrences'] as &$hit) {
            $hit['node_sync'] = ['revision' => 42, 'sampled_at' => $hit['active_at'] - 1, 'run_id' => str_repeat('c', 32)];
        }
        unset($hit, $candidate);
        $confirmed = $this->copyEvent($event);
        $confirmed->forceFill(['evidence' => $evidence])->save();
        $service->reconcilePending();
        $this->assertSame('applied', $confirmed->fresh()->evidence['credential_action']['state']);
        $this->assertSame(2, DB::table('v2_machine_risk_credential_action')->count());
        $service->reviewRepeat($repeat->id, 'false_positive');
        $this->assertSame('false_positive', $service->repeatedAccounts()[0]['repeat_verdict']);
    }

    public function test_defaults_are_off_and_activation_is_revisioned_and_explicit(): void
    {
        $policy = app(MachineRiskSettings::class);
        $this->assertFalse($policy->enabled()); $this->sample([1 => 2]); $this->report(time(), ['unreachable', 'unreachable']);
        Bus::assertNothingDispatched(); $this->assertNull(Cache::get(app(MachineRiskActivity::class)->key($this->machine->id, $this->node->id)));
        try { $policy->save(array_replace(MachineRiskSettings::DEFAULTS, ['enabled' => true]), 1, 1, false); $this->fail(); }
        catch (\RuntimeException $error) { $this->assertSame('confirmation_required', $error->getMessage()); }
        $this->enable(); $this->assertSame(2, $policy->snapshot()['revision']);
        try { $policy->save(MachineRiskSettings::DEFAULTS, 1, 1, true); $this->fail(); }
        catch (\RuntimeException $error) { $this->assertSame('policy_changed', $error->getMessage()); }
        $policy->save(array_replace(MachineRiskSettings::DEFAULTS, ['auto_ai' => true]), 2, 1, true);
        $this->assertFalse($policy->settings()['auto_ai']);
    }

    public function test_activity_is_bounded_ordered_and_does_not_store_addresses(): void
    {
        $this->enable(); $activity = app(MachineRiskActivity::class); $at = time();
        $this->sample(array_fill_keys(range(1, 70), 2), $at - 20); $this->sample([100 => 9], $at - 21);
        $key = $activity->key($this->machine->id, $this->node->id); $value = json_decode(Cache::get($key), true);
        $this->assertCount(64, $value['samples'][0]['users']); $this->assertTrue($value['samples'][0]['capped']);
        $this->sample([], $at - 10); $result = $activity->forMachine($this->machine->id, $at);
        $this->assertSame(2, $result['sample_count']); $this->assertFalse($result['exact_connection_times']);
        $this->assertSame($at - 20, $result['users'][1]['last_at']);
        $this->sample([101 => 1], $at - 301); $this->sample([102 => 1], $at + 60);
        $this->assertSame(2, $activity->forMachine($this->machine->id, $at)['sample_count']);
        Cache::forget($key);
        for ($i = 100; $i >= 30; $i--) $this->sample([1 => 1], $at - $i);
        $this->assertCount(60, json_decode(Cache::get($key), true)['samples']);
        $this->assertLessThanOrEqual(131072, strlen(Cache::get($key)));
        $this->node->forceFill(['machine_id' => 99])->save();
        $this->assertSame(0, $activity->forMachine($this->machine->id, $at)['sample_count']);
    }

    public function test_only_loss_in_the_incident_window_blocks_activity_coverage(): void
    {
        $this->enable();
        $activity = app(MachineRiskActivity::class);
        $key = $activity->key($this->machine->id, $this->node->id);
        $at = time();
        $source = 'machine:' . $this->machine->id . ':' . str_repeat('a', 32);
        $record = fn ($offset, $user, $capped = false) => $activity->record('hysteria', $this->node->id,
            ['users' => [$user => 1], 'capped' => $capped], $at + $offset, $this->machine->id, true, $source);
        $read = fn ($seconds) => $activity->forMachine($this->machine->id, $at, failureAt: $at, failureWindow: $seconds);
        for ($i = -90; $i <= -31; $i++) $record($i, 1, true);
        $record(-30, 2);
        $record(-1, 2);
        $record(0, 3, true); // The onset itself is outside the pre-failure interval.
        // Replay the stored samples as received on time, independent of the test runner's speed.
        $state = json_decode(Cache::get($key), true);
        foreach (array_keys($state['samples']) as $i) $state['samples'][$i]['received_at'] = $state['samples'][$i]['at'];
        Cache::put($key, json_encode($state), 300);
        $recent = $read(30);
        $this->assertSame([2], array_keys($recent['users']));
        $this->assertFalse($recent['capped']);
        $this->assertTrue($recent['action_coverage']);
        $this->assertFalse($read(31)['action_coverage']); // Includes a capped row, but no lost row.
        $state = json_decode(Cache::get($key), true);
        $this->assertSame($at - 88, $state['truncated_through']);
        $this->assertTrue($read(88)['capped']); // Loss at the inclusive start.
        // Old writers dropped only a prefix, but recorded no exact loss timestamp.
        unset($state['truncated_through']);
        Cache::put($key, json_encode($state), 300);
        $this->assertTrue($read(30)['action_coverage']);
        $this->assertFalse($read(88)['action_coverage']);
        $record(1, 3);
        $this->assertSame($at - 87, json_decode(Cache::get($key), true)['truncated_through']);
    }

    public function test_a_fresh_last_sample_does_not_cover_missing_start_middle_or_tail_of_window(): void
    {
        $activity = app(MachineRiskActivity::class);
        $key = $activity->key($this->machine->id, $this->node->id);
        $at = time();
        foreach ([
            [[-300, -200, -100, -1], true],
            [[-119, -1], false],
            [[-300, -250, -20], false],
            [[-300, -220, -121], false],
            [[], false],
        ] as [$offsets, $covered]) {
            $rows = array_map(fn ($offset) => ['at' => $at + $offset, 'received_at' => $at + $offset,
                'verified_source' => true, 'capped' => false, 'users' => [1 => 1]], $offsets);
            Cache::put($key, json_encode(['samples' => $rows]), 300);
            $activityEvidence = $activity->forMachine($this->machine->id, $at, failureAt: $at);
            $this->assertSame($covered, $activityEvidence['action_coverage'], json_encode($offsets));
        }
    }

    public function test_size_eviction_marks_loss_even_without_hitting_the_sample_count_limit(): void
    {
        $this->enable();
        $at = time();
        $activity = app(MachineRiskActivity::class);
        $key = $activity->key($this->machine->id, $this->node->id);
        // A wide retained sample forces eviction by byte budget, not by row count.
        $wide = ['at' => $at - 15, 'users' => [], 'padding' => str_repeat('x', 131072)];
        Cache::put($key, json_encode(['samples' => [$wide], 'latest_at' => $wide['at']]), 300);
        $this->sample([], $at);
        $state = json_decode(Cache::get($key), true);
        $this->assertCount(1, $state['samples']);
        $this->assertSame($wide['at'], $state['truncated_through']);
        $this->assertTrue($activity->forMachine($this->machine->id, $at, failureAt: $at, failureWindow: 15)['capped']);
        $this->assertFalse($activity->forMachine($this->machine->id, $at, failureAt: $at, failureWindow: 14)['capped']);
    }

    public function test_confirmed_failure_is_deduplicated_and_recovery_cannot_be_reopened_by_late_jobs(): void
    {
        $this->enable(); $episode = $this->episode(); $this->report(time(), ['unreachable', 'unreachable']);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
        $service = app(MachineRiskEventService::class); $event = $service->persist($episode, time() + 1);
        $this->assertSame('recovered', $event->status); $this->assertSame($event->id, $service->persist($episode)->id);
        $this->assertSame('recovered', $event->fresh()->status); $this->assertSame(1, MachineRiskEvent::query()->count());
        $this->report(time() + 1, ['reachable', 'unreachable'], 0);
        $this->report(time() + 2, ['unreachable', 'unreachable']);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 2);
        Bus::assertDispatched(RecordMachineRiskEventJob::class, fn ($job) => $job->recoveredAt !== null);
    }

    public function test_policy_switch_keeps_a_fresh_baseline_and_does_not_reopen_a_continuing_failure(): void
    {
        $service = app(MachineRiskEventService::class);
        $at = time() - 25;
        $this->enable();
        $this->report($at, ['reachable', 'unreachable'], 0);
        $this->enable(['notify_admin' => true]);
        $this->report($at + 5, ['unreachable', 'unreachable'], 1);
        Bus::assertNothingDispatched();
        $this->report($at + 10, ['unreachable', 'unreachable'], 2);
        $episode = Bus::dispatched(RecordMachineRiskEventJob::class)->sole()->episode;
        $this->assertSame($at, $episode['last_reachable_at']);
        $this->assertSame($at + 5, MachineRiskOverlap::onset($episode));
        $this->assertSame(app(MachineRiskSettings::class)->snapshot()['revision'], $episode['policy_revision']);
        $event = $service->persist($episode);
        $this->assertNotNull($event);

        $this->enable();
        $this->report($at + 15, ['unreachable', 'unreachable'], 2);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
        $this->assertNull($service->persist($episode));
        $this->report($at + 20, ['reachable', 'unreachable'], 0);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 2);
        $recovery = Bus::dispatched(RecordMachineRiskEventJob::class)->last();
        $this->assertSame($episode, $recovery->episode);
        $this->assertSame($at + 20, $recovery->recoveredAt);
        $this->assertSame($event->id, $service->persist($recovery->episode, $recovery->recoveredAt)?->id);
        $this->assertSame('recovered', $event->fresh()->status);
        $this->assertSame(1, MachineRiskEvent::query()->count());
    }

    public function test_policy_switch_cannot_backfill_an_old_episode_that_was_never_persisted(): void
    {
        $this->enable();
        $old = $this->episode();
        $this->enable();
        $this->report(time() + 1, ['unreachable', 'unreachable'], 2);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
        $this->report(time() + 2, ['reachable', 'unreachable'], 0);
        $recovery = Bus::dispatched(RecordMachineRiskEventJob::class)->last();
        $this->assertSame($old, $recovery->episode);
        $this->assertNotNull($recovery->recoveredAt);
        $this->assertNull(app(MachineRiskEventService::class)->persist($old, $recovery->recoveredAt));
        $this->assertSame(0, MachineRiskEvent::query()->count());
    }

    public function test_first_matching_report_materializes_a_legacy_episode_without_replaying_it(): void
    {
        $this->enable();
        $episode = $this->episode();
        $scope = $episode['authority_hash'] . ':' . $episode['probe_revision'];
        $key = 'machine_risk:edge:v2:' . $scope;
        $legacy = 'machine_risk:edge:' . $scope . ':' . $episode['policy_revision'];
        $state = Cache::get($key);
        Cache::put($legacy, $state, 600);
        Cache::forget($key);

        $at = $episode['detected_at'];
        $this->report($at - 1, ['unreachable', 'unreachable'], 2);
        $this->assertNull(Cache::get($key));
        $this->report($at, ['unreachable', 'unreachable'], 2);
        $this->assertSame($state, Cache::get($key));
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
        $this->assertSame(0, MachineRiskEvent::query()->count());
    }

    public function test_redeployment_prefers_the_newer_legacy_recovery_over_a_frozen_v2_episode(): void
    {
        $this->enable();
        $at = time();
        $this->report($at - 20, ['reachable', 'unreachable'], 0);
        $this->report($at - 15, ['unreachable', 'unreachable'], 2);
        $episode = Bus::dispatched(RecordMachineRiskEventJob::class)->sole()->episode;
        $event = app(MachineRiskEventService::class)->persist($episode, $at - 10);
        $scope = $episode['authority_hash'] . ':' . $episode['probe_revision'];
        $key = 'machine_risk:edge:v2:' . $scope;
        $legacy = 'machine_risk:edge:' . $scope . ':' . $episode['policy_revision'];
        $recovery = ['last_checked_at' => $at - 10, 'last_reachable_at' => $at - 10,
            'failure_rounds' => 0, 'last_event_at' => $at - 15];
        $this->assertArrayHasKey('episode', Cache::get($key));
        Cache::put($legacy, $recovery, 600);

        $this->report($at - 10, ['reachable', 'unreachable'], 0);
        $this->assertSame($recovery, Cache::get($key));
        $this->report($at - 5, ['unreachable', 'unreachable'], 2);
        $stable = Cache::get($key);
        $this->report($at - 5, ['unreachable', 'unreachable'], 2);
        $this->assertSame($stable, Cache::get($key));
        $this->assertArrayNotHasKey('episode', $stable);
        $this->assertSame($at - 10, $event->fresh()->recovered_at);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
    }

    public function test_rollout_adopts_a_long_running_legacy_episode_and_only_records_its_recovery(): void
    {
        $this->enable();
        $service = app(MachineRiskEventService::class);
        $old = $this->episode();
        $event = $service->persist($old);
        $at = time();
        $old['last_reachable_at'] = $at - 2410;
        $old['first_failure_at'] = $at - 2405;
        $old['detected_at'] = $old['probe']['checked_at'] = $at - 2400;
        $scope = $old['authority_hash'] . ':' . $old['probe_revision'];
        $old['episode_key'] = hash('sha256', $scope . ':' . $old['detected_at']);
        $event->forceFill(array_intersect_key($old, array_flip(['episode_key', 'detected_at', 'first_failure_at', 'last_reachable_at'])))->save();
        Cache::forget('machine_risk:edge:v2:' . $scope);
        Cache::put('machine_risk:edge:' . $scope . ':' . $old['policy_revision'], [
            'last_checked_at' => $at - 5, 'failure_rounds' => 2, 'episode' => $old, 'last_event_at' => $old['detected_at'],
        ], 600);

        $this->enable();
        $this->report($at, ['unreachable', 'unreachable'], 2);
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
        $this->report($at + 1, ['reachable', 'unreachable'], 0);
        $job = Bus::dispatched(RecordMachineRiskEventJob::class)->last();
        $this->assertSame($old, $job->episode);
        $this->assertSame($event->id, $service->persist($job->episode, $job->recoveredAt)?->id);
        $this->assertSame('recovered', $event->fresh()->status);
        $this->assertSame(1, MachineRiskEvent::query()->count());
    }

    public function test_only_legacy_baselines_from_the_same_scope_and_within_five_minutes_can_carry_over(): void
    {
        $at = time() - 10;
        $this->enable();
        $risk = app(MachineRiskEventService::class);
        $policy = app(MachineRiskSettings::class)->snapshot()['revision'];
        $probeRevision = app(MachineEntryProbe::class)->configuration()['revision'];
        $machines = [];
        foreach ([300, 301, 5, 5] as $case => $age) {
            $machine = ServerMachine::query()->create(['name' => 'Synthetic server', 'token' => 'private-machine-token',
                'is_active' => true, 'load_status' => []]);
            $machines[] = $machine;
            $revision = $case === 2 ? str_repeat('a', 64) : $probeRevision;
            $authority = $case === 3 ? str_repeat('b', 64) : $risk->authority($machine);
            $legacy = 'machine_risk:edge:' . $authority . ':' . $revision . ':' . $policy;
            Cache::put($legacy, ['last_checked_at' => $at - $age, 'last_reachable_at' => $at - $age, 'failure_rounds' => 0], 600);
        }
        $this->enable();
        foreach ($machines as $machine) {
            $this->machine = $machine;
            $this->report($at, ['unreachable', 'unreachable'], 2);
        }
        Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 4);
        $baselines = Bus::dispatched(RecordMachineRiskEventJob::class)->map(fn ($job) => $job->episode['last_reachable_at'])->all();
        $this->assertSame([$at - 300, null, null, null], $baselines);
    }

    public function test_tool_errors_partial_stale_or_wrong_revision_reports_do_not_create_incidents(): void
    {
        $this->enable();
        $this->report(time() - 1000, ['unreachable', 'unreachable']);
        $this->report(time() - 6, ['unreachable', 'error']);
        $this->report(time() - 5, ['unreachable', 'unreachable'], 1);
        $this->report(time() - 4, ['unreachable', 'unreachable'], 2, str_repeat('a', 64));
        $this->report(time() - 3, ['reachable', 'unreachable']);
        Bus::assertNothingDispatched();
    }

    public function test_legacy_reports_need_two_distinct_complete_rounds_and_incomplete_rounds_reset_confirmation(): void
    {
        $this->enable(); $this->report(time() - 4, ['unreachable', 'unreachable'], null);
        $this->report(time() - 3, ['unreachable', 'error'], null);
        $this->report(time() - 2, ['unreachable', 'unreachable'], null); Bus::assertNothingDispatched();
        $this->report(time() - 1, ['unreachable', 'unreachable'], null); Bus::assertDispatchedTimes(RecordMachineRiskEventJob::class, 1);
    }

    public function test_policy_and_reporter_revocation_discard_queued_evidence(): void
    {
        $this->enable(); $episode = $this->episode(); $this->enable();
        $this->assertNull(app(MachineRiskEventService::class)->persist($episode));
        $episode['policy_revision'] = app(MachineRiskSettings::class)->snapshot()['revision'];
        $this->machine->forceFill(['token' => 'rotated'])->save();
        $this->assertNull(app(MachineRiskEventService::class)->persist($episode));
    }

    public function test_candidates_are_currently_authorized_ordinary_accounts_and_not_exact_connection_events(): void
    {
        $this->enable(); $own = $this->user(); $other = $this->user(['group_id' => 2]); $admin = $this->user(['is_admin' => true]);
        $this->sample([$own->id => 2, $other->id => 10, $admin->id => 10]);
        $event = $this->event(); $rows = $event->evidence['users'];
        $this->assertCount(1, $rows); $this->assertSame($own->id, $rows[0]['user_id']);
        $this->assertFalse($rows[0]['within_5_seconds']); $this->assertTrue($rows[0]['within_5_minutes']);
        $this->assertSame(1, $event->evidence['activity']['related_users_lower_bound']);
        $prompt = json_encode($this->analysis()->promptEvidence($event));
        foreach (['private@example.test', 'private-sub-token', 'private-node-uuid', 'private-machine-token', '223.5.5.5', 'user_id', 'site_id'] as $private) $this->assertStringNotContainsString($private, $prompt);
        $this->assertStringContainsString('connection_start_times_not_collected', $prompt);
        $this->assertFalse($own->fresh()->banned);
    }

    public function test_existing_online_job_records_report_time_without_retaining_raw_addresses_and_is_failure_isolated(): void
    {
        $this->enable(); $user = $this->user();
        Schema::table('v2_user', function (Blueprint $table): void { $table->integer('online_count')->default(0); $table->timestamp('last_online_at')->nullable(); });
        $at = microtime(true) - 20;
        (new \App\Jobs\UpdateAliveDataJob([$user->id => ['192.0.2.101', '192.0.2.102']], 'hysteria', $this->node->id, $at))->handle();
        $key = app(MachineRiskActivity::class)->key($this->machine->id, $this->node->id); $value = Cache::get($key);
        $this->assertIsString($value); $this->assertStringNotContainsString('192.0.2.', $value);
        $this->assertSame((int) $at, json_decode($value, true)['latest_at']);
        (new \App\Jobs\UpdateAliveDataJob([$user->id => ['192.0.2.103']], 'hysteria', $this->node->id, $at - 1))->handle();
        $this->assertSame($value, Cache::get($key));
        app()->instance(MachineRiskActivity::class, new class extends MachineRiskActivity {
            public function record(string $nodeType, int $nodeId, array $sample, float $reportedAt, ?int $sourceMachineId = null,
                bool $identified = false, ?string $sourceKey = null): void { throw new \RuntimeException('Synthetic cache outage'); }
        });
        (new \App\Jobs\UpdateAliveDataJob([], 'hysteria', $this->node->id, $at + 1))->handle();
        $this->assertSame(0, $user->fresh()->online_count);
    }

    public function test_subscription_evidence_is_credential_site_and_time_scoped(): void
    {
        $this->enable(); $user = $this->user(); $this->sample([$user->id => 1]); $now = time();
        Schema::create(SubscriptionAiBehaviorService::TABLE, function (Blueprint $table): void {
            $table->id(); $table->integer('user_id'); $table->integer('site_id'); $table->string('credential_hash');
            $table->integer('bucket_at'); $table->text('sample');
        });
        Schema::create('v2_subscription_ai_policy_version', fn (Blueprint $table) => $table->id());
        $credential = app(SubscriptionAiBehaviorService::class)->credential($user);
        $base = ['user_id' => $user->id, 'site_id' => 2, 'credential_hash' => $credential];
        foreach ([[-600, 3, 2, $credential, -300], [-300, 900, 2, $credential, 10], [-300, 900, 3, $credential, -10], [-300, 900, 2, 'old', -10], [-4000, 4, 2, $credential, -3700]] as [$offset, $pulls, $site, $key, $last]) {
            DB::table(SubscriptionAiBehaviorService::TABLE)->insert(array_replace($base, ['site_id' => $site, 'credential_hash' => $key, 'bucket_at' => $now + $offset,
                'sample' => json_encode(['last_at' => $now + $last, 'pulls' => $pulls, 'ips' => [str_repeat('a', 64) => 1],
                    'response_nodes' => [$this->node->id => 1], 'clients' => ['mihomo' => $pulls]])]));
        }
        $result = $this->event()->evidence['users'][0]['subscription'];
        $this->assertSame(3, $result['pulls_lower_bound']); $this->assertTrue($result['capped']);
        $this->assertTrue($result['render_candidate_observed']); $this->assertSame([4], $result['reference']['pull_counts']);
        $this->assertFalse($result['reference']['verified_legitimate']);
        $this->assertSame(1, $result['observed_buckets']); $this->assertSame(1, $result['sampled_networks']);
        $this->assertStringNotContainsString(str_repeat('a', 64), json_encode($result));
    }

    public function test_online_job_rotates_within_the_original_cap_without_changing_online_counts(): void
    {
        $this->enable();
        Schema::table('v2_user', function (Blueprint $table): void { $table->integer('online_count')->default(0); $table->timestamp('last_online_at')->nullable(); });
        $data = array_fill_keys(range(1, 70), ['192.0.2.101']); $at = time() - 80;
        $key = app(MachineRiskActivity::class)->key($this->machine->id, $this->node->id);
        (new \App\Jobs\UpdateAliveDataJob($data, 'hysteria', $this->node->id, $at))->handle();
        $first = json_decode(Cache::get($key), true)['samples'][0]['users'];
        (new \App\Jobs\UpdateAliveDataJob($data, 'hysteria', $this->node->id, $at + 60))->handle();
        $samples = json_decode(Cache::get($key), true)['samples']; $second = $samples[1]['users'];
        $this->assertCount(64, $first); $this->assertCount(64, $second); $this->assertNotSame(array_keys($first), array_keys($second));
        $this->assertCount(70, $first + $second); $this->assertSame('rotating_offset_v1', $samples[1]['sampling']);
        $this->assertTrue($samples[1]['capped']); $this->assertStringNotContainsString('192.0.2.', Cache::get($key));
        $this->assertSame(2, app(MachineRiskActivity::class)->forMachine($this->machine->id, time())['sample_count']);
    }

    public function test_comparisons_and_account_measurements_are_frozen_and_sent_without_private_identifiers(): void
    {
        $this->enable(); $user = $this->user(); $this->sample([$user->id => 1]);
        $event = $this->event(); $original = $event->evidence['comparison'];
        $this->assertSame(1, $original['schema']); $this->assertFalse($original['absence_is_evidence']);
        $this->assertSame(64, strlen($event->evidence['users'][0]['identity_epoch']));
        $analysis = $this->analysis(); $analysis->request($event); $event->refresh(); $analysis->process($event->id, $event->ai_attempt);
        $messages = app(TicketAiProviderClient::class)->messages; $prompt = json_decode($messages[1]['content'], true);
        $parts = array_column($prompt['evidence'], 'value', 'id');
        $this->assertSame($original, $parts['comparison']); $this->assertCount(1, $parts['account_activity']);
        foreach (['user_id', 'site_id', 'identity_epoch', $event->evidence['users'][0]['identity_epoch'],
            'private@example.test', 'private-sub-token', 'private-node-uuid', 'private-machine-token'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($messages));
        }
        $this->assertSame('completed', $event->fresh()->ai_status); $this->assertFalse($user->fresh()->banned);
    }

    public function test_comparison_storage_failure_preserves_incident_and_does_not_block_analysis_or_existing_followup(): void
    {
        $this->enable(); $user = $this->user(); $this->sample([$user->id => 1]);
        app()->instance(\App\Services\ServerMachine\MachineRiskComparison::class, new class extends \App\Services\ServerMachine\MachineRiskComparison {
            public function capture(ServerMachine $machine, array $episode, array $users): array { throw new \RuntimeException('Synthetic cache outage'); }
            public function collect(): array { throw new \RuntimeException('Synthetic cache outage'); }
        });
        $event = $this->event(); $this->assertSame('unavailable', $event->evidence['comparison']['state']);
        $analysis = $this->analysis(); $analysis->request($event); $event->refresh(); $analysis->process($event->id, $event->ai_attempt);
        $this->assertSame('completed', $event->fresh()->ai_status);
        $this->assertSame(1, app(MachineRiskEventService::class)->advance()['healthy_controls']['errors']);
        $this->assertFalse($user->fresh()->banned); $this->assertSame('private-sub-token', $user->fresh()->token);
    }

    public function test_prompt_budget_trims_all_account_sections_together_and_declares_missing_coverage(): void
    {
        $this->enable(); $event = $this->event(); $e = $event->evidence;
        $clients = []; for ($i = 0; $i < 16; $i++) $clients[str_pad((string) $i, 40, 'a')] = 1000000;
        $e['users'] = []; $e['subscription_generation']['users'] = [];
        for ($i = 0; $i < 20; $i++) {
            $ref = 'synthetic-' . $i;
            $e['users'][] = ['ref' => $ref, 'activity' => [], 'within_5_seconds' => false, 'within_5_minutes' => true,
                'subscription' => ['state' => 'sampled', 'pulls_lower_bound' => 1000000, 'observed_buckets' => 6,
                    'sampled_networks' => 96, 'client_categories' => $clients, 'capped' => true,
                    'reference' => ['bucket_count' => 48, 'pull_counts' => array_fill(0, 48, 1000000)]]];
            $e['subscription_generation']['users'][] = ['ref' => 'render-' . $i, 'versions' => array_fill(0, 8,
                ['node_id' => 1000000, 'version' => str_repeat('a', 64)])];
        }
        $event->evidence = $e;
        $p = $this->analysis()->promptEvidence($event); $parts = array_column($p['evidence'], 'value', 'id');
        $this->assertLessThanOrEqual(65536, strlen(json_encode($p)));
        $this->assertTrue($parts['coverage']['ai_prompt_truncated']);
        $this->assertSame(array_column($parts['users'], 'ref'), array_column($parts['account_activity'], 'ref'));
        $this->assertLessThan(20, count($parts['users']));
    }

    public function test_ai_calls_are_budgeted_once_and_duplicate_jobs_do_not_call_again(): void
    {
        $this->enable(['hourly_budget' => 1]); $event = $this->event(); $analysis = $this->analysis();
        $this->assertTrue($analysis->request($event)); $event->refresh(); $attempt = $event->ai_attempt;
        $this->assertFalse($analysis->request($event));
        $analysis->process($event->id, $attempt); $analysis->process($event->id, $attempt);
        $this->assertSame('completed', $event->fresh()->ai_status); $this->assertSame(1, app(TicketAiProviderClient::class)->calls);
        $event->forceFill(['ai_status' => 'failed'])->save();
        $this->assertTrue($analysis->request($event)); $this->assertSame('waiting', $event->fresh()->ai_status);
        $this->assertSame(1, DB::table('v2_machine_risk_ai_attempt')->count());
        Bus::assertDispatchedTimes(AnalyzeMachineRiskEventJob::class, 1);
    }

    public function test_in_flight_revocation_discards_the_model_response(): void
    {
        $this->enable(); $event = $this->event();
        $analysis = $this->analysis(function (): array {
            $policy = app(MachineRiskSettings::class); $policy->save(MachineRiskSettings::DEFAULTS, $policy->snapshot()['revision'], 1, true);
            return ['classification' => 'insufficient_evidence', 'summary' => 'Old result', 'evidence_ids' => [], 'limitations' => [], 'related_users' => []];
        });
        $analysis->request($event); $event->refresh(); $analysis->process($event->id, $event->ai_attempt);
        $this->assertSame('failed', $event->fresh()->ai_status); $this->assertSame('context_changed', $event->fresh()->ai_error_code);
        $this->assertNull($event->fresh()->analysis);
    }

    public function test_unrecognized_model_actions_and_account_references_are_rejected(): void
    {
        $analysis = $this->analysis(); $evidence = ['evidence' => [[], [], ['value' => [['ref' => 'opaque']]]]];
        $valid = ['classification' => 'insufficient_evidence', 'summary' => 'Insufficient', 'evidence_ids' => ['probe'], 'limitations' => [], 'related_users' => []];
        $this->assertSame($valid, $analysis->validate($valid, $evidence));
        foreach ([array_replace($valid, ['action' => 'ban']), array_replace($valid, ['summary' => 'https://untrusted.test']),
            array_replace($valid, ['evidence_ids' => [['bad']]]), array_replace($valid, ['related_users' => [['ref' => 'outsider', 'assessment' => 'review', 'reason' => 'Check', 'evidence_ids' => ['users']]]])] as $bad) {
            try { $analysis->validate($bad, $evidence); $this->fail('Unsafe output accepted'); }
            catch (\RuntimeException $error) { $this->assertSame('unsafe_analysis', $error->getMessage()); }
        }
    }

    public function test_reporter_rotation_during_inference_discards_the_result_and_failed_calls_do_not_refund_budget(): void
    {
        $this->enable(['hourly_budget' => 1]); $event = $this->event();
        $analysis = $this->analysis(function (): array {
            $this->machine->forceFill(['token' => 'rotated-reporter'])->save();
            return ['classification' => 'insufficient_evidence', 'summary' => 'Old result', 'evidence_ids' => [], 'limitations' => [], 'related_users' => []];
        });
        $analysis->request($event); $event->refresh(); $analysis->process($event->id, $event->ai_attempt);
        $this->assertSame('context_changed', $event->fresh()->ai_error_code); $this->assertNull($event->fresh()->analysis);
        $this->assertSame(1, DB::table('v2_machine_risk_ai_attempt')->count());
        $this->assertFalse($analysis->request($event->fresh()));
    }

    public function test_provider_failure_has_a_fixed_safe_error_and_no_report_or_account_action(): void
    {
        $this->enable(); $user = $this->user(); $this->sample([$user->id => 1]); $event = $this->event();
        $analysis = $this->analysis(fn () => throw new \RuntimeException('Private provider body with credentials'));
        $analysis->request($event); $event->refresh(); $analysis->process($event->id, $event->ai_attempt);
        $this->assertSame('analysis_failed', $event->fresh()->ai_error_code); $this->assertNull($event->fresh()->analysis);
        $this->assertStringNotContainsString('Private provider', json_encode($event->fresh()->toArray()));
        $this->assertFalse($user->fresh()->banned); $this->assertSame('private-sub-token', $user->fresh()->token);
    }

    public function test_missing_storage_and_inactive_reporters_are_fail_closed(): void
    {
        $this->enable(); $this->machine->forceFill(['is_active' => false])->save();
        $this->report(time(), ['unreachable', 'unreachable']); Bus::assertNothingDispatched();
        (require base_path('database/migrations/2026_11_03_000001_create_machine_risk_events.php'))->down();
        Cache::forget(MachineRiskSettings::CACHE_KEY); $this->assertFalse(app(MachineRiskSettings::class)->enabled());
        $result = (new MachineRiskController())->overview(Request::create('/risk/node-events'), app(MachineRiskSettings::class))->getData(true)['data'];
        $this->assertFalse($result['available']); $this->assertSame([], $result['events']);
    }

    public function test_recovery_requires_fresh_current_authority_and_retention_runs_even_when_disabled(): void
    {
        $this->enable(); $event = $this->event(); $this->report(time() + 1, ['reachable', 'unreachable'], 0);
        $this->assertSame(1, app(MachineRiskEventService::class)->advance()['recovered']);
        $policy = app(MachineRiskSettings::class); $policy->save(MachineRiskSettings::DEFAULTS, $policy->snapshot()['revision'], 1, true);
        DB::table('v2_machine_risk_event')->where('id', $event->id)->update(['created_at' => time() - 8 * 86400]);
        app(MachineRiskEventService::class)->advance(); $this->assertSame(0, MachineRiskEvent::query()->count());
    }

    public function test_admin_list_is_bounded_and_does_not_expose_authority_or_report_bodies(): void
    {
        $this->enable(); $event = $this->event(); $this->analysis();
        $controller = new MachineRiskController(); $request = Request::create('/risk/node-events');
        $result = $controller->overview($request, app(MachineRiskSettings::class))->getData(true)['data'];
        $this->assertSame(1, $result['summary']['open']); $this->assertCount(1, $result['events']);
        foreach (['authority_hash', 'episode_key', 'ai_attempt', 'evidence', 'analysis'] as $field) $this->assertArrayNotHasKey($field, $result['events'][0]);
        $detail = $controller->detail($event->id)->getData(true)['data'];
        $this->assertTrue($detail['context_current']); $this->assertArrayHasKey('users', $detail['evidence']);
    }

    public function test_routes_remain_admin_only(): void
    {
        $this->bindTestRouter(); (new \App\Http\Routes\V2\AdminRoute())->map(app('router'));
        $routes = array_filter(iterator_to_array(app('router')->getRoutes()), fn ($route) => str_contains($route->uri(), '/risk/node-events'));
        $this->assertCount(7, $routes);
        foreach ($routes as $route) $this->assertContains('admin', $route->gatherMiddleware());
    }

    public function test_waiting_intents_are_deduplicated_fifo_and_only_actual_reservations_consume_budget(): void
    {
        $this->enable(['hourly_budget' => 1]); $event = $this->event(); $next = $this->copyEvent($event);
        $analysis = $this->analysis(); $this->fullBudget();
        $this->assertTrue($analysis->request($event)); $deadline = $event->investigation->fresh()->ai_deadline_at;
        $this->assertTrue($analysis->request($next)); $this->assertTrue($analysis->request($event->fresh()));
        $this->assertSame($deadline, $event->investigation->fresh()->ai_deadline_at);
        $this->assertSame('waiting', $event->fresh()->ai_status); Bus::assertNotDispatched(AnalyzeMachineRiskEventJob::class);
        $this->assertSame(1, DB::table('v2_machine_risk_ai_attempt')->count());
        DB::table('v2_machine_risk_ai_attempt')->update(['created_at' => time() - 3601]);
        MachineRiskInvestigation::query()->update(['ai_next_at' => time() - 1]);
        $this->assertSame(1, $analysis->drain()); $this->assertSame(0, $analysis->drain());
        $this->assertSame('pending', $event->fresh()->ai_status); $this->assertSame('waiting', $next->fresh()->ai_status);
        Bus::assertDispatchedTimes(AnalyzeMachineRiskEventJob::class, 1);
        $this->assertSame(2, DB::table('v2_machine_risk_ai_attempt')->count());
    }

    public function test_auto_queue_waits_for_fresh_complete_probe_and_provider_without_spending_an_attempt(): void
    {
        $this->enable(['auto_ai' => true]); $analysis = new class extends MachineRiskAnalysis {
            public function providerSettings(): array { return []; }
        };
        app()->instance(MachineRiskAnalysis::class, $analysis); $event = $this->event();
        $this->assertSame('waiting', $event->fresh()->ai_status); $this->assertSame('ai_disabled', $event->fresh()->ai_error_code);
        $analysis = $this->analysis(); $this->report(time(), ['unreachable', 'error']);
        $this->assertTrue($analysis->request($event, true)); $this->assertSame('probe_not_fresh', $event->fresh()->ai_error_code);
        $this->assertSame(0, DB::table('v2_machine_risk_ai_attempt')->count());
        $this->report(time(), ['unreachable', 'unreachable']);
        $this->assertTrue($analysis->request($event, true)); $this->assertSame('pending', $event->fresh()->ai_status);
        Bus::assertDispatchedTimes(AnalyzeMachineRiskEventJob::class, 1);
    }

    public function test_auto_recovery_cancels_reserved_job_before_any_provider_call(): void
    {
        $this->enable(['auto_ai' => true]); $analysis = $this->analysis(); $event = $this->event();
        $this->report(time() + 1, ['reachable', 'unreachable'], 0); $analysis->process($event->id, $event->ai_attempt);
        $this->assertSame('cancelled', $event->fresh()->ai_status); $this->assertSame('probe_recovered', $event->fresh()->ai_error_code);
        $this->assertSame(0, app(TicketAiProviderClient::class)->calls); $this->assertSame(1, DB::table('v2_machine_risk_ai_attempt')->count());
        $this->assertFalse($analysis->request($event->fresh(), true));
    }

    public function test_recovery_during_inference_discards_result_without_refunding_or_retrying(): void
    {
        $this->enable(['auto_ai' => true]); $analysis = $this->analysis(function (): array {
            $this->report(time() + 1, ['reachable', 'unreachable'], 0);
            return ['classification' => 'insufficient_evidence', 'summary' => 'Late result', 'evidence_ids' => [], 'limitations' => [], 'related_users' => []];
        });
        $event = $this->event(); $analysis->process($event->id, $event->ai_attempt);
        $this->assertSame('cancelled', $event->fresh()->ai_status); $this->assertNull($event->fresh()->analysis);
        $this->assertSame(1, app(TicketAiProviderClient::class)->calls); $this->assertFalse($analysis->request($event->fresh(), true));
        $this->assertSame(1, DB::table('v2_machine_risk_ai_attempt')->count());
    }

    public function test_manual_queue_expires_at_its_consent_deadline_even_if_budget_is_not_due_yet(): void
    {
        $this->enable(['hourly_budget' => 1]); $event = $this->event(); $analysis = $this->analysis(); $this->fullBudget();
        $analysis->request($event); $row = $event->investigation->fresh();
        $this->assertLessThanOrEqual(time() + 1800, $row->ai_deadline_at);
        $row->forceFill(['ai_deadline_at' => time() - 1, 'ai_next_at' => time() + 1200])->save();
        app(MachineRiskEventService::class)->advance();
        $this->assertSame('expired', $event->fresh()->ai_status); $this->assertNull($row->fresh()->ai_next_at);
        $this->assertSame('watching', $row->fresh()->state); Bus::assertNotDispatched(AnalyzeMachineRiskEventJob::class);
    }

    public function test_policy_reporter_and_probe_changes_cancel_waiting_intents_instead_of_reauthorizing(): void
    {
        foreach (['policy', 'reporter', 'probe'] as $change) {
            $this->machine = ServerMachine::query()->create(['name' => 'Synthetic server', 'token' => 'private-machine-token',
                'is_active' => true, 'load_status' => []]);
            $this->enable(['hourly_budget' => 1]); $event = $this->event(); $analysis = $this->analysis(); $this->fullBudget(); $analysis->request($event);
            if ($change === 'policy') $this->enable(['hourly_budget' => 1]);
            elseif ($change === 'reporter') $this->machine->forceFill(['token' => 'new-token'])->save();
            else $this->bindTestSettings(['server_entry_probe_enable' => true, 'server_entry_probe_interval' => 6, 'server_entry_probe_targets' => ['223.5.5.5']]);
            $this->due($event); app(MachineRiskEventService::class)->advance();
            $this->assertSame('context_changed', $event->investigation->fresh()->state);
            $this->assertSame('cancelled', $event->fresh()->ai_status); $this->assertNull($event->investigation->fresh()->ai_next_at);
            $this->assertFalse($analysis->request($event->fresh()));
        }
        Bus::assertNotDispatched(AnalyzeMachineRiskEventJob::class);
    }

    public function test_recovery_requires_two_distinct_successes_and_partial_or_out_of_order_samples_do_not_confirm_it(): void
    {
        $this->enable(); $event = $this->event(); $loop = app(MachineRiskEventService::class); $at = time();
        $this->report($at + 1, ['reachable', 'unreachable'], 0); $loop->advance();
        $this->assertSame('verifying_recovery', $event->investigation->fresh()->state);
        $this->due($event); $loop->advance(); $this->assertSame(1, $event->investigation->fresh()->recovery_samples);
        $this->report($at + 2, ['unreachable', 'error']); $this->due($event); $loop->advance();
        $this->assertSame('awaiting_telemetry', $event->investigation->fresh()->state); $this->assertSame(0, $event->investigation->fresh()->recovery_samples);
        $this->report($at + 3, ['unreachable', 'unreachable']); $this->due($event); $loop->advance();
        $this->assertSame('recurring', $event->investigation->fresh()->state);
        $this->report($at + 2, ['reachable', 'unreachable'], 0); $this->due($event); $loop->advance();
        $this->assertSame('awaiting_telemetry', $event->investigation->fresh()->state);
        $this->report($at + 4, ['reachable', 'unreachable'], 0); $this->due($event); $loop->advance();
        $this->assertSame(1, $event->investigation->fresh()->recovery_samples);
        $this->report($at + 5, ['reachable', 'unreachable'], 0); $this->due($event); $loop->advance();
        $this->assertSame('recovered', $event->investigation->fresh()->state); $this->assertSame($at + 1, $event->fresh()->recovered_at);
    }

    public function test_followup_window_is_bounded_and_legacy_events_are_not_automatically_enrolled(): void
    {
        $this->enable(['hourly_budget' => 1]); $event = $this->event(); $analysis = $this->analysis(); $this->fullBudget(); $analysis->request($event);
        $event->investigation->forceFill(['deadline_at' => time() - 1])->save();
        app(MachineRiskEventService::class)->advance(); $this->assertSame('expired', $event->investigation->fresh()->state);
        $this->assertSame('expired', $event->fresh()->ai_status);
        $legacy = $this->copyEvent($event); $legacy->investigation()->delete();
        $this->assertFalse($analysis->request($legacy, true)); $this->assertNull($legacy->fresh()->investigation);
        $this->assertTrue($analysis->request($legacy)); $this->assertSame('manual', $legacy->fresh()->investigation->ai_origin);
    }

    public function test_provider_and_worker_failures_do_not_automatically_retry_or_refund(): void
    {
        $this->enable(['auto_ai' => true]); $analysis = $this->analysis(fn() => throw new \RuntimeException('secret'));
        $event = $this->event(); $analysis->process($event->id, $event->ai_attempt);
        $this->assertSame('failed', $event->fresh()->ai_status); $this->assertFalse($analysis->request($event->fresh(), true));
        $timeout = $this->copyEvent($event); $analysis->request($timeout, true);
        $timeout->forceFill(['ai_requested_at' => time() - 301])->save(); app(MachineRiskEventService::class)->advance();
        $this->assertSame('worker_timeout', $timeout->fresh()->ai_error_code);
        $this->assertFalse($analysis->request($timeout->fresh(), true)); $this->assertSame(2, DB::table('v2_machine_risk_ai_attempt')->count());
    }

    public function test_followup_notifications_require_new_explicit_opt_in_and_are_attempted_at_most_once(): void
    {
        $this->enable(['notify_admin' => true]); $this->bindTestSettings(['telegram_bot_enable' => true,
            'server_entry_probe_enable' => true, 'server_entry_probe_interval' => 5, 'server_entry_probe_targets' => ['223.5.5.5', '119.29.29.29']]);
        $telegram = \Mockery::mock(\App\Services\TelegramService::class); $messages = [];
        $telegram->shouldReceive('sendMessageWithAdmin')->times(3)->andReturnUsing(function ($text) use (&$messages): void { $messages[] = $text; });
        app()->instance(\App\Services\TelegramService::class, $telegram);
        $event = $this->event(); $loop = app(MachineRiskInvestigationService::class);
        $loop->notify($event, 'opened'); $loop->notify($event, 'report');
        $this->assertSame('disabled', $event->investigation->fresh()->notices['report']['status']);
        $this->enable(['notify_admin' => true, 'notify_followup' => true]);
        $next = $this->copyEvent($event); $loop->notify($next, 'opened'); $loop->notify($next, 'report'); $loop->notify($next, 'report');
        $this->assertSame('submitted', $next->investigation->fresh()->notices['report']['status']);
        foreach ($messages as $text) foreach (['private-machine-token', '223.5.5.5', 'Synthetic server', 'private@example.test'] as $private) $this->assertStringNotContainsString($private, $text);
    }

    public function test_notice_failures_and_interrupted_delivery_are_not_resent(): void
    {
        $this->enable(['notify_admin' => true, 'notify_followup' => true]); $this->bindTestSettings(['telegram_bot_enable' => true,
            'server_entry_probe_enable' => true, 'server_entry_probe_interval' => 5, 'server_entry_probe_targets' => ['223.5.5.5', '119.29.29.29']]);
        $telegram = \Mockery::mock(\App\Services\TelegramService::class);
        $telegram->shouldReceive('sendMessageWithAdmin')->once()->andThrow(new \RuntimeException('private response'));
        app()->instance(\App\Services\TelegramService::class, $telegram); $event = $this->event(); $loop = app(MachineRiskInvestigationService::class);
        $loop->notify($event, 'opened'); $this->assertSame('failed', $event->fresh()->notification_status);
        $event->investigation->forceFill(['notices' => ['opened' => ['status' => 'sending', 'at' => time() - 301]]])->save();
        $loop->recoverNotices(); $loop->notify($event, 'opened');
        $this->assertSame('unknown', $event->fresh()->notification_status);
        $this->assertSame('unknown', $event->investigation->fresh()->notices['opened']['status']);
    }

    public function test_legacy_settings_cannot_implicitly_enable_followup_notices_and_missing_migration_ignores_old_cache(): void
    {
        $this->enable(['notify_admin' => true]); $this->assertFalse(app(MachineRiskSettings::class)->settings()['notify_followup']);
        $policy = app(MachineRiskSettings::class); $old = array_diff_key($policy->settings(), ['notify_followup' => true]);
        $policy->save($old, $policy->snapshot()['revision'], 1, true); $this->assertFalse($policy->settings()['notify_followup']);
        $this->enable(['notify_admin' => false, 'notify_followup' => true]); $this->assertFalse($policy->settings()['notify_followup']);
        Cache::put('machine_risk:policy', ['available' => true, 'settings' => ['enabled' => true]], 30);
        Cache::forget(MachineRiskSettings::CACHE_KEY); Schema::drop('v2_machine_risk_investigation');
        $this->assertFalse($policy->enabled()); $this->assertFalse($policy->available());
    }

    public function test_current_resources_are_numeric_only_and_admin_reads_cannot_advance_or_spend(): void
    {
        $this->enable(); $event = $this->event(); $analysis = $this->analysis();
        $status = $this->machine->load_status; $status['cpu'] = 'private body'; $status['mem'] = ['used' => 123, 'total' => 456, 'secret' => 'private'];
        $status['uptime'] = -1; $this->machine->forceFill(['load_status' => $status])->save();
        $analysis->request($event); $analysis->process($event->id, $event->fresh()->ai_attempt);
        $prompt = json_decode(app(TicketAiProviderClient::class)->messages[1]['content'], true);
        $snapshot = $prompt['evidence'][5]['value']['observation'];
        $this->assertNull($snapshot['resources']['cpu_percent']); $this->assertSame(123, $snapshot['resources']['memory_used_bytes']);
        $this->assertNull($snapshot['resources']['uptime_seconds']); $this->assertStringNotContainsString('private', json_encode($snapshot));
        $before = $event->investigation->fresh()->toArray(); $calls = app(TicketAiProviderClient::class)->calls;
        $controller = new MachineRiskController(); $controller->overview(Request::create('/risk/node-events'), app(MachineRiskSettings::class)); $controller->detail($event->id);
        $this->assertSame($before, $event->investigation->fresh()->toArray()); $this->assertSame($calls, app(TicketAiProviderClient::class)->calls);
    }

    public function test_failed_dispatch_is_counted_once_and_not_automatically_retried(): void
    {
        $this->enable(); $event = $this->event(); $analysis = $this->analysis();
        Bus::swap(new class {
            public function dispatch($job): void { throw new \RuntimeException('private queue failure'); }
        });
        $this->assertTrue($analysis->request($event)); $this->assertSame('queue_unavailable', $event->fresh()->ai_error_code);
        $this->assertSame('failed', $event->fresh()->ai_status); $this->assertSame(0, app(TicketAiProviderClient::class)->calls);
        $this->assertSame(0, $analysis->drain()); $this->assertSame(1, DB::table('v2_machine_risk_ai_attempt')->count());
    }

    public function test_disabling_policy_closes_existing_intents_without_touching_accounts_or_node_configuration(): void
    {
        $this->enable(['auto_ai' => true, 'hourly_budget' => 1]); $analysis = $this->analysis(); $this->fullBudget();
        $user = $this->user(); $event = $this->event(); $beforeMachine = $this->machine->fresh()->toArray(); $beforeNode = $this->node->fresh()->toArray();
        $settings = app(MachineRiskSettings::class); $settings->save(MachineRiskSettings::DEFAULTS, $settings->snapshot()['revision'], 1, true);
        $this->due($event); app(MachineRiskEventService::class)->advance();
        $this->assertSame('cancelled', $event->fresh()->ai_status); $this->assertSame('context_changed', $event->investigation->fresh()->state);
        $this->assertSame($beforeMachine, $this->machine->fresh()->toArray()); $this->assertSame($beforeNode, $this->node->fresh()->toArray());
        $this->assertSame('private-sub-token', $user->fresh()->token); $this->assertFalse($user->fresh()->banned);
        $this->assertSame(0, $analysis->drain()); Bus::assertNotDispatched(AnalyzeMachineRiskEventJob::class);
    }

    public function test_stale_probe_never_proves_recovery_or_authorizes_automatic_inference(): void
    {
        $this->enable(['auto_ai' => true, 'hourly_budget' => 1]); $analysis = $this->analysis(); $this->fullBudget(); $event = $this->event();
        $this->report(time() - 1000, ['reachable', 'unreachable'], 0);
        app(MachineRiskEventService::class)->advance();
        $this->assertSame('awaiting_telemetry', $event->investigation->fresh()->state); $this->assertSame('open', $event->fresh()->status);
        $this->assertSame(0, $event->investigation->fresh()->recovery_samples);
        $this->assertTrue($analysis->request($event->fresh(), true)); $this->assertSame('probe_not_fresh', $event->fresh()->ai_error_code);
        Bus::assertNotDispatched(AnalyzeMachineRiskEventJob::class);
    }

    public function test_notice_reconciliation_finds_stale_claim_even_after_recent_followup_checks(): void
    {
        $this->enable(); $event = $this->event();
        $event->investigation->forceFill(['checked_at' => time(), 'notices' => ['report' => ['status' => 'sending', 'at' => time() - 301],
            'recovered' => ['status' => 'sending', 'at' => time()]]])->save();
        app(MachineRiskInvestigationService::class)->recoverNotices();
        $this->assertSame('unknown', $event->investigation->fresh()->notices['report']['status']);
        $this->assertSame('sending', $event->investigation->fresh()->notices['recovered']['status']);
    }

    public function test_failed_followup_creation_rolls_back_incident_so_the_worker_can_retry_safely(): void
    {
        $this->enable(); $episode = $this->episode(); $service = app(MachineRiskInvestigationService::class);
        app()->instance(MachineRiskInvestigationService::class, new class extends MachineRiskInvestigationService {
            public function register(MachineRiskEvent $event, int $revision, bool $manual = false): MachineRiskInvestigation { throw new \RuntimeException('Synthetic write failure'); }
        });
        try { app(MachineRiskEventService::class)->persist($episode); $this->fail('Write failure expected'); }
        catch (\RuntimeException $error) { $this->assertSame('Synthetic write failure', $error->getMessage()); }
        $this->assertSame(0, MachineRiskEvent::query()->count());
        app()->instance(MachineRiskInvestigationService::class, $service); $event = app(MachineRiskEventService::class)->persist($episode);
        $this->assertNotNull($event->investigation); $this->assertSame(1, MachineRiskEvent::query()->count());
    }

    public function test_worker_failure_hook_records_notice_once_and_does_not_overwrite_completed_reports(): void
    {
        $this->enable(); $event = $this->event(); $analysis = $this->analysis(); $analysis->request($event);
        $event->refresh(); $job = new AnalyzeMachineRiskEventJob($event->id, $event->ai_attempt);
        $job->failed(new \RuntimeException('Private worker error')); $job->failed(null);
        $this->assertSame('worker_failed', $event->fresh()->ai_error_code); $this->assertNotNull($event->fresh()->ai_finished_at);
        $this->assertSame('disabled', $event->investigation->fresh()->notices['report']['status']);
        $event->forceFill(['ai_status' => 'completed'])->save(); $job->failed(null);
        $this->assertSame('completed', $event->fresh()->ai_status); $this->assertSame(1, DB::table('v2_machine_risk_ai_attempt')->count());
    }

    public function test_legacy_auto_investigation_uses_distinct_complete_observations_without_inventing_an_agent_counter(): void
    {
        $this->enable(['auto_ai' => true]); $analysis = $this->analysis();
        $at = time(); $this->report($at - 1, ['unreachable', 'unreachable'], null); $this->report($at, ['unreachable', 'unreachable'], null);
        $event = app(MachineRiskEventService::class)->persist(Bus::dispatched(RecordMachineRiskEventJob::class)->last()->episode)->fresh();
        $this->assertSame('pending', $event->ai_status);
        $this->assertSame('panel_observed_rounds', $event->investigation->observation['failure_confirmation_source']);
        $this->assertNull($event->investigation->observation['probe']['consecutive_failures']);
        $loop = app(MachineRiskInvestigationService::class); $row = $event->investigation;
        $this->report($at + 1, ['unreachable', 'error'], null);
        $row->observation = $loop->withFailureSamples($event, $row, $loop->observation($this->machine));
        $this->report($at + 2, ['unreachable', 'unreachable'], null);
        $row->observation = $loop->withFailureSamples($event, $row, $loop->observation($this->machine));
        $this->assertFalse($loop->failureConfirmed($row->observation, $event));
        $duplicate = $loop->withFailureSamples($event, $row, $loop->observation($this->machine));
        $this->assertSame(1, $duplicate['failure_samples']);
        $this->report($at + 3, ['unreachable', 'unreachable'], null);
        $this->assertTrue($loop->failureConfirmed($loop->withFailureSamples($event, $row, $loop->observation($this->machine)), $event));
    }
}
