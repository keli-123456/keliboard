<?php
namespace Tests\Unit\Services;

use App\Http\Controllers\V2\Admin\Server\MachineFailoverServiceController;
use App\Models\MachineCloudAccount;
use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverAction as Action;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverRun as Run;
use App\Models\MachineFailoverRunMember as RunMember;
use App\Models\MachineFailoverService as Service;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverAttention;
use App\Services\ServerMachine\Cloud\MachineFailoverPolicyService;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto;
use App\Services\ServerMachine\Cloud\MachineFailoverSimulation;
use App\Services\ServerMachine\Cloud\MachineFailoverSimulationDriver;
use App\Services\ServerMachine\Cloud\MachineFailoverStateMachine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

class MachineFailoverServicesTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private MachineFailoverServiceRegistry $registry;
    private MachineFailoverSimulation $simulation;
    private User $admin;
    private array $policies = [];
    private array $service;

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpInMemoryDatabase(); $this->bindJsonResponseFactory();
        app()->instance('encrypter', new Encrypter(str_repeat('s', 32), 'AES-256-CBC'));
        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app())); Bus::fake();
        $this->bindTestSettings(['app_url' => 'https://panel.example.test']);
        foreach (['machine_provision', 'machine_failover', 'machine_acceptance'] as $key) config([$key => require base_path('config/' . $key . '.php')]);
        foreach (['2026_11_05_170000_create_machine_cloud_tables.php', '2026_11_06_010000_add_machine_cloud_providers.php',
            '2026_11_06_020000_create_machine_cloud_groups.php', '2026_11_05_160000_create_machine_dns_tables.php',
            '2026_11_05_220000_create_machine_provision_tasks.php', '2026_11_06_030000_create_machine_failover_policies.php',
            '2026_11_07_120000_add_provider_groups_to_machine_failover.php', '2026_11_06_050000_create_machine_acceptance_tables.php', '2026_11_09_140000_add_machine_dns_readback_state.php',
            '2026_11_07_140000_create_machine_failover_services.php'] as $file) (require base_path('database/migrations/' . $file))->up();
        Schema::create('v2_user', function (Blueprint $t) { $t->id(); $t->boolean('is_admin'); $t->boolean('banned')->default(false); $t->timestamps(); });
        Schema::create('v2_server_machine', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('token'); $t->boolean('is_active'); $t->timestamps(); });
        Schema::create('v2_server', function (Blueprint $t) { $t->id(); $t->integer('machine_id'); $t->boolean('enabled'); });
        $this->admin = User::query()->create(['is_admin' => true]);
        $account = MachineCloudAccount::query()->create(['name' => 'Synthetic account', 'provider' => 'linode', 'revision' => 1, 'credentials' => ['api_token' => 'synthetic-cloud-secret']]);
        $dns = MachineDnsCredential::query()->create(['name' => 'Synthetic DNS', 'provider' => 'cloudflare', 'revision' => 1, 'credentials' => ['api_token' => 'synthetic-dns-secret']]);
        for ($i = 1; $i <= 2; $i++) {
            $machine = ServerMachine::query()->create(['name' => 'Isolated fixture ' . $i, 'token' => 'synthetic-machine-secret-' . $i, 'is_active' => true]);
            DB::table('v2_server')->insert(['machine_id' => $machine->id, 'enabled' => true]);
            $this->policies[] = app(MachineFailoverPolicyService::class)->save(['name' => 'Member policy ' . $i, 'machine_id' => $machine->id,
                'account_id' => $account->id, 'region' => 'sg-sin-2', 'size' => 'g6-standard-4', 'image' => 'linode/debian12',
                'failure_threshold' => 2, 'stale_after_seconds' => 300, 'cooldown_seconds' => 1800, 'monthly_limit_usd' => 100,
                'daily_limit' => 1, 'dns_credential_id' => $dns->id, 'dns_hostname' => 'isolated-' . $i . '.example.test', 'isolation_confirmed' => true], $this->admin->id);
        }
        $this->registry = app(MachineFailoverServiceRegistry::class); $this->simulation = app(MachineFailoverSimulation::class);
        $this->service = $this->registry->save($this->input(), $this->admin->id);
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests(); Http::fake();
    }
    private function input(): array
    {
        return ['name' => 'Synthetic service', 'max_parallel' => 1, 'attempt_limit' => 2, 'monthly_cap_usd' => 200,
            'members' => array_map(fn ($row) => ['policy_id' => $row['id'], 'policy_revision' => $row['revision'], 'name' => $row['name'],
                'priority' => $row['id'], 'enabled' => true], $this->policies)];
    }
    public function test_check_timing_preserves_old_services_and_switches_and_defaults_only_new_services_to_sixty(): void
    {
        (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        $auto = app(MachineFailoverServiceAuto::class);
        $q = DB::table($auto::TABLE)->where('service_id', $this->service['id']);
        $other = $this->registry->save(['name' => 'Legacy off'], $this->admin->id);
        $q->insert(['service_id' => $this->service['id'], 'enabled' => true, 'admin_id' => $this->admin->id,
            'service_revision' => 1, 'generation' => 4, 'context_hash' => str_repeat('c', 64), 'changed_at' => 123, 'next_check_at' => 456]);
        $before = (array) (clone $q)->first();
        (require base_path('database/migrations/2026_12_03_000003_add_machine_failover_check_timing.php'))->up();
        self::assertSame($before, array_intersect_key((array) (clone $q)->first(), $before));
        $new = $this->registry->save(['name' => 'New service'], $this->admin->id);
        $rows = collect($this->registry->overview()['services'])->keyBy('id');
        self::assertSame(5, $rows[$this->service['id']]['automatic']['interval_seconds']);
        self::assertSame(5, $rows[$other['id']]['automatic']['interval_seconds']);
        self::assertSame(60, $rows[$new['id']]['automatic']['interval_seconds']);
        self::assertFalse($rows[$new['id']]['automatic']['enabled']);
        $set = fn ($expected, $seconds) => $auto->interval($this->service['id'], 1, 4, $expected, $seconds, $this->admin->id);
        $this->code('invalid_check_interval', fn () => $set(5, 59));
        $this->code('invalid_check_interval', fn () => $set(5, 86401));
        $this->code('config_changed', fn () => $set(60, 90));
        $q->update(['last_checked_at' => 100, 'next_check_at' => 105]);
        self::assertSame(220, $set(5, 120)['next_check_at']);
        $q->update(['scan_due_at' => 220, 'scan_ticket' => str_repeat('a',32), 'next_check_at' => 400]);
        self::assertSame(220, $set(120, 90)['next_check_at']);
        $row = $q->first();
        self::assertSame([400, 4, 123, $before['context_hash'], $before['enabled'], str_repeat('a',32)],
            [$row->next_check_at, $row->generation, $row->changed_at, $row->context_hash, $row->enabled, $row->scan_ticket]);
        $this->untouched();
    }

    public function test_service_money_is_optional_and_old_values_are_not_erased_on_edit(): void
    {
        $this->registry->drop($this->service['id'], 1, $this->admin->id);
        $input = $this->input(); unset($input['monthly_cap_usd']);
        $row = $this->registry->save($input, $this->admin->id); $this->assertSame(0.0, $row['monthly_cap_usd']);
        Service::query()->whereKey($row['id'])->update(['monthly_cap_usd' => 48]);
        $row = $this->registry->save($input + ['id' => $row['id'], 'expected_revision' => 1], $this->admin->id);
        $this->assertSame(48.0, $row['monthly_cap_usd']); $this->assertFalse($row['execution_enabled']); $this->untouched();
    }

    public function test_simulation_pins_readiness_and_protocol_diagnostics_as_separate_contracts(): void
    {
        $start = $this->start(); $this->assertSame('agent_readiness_v1', $start['workflow']);
        config(['machine_failover.workflow' => 'protocol_verification_v1']);
        $this->assertSame($start['id'], $this->start()['id']);
        $result = $this->simulation->advance($start['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']);
        $this->assertNotContains('forwarding', array_column($result['actions'], 'kind'));
        $specialist = $this->simulation->advance($this->start('forwarding_failed', 1, str_repeat('b', 32))['id'], $this->admin->id);
        $this->assertSame('protocol_verification_v1', $specialist['workflow']);
        $this->assertSame('failed', $specialist['status']);
        $this->assertContains('forwarding', array_column($specialist['actions'], 'kind')); $this->untouched();
    }

    private function start(string $scenario = 'replace', ?int $target = 1, string $key = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): array
    {
        return $this->simulation->start($this->service['id'], $this->service['revision'], $scenario, $target, $key, $this->admin->id);
    }
    private function code(string $expected, callable $work): void
    {
        try { $work(); $this->fail('Expected ' . $expected); }
        catch (CloudException $error) { $this->assertSame($expected, $error->getMessage()); }
    }
    private function untouched(): void
    {
        foreach (['provision_task', 'owned_instance', 'dns_transition', 'owned_dns', 'cloud_task', 'dns_binding'] as $table) $this->assertSame(0, DB::table('v2_machine_' . $table)->count());
        Http::assertNothingSent(); Bus::assertNothingDispatched();
        $this->assertFalse(config('machine_failover.allow_replacement')); $this->assertFalse(config('machine_provision.allow_live')); $this->assertFalse(config('machine_acceptance.allow_dns'));
    }

    public function test_service_list_projects_simulation_journal_without_native_tables(): void
    {
        $read = fn () => $this->registry->overview()['services'][0]['activity'];
        $this->assertNull($read());
        $run = $this->start();
        $current = $read();
        $this->assertSame('simulation', $current['mode']);
        $this->assertSame('running', $current['status']);
        $this->assertSame(2, $current['total']);
        $this->simulation->advance($run['id'], $this->admin->id);
        $closed = $read();
        $this->assertSame(['completed', 2, 2, null], [$closed['status'], $closed['done'], $closed['total'], $closed['phase']]);
        $this->untouched();
    }

    public function test_active_native_journal_has_priority_and_stop_state_and_never_reads_private_payloads(): void
    {
        foreach (['2026_11_07_180000_create_machine_failover_native_journal.php', '2026_11_07_220000_create_machine_failover_runtime.php'] as $migration)
            (require base_path('database/migrations/' . $migration))->up();
        $started = time() - 120;
        $run = $this->start();
        $attention = fn () => app(MachineFailoverAttention::class)->report($this->admin->id)['items'];
        $this->assertSame([], $attention());
        $native = '90000000-0000-4000-8000-000000000001';
        DB::table('v2_machine_failover_execution')->insert(['id' => $native, 'service_id' => $this->service['id'], 'service_revision' => 1,
            'admin_id' => $this->admin->id, 'request_key' => 'private-intent', 'context_hash' => 'private-context', 'intent_hash' => 'private-hash',
            'payload' => 'not-decryptable', 'status' => 'running', 'deadline_at' => $started + 1800, 'created_at' => $started, 'updated_at' => $started]);
        foreach ($this->service['members'] as $i => $member) DB::table('v2_machine_failover_execution_member')->insert([
            'execution_id' => $native, 'member_id' => $member['id'], 'policy_id' => $member['policy_id'], 'policy_revision' => $member['policy_revision'],
            'plan_id' => 1, 'episode_key' => 'private-episode-' . $i, 'phase' => $i === 0 ? 'waiting_agent' : 'retained',
            'payload' => 'not-decryptable', 'created_at' => $started, 'updated_at' => $started + 30]);

        DB::enableQueryLog();
        try {
            $row = $this->registry->overview()['services'][0];
            foreach (DB::getQueryLog() as $query) $this->assertMatchesRegularExpression('/^(select|pragma)\b/i', $query['query']);
        } finally { DB::disableQueryLog(); }
        $this->assertSame($run['id'], $row['latest_run']['id']);
        $this->assertSame(['mode' => 'native', 'status' => 'running', 'service_revision' => 1, 'phase' => 'waiting_agent',
            'done' => 1, 'total' => 2, 'updated_at' => $started + 30, 'execution' => $native], $row['activity']);
        $this->assertStringNotContainsString('private-', json_encode($row['activity'], JSON_THROW_ON_ERROR));
        $this->assertSame([['id' => $this->service['id'], 'name' => 'Synthetic service', 'running' => 'running',
            'collection_interrupted' => false, 'configuration' => []]], $attention());

        DB::table('v2_machine_failover_runtime')->insert(['execution_id' => $native, 'stop_requested_at' => $started + 40,
            'created_at' => $started, 'updated_at' => $started + 41]);
        $stopping = $this->registry->overview()['services'][0]['activity'];
        $this->assertSame(['stopping', null, $started + 41], [$stopping['status'], $stopping['phase'], $stopping['updated_at']]);
        $this->assertSame($native, $stopping['execution']);
        $this->assertSame('stopping', $attention()[0]['running']);
        DB::table('v2_machine_failover_execution')->where('id', $native)->update(['status' => 'needs_review']);
        $this->assertSame('simulation', $this->registry->overview()['services'][0]['activity']['mode']);
        $this->untouched();
    }

    public function test_dashboard_attention_only_reports_incomplete_services_and_requires_an_admin(): void
    {
        $empty = $this->registry->save(['name' => 'Empty service', 'max_parallel' => 1, 'attempt_limit' => 1, 'members' => []], $this->admin->id);
        Policy::query()->whereKey($this->policies[0]['id'])->update(['dns_credential_id' => null]);
        $attention = app(MachineFailoverAttention::class);
        $request = Request::create('/cloud/failover/services/attention');
        $request->setUserResolver(fn () => $this->admin);
        $response = app(MachineFailoverServiceController::class)->attention($request, $attention);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $items = collect($response->getData(true)['data']['items'])->keyBy('id');
        $this->assertSame(['members_missing'], $items[$empty['id']]['configuration']);
        $this->assertSame(['dns_missing'], $items[$this->service['id']]['configuration']);
        $nonAdmin = User::query()->create(['is_admin' => false]);
        $this->code('permission_revoked', fn () => $attention->report($nonAdmin->id));
        $this->untouched();
    }

    public function test_lost_scan_enqueue_reply_releases_only_its_ticket_and_other_services_still_run(): void
    {
        (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        (require base_path('database/migrations/2026_12_03_000003_add_machine_failover_check_timing.php'))->up();
        $auto = app(MachineFailoverServiceAuto::class);
        $auto->initialize($this->service['id'], 1, $this->admin->id);
        $other = $this->registry->save(['name' => 'Second service'], $this->admin->id);
        $ids = [$this->service['id'], $other['id']];
        $rows = fn () => DB::table($auto::TABLE)->whereIn('service_id', $ids);
        $rows()->update(['enabled' => true, 'generation' => 3, 'next_check_at' => 1, 'last_checked_at' => 10,
            'check_interval_seconds' => 60]);
        $jobs = [];
        $bus = Bus::getFacadeRoot();
        $handler = \Mockery::mock(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        $handler->shouldReceive('report')->once()->with(\Mockery::type(\RuntimeException::class));
        app()->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, $handler);
        $dispatcher = \Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->twice()->andReturnUsing(function ($job) use (&$jobs) {
            $jobs[] = $job;
            if (count($jobs) === 1) throw new \RuntimeException('simulated enqueue reply lost');
        });
        Bus::swap($dispatcher);
        try { $auto->schedule(); } finally { Bus::swap($bus); }
        $first = $rows()->where('service_id', $ids[0])->first();
        self::assertSame('scan_enqueue_failed', $first->blocker);
        self::assertNull($first->scan_ticket);
        self::assertNull($first->scan_due_at);
        self::assertSame(10, $first->last_checked_at);
        self::assertLessThanOrEqual(now()->timestamp + 5, $first->next_check_at);
        self::assertSame($jobs[1]->ticket, $rows()->where('service_id', $ids[1])->value('scan_ticket'));
        $rows()->where('service_id', $ids[0])->update(['next_check_at' => 1]);
        $auto->schedule();
        $retry = Bus::dispatched(\App\Jobs\MachineFailoverServiceAutoCheckJob::class)->sole();
        self::assertNotSame($jobs[0]->ticket, $retry->ticket);
        $jobs[0]->handle($auto);
        self::assertSame($retry->ticket, $rows()->where('service_id', $ids[0])->value('scan_ticket'));
        $rows()->where('service_id', $ids[0])->update(['enabled' => false, 'generation' => 4, 'scan_ticket' => null]);
        $retry->handle($auto);
        self::assertSame(10, $rows()->where('service_id', $ids[0])->value('last_checked_at'));
        Http::assertNothingSent();
    }

    public function test_readiness_distinguishes_capacity_contention_from_lost_heartbeat_and_unknown_cleanup(): void
    {
        $scan = ['enabled'=>true,'last_checked_at'=>55,'next_check_at'=>115,'blocker'=>'capacity_busy'];
        $view = fn (array $attrs = [], bool $alive = true, int $now = 65) =>
            MachineFailoverServiceAuto::readiness($attrs + $scan, $alive, $now);
        self::assertSame('waiting', $view()['state']);
        self::assertSame('runner_disabled', $view([],false)['reason']);
        self::assertSame('scan_overdue', $view([],true,305)['reason']);
        self::assertSame('attention', $view(['blocker'=>'candidate_cleanup_unconfirmed'])['state']);
        self::assertSame('checked', $view(['blocker'=>null])['state']);
        self::assertSame('pending', $view(['blocker'=>null, 'last_decision_at'=>null])['state']);
        self::assertSame('checked', $view(['blocker'=>null, 'last_decision_at'=>54])['state']);
        self::assertSame('off', $view(['enabled'=>false],false)['state']);
    }

    public function test_dns_wait_never_hides_another_members_intervention_reason(): void
    {
        $display = new \ReflectionMethod(MachineFailoverServiceAuto::class, 'preferIssue');
        foreach (['dns_ownership_changed', 'waiting_for_credential'] as $issue) {
            self::assertSame($issue, $display->invoke(null, 'dns_writer_busy', $issue));
            self::assertSame($issue, $display->invoke(null, $issue, 'dns_writer_busy'));
        }
        foreach (['task_active', 'run_active', 'replacement_cooldown'] as $wait) {
            self::assertSame($wait, $display->invoke(null, $wait, 'dns_writer_busy'));
            self::assertSame('dns_writer_busy', $display->invoke(null, 'dns_writer_busy', $wait));
        }
    }

    public function test_dns_lock_timeout_inside_work_is_never_replayed_and_does_not_leak_locks(): void
    {
        $calls = 0;
        try {
            $this->registry->withDnsLocks('one.example.test', 55, function () use (&$calls) {
                ++$calls;
                throw new \Illuminate\Contracts\Cache\LockTimeoutException('after dispatch');
            });
            self::fail('Timeout should reach the caller');
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $error) {
            self::assertSame('after dispatch', $error->getMessage());
        }
        self::assertSame(1, $calls);
        self::assertTrue($this->registry->withDnsLocks('one.example.test', 55, fn () => true));
    }

    public function test_service_members_are_unique_and_do_not_mutate_existing_policies(): void
    {
        $before = Policy::query()->get()->toArray(); $view = $this->registry->overview();
        $this->assertCount(2, $view['services'][0]['members']); $this->assertTrue($view['simulation_only']);
        $this->assertSame($this->service['id'], $view['policies'][0]['used_service_id']);
        $this->code('member_in_use', fn () => $this->registry->save($this->input(), $this->admin->id));
        $duplicate = $this->input(); $duplicate['members'][] = $duplicate['members'][0];
        $duplicate += ['id' => $this->service['id'], 'expected_revision' => 1];
        $this->code('duplicate_member', fn () => $this->registry->save($duplicate, $this->admin->id));
        $this->code('policy_in_use', fn () => app(MachineFailoverPolicyService::class)->drop($this->policies[0]['id'], 1, $this->admin->id));
        $this->assertSame($before, Policy::query()->get()->toArray()); $this->untouched();
    }

    public static function credentialCases(): array
    {
        return [['credential_auth_rotate', 'completed', 2, 'B'], ['credential_permission_rotate', 'completed', 2, 'B'],
            ['credential_billing_rotate', 'completed', 2, 'C'], ['credential_quota_same_account', 'failed', 1, 'A'],
            ['credential_rate_limited', 'failed', 1, 'A'], ['credential_template_error', 'failed', 1, 'A'],
            ['credential_unknown_no_rotate', 'needs_review', 1, 'A'], ['credential_pool_exhausted', 'failed', 1, 'A'],
            ['credential_identity_unknown', 'failed', 1, 'A'], ['credential_duplicate_token', 'completed', 2, 'C']];
    }
    #[DataProvider('credentialCases')]
    public function test_credential_error_matrix_uses_bounded_synthetic_attempts_only(string $scenario, string $status, int $count, string $selected): void
    {
        $run = $this->simulation->advance($this->start($scenario)['id'], $this->admin->id);
        $this->assertSame($status, $run['status']); $this->assertSame($count, $run['attempts']);
        $this->assertCount($count, $run['members'][0]['credential_attempts']);
        $this->assertSame($selected, $run['members'][0]['credential_attempts'][$count - 1]['credential']);
        $this->assertSame('healthy', $run['members'][1]['phase']);
        $this->assertSame(1, Action::query()->where('kind', 'create')->count());
        if ($scenario === 'credential_unknown_no_rotate') {
            $this->assertSame('reconcile', $run['members'][0]['credential_attempts'][0]['action']);
            $this->assertSame(1, Action::query()->where('kind', 'reconcile_create')->count());
        }
        $this->assertArrayNotHasKey('intent', $run['members'][0]['credential_attempts'][0]); $this->untouched();
    }

    public function test_credential_rotation_cannot_multiply_service_attempt_or_reservation_caps(): void
    {
        Service::query()->whereKey($this->service['id'])->update(['attempt_limit' => 1]);
        $run = $this->simulation->advance($this->start('credential_auth_rotate')['id'], $this->admin->id);
        $this->assertSame('failed', $run['status']); $this->assertSame(1, $run['attempts']); $this->assertSame(0.0, $run['reserved_usd']);
        $this->assertSame('rotation_budget_exhausted', $run['members'][0]['credential_attempts'][0]['reason']); $this->untouched();
    }

    public static function outcomes(): array
    {
        return [['healthy', 'completed', 'healthy', 0], ['replace', 'completed', 'completed', 1], ['one_target_reachable', 'completed', 'healthy', 0],
            ['no_baseline', 'completed', 'completed', 1], ['unknown_probe', 'failed', 'blocked', 0], ['stale_probe', 'failed', 'blocked', 0],
            ['recover_before_create', 'completed', 'recovered', 0], ['recover_after_create', 'completed', 'retained', 1],
            ['create_rejected', 'failed', 'failed', 1], ['create_unknown_found', 'completed', 'completed', 1], ['create_ambiguous', 'needs_review', 'needs_review', 1],
            ['initialization_timeout', 'failed', 'failed', 1], ['reports_mismatch', 'failed', 'failed', 1], ['ipv4_unreachable', 'failed', 'failed', 1],
            ['forwarding_failed', 'failed', 'failed', 1], ['dns_conflict', 'needs_review', 'needs_review', 1],
            ['dns_unknown_applied', 'completed', 'completed', 1], ['dns_unknown_unresolved', 'needs_review', 'needs_review', 1]];
    }
    #[DataProvider('outcomes')]
    public function test_simulated_state_machine_is_member_scoped_and_never_executes_live(string $scenario, string $status, string $phase, int $creates): void
    {
        $start = $this->start($scenario); $result = $this->simulation->advance($start['id'], $this->admin->id);
        $this->assertSame($status, $result['status']); $this->assertSame($phase, $result['members'][0]['phase']);
        $this->assertSame('healthy', $result['members'][1]['phase']); $this->assertFalse($result['business_verified']);
        $this->assertFalse($result['execution_enabled']); $this->assertFalse($result['dns_cutover']); $this->assertSame('synthetic', $result['evidence_origin']);
        $this->assertSame($creates, Action::query()->where('kind', 'create')->count());
        $this->assertSame(0, Action::query()->where('member_id', 2)->count());
        $this->assertSame($result['id'], $this->start($scenario)['id']);
        $this->assertSame($result, $this->simulation->advance($result['id'], $this->admin->id));
        if (in_array($scenario, ['replace', 'no_baseline'], true)) $this->assertSame(['create', 'initialize', 'reports', 'ipv4', 'prepare_dns', 'switch_dns', 'verify_dns'], array_column($result['actions'], 'kind'));
        foreach (['synthetic-cloud-secret', 'synthetic-dns-secret', 'synthetic-machine-secret', 'receipt', 'context_hash', 'root_pass'] as $secret) $this->assertStringNotContainsString($secret, json_encode($result));
        $this->untouched();
    }

    public function test_service_serialization_and_aggregate_budget_cover_all_members(): void
    {
        $run = $this->start('replace', null);
        for ($i = 0; $i < 100 && $run['status'] === 'running'; $i++) {
            $run = $this->simulation->advance($run['id'], $this->admin->id, 1);
            $this->assertLessThanOrEqual(1, RunMember::query()->whereIn('phase', array_keys(MachineFailoverStateMachine::ACTIONS))->count());
        }
        $this->assertSame('completed', $run['status']); $this->assertSame(2, $run['attempts']); $this->assertSame(0.0, $run['reserved_usd']);
        $this->assertSame(['completed', 'completed'], array_column($run['members'], 'phase')); $this->untouched();
    }

    public static function budgetCases(): array { return [['attempt_limit', 1, 'service_attempt_limit']]; }
    #[DataProvider('budgetCases')]
    public function test_service_caps_do_not_multiply_per_member(string $field, int $value, string $reason): void
    {
        Service::query()->whereKey($this->service['id'])->update([$field => $value]);
        $run = $this->simulation->advance($this->start('replace', null)['id'], $this->admin->id);
        $this->assertSame('partial', $run['status']); $this->assertSame($reason, $run['members'][1]['reason']);
        $this->assertSame(1, $run['attempts']); $this->assertSame(1, Action::query()->where('kind', 'create')->count()); $this->untouched();
    }

    public function test_exact_cent_reservations_do_not_reject_a_matching_service_cap(): void
    {
        Policy::query()->whereKey($this->policies[0]['id'])->update(['monthly_limit_usd' => 0.1]);
        Policy::query()->whereKey($this->policies[1]['id'])->update(['monthly_limit_usd' => 0.2]);
        Service::query()->whereKey($this->service['id'])->update(['monthly_cap_usd' => 0.3]);
        $result = $this->simulation->advance($this->start('replace', null)['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertSame(2, $result['attempts']);
        $this->assertSame(0.0, $result['reserved_usd']); $this->untouched();
    }

    public function test_unknown_create_and_dns_intents_are_reconciled_without_replaying_writes(): void
    {
        foreach (['create_unknown_found' => 'create', 'dns_unknown_applied' => 'switch_dns'] as $scenario => $kind) {
            $run = $this->simulation->advance($this->start($scenario, 1, substr(hash('sha256', $scenario), 0, 32))['id'], $this->admin->id);
            $this->assertSame('completed', $run['status']);
            $this->assertSame(1, Action::query()->where('run_id', $run['id'])->where('kind', $kind)->count());
            $this->assertSame(1, Action::query()->where('run_id', $run['id'])->where('kind', $kind === 'create' ? 'reconcile_create' : 'reconcile_dns')->count());
        }
        $this->untouched();
    }

    public function test_lost_dispatch_receipt_cannot_repeat_create(): void
    {
        $start = $this->start(); $this->simulation->advance($start['id'], $this->admin->id, 4);
        $row = RunMember::query()->where('run_id', $start['id'])->where('member_id', 1)->firstOrFail();
        $payload = $row->payload; $payload['state']['phase'] = 'creating'; $payload['state']['create_dispatched'] = false; $payload['state']['candidate'] = null;
        $row->fill(['phase' => 'creating', 'payload' => $payload])->save();
        Action::query()->where('run_id', $start['id'])->where('kind', 'create')->update(['receipt' => null, 'status' => 'dispatched']);
        $result = $this->simulation->advance($start['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertSame(1, Action::query()->where('kind', 'create')->count());
        $this->assertSame(1, Action::query()->where('kind', 'reconcile_create')->count()); $this->untouched();
    }

    public static function workflowContracts(): array { return [['agent_readiness_v1'], ['protocol_verification_v1']]; }
    #[DataProvider('workflowContracts')]
    public function test_lost_dns_dispatch_receipt_cannot_repeat_dns_write(string $workflow): void
    {
        config(['machine_failover.workflow' => $workflow]); $start = $this->start();
        for ($tick = 0; $tick < 12; $tick++) {
            $this->simulation->advance($start['id'], $this->admin->id, 1);
            $row = RunMember::query()->where('run_id', $start['id'])->where('member_id', 1)->firstOrFail();
            if ($row->phase === 'checking_dns') break;
        }
        $this->assertSame('checking_dns', $row->phase);
        $payload = $row->payload; $payload['state']['phase'] = 'switching_dns'; $payload['state']['dns_dispatched'] = false;
        $row->fill(['phase' => 'switching_dns', 'payload' => $payload])->save();
        Action::query()->where('run_id', $start['id'])->where('kind', 'switch_dns')->update(['receipt' => null, 'status' => 'dispatched']);
        $result = $this->simulation->advance($start['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertSame(1, Action::query()->where('kind', 'switch_dns')->count());
        $this->assertSame(1, Action::query()->where('kind', 'reconcile_dns')->count()); $this->untouched();
    }

    public static function interruptedInvalidationCases(): array { return [['cancel'], ['config']]; }
    #[DataProvider('interruptedInvalidationCases')]
    public function test_invalidation_checks_dispatch_journal_even_if_state_write_was_lost(string $cause): void
    {
        $start = $this->start(); $this->simulation->advance($start['id'], $this->admin->id, 4);
        $row = RunMember::query()->where('run_id', $start['id'])->where('member_id', 1)->firstOrFail();
        $payload = $row->payload; $payload['state']['phase'] = 'creating'; $payload['state']['create_dispatched'] = false; $payload['state']['candidate'] = null;
        $row->fill(['phase' => 'creating', 'payload' => $payload])->save();
        Action::query()->where('run_id', $start['id'])->where('kind', 'create')->update(['receipt' => null, 'status' => 'dispatched']);
        if ($cause === 'config') Policy::query()->whereKey($this->policies[0]['id'])->update(['revision' => 2]);
        $result = $cause === 'cancel' ? $this->simulation->cancel($start['id'], $this->admin->id) : $this->simulation->advance($start['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertSame('needs_review', $result['members'][0]['phase']);
        $this->assertFalse($result['members'][0]['synthetic_resource_retained']);
        $this->assertSame(1, Action::query()->count()); $this->untouched();
    }

    public function test_reservation_and_member_transition_roll_back_together(): void
    {
        $start = $this->start(); $fail = true;
        RunMember::setEventDispatcher(new \Illuminate\Events\Dispatcher(app()));
        RunMember::saving(function ($row) use (&$fail) {
            if ($fail && $row->phase === 'creating') throw new \RuntimeException('synthetic persistence interruption');
        });
        try { $this->simulation->advance($start['id'], $this->admin->id, 3); $this->fail('Expected interruption'); }
        catch (\RuntimeException $error) { $this->assertSame('synthetic persistence interruption', $error->getMessage()); }
        finally { $fail = false; RunMember::unsetEventDispatcher(); }
        $this->assertSame(0, Run::query()->firstOrFail()->attempts);
        $this->assertSame(0.0, Run::query()->firstOrFail()->reserved_usd);
        $this->assertSame(0, Action::query()->count());
        $result = $this->simulation->advance($start['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertSame(1, $result['attempts']); $this->untouched();
    }

    public function test_unresolved_member_holds_other_creation_but_not_healthy_observation(): void
    {
        $result = $this->simulation->advance($this->start('create_ambiguous', null)['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertSame('service_review_required', $result['members'][1]['reason']);
        $this->assertSame(1, Action::query()->where('kind', 'create')->count()); $this->untouched();
    }

    public function test_lost_client_response_is_resolved_read_only_with_its_original_request(): void
    {
        $started = $this->start(); $before = Run::query()->firstOrFail()->getAttributes();
        $resolved = $this->simulation->resolve($this->service['id'], str_repeat('a', 32), $this->admin->id);
        $this->assertSame($started['id'], $resolved['id']); $this->assertSame($before, Run::query()->firstOrFail()->getAttributes());
        $this->assertNull($this->simulation->resolve($this->service['id'], str_repeat('b', 32), $this->admin->id));
        $this->assertSame(1, Run::query()->count()); $this->assertSame(0, Action::query()->count()); $this->untouched();
    }

    public function test_revoked_original_actor_stops_progress_even_when_another_admin_checks(): void
    {
        $start = $this->start(); $this->simulation->advance($start['id'], $this->admin->id, 4);
        $other = User::query()->create(['is_admin' => true]); $this->admin->fill(['banned' => true])->save();
        $result = $this->simulation->advance($start['id'], $other->id);
        $this->assertSame('permission_revoked', $result['reason']); $this->assertSame('needs_review', $result['status']);
        $this->assertSame(1, Action::query()->count()); $this->untouched();
    }

    public function test_context_changes_after_reservation_or_create_stop_future_stages(): void
    {
        $start = $this->start(); $this->simulation->advance($start['id'], $this->admin->id, 4);
        Policy::query()->whereKey($this->policies[0]['id'])->update(['revision' => 2]);
        $result = $this->simulation->advance($start['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertSame('member_policy_changed', $result['reason']);
        $this->assertSame(1, Action::query()->count()); $this->untouched();
    }

    public function test_service_editor_and_requests_use_revisions_and_do_not_overwrite_a_running_audit(): void
    {
        $start = $this->start(); $input = $this->input() + ['id' => $this->service['id'], 'expected_revision' => 1];
        $this->code('run_active', fn () => $this->registry->save($input, $this->admin->id));
        $this->code('request_conflict', fn () => $this->start('dns_conflict'));
        $this->code('run_active', fn () => $this->start('replace', 1, str_repeat('b', 32)));
        $this->simulation->advance($start['id'], $this->admin->id); $before = $this->simulation->report($start['id'], $this->admin->id);
        $input['name'] = 'Edited'; $updated = $this->registry->save($input, $this->admin->id); $this->assertSame(2, $updated['revision']);
        $this->code('config_changed', fn () => $this->registry->save($input, $this->admin->id));
        $this->assertSame($before, $this->simulation->report($start['id'], $this->admin->id));
        $this->code('service_in_use', fn () => $this->registry->drop($updated['id'], 2, $this->admin->id));
        array_pop($input['members']); $input['expected_revision'] = 2;
        $this->code('member_audit_retained', fn () => $this->registry->save($input, $this->admin->id)); $this->untouched();
    }

    public function test_disabled_member_is_not_simulated_and_cannot_be_targeted(): void
    {
        Member::query()->whereKey(2)->update(['enabled' => false]);
        $this->code('member_missing', fn () => $this->start('replace', 2));
        $result = $this->simulation->advance($this->start()['id'], $this->admin->id);
        $this->assertCount(1, $result['members']); $this->assertSame('completed', $result['status']); $this->untouched();
    }

    public function test_receipt_identity_cleanup_and_timing_are_not_bypassed_by_a_success_label(): void
    {
        config(['machine_failover.workflow' => 'protocol_verification_v1']);
        $driver = new class extends MachineFailoverSimulationDriver {
            public function execute(string $kind, array $context, array $state, string $scenario, string $operation, int $now): array {
                $fact = parent::execute($kind, $context, $state, $scenario, $operation, $now);
                if ($kind === 'forwarding') $fact['cleanup_complete'] = false;
                return $fact;
            }
        };
        $this->simulation = new MachineFailoverSimulation($this->registry, new MachineFailoverStateMachine(), $driver);
        $result = $this->simulation->advance($this->start()['id'], $this->admin->id);
        $this->assertSame('failed', $result['status']); $this->assertSame('forwarding_failed', $result['members'][0]['reason']);
        $this->assertSame(0, Action::query()->whereIn('kind', ['prepare_dns', 'switch_dns'])->count()); $this->untouched();
    }

    public function test_no_live_entry_exists_even_if_old_gates_are_enabled(): void
    {
        config(['machine_provision.allow_live' => true, 'machine_failover.allow_replacement' => true, 'machine_acceptance.allow_dns' => true]);
        $this->code('orchestration_disabled', fn () => $this->simulation->startLive());
        $input = $this->input() + ['enabled' => true];
        $this->code('invalid_service', fn () => $this->registry->save($input, $this->admin->id));
        $this->assertSame(0, Run::query()->count()); Http::assertNothingSent(); Bus::assertNothingDispatched();
    }

    public function test_admin_api_rejects_execution_flags_and_fabricated_receipts_before_any_work(): void
    {
        $controller = new MachineFailoverServiceController();
        foreach ([null, (object) ['is_admin' => false, 'banned' => false], (object) ['is_admin' => true, 'banned' => true]] as $actor) {
            $request = Request::create('/synthetic', 'POST'); $request->setUserResolver(fn () => $actor);
            try { $controller->simulate($request, $this->simulation); $this->fail('Expected forbidden'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) { $this->assertSame(403, $error->getStatusCode()); }
        }
        $request = Request::create('/synthetic', 'POST', ['allow_live' => true, 'receipt' => ['status' => 'passed']]); $request->setUserResolver(fn () => $this->admin);
        $this->assertSame(422, $controller->simulate($request, $this->simulation)->getStatusCode()); $this->assertSame(0, Run::query()->count()); $this->untouched();
    }

    public function test_admin_api_runs_the_full_simulation_then_resolves_the_same_intent_read_only(): void
    {
        $controller = new MachineFailoverServiceController();
        $input = ['service_id' => $this->service['id'], 'service_revision' => 1, 'scenario' => 'replace', 'member_id' => 1, 'request_id' => str_repeat('a', 32)];
        $request = Request::create('/synthetic', 'POST', $input); $request->setUserResolver(fn () => $this->admin);
        $response = $controller->simulate($request, $this->simulation);
        $this->assertSame(200, $response->getStatusCode()); $body = $response->getData(true);
        $this->assertSame('success', $body['status']); $this->assertSame('completed', $body['data']['status']);
        $this->assertSame('completed', $body['data']['members'][0]['phase']); $this->assertSame('healthy', $body['data']['members'][1]['phase']);
        $this->assertFalse($body['data']['execution_enabled']); $this->assertFalse($body['data']['dns_cutover']); $this->assertFalse($body['data']['business_verified']);
        foreach (['payload', 'admin_id', 'request_key', 'intent_hash', 'context_hash'] as $key) $this->assertArrayNotHasKey($key, $body['data']);
        $this->assertStringNotContainsString('synthetic-cloud-secret', $response->getContent());
        $before = Action::query()->get()->toArray();
        $lookup = Request::create('/synthetic', 'GET', ['service_id' => $this->service['id'], 'request_id' => $input['request_id']]);
        $lookup->setUserResolver(fn () => $this->admin);
        $this->assertSame($body['data']['id'], $controller->report($lookup, $this->simulation)->getData(true)['data']['id']);
        $this->assertSame($before, Action::query()->get()->toArray()); $this->assertSame(1, Run::query()->count()); $this->untouched();
    }

    public function test_downgrade_keeps_simulation_audit_and_draft_deletion_leaves_policies_untouched(): void
    {
        $before = Policy::query()->count(); $this->registry->drop($this->service['id'], 1, $this->admin->id);
        $this->assertSame(0, Member::query()->count()); $this->assertSame($before, Policy::query()->count());
        $this->service = $this->registry->save($this->input(), $this->admin->id); $this->start('healthy', null);
        $this->expectException(\RuntimeException::class);
        (require base_path('database/migrations/2026_11_07_140000_create_machine_failover_services.php'))->down();
    }
}
