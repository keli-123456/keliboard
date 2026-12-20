<?php
namespace Tests\Unit\Services;

use App\Models\MachineAcceptanceCheck;
use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudGroup;
use App\Models\MachineDnsCredential;
use App\Models\MachineDnsTransition;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverPlan;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedDns;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease;
use App\Models\User;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineCloudCredentialHealth;
use App\Services\ServerMachine\Cloud\MachineFailoverCredentials;
use App\Services\ServerMachine\Cloud\MachineFailoverExecutionGate;
use App\Services\ServerMachine\Cloud\MachineFailoverNativeBridge;
use App\Services\ServerMachine\Cloud\MachineFailoverObserver;
use App\Services\ServerMachine\Cloud\MachineFailoverPolicyService;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry;
use App\Services\ServerMachine\Cloud\MachineOwnedDnsService;
use App\Services\ServerMachine\Cloud\MachineProvisionService;
use App\Services\ServerMachine\Cloud\MachineReplacementService;
use App\Services\ServerMachine\Cloud\ProvisionPlan;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use App\Services\ServerMachine\Cloud\MachineCandidateProbe;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

class MachineFailoverNativeBridgeTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    use \Tests\Support\TestsCandidateRetry;
    use \Tests\Support\TestsProvisionLimits;
    use \Tests\Support\TestsMemberRetryAcceptance;
    use \Tests\Support\TestsMemberRetryDriver;
    use \Tests\Support\TestsMemberTransport;
    use \Tests\Support\TestsMemberCli;
    use \Tests\Support\TestsMemberInitialization;
    use \Tests\Support\TestsProviderVisibility;
    use \Tests\Support\TestsHandoverDispatch;
    use \Tests\Support\TestsServiceEntryDomain;
    use \Tests\Support\TestsUsdo1NativeBindings;
    use \Tests\Support\TestsUsdo1IntegratedExecution;
    private ?int $memberAttemptLimit = null;
    private User $admin;
    private ServerMachineRelease $release;
    private array $fixtures = [];
    private array $remote = [];
    private array $records = [];
    private array $posts = [];
    private int $dnsWrites = 0;
    private int $verifications = 0;
    private string $mode = '';
    private $duringPost = null;
    private $duringPreflight = null;
    private $duringDnsRead = null;
    private $duringDnsWrite = null;
    private $duringInstanceRead = null;
    private $duringVerification = null;
    private bool $dualStack = false;
    private bool $nodeReadiness = false;
    private string $addressFailure = '';
    private array $challenges = [];

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpInMemoryDatabase(); $this->bindJsonResponseFactory();
        app()->instance('encrypter', new Encrypter(str_repeat('n', 32), 'AES-256-CBC'));
        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app())); Bus::fake();
        $budget = \Mockery::mock(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class);
        $budget->shouldNotReceive('forecast');
        app()->instance(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class, $budget);
        foreach (['machine_provision', 'machine_failover', 'machine_acceptance'] as $key) config([$key => require base_path('config/' . $key . '.php')]);
        foreach (['2026_11_05_160000_create_machine_dns_tables.php', '2026_11_05_170000_create_machine_cloud_tables.php',
            '2026_11_05_200000_create_machine_operation_notices.php', '2026_11_05_220000_create_machine_provision_tasks.php',
            '2026_11_06_010000_add_machine_cloud_providers.php', '2026_11_06_020000_create_machine_cloud_groups.php',
            '2026_11_06_030000_create_machine_failover_policies.php', '2026_11_06_040000_create_machine_failover_observations.php',
            '2026_11_06_050000_create_machine_acceptance_tables.php', '2026_11_09_140000_add_machine_dns_readback_state.php', '2026_11_07_090000_create_machine_replacement_tasks.php',
            '2026_11_07_120000_add_provider_groups_to_machine_failover.php', '2026_11_07_140000_create_machine_failover_services.php',
            '2026_11_07_160000_create_machine_credential_health.php', '2026_11_07_180000_create_machine_failover_native_journal.php',
            '2026_06_12_000002_create_v2_server_machine_release_table.php', '2026_07_14_000001_add_binary_sha256_to_server_machine_release.php',
            '2026_11_16_120000_add_machine_provision_limits.php'] as $file) {
            (require base_path('database/migrations/' . $file))->up();
        }
        Schema::create('v2_user', function (Blueprint $t) { $t->id(); $t->boolean('is_admin'); $t->boolean('banned')->default(false); $t->timestamps(); });
        Schema::create('v2_server_machine', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('token'); $t->boolean('is_active'); $t->timestamps(); });
        Schema::create('v2_server', function (Blueprint $t) { $t->id(); $t->integer('machine_id'); $t->boolean('enabled'); $t->string('type'); $t->string('host')->nullable(); $t->integer('port'); $t->integer('server_port'); $t->text('protocol_settings')->nullable(); });
        $this->bindTestSettings(['app_url' => 'https://panel.example.test', 'server_entry_probe_enable' => true,
            'server_entry_probe_interval' => 5, 'server_entry_probe_targets' => ['1.1.1.1', '9.9.9.9']]);
        $this->admin = User::query()->create(['is_admin' => true]);
        config(['machine_provision.new_machine_version' => 'v0.1.392']);
        $this->release = ServerMachineRelease::query()->create(['component' => 'kelinode-rs', 'version' => 'v0.1.999', 'platform' => 'linux-x86_64',
            'manifest_path' => 'synthetic/manifest.json', 'archive_path' => 'synthetic/node.tar.gz', 'sha256' => str_repeat('a', 64),
            'binary_sha256' => str_repeat('b', 64), 'status' => 'active', 'is_default' => true]);
        $this->fake(); $this->fixtures[] = $this->fixture(1);
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function fixture(int $n, string $provider = 'linode', bool $initiallyUnreachable = false, int $sampleAge = 2,
        bool $usdo1 = false, ?string $templateSize = null): array
    {
        [$region, $size, $image] = match ($provider) {
            'digitalocean' => ['sgp1', 's-1vcpu-1gb', 'debian-12-x64'], 'vultr' => ['sgp', 'vc2-1c-1gb', '2136'],
            default => ['sg-sin-2', 'g6-standard-4', 'linode/debian12'],
        };
        $machine = ServerMachine::query()->create(['name' => 'Isolated fixture ' . $n, 'token' => 'synthetic-machine-' . $n, 'is_active' => true]);
        $size = $templateSize ?? $size;
        DB::table('v2_server')->insert(['id' => $n, 'machine_id' => $machine->id, 'enabled' => true, 'type' => 'hysteria', 'port' => 8443, 'server_port' => 8443]);
        $group = MachineCloudGroup::query()->create(['name' => 'Fixture pool ' . $n, 'name_key' => hash('sha256', 'pool' . $n), 'revision' => 1]);
        $accounts = [];
        foreach ($usdo1 ? ['a'] : ['a', 'b'] as $letter) {
            $account = Account::query()->create(['name' => 'Fixture ' . $n . $letter, 'provider' => $provider, 'group_id' => $group->id,
                'group_revision' => 1, 'revision' => 1, 'credentials' => ['api_token' => 'synthetic-token-' . $n . $letter]]);
            app(MachineCloudCredentialHealth::class)->verify($account->id, 1, $this->admin->id); $accounts[] = $account;
        }
        $pool = app(MachineFailoverCredentials::class)->pool($group->id, $provider); $fingerprint = hash('sha256', 'synthetic-catalog-' . $n);
        Cache::put('machine-cloud:catalog:v2:' . $pool['fingerprint'], ['checked_at' => time(), 'expires_at' => time() + 600, 'fingerprint' => $fingerprint,
            'regions' => [['id' => $region]], 'sizes' => [['id' => $size, 'regions' => [$region], 'disk_gib' => 80]],
            'images' => [['id' => $image, 'regions' => [$region], 'min_disk_gib' => 4]]], 600);
        $credential = MachineDnsCredential::query()->create(['name' => 'Synthetic DNS ' . $n, 'provider' => 'cloudflare', 'revision' => 1, 'credentials' => ['api_token' => 'synthetic-dns-' . $n]]);
        $saved = app(MachineFailoverPolicyService::class)->save(['name' => 'Fixture ' . $n, 'machine_id' => $machine->id, 'provider' => $provider,
            'credential_group_id' => $group->id, 'catalog_fingerprint' => $fingerprint, 'region' => $region, 'size' => $size,
            'image' => $image, 'failure_threshold' => $usdo1 ? 3 : 2, 'stale_after_seconds' => 300, 'cooldown_seconds' => 300,
            'monthly_limit_usd' => 100, 'daily_limit' => 2, 'dns_credential_id' => $credential->id, 'dns_hostname' => 'fixture' . $n . '.example.test',
            'isolation_confirmed' => true], $this->admin->id);
        $policy = Policy::query()->findOrFail($saved['id']); $policy->forceFill(['created_at' => time() - 60])->save();
        $choice = app(MachineFailoverCredentials::class)->selection($policy);
        $plan = ProvisionPlan::normalize($choice + ['machine_id' => $machine->id, 'slot' => $policy->slot, 'panel_origin' => 'https://panel.example.test',
            'region' => $policy->region, 'size' => $policy->size, 'image' => $policy->image, 'authorized_keys' => [], 'monthly_limit_usd' => 100]);
        $id = (string) Str::uuid(); $source = Task::query()->create(['id' => $id, 'request_key' => hash('sha256', $id), 'admin_id' => $this->admin->id,
            'account_id' => $accounts[0]->id, 'account_revision' => 1, 'machine_id' => $machine->id, 'machine_authority' => hash('sha256', $machine->token),
            'plan_hash' => hash('sha256', json_encode($plan)), 'slot' => $policy->slot, 'installation_id' => bin2hex(random_bytes(16)),
            'callback_hash' => str_repeat('c', 64), 'marker' => 'synthetic-source-' . $n, 'payload' => ['plan' => $plan, 'request' => []],
            'status' => 'accepted', 'deadline_at' => time() - 86400, 'created_at' => time() - 86401, 'updated_at' => time() - 86401]);
        $sourceIp = $n === 1 ? '8.8.8.8' : '9.9.9.10';
        $owned = MachineOwnedInstance::query()->create(['policy_id' => $policy->id, 'policy_revision' => 1, 'task_id' => $source->id,
            'installation_id' => $source->installation_id, 'release_id' => $this->release->id, 'binary_sha256' => $this->release->binary_sha256,
            'version' => $this->release->version, 'ip' => $sourceIp, 'status' => 'active', 'active_policy_id' => $policy->id]);
        $dns = MachineOwnedDns::query()->create(['policy_id' => $policy->id, 'credential_id' => $credential->id, 'credential_revision' => 1,
            'zone' => str_repeat(dechex($n), 32), 'hostname' => $policy->dns_hostname, 'marker' => 'keli-owned-synthetic-' . $n,
            'record_id' => str_repeat(dechex($n + 8), 32), 'active_instance_id' => $owned->id, 'ip' => $sourceIp, 'status' => 'live'])->fresh();
        $this->records[$dns->record_id] = ['id' => $dns->record_id, 'name' => $dns->hostname, 'type' => 'A', 'content' => $sourceIp,
            'proxied' => false, 'ttl' => 60, 'comment' => $dns->marker, 'locked' => false];
        $fixture = compact('machine', 'policy', 'accounts', 'source', 'sourceIp', 'dns');
        config(['machine_failover.observe_enabled' => true]);
        $samples = $usdo1 ? [-$sampleAge - 15 => !$initiallyUnreachable, -$sampleAge - 10 => false, -$sampleAge - 5 => false, -$sampleAge => false]
            : [-$sampleAge - 10 => !$initiallyUnreachable, -$sampleAge - 5 => false, -$sampleAge => false];
        foreach ($samples as $delta => $healthy) $this->sourceReport($fixture, $healthy, time() + $delta);
        Carbon::setTestNow();
        return $fixture;
    }

    private function sourceReport(array $f, bool $healthy, ?int $at = null): void
    {
        $at ??= time() - ($healthy ? 0 : 1); $this->report($f, $f['source'], $f['sourceIp'], $healthy, $at);
        Carbon::setTestNow(Carbon::createFromTimestampUTC($at)); app(MachineFailoverObserver::class)->observe($f['policy']->id); Carbon::setTestNow();
    }

    private function boundReports(array $f, Task $task, string $ip, bool $healthy, int $at): void
    {
        foreach ([-2,-1,0] as $offset) $this->report($f, $task, $ip, $healthy, $at + $offset);
    }

    private function report(array $f, Task $task, string $ip, bool $healthy, int $at, bool $agentOnly = false, ?string $session = null, ?int $uptime = null, int $failures = 2): void
    {
        $config = app(MachineEntryProbe::class)->configuration();
        $probe = ['schema' => 1, 'revision' => $config['revision'], 'state' => 'ready', 'checked_at' => $at,
            'targets' => array_map(fn ($target, $index) => ['id' => $target['id'], 'status' => $healthy && $index === 0 ? 'reachable' : 'unreachable', 'source_ip' => $ip], $config['targets'], array_keys($config['targets']))];
        $addresses = ['public_ipv4' => $ip];
        if ($this->dualStack && ($v6 = array_values(array_filter($task->public_ips ?? [], fn ($v) => str_contains($v, ':'))))) $addresses['public_ipv6'] = $v6[0];
        $session ??= str_repeat('e', 32);
        $runtime = $agentOnly ? app(\App\Services\ServerMachine\MachineInstanceRuntime::class)->normalize(['runtime' => [
            'binary_sha256' => $this->release->binary_sha256, 'node_statuses' => [],
            'observation' => ['schema' => 1, 'session' => $session, 'pid' => 1, 'started_at' => 1, 'uptime_seconds' => $uptime ?? $at]]])
            : ['binary_sha256' => $this->release->binary_sha256, 'observation_session' => $session, 'observation_uptime' => $uptime ?? $at,
                'configured_nodes' => [['id' => $f['machine']->id, 'protocol' => 'hysteria2', 'port' => 8443]]];
        if (!empty($task->payload['candidate_probe']) && $task->status !== 'accepted') {
            $probe += ['candidate_session' => $session, 'candidate_elapsed_seconds' => 65];
            if (!$healthy) $probe += ['failed_target_attempts' => 3, 'consecutive_failures' => $failures, 'source_failures' => [$ip => $failures]];
        }
        app(MachineAddressInventory::class)->record($f['machine'], $task->installation_id, $addresses, $at,
            ['version' => $this->release->version] + $runtime, $probe);
        if ($agentOnly) return;
        $rows = Cache::get('node_instances:' . $f['machine']->id, []);
        $rows[$task->installation_id] = ['machine_id' => $f['machine']->id, 'installation_id' => $task->installation_id, 'last_seen_at' => $at, 'last_status_at' => $at];
        Cache::put('node_instances:' . $f['machine']->id, $rows, 300);
    }

    private function enable(): void
    {
        app()->instance(MachineFailoverExecutionGate::class, new class extends MachineFailoverExecutionGate { public function assertAllowed(string $operation): void {} });
        config(['app.key' => str_repeat('n', 32),
            'machine_failover.workflow' => $this->nodeReadiness ? 'agent_readiness_v1' : 'protocol_verification_v1',
            'machine_acceptance.allow_readiness' => $this->nodeReadiness,
            'machine_provision.allow_live' => true, 'machine_provision.allowed_test_machine_ids' => array_map(fn ($f) => $f['machine']->id, $this->fixtures),
            'machine_failover.allow_replacement' => true, 'machine_failover.allowed_replacement_policy_ids' => array_map(fn ($f) => $f['policy']->id, $this->fixtures),
            'machine_failover.allow_rotation' => true, 'machine_failover.allowed_rotation_policy_ids' => array_map(fn ($f) => $f['policy']->id, $this->fixtures),
            'machine_acceptance.allow_verification' => true, 'machine_acceptance.allow_dns' => true,
            'machine_acceptance.allowed_policy_ids' => array_map(fn ($f) => $f['policy']->id, $this->fixtures),
            'machine_acceptance.verifier_url' => 'https://verifier.example.test/v1/verify', 'machine_acceptance.verifier_key' => str_repeat('k', 32),
            'machine_acceptance.verifier_profiles' => array_fill_keys(array_map(fn ($f) => $f['policy']->id, $this->fixtures), 'fixture-profile')]);
    }

    private function start(int $cap = 400, int $parallel = 1, int $attempts = 4, bool $handover = false): array
    {
        $this->enable();
        $service = app(MachineFailoverServiceRegistry::class)->save(['name' => 'Native fixture', 'max_parallel' => $parallel,
            'attempt_limit' => $attempts, 'monthly_cap_usd' => $cap, 'members' => array_map(fn ($f) => ['policy_id' => $f['policy']->id,
                'policy_revision' => $f['policy']->revision, 'name' => $f['machine']->name, 'priority' => $f['machine']->id, 'enabled' => true]
                + ($this->memberAttemptLimit === null ? [] : ['attempt_limit' => $this->memberAttemptLimit]), $this->fixtures)], $this->admin->id);
        return app(MachineFailoverNativeBridge::class)->start($service['id'], 1, array_map(fn ($f) => MachineFailoverPlan::query()
            ->where('policy_id', $f['policy']->id)->latest('id')->value('id'), $this->fixtures), $this->release->id, str_repeat('d', 32), $this->admin->id,
            handoverGrantId: $handover ? $this->issueHandover($service['id'], 1) : null);
    }

    private function advance(array $run): array { return app(MachineFailoverNativeBridge::class)->advance($run['id'], $this->admin->id); }
    private function task(int $member = 0): Task { return Task::query()->findOrFail(Attempt::query()->where('execution_member_id', Member::query()->orderBy('id')->skip($member)->value('id'))->latest('ordinal')->value('task_id')); }
    public function test_candidate_grace_and_retry_proof_are_scoped_to_the_current_installation_and_session(): void
    {
        [$source, $machine, $task] = $this->plannedOverlapFixture();
        $service = app(MachineEntryProbe::class);
        $config = $service->configuration();
        $profile = fn ($id) => MachineCandidateProbe::configuration($config, $machine, $id);
        self::assertSame($config + ['candidate' => true], $profile($task->installation_id));
        self::assertSame($config, $profile($source['source']->installation_id));
        self::assertSame($config, $profile(null));
        $now = time();
        $task->dispatched_at = $now - 100;
        $ip = $task->public_ips[0];
        $session = str_repeat('c', 32);
        $report = ['schema' => 1, 'state' => 'ready', 'revision' => $config['revision'], 'checked_at' => $now,
            'candidate_session' => $session, 'candidate_elapsed_seconds' => 60, 'failed_target_attempts' => 3,
            'consecutive_failures' => 1, 'source_failures' => [$ip => 1],
            'targets' => array_map(fn ($t) => ['id' => $t['id'], 'source_ip' => $ip, 'status' => 'unreachable'], $config['targets'])];
        $state = function (array $raw, ?int $uptime = 60) use ($task, $session, $service, $now) {
            $row = ['entry_probe' => $service->normalizeReport($raw), 'entry_probe_updated_at' => $now,
                'entry_probe_installation_id' => $task->installation_id, 'runtime' => $uptime === null ? [] :
                    ['observation_session' => $session, 'observation_uptime' => $uptime]];
            return MachineCandidateProbe::state($task, $row, $service->snapshot($row, $now), $now);
        };
        self::assertSame('waiting_agent', $state([], null));
        self::assertSame('stabilizing', $state($report, 59));
        self::assertSame('waiting_probe', $state(['state' => 'pending', 'targets' => [], 'source_failures' => []] + $report));
        self::assertSame('round_failed', $state($report));
        foreach (['candidate_elapsed_seconds' => 59, 'candidate_session' => str_repeat('a', 32),
            'failed_target_attempts' => 2, 'revision' => str_repeat('d', 64), 'state' => 'expired'] as $key => $value) {
            self::assertSame('probe_error', $state([$key => $value] + $report), $key);
        }
        $report['targets'][0]['status'] = 'error';
        self::assertSame('probe_error', $state($report));
        $report['targets'][0]['status'] = 'reachable';
        self::assertSame('reachable', $state($report));
        $task->fill(['status' => 'accepted'])->save();
        self::assertSame($config, $profile($task->installation_id));
    }

    public function test_readiness_workflow_completes_without_a_protocol_verifier_and_never_claims_forwarding(): void
    {
        $this->nodeReadiness = true; $run = $this->start();
        config(['machine_acceptance.allow_verification' => false, 'machine_acceptance.verifier_url' => '',
            'machine_acceptance.verifier_key' => '', 'machine_acceptance.verifier_profiles' => []]);
        $run = $this->advance($run);
        $this->assertSame('waiting_initialization', $run['members'][0]['phase']);
        $run = $this->ready($run);
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $this->assertFalse($run['protocol_verification_required']);
        $instance = MachineOwnedInstance::query()->where('task_id', $this->task()->id)->firstOrFail();
        $this->assertSame('ready', $instance->status); $this->assertNull($instance->verification); $this->assertNull($instance->verified_until);
        $run = $this->advance($run);
        $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame('accepted', $this->task()->status);
        $this->assertTrue($this->task()->evidence['readiness_verified']);
        $this->assertFalse($this->task()->evidence['forwarding_verified']);
        $this->assertSame(0, $this->verifications); $this->assertSame(0, MachineAcceptanceCheck::query()->count());
        $this->assertCount(1, $this->posts); $this->assertSame(1, $this->dnsWrites);
        $payload = Attempt::query()->firstOrFail()->payload;
        $this->assertArrayHasKey('readiness_receipt', $payload); $this->assertArrayHasKey('dns_receipt', $payload);
        $this->assertArrayNotHasKey('forwarding_receipt', $payload);
        $member = \App\Models\MachineFailoverMember::findOrFail(Member::firstOrFail()->member_id);
        $admission = app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class);
        $task = $this->task(); $instance->refresh();
        $this->assertNull($admission->acceptedReportSince($member,$instance,$task));
    }

    public static function unboundDnsCases(): array { return [[false], [true]]; }

    #[DataProvider('unboundDnsCases')]
    public function test_unbound_member_requires_three_distinct_agent_reports_and_reachable_ipv4_before_aliyun_dns(bool $bindingAdded): void
    {
        $this->nodeReadiness = true;
        $f = $this->fixtures[0];
        DB::table('v2_server')->where('machine_id', $f['machine']->id)->delete();
        $run = $this->startSets(['A'], 'aliyun', 1, false);
        $this->assertTrue(Member::query()->sole()->payload['agent_only']);
        $run = $this->advance($run); $task = $this->task();
        $this->assertCount(1, $this->posts);
        $this->assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh()->fill(['dispatched_at' => time() - 10, 'next_check_at' => 0])->save();
        $ip = $task->public_ips[0]; $now = time();
        $this->report($f, $task, $ip, true, $now - 7, true, uptime: $now - 7);
        $this->report($f, $task, $ip, true, $now - 6, true, uptime: $now - 7);
        $this->report($f, $task, $ip, true, $now - 5, true);
        $run = $this->advance($run);
        $this->assertSame('waiting_agent', $task->fresh()->status, json_encode($run));
        $this->assertSame(0, $this->dnsWrites);
        foreach ([-4, -3, -2] as $at) $this->report($f, $task, $ip, false, $now + $at, true, str_repeat('f', 32));
        $task->fresh()->fill(['next_check_at' => 0])->save(); $run = $this->advance($run);
        $this->assertSame('waiting_ipv4_probe', $task->fresh()->status, json_encode($run));
        $this->assertSame(0, $this->dnsWrites);
        $this->report($f, $task, $ip, true, $now - 1, true, str_repeat('f', 32));
        $task->fresh()->fill(['next_check_at' => 0])->save(); $run = $this->advance($run);
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $proof = \App\Models\MachineNativeAddressProof::query()->sole();
        $this->assertSame('native_agent_readiness_v1', $proof->payload['origin']);
        $this->assertFalse($proof->payload['protocol_verified']);
        $this->assertSame(0, $this->dnsWrites);
        if ($bindingAdded) DB::table('v2_server')->insert(['id' => 1, 'machine_id' => $f['machine']->id, 'enabled' => false,
            'type' => 'hysteria', 'port' => 8443, 'server_port' => 8443]);
        $run = $this->finishSets($run);
        $this->assertSame($bindingAdded ? 'needs_review' : 'completed', $run['status'], json_encode($run));
        $this->assertSame($bindingAdded ? 0 : 3, $this->dnsWrites);
        $this->assertCount(1, $this->posts);
        $this->assertSame(0, $this->verifications);
    }

    public function test_healthy_unbound_source_and_one_failed_report_never_admit_replacement(): void
    {
        $this->nodeReadiness = true; $f = $this->fixtures[0];
        DB::table('v2_server')->where('machine_id', $f['machine']->id)->delete();
        $service = $this->startSets(['A'], 'aliyun', 1, false, operator: true);
        $shadow = app(\App\Services\ServerMachine\Cloud\MachineFailoverShadow::class);
        \App\Models\MachineFailoverObservation::query()->where('policy_id', $f['policy']->id)->delete();
        Cache::forget('machine_addresses:' . $f['machine']->id . ':' . hash('sha256', $f['machine']->token));
        $this->sourceReport($f, true, time() - 6);
        $this->assertSame('healthy', $shadow->report($service['id'], $service['revision'], $this->admin->id)['members'][0]['decision']);
        $this->sourceReport($f, false, time() - 1);
        $member = $shadow->report($service['id'], $service['revision'], $this->admin->id)['members'][0];
        $this->assertSame('awaiting_samples', $member['decision'], json_encode($member));
        $this->assertNotContains('node_group_empty', $member['blockers']);
        $this->assertCount(0, $this->posts);
        $this->assertSame(0, $this->dnsWrites);
    }

    public static function initialSourceCases(): array { return [['normal'], ['revoked'], ['unknown']]; }

    #[DataProvider('initialSourceCases')]
    public function test_initial_source_requires_a_pinned_empty_slot_and_never_changes_dns_or_queues(string $mode): void
    {
        $f = $this->fixtures[0];
        $seed = app(\App\Services\ServerMachine\Cloud\MachineFailoverInitialSource::class);
        $this->nodeReadiness = true; $this->enable();
        $service = app(MachineFailoverServiceRegistry::class)->save(['name' => 'First source', 'max_parallel' => 1,
            'attempt_limit' => 1, 'members' => [['policy_id' => $f['policy']->id, 'policy_revision' => 1,
                'name' => 'Empty member', 'priority' => 1, 'enabled' => true]]], $this->admin->id);
        $grant = ['service_id' => $service['id'], 'service_revision' => 1, 'member_id' => $service['members'][0]['id'],
            'release_id' => $this->release->id, 'admin_id' => $this->admin->id, 'expires_at' => time() + 1800];
        config(['machine_failover.initial_sources' => [$service['id'] => $grant]]);
        try { $seed->advance($service['id']); $this->fail('A template alone must not enable execution.'); }
        catch (CloudException $error) { $this->assertSame('initial_source_not_authorized', $error->getMessage()); }
        config(['machine_failover.admission_enabled' => true]);
        DB::table('v2_server')->where('machine_id', $f['machine']->id)->delete();
        try { $seed->advance($service['id']); $this->fail('An installed source without nodes is not empty.'); }
        catch (CloudException $error) { $this->assertSame('initial_source_not_empty', $error->getMessage()); }
        $this->assertCount(0, $this->posts);

        MachineOwnedDns::query()->where('policy_id', $f['policy']->id)->delete();
        MachineOwnedInstance::query()->where('policy_id', $f['policy']->id)->delete();
        $f['source']->delete();
        Cache::forget('machine_addresses:' . $f['machine']->id . ':' . hash('sha256', $f['machine']->token));
        if ($mode === 'revoked') $this->duringPreflight = fn () => config(['machine_failover.initial_sources' => []]);
        if ($mode === 'unknown') $this->mode = 'unknown_with_instance';
        $created = $seed->advance($service['id']);
        self::assertSame($this->release->id, Task::findOrFail($created['task_id'])->payload['agent_release']['id']);
        if ($mode === 'revoked') {
            $task = Task::query()->findOrFail($created['task_id']);
            $this->assertSame('failed', $task->status);
            $this->assertSame('initial_source_not_authorized', $task->reason);
            $this->assertNull($task->dispatched_at);
            $this->assertCount(0, $this->posts);
            $this->assertSame(0, $this->dnsWrites);
            Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
            return;
        }
        if ($mode === 'unknown') {
            $this->assertSame('outcome_unknown', $created['status']);
            Task::query()->findOrFail($created['task_id'])->fill(['next_check_at' => 0])->save();
            $reconciled = $seed->advance($service['id']);
            $this->assertSame($created['task_id'], $reconciled['task_id']);
            $this->assertCount(1, $this->posts);
            $created = $reconciled;
        }
        $this->assertSame('waiting_initialization', $created['status'], json_encode($created));
        $task = Task::query()->findOrFail($created['task_id']);
        $this->assertSame($created, $seed->advance($service['id']));
        $this->assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh()->fill(['dispatched_at' => time() - 10, 'next_check_at' => 0])->save();
        $now = time(); $ip = $task->public_ips[0];
        foreach ([-3, -2, -1] as $at) $this->report($f, $task, $ip, true, $now + $at, true);
        $accepted = $seed->advance($service['id']);
        $this->assertSame(['task_id' => $task->id, 'status' => 'accepted', 'dns_changed' => false], $accepted);
        $this->assertSame($accepted, $seed->advance($service['id']));
        $this->assertSame($task->id, MachineOwnedInstance::query()->where('active_policy_id', $f['policy']->id)->sole()->task_id);
        $this->assertCount(1, $this->posts);
        $this->assertSame(0, $this->dnsWrites);
        Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
    }

    public function test_readiness_workflow_waits_through_install_reports_and_ipv4_without_recreating(): void
    {
        $this->nodeReadiness = true; $run = $this->advance($this->start());
        $this->assertSame('waiting_initialization', $run['members'][0]['phase']);
        $task = $this->task();
        $this->assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh()->fill(['dispatched_at' => time() - 10, 'next_check_at' => 0])->save();
        $run = $this->advance($run); $this->assertSame('waiting_reports', $run['members'][0]['phase']);
        $now = time();
        foreach ([-3,-2,-2] as $offset) $this->report($this->fixtures[0], $task, $task->public_ips[0], true, $now + $offset);
        $task->refresh()->fill(['next_check_at' => 0])->save();
        $run = $this->advance($run);
        $this->assertSame('waiting_reports', $run['members'][0]['phase']);
        $this->assertSame(0, $this->dnsWrites);
        $this->report($this->fixtures[0], $task, $task->public_ips[0], false, time() - 1);
        $task->refresh()->fill(['next_check_at' => 0])->save();
        $run = $this->advance($run); $this->assertSame('checking_ipv4', $run['members'][0]['phase']);
        $this->boundReports($this->fixtures[0], $task, $task->public_ips[0], true, time());
        $task->refresh()->fill(['next_check_at' => 0])->save();
        $run = $this->advance($run); $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $run = $this->advance($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertCount(1, $this->posts); $this->assertSame(0, $this->verifications);
    }

    public static function protocolDiagnosticOutcomes(): array { return [[false, false], [true, false], [false, true], [true, true]]; }
    #[DataProvider('protocolDiagnosticOutcomes')]
    public function test_readiness_workflow_protocol_diagnostic_does_not_replace_or_erase_readiness(bool $passed, bool $completed): void
    {
        $this->nodeReadiness = true; $run = $this->ready($this->advance($this->start()));
        if ($completed) { $run = $this->advance($run); $this->assertSame('completed', $run['status']); }
        $task = $this->task(); $before = $task->payload['node_readiness'];
        $instance = MachineOwnedInstance::query()->where('task_id', $task->id)->firstOrFail();
        $this->mode = $passed ? '' : 'bad_receipt';
        $result = app(\App\Services\ServerMachine\Cloud\MachineInstanceAcceptance::class)->verify($instance->id, 1, $instance->revision, $this->admin->id);
        $this->assertSame($passed ? 'passed' : 'failed', $result['protocol_diagnostic']['state']);
        $this->assertSame($passed ? null : 'verification_invalid', $result['protocol_diagnostic']['reason']);
        $this->assertNull($instance->fresh()->reason); $this->assertSame($instance->revision, $instance->fresh()->revision);
        $this->assertSame($before, $task->fresh()->payload['node_readiness']);
        $this->assertSame(1, MachineAcceptanceCheck::query()->where('state', $passed ? 'passed' : 'failed')->count());
        $this->assertNull($instance->fresh()->verification); $this->assertNull($instance->fresh()->verified_until);
        if (!$completed) $run = $this->advance($run);
        $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame(1, $this->verifications); $this->assertFalse($this->task()->evidence['forwarding_verified']);
        if ($completed) $this->code('native_intent_expired', fn () => app(\App\Services\ServerMachine\Cloud\MachineInstanceReadiness::class)
            ->requireReady($instance->fresh(), $this->fixtures[0]['policy']->fresh(), $this->admin->id));
    }

    public static function completedDiagnosticConflicts(): array
    {
        return array_map(fn ($kind) => [$kind], ['candidate', 'task', 'dns_marker', 'dns_ip', 'dns_owner', 'dns_record_id',
            'dns_zone', 'dns_hostname', 'dns_credential', 'dns_credential_revision', 'readiness_seal']);
    }
    #[DataProvider('completedDiagnosticConflicts')]
    public function test_readiness_workflow_completed_diagnostic_cannot_target_a_changed_instance_or_dns(string $kind): void
    {
        $this->nodeReadiness = true; $run = $this->advance($this->ready($this->advance($this->start())));
        $this->assertSame('completed', $run['status']); $task = $this->task();
        $instance = MachineOwnedInstance::query()->where('task_id', $task->id)->firstOrFail();
        if ($kind === 'candidate') $instance->fill(['active_policy_id' => null, 'status' => 'retained'])->save();
        elseif ($kind === 'task') $task->fill(['marker' => 'changed-marker'])->save();
        elseif ($kind === 'readiness_seal') { $payload = $task->payload; $payload['node_readiness']['seal'] = str_repeat('0', 64); $task->payload = $payload; $task->save(); }
        else {
            $field = match ($kind) { 'dns_marker' => 'marker', 'dns_ip' => 'ip', 'dns_record_id' => 'record_id', 'dns_zone' => 'zone',
                'dns_hostname' => 'hostname', 'dns_credential' => 'credential_id', 'dns_credential_revision' => 'credential_revision', default => 'active_instance_id' };
            $value = match ($kind) { 'dns_owner' => null, 'dns_credential', 'dns_credential_revision' => 999, default => 'changed' };
            $this->fixtures[0]['dns']->fresh()->fill([$field => $value])->save();
        }
        try {
            app(\App\Services\ServerMachine\Cloud\MachineInstanceAcceptance::class)->verify($instance->id, 1, $instance->revision, $this->admin->id);
            $this->fail('Changed diagnostic scope was accepted');
        } catch (CloudException) {}
        $this->assertSame(0, $this->verifications); $this->assertSame(0, MachineAcceptanceCheck::query()->count());
        $this->assertSame(1, $this->dnsWrites); $this->assertCount(1, $this->posts);
    }

    public static function readinessConflicts(): array
    {
        return array_map(fn ($kind) => [$kind], ['seal', 'proof_binding', 'installation', 'provider_identity', 'release',
            'resource_owner', 'dns_marker', 'readiness_permission', 'readiness_expired', 'source_recovered']);
    }

    #[DataProvider('readinessConflicts')]
    public function test_readiness_workflow_preserves_identity_recovery_and_dns_guards(string $kind): void
    {
        $this->nodeReadiness = true; $run = $this->ready($this->advance($this->start()));
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $task = $this->task(); $instance = MachineOwnedInstance::query()->where('task_id', $task->id)->firstOrFail();
        if (in_array($kind, ['seal', 'proof_binding', 'readiness_expired'], true)) {
            $payload = $task->payload;
            if ($kind === 'seal') $payload['node_readiness']['seal'] = str_repeat('0', 64);
            elseif ($kind === 'proof_binding') $payload['node_readiness']['binding']['task']['external_id'] = 'foreign';
            else $payload['node_readiness']['expires_at'] = time() - 1;
            $task->payload = $payload; $task->save();
        } elseif ($kind === 'installation') { $task->installation_id = str_repeat('1', 32); $task->save(); }
        elseif ($kind === 'provider_identity') $this->remote[(int) $task->external_id]['created'] = '2020-01-01T00:00:00';
        elseif ($kind === 'release') { $this->release->binary_sha256 = str_repeat('d', 64); $this->release->save(); }
        elseif ($kind === 'resource_owner') \App\Models\MachineCloudResource::query()->whereKey($instance->resource_id)->update(['installation_id' => str_repeat('f', 32)]);
        elseif ($kind === 'dns_marker') $this->records[$this->fixtures[0]['dns']->record_id]['comment'] = 'foreign-owner';
        elseif ($kind === 'readiness_permission') config(['machine_acceptance.allow_readiness' => false]);
        elseif ($kind === 'source_recovered') $this->sourceReport($this->fixtures[0], true);
        $run = $this->advance($run);
        $this->assertNotSame('completed', $run['status'], json_encode($run));
        $this->assertSame($kind === 'source_recovered' ? 'retained' : 'needs_review', $run['members'][0]['phase'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertCount(1, $this->posts); $this->assertSame(0, $this->verifications);
        $this->assertSame($this->fixtures[0]['sourceIp'], $this->records[$this->fixtures[0]['dns']->record_id]['content']);
    }

    public function test_readiness_workflow_does_not_lower_a_historical_protocol_run_when_configuration_changes(): void
    {
        $run = $this->start();
        $this->assertArrayNotHasKey('workflow', Execution::query()->firstOrFail()->payload);
        config(['machine_failover.workflow' => 'agent_readiness_v1', 'machine_acceptance.allow_readiness' => true]);
        $this->mode = 'bad_receipt'; $run = $this->ready($this->advance($run));
        $this->assertSame('needs_review', $run['members'][0]['phase']);
        $this->assertSame('protocol_verification_v1', $run['workflow']);
        $this->assertSame(1, $this->verifications); $this->assertSame(0, $this->dnsWrites);
        $this->assertArrayNotHasKey('node_readiness', $this->task()->payload);
    }

    public function test_readiness_workflow_configuration_changes_do_not_reinterpret_a_new_run(): void
    {
        $this->nodeReadiness = true; $run = $this->start();
        config(['machine_failover.workflow' => 'protocol_verification_v1', 'machine_acceptance.allow_verification' => false]);
        $run = $this->ready($this->advance($run)); $run = $this->advance($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(0, $this->verifications);
    }

    public function test_readiness_workflow_flags_still_cannot_bypass_the_production_execution_gate(): void
    {
        $this->nodeReadiness = true; $run = $this->start();
        app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        $this->expectExceptionMessage('orchestration_disabled');
        try { $this->advance($run); }
        finally { $this->assertCount(0, $this->posts); $this->assertSame(0, $this->dnsWrites); $this->assertSame(0, $this->verifications); }
    }

    public function test_readiness_workflow_start_replay_uses_the_pinned_contract_after_a_configuration_change(): void
    {
        $this->nodeReadiness = true; $run = $this->start(); $stored = Execution::query()->firstOrFail();
        config(['machine_failover.workflow' => 'protocol_verification_v1']);
        $again = app(MachineFailoverNativeBridge::class)->start($stored->service_id, $stored->service_revision,
            Member::query()->where('execution_id', $stored->id)->pluck('plan_id')->all(), $this->release->id, str_repeat('d', 32), $this->admin->id);
        $this->assertSame($run['id'], $again['id']); $this->assertSame('agent_readiness_v1', $again['workflow']);
        $this->assertSame(1, Execution::query()->count()); $this->assertCount(0, $this->posts);
    }

    public function test_readiness_workflow_permission_is_checked_before_creating_or_reserving_a_candidate(): void
    {
        $this->nodeReadiness = true; $run = $this->start(); config(['machine_acceptance.allow_readiness' => false]);
        $run = $this->advance($run);
        $this->assertSame('needs_review', $run['status']); $this->assertSame('acceptance_disabled', $run['members'][0]['reason']);
        $this->assertSame(0, Attempt::query()->count()); $this->assertCount(0, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }

    public function test_readiness_workflow_unknown_create_is_only_reconciled_and_not_created_twice(): void
    {
        $this->nodeReadiness = true; $this->mode = 'unknown_present'; $run = $this->advance($this->start());
        $this->assertSame('reconciling_create', $run['members'][0]['phase']);
        $task = $this->task(); $id = $task->id; $task->fill(['next_check_at' => 0])->save();
        $run = $this->advance($run); $run = $this->ready($run); $run = $this->advance($run);
        $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame($id, $this->task()->id); $this->assertCount(1, $this->posts); $this->assertSame(0, $this->verifications);
    }

    public function test_readiness_workflow_committed_dns_is_acknowledged_without_readmitting_stale_health(): void
    {
        $this->nodeReadiness = true; $run = $this->ready($this->advance($this->start())); $attempt = Attempt::query()->firstOrFail();
        app(MachineOwnedDnsService::class)->execute($attempt->payload['transition_id'], $this->admin->id);
        $this->assertSame('accepted', $this->task()->status); $this->assertSame(1, $this->dnsWrites);
        DB::table('v2_server')->where('id', 1)->update(['server_port' => 9443]);
        $this->duringInstanceRead = fn () => throw new \RuntimeException('No new provider read allowed after committed DNS');
        $run = $this->advance($run);
        $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame(1, $this->dnsWrites); $this->assertSame(0, $this->verifications); $this->assertCount(1, $this->posts);
    }

    public static function readinessDnsScopes(): array
    {
        return [[['A'], 'cloudflare', 1], [['A', 'AAAA'], 'cloudflare', 2], [['A', 'AAAA'], 'aliyun', 6]];
    }

    #[DataProvider('readinessDnsScopes')]
    public function test_readiness_workflow_native_record_sets_keep_address_identity_without_protocol_receipts(array $types, string $provider, int $writes): void
    {
        $this->nodeReadiness = true; $run = $this->startSets($types, $provider);
        config(['machine_acceptance.allow_verification' => false, 'machine_acceptance.verifier_url' => '',
            'machine_acceptance.verifier_key' => '', 'machine_acceptance.verifier_profiles' => []]);
        $run = $this->ready($this->advance($run));
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $proofs = \App\Models\MachineNativeAddressProof::query()->orderBy('family')->get();
        $this->assertSame($types, $proofs->pluck('family')->all());
        foreach ($proofs as $proof) {
            $this->assertSame('ready', $proof->state); $this->assertSame('native_node_readiness_v1', $proof->payload['origin']);
            $this->assertFalse($proof->payload['protocol_verified']); $this->assertNull($proof->receipt_sha256);
            $this->assertArrayNotHasKey('receipt', $proof->payload);
        }
        $run = $this->finishSets($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame($writes, $this->dnsWrites);
        $this->assertSame(0, $this->verifications); $this->assertSame(0, MachineAcceptanceCheck::query()->count()); $this->assertCount(1, $this->posts);
        $this->assertFalse($this->task()->evidence['forwarding_verified']); $this->assertTrue($this->task()->evidence['readiness_verified']);
        $this->assertTrue(app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)->completionCurrent(Attempt::query()->firstOrFail(), $this->task()));
        $this->enable(); $instance = MachineOwnedInstance::query()->where('task_id', $this->task()->id)->firstOrFail();
        $revision = $instance->revision; $proofs = $proofs->map(fn ($proof) => $proof->fresh()->toArray())->all();
        $diagnostic = app(\App\Services\ServerMachine\Cloud\MachineInstanceAcceptance::class)->verify($instance->id, 1, $revision, $this->admin->id);
        $this->assertSame('passed', $diagnostic['protocol_diagnostic']['state']);
        $this->assertSame($revision, $instance->fresh()->revision); $this->assertSame($writes, $this->dnsWrites);
        $this->assertSame($proofs, \App\Models\MachineNativeAddressProof::query()->orderBy('family')->get()->toArray());
        $this->assertTrue(app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)->completionCurrent(Attempt::query()->firstOrFail(), $this->task()));
        $attempt = Attempt::firstOrFail(); $payload=$attempt->payload;
        $member = \App\Models\MachineFailoverMember::findOrFail(Member::firstOrFail()->member_id);
        $admission = app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class);
        $this->assertIsInt($payload['native_completion']['completed_at']);
        $this->assertSame($payload['native_completion']['completed_at'],$admission->acceptedReportSince($member,$instance->fresh(),$this->task()));
        $payload['native_completion']['completed_at']--; $attempt->update(['payload'=>$payload]);
        $this->assertNull($admission->acceptedReportSince($member,$instance->fresh(),$this->task()));
    }

    public static function readinessPublicationConflicts(): array
    {
        return array_map(fn ($kind) => [$kind], ['expired', 'seal', 'origin', 'proof_links', 'source', 'task_ip', 'task_identity',
            'resource', 'authority', 'session', 'configuration', 'release', 'dns_binding', 'publication', 'initial_inventory',
            'dns_permission', 'readiness_permission', 'candidate_retained', 'candidate_accepted', 'resource_stopped', 'manual_hold', 'dns_hold']);
    }

    #[DataProvider('readinessPublicationConflicts')]
    public function test_readiness_workflow_native_publication_conflicts_still_cannot_write_dns(string $kind): void
    {
        $this->nodeReadiness = true;
        $this->test_native_context_or_publication_changes_after_proof_cannot_write_dns($kind);
    }

    private function ready(array $run, int $member = 0): array
    {
        $task = $this->task($member); $this->assertSame('waiting_initialization', $task->status);
        $this->assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh()->fill(['dispatched_at' => time() - 6, 'next_check_at' => 0])->save();
        $this->boundReports($this->fixtures[$member], $task, $task->public_ips[0], true, time());
        return $this->advance($run);
    }

    private function callbackSecret(Task $task): string
    {
        $provider = $task->payload['plan']['provider'] ?? 'linode'; $request = $task->payload['request'];
        $data = Yaml::parse($provider === 'digitalocean' ? $request['user_data'] : base64_decode($provider === 'vultr' ? $request['user_data'] : $request['metadata']['user_data']));
        preg_match('/Bearer ([a-f0-9]{64})/', $data['write_files'][2]['content'], $match);
        return $match[1];
    }

    private function fake(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($this->dualStack) $this->assertSame(0, DB::transactionLevel(), 'Native provider/verifier I/O must not hold SQL locks');
            $url = $request->url();
            if (str_starts_with($url, 'https://api.digitalocean.com/') || str_starts_with($url, 'https://api.vultr.com/')) return $this->jsonProvider($request);
            if (str_starts_with($url, 'https://api.linode.com/')) {
                if ($request->method() === 'POST') {
                    $token = $request->header('Authorization')[0]; $this->posts[] = [$token, $request['label']];
                    if ($this->duringPost) ($this->duringPost)();
                    if ($this->mode === 'reject_all' || in_array($this->mode,['reject','reject_check_rate','reject_check_partial','reject_check_denied'],true) && count($this->posts) === 1) return Http::response(['errors' => [['reason' => 'fixture denial']]], 401);
                    if ($this->mode === 'billing' && count($this->posts) === 1) return Http::response(['errors' => [['reason' => 'fixture billing']]], 402);
                    if ($this->mode === 'quota' && count($this->posts) === 1) return Http::response(['errors' => [['reason' => 'quota exceeded']]], 422);
                    if ($this->mode === 'rate') return Http::response(['errors' => [['reason' => 'fixture rate']]], 429, ['Retry-After' => '120']);
                    $row = ['id' => 1000 + count($this->posts), 'label' => $request['label'], 'tags' => $request['tags'], 'region' => $request['region'],
                        'type' => $request['type'], 'image' => $request['image'], 'created' => gmdate('Y-m-d\TH:i:s'), 'status' => 'running',
                        'ipv4' => [count($this->posts) === 1 ? '8.8.4.4' : '9.9.9.11'], 'ipv6' => $this->dualStack ? '2600:3c00::' . (100 + count($this->posts)) : ''];
                    $row['backups'] = ['enabled' => false];
                    if ($this->mode !== 'unknown_absent') $this->remote[$row['id']] = $row;
                    if ($this->mode === 'reject_but_found') return Http::response([],403);
                    if (str_starts_with($this->mode, 'unknown')) return Http::response([], 503);
                    return Http::response($row);
                }
                if (str_ends_with($url, '/v4/account')) return Http::response(['euuid' => $this->mode === 'changed_account' ? 'different-fixture-account' : 'fixture-account-' . substr(hash('sha256', $request->header('Authorization')[0]), 0, 16)]);
                if (str_ends_with($url, '/profile/grants')) return $this->mode === 'restricted_account' ? Http::response(['linode' => []]) : Http::response('', 204);
                $catalogPath = parse_url($url, PHP_URL_PATH);
                $catalog = [
                    '/v4/regions/availability' => [],
                    '/v4/regions' => [['id' => 'sg-sin-2', 'status' => 'ok', 'site_type' => 'core', 'capabilities' => ['Linodes', 'Metadata']]],
                    '/v4/linode/types' => [
                        ['id' => 'g6-standard-4', 'class' => 'standard', 'disk' => 163840, 'memory' => 8192, 'vcpus' => 4],
                        ['id' => 'g6-standard-2', 'class' => 'standard', 'disk' => 81920, 'memory' => 4096, 'vcpus' => 2],
                    ],
                    '/v4/images' => [['id' => 'linode/debian12', 'is_public' => true, 'deprecated' => false, 'status' => 'available', 'capabilities' => ['cloud-init']]],
                ];
                if (isset($catalog[$catalogPath])) {
                    if ($this->mode === 'catalog_unavailable') return Http::response(['errors' => [['reason' => 'private-provider-details']]], 503);
                    return Http::response(['page' => 1, 'pages' => 1, 'results' => count($catalog[$catalogPath]), 'data' => $catalog[$catalogPath]]);
                }
                if (str_contains($url, '/volumes?')) return Http::response(['page' => 1, 'pages' => 1, 'results' => 0, 'data' => []]);
                if (str_contains($url, '/regions/')) return Http::response(['id' => 'sg-sin-2', 'status' => 'ok', 'capabilities' => ['Metadata']]);
                if (str_contains($url, '/images/')) return Http::response(['id' => 'linode/debian12', 'status' => 'available', 'deprecated' => false, 'capabilities' => ['cloud-init']]);
                if (str_contains($url, '/linode/types/')) return Http::response(['id' => basename(parse_url($url, PHP_URL_PATH)), 'class' => 'standard', 'price' => ['monthly' => 48], 'region_prices' => []]);
                if (str_contains($url, '/account/settings')) {
                    if ($this->duringPreflight) ($this->duringPreflight)();
                    if ($this->mode==='preflight_once') { $this->mode=''; return Http::response([],403); }
                    return Http::response(['backups_enabled' => false]);
                }
                if (preg_match('~/linode/instances/(\d+)$~', $url, $m)) {
                    if ($request->method() === 'DELETE') {
                        $this->candidateDeletes++;
                        unset($this->remote[(int) $m[1]]);
                        if ($this->mode === 'delete_response_lost')
                            throw new \Illuminate\Http\Client\ConnectionException('synthetic DELETE acknowledgement lost');
                        return Http::response('', 204);
                    }
                    if ($this->duringInstanceRead && ($response = ($this->duringInstanceRead)()) !== null) return $response;
                    if (!isset($this->remote[(int) $m[1]])) return Http::response(['errors' => [['reason' => 'Not found']]], 404);
                    return Http::response($this->remote[(int) $m[1]]);
                }
                if (str_contains($url, '/linode/instances?')) {
                    $filter = json_decode($request->header('X-Filter')[0] ?? '{}', true);
                    if (isset($filter['label']) && $this->posts) {
                        if ($this->mode === 'reject_check_partial') return Http::response(['data'=>[],'pages'=>1,'page'=>1,'results'=>1]);
                        if ($this->mode === 'reject_check_rate') return Http::response([],429,['Retry-After'=>'140']);
                        if ($this->mode === 'reject_check_denied') return Http::response([],403);
                    }
                    $rows = array_values(array_filter($this->remote, fn ($row) => !isset($filter['label']) || $filter['label'] === $row['label']));
                    return Http::response(['data' => $rows, 'pages' => 1, 'page' => 1, 'results' => count($rows)]);
                }
            }
            if ($url === 'https://verifier.example.test/v1/verify') {
                $this->verifications++; $challenge = json_decode($request->body(), true);
                $this->challenges[] = $challenge;
                $echo = ['sent' => 3, 'received' => 3, 'missing' => 0, 'duplicates' => 0, 'bytes' => 96, 'sha256' => $challenge['echo_sha256']];
                $reply = ['schema' => $challenge['schema'], 'challenge_id' => $challenge['challenge_id'], 'request_sha256' => hash('sha256', $request->body()),
                    'finished_at' => time(), 'cleanup_complete' => true, 'results' => array_map(fn ($node) => ['node_id' => $node['id'],
                        'endpoint_authenticated' => true, 'tcp' => $echo, 'udp' => $echo], $challenge['nodes'])];
                if ($this->mode === 'bad_receipt') $reply['challenge_id'] = str_repeat('0', 32);
                if ($challenge['schema'] === 2) {
                    foreach (['address_family', 'target_ip', 'task_id', 'installation_id', 'attempt_id', 'native_context_sha256',
                        'source_installation_id', 'session', 'binary_sha256', 'configuration_fingerprint'] as $field) $reply[$field] = $challenge[$field];
                    if ($this->addressFailure === 'legacy') $reply['schema'] = 1;
                    elseif ($this->addressFailure === 'udp_missing') $reply['results'][0]['udp']['received'] = 2;
                    elseif ($this->addressFailure === 'cleanup') $reply['cleanup_complete'] = false;
                    elseif ($this->addressFailure !== '') $reply[$this->addressFailure] = 'foreign-receipt';
                }
                if ($this->duringVerification) ($this->duringVerification)($challenge);
                $raw = json_encode($reply);
                return Http::response($raw, 200, ['X-Keli-Signature' => hash_hmac('sha256', "response\n" . $raw, config('machine_acceptance.verifier_key'))]);
            }
            if ($url === 'https://alidns.aliyuncs.com/') {
                $this->assertSame(0, DB::transactionLevel(), 'Provider I/O must not hold database locks');
                if ($request['Action'] === 'DescribeSubDomainRecords') {
                    if ($this->duringDnsRead) ($this->duringDnsRead)();
                    $rows = array_values(array_filter($this->records, fn ($r) => isset($r['DomainName']) && $r['RR'] . '.' . $r['DomainName'] === $request['SubDomain']));
                    return Http::response(['RequestId' => 'fixture-read', 'PageNumber' => 1, 'PageSize' => 50,
                        'TotalCount' => count($rows), 'DomainRecords' => ['Record' => $rows]]);
                }
                if ($this->mode === 'entry_domain' && $request['Action'] === 'DescribeDomains')
                    return Http::response(['TotalCount'=>1,'Domains'=>['Domain'=>[['DomainName'=>'other.test']]]]);
                if ($this->mode === 'entry_domain' && $request['Action'] === 'DescribeDomainInfo')
                    return Http::response(['DomainName'=>'other.test','MinTtl'=>1]);
                if (in_array($this->mode,['entry_domain','entry_lost_ack'],true) && $request['Action'] === 'AddDomainRecord') {
                    $id = (string)(81000 + ++$this->dnsWrites);
                    $this->records[$id] = ['RecordId'=>$id,'DomainName'=>$request['DomainName'],'RR'=>$request['RR'],'Type'=>$request['Type'],
                        'Value'=>$request['Value'],'TTL'=>(int)$request['TTL'],'Line'=>$request['Line'],'Status'=>'ENABLE','Locked'=>false,'Remark'=>''];
                    return Http::response(['RequestId'=>'fixture-create'] + ($this->mode==='entry_lost_ack' ? [] : ['RecordId'=>$id]));
                }
                if ($this->mode === 'entry_domain' && $request['Action'] === 'DeleteDomainRecord') {
                    unset($this->records[$request['RecordId']]); $this->dnsWrites++;
                    return Http::response(['RequestId'=>'fixture-delete']);
                }
                $this->assertSame('UpdateDomainRecord', $request['Action']); $this->dnsWrites++;
                $id = $request['RecordId']; foreach (['RR', 'Type', 'Value', 'TTL', 'Line'] as $field) $this->records[$id][$field] = $request[$field];
                if ($this->duringDnsWrite) ($this->duringDnsWrite)();
                return Http::response(['RequestId' => 'fixture-write', 'RecordId' => $id]);
            }
            if (str_starts_with($url, 'https://api.cloudflare.com/')) {
                if ($request->method() === 'GET') {
                    if ($this->duringDnsRead) ($this->duringDnsRead)();
                    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
                    $hostname = $query['name_exact'] ?? $query['name'] ?? null;
                    $rows = array_values(array_filter($this->records, fn ($row) => $hostname === null || $row['name'] === $hostname));
                    return Http::response(['success' => true, 'result' => $rows,
                        'result_info' => ['total_pages' => 1, 'total_count' => count($rows), 'page' => 1, 'per_page' => 50]]);
                }
                if ($this->mode==='entry_domain' && $request->method()==='POST') {
                    $id=md5('fixture-entry-domain-'.++$this->dnsWrites);
                    $this->records[$id]=['id'=>$id,'locked'=>false]+$request->data();
                    return Http::response(['success'=>true,'result'=>$this->records[$id]]);
                }
                if ($this->mode==='entry_domain' && $request->method()==='DELETE') {
                    $id=basename(parse_url($url, PHP_URL_PATH)); unset($this->records[$id]); $this->dnsWrites++;
                    return Http::response(['success'=>true,'result'=>['id'=>$id]]);
                }
                $this->assertSame('PATCH', $request->method()); $this->dnsWrites++;
                $id = basename(parse_url($url, PHP_URL_PATH)); $this->records[$id] = array_replace($this->records[$id], $request->data());
                if ($this->duringDnsWrite) ($this->duringDnsWrite)();
                if ($this->mode === 'dns_unknown') throw new ConnectionException('synthetic outcome unknown');
                return Http::response(['success' => true, 'result' => $this->records[$id]]);
            }
            throw new \RuntimeException('Unmocked fixture transport');
        });
    }

    private array $jsonDestructions = [];

    private function jsonProvider($request)
    {
        $provider = str_contains($request->url(), 'api.digitalocean.com') ? 'digitalocean' : 'vultr';
        $path = substr(parse_url($request->url(), PHP_URL_PATH), 3);
        if ($request->method() === 'DELETE') {
            $prefix = $provider === 'digitalocean' ? '/droplets/' : '/instances/';
            self::assertStringStartsWith($prefix, $path);
            $id = substr($path, strlen($prefix));
            self::assertArrayHasKey($id, $this->remote);
            unset($this->remote[$id]);
            $this->candidateDeletes++;
            $this->jsonDestructions[$id] = gmdate('Y-m-d\TH:i:s\Z');
            if ($this->mode === 'delete_response_lost') throw new \Illuminate\Http\Client\ConnectionException('fixture');
            return Http::response('', 204);
        }
        if ($path === '/logs' || str_starts_with($path, '/actions')) {
            self::assertSame('GET', $request->method());
            $rows = [];
            foreach ($this->jsonDestructions as $id => $at) {
                if ($provider === 'digitalocean') {
                    $action = ['id' => 100 + (int) $id, 'resource_id' => (int) $id, 'resource_type' => 'droplet',
                        'type' => 'destroy', 'status' => 'completed', 'completed_at' => $at];
                    if ($path === '/actions/' . $action['id']) return Http::response(['action' => $action]);
                    $rows[] = $action;
                } elseif ($request['resource_id'] === $id) {
                    $rows[] = ['resource_id' => $id, 'timestamp' => $at, 'metadata' => ['method' => 'DELETE',
                        'http_status_code' => 204, 'request_path' => '/v2/instances/' . $id]];
                }
            }
            return Http::response([$provider === 'digitalocean' ? 'actions' : 'logs' => $rows]);
        }
        if ($path === '/account') return Http::response(['account' => $provider === 'digitalocean'
            ? ['status' => 'active', 'droplet_limit' => 100, 'uuid' => 'fixture-account-' . substr(hash('sha256', $request->header('Authorization')[0]), 0, 16)] : ['balance' => 20]]);
        if ($request->method() === 'POST') {
            $this->assertSame($provider === 'digitalocean' ? '/droplets' : '/instances', $path);
            $label = $request[$provider === 'digitalocean' ? 'name' : 'label'];
            $this->posts[] = [$request->header('Authorization')[0], $label];
            if ($this->mode === 'reject_all' || $this->mode === 'reject' && count($this->posts) === 1) return Http::response([], 401);
            if ($this->mode === 'billing' && count($this->posts) === 1) return Http::response([], 402);
            if ($this->mode === 'quota' && count($this->posts) === 1) return Http::response([$provider === 'digitalocean' ? 'message' : 'error' => 'Instance limit reached'], 422);
            if ($this->mode === 'rate') return Http::response([], 429, ['Retry-After' => '120']);
            $n = count($this->posts);
            $row = ['tags' => $request['tags'], 'features' => ['ipv6']] + ($provider === 'digitalocean'
                ? ['id' => 2000 + $n, 'name' => $label, 'region' => ['slug' => $request['region']], 'size_slug' => $request['size'],
                    'image' => ['slug' => $request['image']], 'created_at' => gmdate('Y-m-d\TH:i:s\Z'), 'status' => 'active', 'locked' => false,
                    'volume_ids' => [], 'networks' => ['v4' => [['ip_address' => '8.8.4.4', 'type' => 'public']]]]
                : ['id' => sprintf('20000000-0000-4000-8000-%012d', $n), 'label' => $label, 'region' => $request['region'], 'plan' => $request['plan'],
                    'os_id' => $request['os_id'], 'date_created' => gmdate('Y-m-d H:i:s'), 'status' => 'active', 'server_status' => 'ok',
                    'power_status' => 'running', 'main_ip' => '8.8.4.4', 'default_password' => 'never-export-this']);
            if ($this->dualStack) {
                if ($provider === 'digitalocean') $row['networks']['v6'] = [['ip_address' => '2600:3c00::100', 'type' => 'public']];
                else $row['v6_main_ip'] = '2600:3c00::100';
            }
            if ($this->mode !== 'unknown_absent') $this->remote[$row['id']] = $row;
            if (str_starts_with($this->mode, 'unknown')) return Http::response([], 503);
            return Http::response([$provider === 'digitalocean' ? 'droplet' : 'instance' => $row], 202);
        }
        $this->assertSame('GET', $request->method());
        $key = ltrim($path, '/');
        $catalog = $provider === 'digitalocean' ? [
            'regions' => [['slug' => 'sgp1', 'name' => 'Singapore', 'available' => true]],
            'sizes' => [['slug' => 's-1vcpu-1gb', 'available' => true, 'regions' => ['sgp1'], 'vcpus' => 1, 'memory' => 1024, 'disk' => 25, 'price_monthly' => 6]],
            'images' => [['slug' => 'debian-12-x64', 'name' => 'Debian', 'public' => true, 'type' => 'base', 'status' => 'available', 'regions' => ['sgp1'], 'min_disk_size' => 4]],
        ] : ['regions' => [['id' => 'sgp', 'city' => 'Singapore']],
            'plans' => [['id' => 'vc2-1c-1gb', 'type' => 'vc2', 'locations' => ['sgp'], 'vcpu_count' => 1, 'ram' => 1024, 'disk' => 25, 'monthly_cost' => 5]],
            'os' => [['id' => 2136, 'name' => 'Debian', 'arch' => 'x64', 'family' => 'debian']]];
        if (isset($catalog[$key])) return Http::response([$key => $catalog[$key], 'meta' => ['total' => count($catalog[$key])]]);
        if (str_ends_with($path, '/availability')) return Http::response(['available_plans' => ['vc2-1c-1gb']]);
        if (preg_match('~^/(?:droplets|instances)/([^/]+)$~', $path, $m)) {
            if ($this->duringInstanceRead && ($response = ($this->duringInstanceRead)()) !== null) return $response;
            if (!isset($this->remote[$m[1]])) return Http::response([], 404);
            return Http::response([$provider === 'digitalocean' ? 'droplet' : 'instance' => $this->remote[$m[1]]]);
        }
        if (in_array($path, ['/droplets', '/instances'], true)) {
            $rows = array_values(array_filter($this->remote, fn ($row) => $provider === 'digitalocean' ? isset($row['size_slug']) : isset($row['os_id'])));
            return Http::response([$provider === 'digitalocean' ? 'droplets' : 'instances' => $rows, 'meta' => ['total' => count($rows)]]);
        }
        throw new \RuntimeException('Unmocked JSON provider transport');
    }

    public static function jsonProviders(): array { return [['digitalocean'], ['vultr']]; }

    private function startSets(array $types = ['A', 'AAAA'], string $dnsProvider = 'cloudflare', int $setCount = 1, bool $legacyDns = true,
        bool $handover = false, ?\Closure $usdo1 = null, bool $operator = false, ?\Closure $operatorRetry = null, bool $prepareOnly = false, int $operatorAttempts = 1): array
    {
        foreach (['2026_11_09_180000_create_machine_failover_dns_sets.php', '2026_11_09_200000_create_machine_dns_set_runtime.php',
            '2026_11_10_010000_create_machine_native_address_proofs.php'] as $file) (require base_path('database/migrations/' . $file))->up();
        config(['app.key' => str_repeat('n', 32)]); $this->dualStack = in_array('AAAA', $types, true); $this->enable();
        foreach ($this->fixtures as $i => $f) {
            if (!$legacyDns) {
                $f['policy']->fill(['dns_credential_id' => null, 'dns_credential_revision' => null, 'dns_hostname' => '', 'dns_scope' => null])->save();
                MachineOwnedDns::query()->where('policy_id', $f['policy']->id)->delete();
            }
            $task = $f['source']; $ips = [$f['sourceIp']]; if ($this->dualStack) $ips[] = '2600:3c00::' . ($i + 1);
            $sourceId = $f['accounts'][0]->provider === 'vultr' ? sprintf('40000000-0000-4000-8000-%012d', 900 + $i) : (string) (900 + $i);
            $task->fill(['external_id' => $sourceId, 'provider_created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400), 'public_ips' => $ips])->save();
            $resource = \App\Models\MachineCloudResource::query()->create(['account_id' => $task->account_id, 'provider' => $f['accounts'][0]->provider,
                'external_id' => $task->external_id, 'provider_created_at' => $task->provider_created_at, 'public_ips' => $ips, 'status' => 'running',
                'label' => $task->marker, 'region' => $f['policy']->region, 'size' => $f['policy']->size,
                'machine_id' => $task->machine_id, 'installation_id' => $task->installation_id, 'machine_authority' => $task->machine_authority, 'observed_at' => time()]);
            MachineOwnedInstance::query()->where('task_id', $task->id)->update(['resource_id' => $resource->id]);
        }
        $service = app(MachineFailoverServiceRegistry::class)->save(['name' => 'Native sets fixture', 'max_parallel' => count($this->fixtures),
            'attempt_limit' => $usdo1 ? 1 : ($operator ? $operatorAttempts : ($operatorRetry ? 2 : 4)), 'monthly_cap_usd' => 400, 'members' => array_map(fn ($f) => ['policy_id' => $f['policy']->id,
                'policy_revision' => $f['policy']->revision, 'name' => $f['machine']->name, 'priority' => $f['machine']->id, 'enabled' => true]
                + ($usdo1 ? ['attempt_limit' => 1] : []), $this->fixtures)], $this->admin->id);
        $credential = $dnsProvider === 'cloudflare' ? MachineDnsCredential::query()->first() : MachineDnsCredential::query()->create([
            'name' => 'Aliyun fixture', 'provider' => 'aliyun', 'revision' => 1, 'credentials' => ['access_key_id' => 'synthetic', 'access_key_secret' => 'synthetic']]);
        $input = ['service_id' => $service['id'], 'service_revision' => 1,
            'credential_id' => $credential->id, 'credential_revision' => 1, 'zone' => $dnsProvider === 'cloudflare' ? str_repeat('c', 32) : 'example.test',
            'zone_name' => 'example.test', 'hostname' => 'native-sets.example.test', 'ttl' => $dnsProvider === 'cloudflare' ? 60 : 600,
            'members' => array_map(fn ($m) => ['member_id' => $m['id'], 'types' => $types, 'lines' => $operator || $operatorRetry || $dnsProvider === 'cloudflare'
                ? ['default'] : ['default', 'telecom', 'unicom']], $service['members'])];
        if ($usdo1) {
            $input['zone'] = $input['zone_name'] = \Keli\Acceptance\Usdo1ExistingA::ZONE;
            foreach ($input['members'] as &$member) $member['lines'] = ['default'];
            unset($member);
        }
        for ($i = 0; $i < $setCount; $i++) {
            $input['service_revision'] = 1 + $i;
            $input['hostname'] = $usdo1 ? \Keli\Acceptance\Usdo1ExistingA::NAME : 'native-sets' . ($i ? '-' . $i : '') . '.example.test';
            $view = app(\App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry::class)->save($input, $this->admin->id);
        }
        foreach ($view['sets'] as $set) foreach (\App\Models\MachineFailoverDnsSlot::query()->where('set_id', $set['id'])->get() as $slot) {
            $index = array_search($slot['member_id'], array_column($service['members'], 'id'), true);
            $ip = $slot['type'] === 'A' ? $this->fixtures[$index]['sourceIp'] : '2600:3c00::' . ($index + 1);
            $id = $dnsProvider === 'cloudflare' ? hash('md5', (string) $slot['id']) : (string) (5000 + $slot['id']);
            $this->records[$id] = $dnsProvider === 'cloudflare' ? ['id' => $id, 'type' => $slot['type'], 'content' => $ip, 'name' => $set['hostname'],
                'ttl' => 60, 'proxied' => false, 'locked' => false, 'comment' => $slot['marker']] : ['RecordId' => $id, 'Type' => $slot['type'], 'Value' => $ip,
                    'RR' => substr($set['hostname'], 0, -strlen('.' . $input['zone_name'])), 'DomainName' => $input['zone_name'], 'Line' => $slot['line'], 'TTL' => 600, 'Remark' => $slot['marker'], 'Status' => 'ENABLE', 'Locked' => false];
        }
        if ($usdo1) return $usdo1($service, $view);
        if ($operator || $prepareOnly) return ['revision' => $view['service_revision']] + $service;
        if ($operatorRetry) return $operatorRetry($service, $view);
        return app(MachineFailoverNativeBridge::class)->start($service['id'], $view['service_revision'], array_map(fn ($f) => MachineFailoverPlan::query()
            ->where('policy_id', $f['policy']->id)->latest('id')->value('id'), $this->fixtures), $this->release->id, str_repeat('d', 32), $this->admin->id,
            handoverGrantId: $handover ? $this->issueHandover($service['id'], $view['service_revision']) : null);
    }
    private function finishSets(array $run): array
    {
        for ($i = 0; $i < 45 && $run['status'] === 'running'; $i++) $run = $this->advance($run);
        return $run;
    }
    public function test_native_record_set_pins_independent_signed_address_family_evidence(): void
    {
        $run = $this->ready($this->advance($this->startSets()));
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $this->assertSame([1, 2, 2], array_column($this->challenges, 'schema'));
        $this->assertSame(['A', 'AAAA'], array_column(array_slice($this->challenges, 1), 'address_family'));
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(2, \App\Models\MachineNativeAddressProof::count());
        $run = $this->finishSets($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame(2, $this->dnsWrites); $this->assertSame('accepted', $this->task()->status);
        $this->assertTrue(app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)->completionCurrent(Attempt::query()->first(), $this->task()));
        $completion = new \ReflectionMethod(MachineReplacementService::class, 'completed');
        $row = (new \App\Models\MachineReplacementTask())->forceFill(['policy_id' => $this->fixtures[0]['policy']->id, 'policy_revision' => 1]);
        $this->assertTrue($completion->invoke(app(MachineReplacementService::class), $row, $this->task()));
        $row->policy_id = 999; $this->assertFalse($completion->invoke(app(MachineReplacementService::class), $row, $this->task()));
        $this->assertSame($run, $this->advance($run)); $this->assertCount(1, $this->posts);
    }
    public function test_native_a_only_record_set_does_not_require_ipv6_or_accept_legacy_receipts(): void
    {
        $run = $this->ready($this->advance($this->startSets(['A'])));
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $this->assertSame(['A'], array_column(array_slice($this->challenges, 1), 'address_family'));
        $run = $this->finishSets($run); $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(1, $this->dnsWrites);
    }
    public function test_native_aliyun_three_lines_publish_only_after_both_family_proofs(): void
    {
        $run = $this->ready($this->advance($this->startSets(['A', 'AAAA'], 'aliyun')));
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $run = $this->finishSets($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame(6, $this->dnsWrites); $this->assertCount(1, $this->posts); $this->assertSame(3, $this->verifications);
    }
    public function test_service_aliyun_scope_needs_no_dummy_cloudflare_or_legacy_owned_dns(): void
    {
        $run = $this->startSets(['A', 'AAAA'], 'aliyun', 1, false); $parent = Execution::query()->first();
        $this->assertSame(0, MachineOwnedDns::count());
        $raw = app(MachineFailoverPolicyService::class)->localChecks($this->fixtures[0]['policy']);
        $this->assertContains('dns_not_configured', array_column($raw, 'code'));
        $unregistered = $parent->payload['snapshot']; $unregistered['dns_sets'][0]['credential_revision']++;
        $this->code('native_context_changed', fn () => app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)->policyChecks($this->fixtures[0]['policy'], $raw, $unregistered));
        $view = app(\App\Services\ServerMachine\Cloud\MachineFailoverShadow::class)->report($parent->service_id, $parent->service_revision, $this->admin->id);
        $this->assertSame('would_replace', $view['members'][0]['decision'], json_encode($view));
        $run = $this->ready($this->advance($run)); $run = $this->finishSets($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(6, $this->dnsWrites);
        $this->assertSame(0, MachineOwnedDns::count()); $this->assertCount(1, $this->posts);
    }
    #[DataProvider('jsonProviders')]
    public function test_native_json_provider_record_set_uses_the_same_identity_and_dual_stack_admission(string $provider): void
    {
        $this->fixtures = [$this->fixture(2, $provider)];
        $run = $this->ready($this->advance($this->startSets())); $run = $this->finishSets($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(2, $this->dnsWrites);
        $this->assertSame(['A', 'AAAA'], array_column(array_slice($this->challenges, 1), 'address_family'));
        $this->assertSame($provider, \App\Models\MachineCloudResource::query()->where('external_id', $this->task()->external_id)->value('provider'));
    }
    public function test_native_two_members_share_one_set_without_overwriting_the_other_member(): void
    {
        $this->fixtures[] = $this->fixture(2);
        $run = $this->advance($this->startSets()); $run = $this->ready($run); $run = $this->ready($run, 1);
        $run = $this->finishSets($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame(4, $this->dnsWrites); $this->assertSame(4, \App\Models\MachineNativeAddressProof::count());
        $this->assertCount(2, $this->posts);
        foreach (Attempt::query()->get() as $attempt) $this->assertTrue(app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)
            ->completionCurrent($attempt, Task::query()->findOrFail($attempt->task_id)));
    }

    public function test_one_shared_panel_member_replaces_only_its_instances_and_aliyun_records(): void
    {
        (require base_path('database/migrations/2026_12_03_230000_scope_failover_members_to_independent_policies.php'))->up();
        $this->fixtures[] = $this->fixture(2);
        $service = $this->startSets(['A', 'AAAA'], 'aliyun', legacyDns: false, prepareOnly: true);
        $a = $this->fixtures[0]; $b = &$this->fixtures[1];
        $b['machine'] = $a['machine'];
        $shared = ['machine_id' => $a['machine']->id, 'machine_authority' => $a['policy']->machine_authority];
        $b['policy']->fill($shared)->save();
        $payload = $b['source']->payload;
        $payload['plan']['machine_id'] = $a['machine']->id;
        $b['source']->fill($shared + ['payload' => $payload, 'plan_hash' => hash('sha256', json_encode($payload['plan']))])->save();
        \App\Models\MachineCloudResource::query()->where('external_id', $b['source']->external_id)->update($shared);
        DB::table('v2_machine_failover_member')->where('policy_id', $b['policy']->id)->update(['machine_id' => $a['machine']->id]);
        $this->sourceReport($b, true);
        $original = array_filter($this->records, fn ($r) => isset($r['RecordId']) && in_array($r['Value'], [$b['sourceIp'], '2600:3c00::2'], true));
        $this->assertCount(6, $original);
        $plan = MachineFailoverPlan::query()->where('policy_id', $a['policy']->id)->latest('id')->firstOrFail();
        $run = app(MachineFailoverNativeBridge::class)->start($service['id'], $service['revision'], [$plan->id], $this->release->id,
            str_repeat('5', 32), $this->admin->id);
        $run = $this->finishSets($this->ready($this->advance($run)));
        $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertCount(1, $this->posts);
        $this->assertSame(6, $this->dnsWrites);
        $this->assertSame($original, array_intersect_key($this->records, $original));
        $this->assertSame($b['source']->id, MachineOwnedInstance::query()->where('active_policy_id', $b['policy']->id)->sole()->task_id);
    }
    public static function changedContexts(): array
    {
        return array_map(fn ($kind) => [$kind], ['expired', 'seal', 'origin', 'proof_links', 'source', 'task_ip', 'task_identity', 'resource',
            'authority', 'session', 'configuration', 'release', 'dns_binding', 'publication', 'initial_inventory', 'dns_permission', 'verification_permission',
            'candidate_retained', 'candidate_accepted', 'resource_stopped', 'manual_hold', 'dns_hold']);
    }
    #[DataProvider('changedContexts')]
    public function test_native_context_or_publication_changes_after_proof_cannot_write_dns(string $kind): void
    {
        $run = $this->ready($this->advance($this->startSets())); $task = $this->task();
        $proof = \App\Models\MachineNativeAddressProof::query()->first(); $attempt = Attempt::query()->first();
        $dns = \App\Models\MachineFailoverDnsRun::query()->first();
        if ($kind === 'expired') $proof->fill(['valid_until' => time() - 1])->save();
        elseif ($kind === 'seal') $proof->fill(['seal' => str_repeat('0', 64)])->save();
        elseif ($kind === 'origin') { $p = $proof->payload; $p['origin'] = 'synthetic'; $proof->payload = $p; $proof->save(); }
        elseif ($kind === 'proof_links') { $p = $attempt->payload; $p['address_proofs'] = array_reverse($p['address_proofs'], true); $attempt->payload = $p; $attempt->save(); }
        elseif ($kind === 'source') MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->increment('revision');
        elseif ($kind === 'task_ip') $task->fill(['public_ips' => ['8.8.4.4', '2600:3c00::999']])->save();
        elseif ($kind === 'task_identity') $task->fill(['provider_created_at' => '2000-01-01T00:00:00Z'])->save();
        elseif ($kind === 'resource') \App\Models\MachineCloudResource::query()->where('external_id', $task->external_id)->update(['provider_created_at' => '2000-01-01T00:00:00Z']);
        elseif ($kind === 'authority') $this->fixtures[0]['machine']->fill(['token' => 'changed-synthetic-authority'])->save();
        elseif ($kind === 'session') {
            app(MachineAddressInventory::class)->record($this->fixtures[0]['machine'], $task->installation_id,
                ['public_ipv4' => $task->public_ips[0], 'public_ipv6' => $task->public_ips[1]], time() + 1,
                ['version' => $this->release->version, 'binary_sha256' => $this->release->binary_sha256,
                    'observation_session' => str_repeat('f', 32), 'configured_nodes' => [['id' => 1, 'protocol' => 'hysteria2', 'port' => 8443]]]);
        } elseif ($kind === 'configuration') DB::table('v2_server')->where('id', 1)->update(['server_port' => 9443]);
        elseif ($kind === 'release') $this->release->fill(['binary_sha256' => str_repeat('c', 64)])->save();
        elseif ($kind === 'dns_permission') config(['machine_acceptance.allow_dns' => false]);
        elseif ($kind === 'verification_permission') config(['machine_acceptance.allow_verification' => false]);
        elseif ($kind === 'readiness_permission') config(['machine_acceptance.allow_readiness' => false]);
        elseif ($kind === 'candidate_retained') MachineOwnedInstance::query()->where('task_id', $task->id)->update(['status' => 'retained']);
        elseif ($kind === 'candidate_accepted') $task->fill(['status' => 'accepted'])->save();
        elseif ($kind === 'resource_stopped') \App\Models\MachineCloudResource::query()->where('external_id', $task->external_id)->update(['status' => 'offline']);
        elseif (in_array($kind, ['manual_hold', 'dns_hold'], true)) \App\Models\MachineCloudResource::query()->where('external_id', $task->external_id)->update([$kind => false]);
        else {
            $p = $dns->payload;
            if ($kind === 'dns_binding') $p['native_binding']['attempt_id'] = (string) Str::uuid();
            elseif ($kind === 'publication') $p['plan']['actions'][0]['after']['content'] = '1.0.0.1';
            else $p['initial'] = [];
            $dns->payload = $p; $dns->save();
        }
        $run = $this->finishSets($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertCount(1, $this->posts); $this->assertSame($this->nodeReadiness ? 0 : 3, $this->verifications);
    }
    public function test_ipv6_must_be_fresh_and_reported_by_the_candidate_installation(): void
    {
        $run = $this->advance($this->startSets());
        $this->duringVerification = function ($challenge) {
            if ($challenge['schema'] !== 1) return;
            $task = $this->task(); $this->dualStack = false;
            $this->boundReports($this->fixtures[0], $task, $task->public_ips[0], true, time());
        };
        $run = $this->ready($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(0, \App\Models\MachineNativeAddressProof::count());
    }
    public function test_context_change_while_ipv6_measurement_is_running_rejects_the_late_receipt(): void
    {
        $run = $this->advance($this->startSets());
        $this->duringVerification = function ($challenge) {
            if (($challenge['address_family'] ?? null) === 'AAAA') MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->increment('revision');
        };
        $run = $this->ready($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(['passed', 'failed'], \App\Models\MachineNativeAddressProof::query()->orderBy('family')->pluck('state')->all());
    }
    public function test_lost_dns_acknowledgement_resumes_only_the_original_journal(): void
    {
        $run = $this->ready($this->advance($this->startSets())); $this->mode = 'dns_unknown';
        $run = $this->finishSets($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame(2, $this->dnsWrites); $this->assertSame(1, \App\Models\MachineFailoverDnsRun::count());
        $this->assertSame(3, $this->verifications); $this->assertCount(1, $this->posts);
    }
    public function test_native_bridge_waits_for_dns_due_time_without_polling_cloud_or_verifier(): void
    {
        $run = $this->ready($this->advance($this->startSets()));
        $child = \App\Models\MachineDnsSetRuntime::query()->first(); $child->fill(['next_check_at' => time() + 60])->save();
        $calls = Http::recorded()->count();
        for ($i = 0; $i < 3; $i++) $run = $this->advance($run);
        $this->assertSame('running', $run['status']); $this->assertSame($calls, Http::recorded()->count());
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(3, $this->verifications);
        $child->fill(['next_check_at' => null])->save(); $run = $this->finishSets($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(2, $this->dnsWrites);
    }
    public function test_dns_receipt_from_a_revoked_lease_cannot_commit_and_recovery_does_not_rewrite(): void
    {
        $run = $this->ready($this->advance($this->startSets()));
        $this->duringDnsWrite = function () {
            $this->duringDnsWrite = null;
            \App\Models\MachineDnsSetRuntime::query()->update(['generation' => 99, 'lease_hash' => null, 'lease_until' => null]);
        };
        $run = $this->advance($run); $dns = \App\Models\MachineFailoverDnsRun::query()->first();
        $this->assertSame('dispatched', $dns->payload['plan']['actions'][0]['state']);
        $this->assertSame(0, $dns->payload['writes']); $this->assertSame(1, $this->dnsWrites);
        $run = $this->finishSets($run); $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(2, $this->dnsWrites);
    }
    public function test_source_recovery_after_one_family_write_is_review_not_clean_retention(): void
    {
        $run = $this->ready($this->advance($this->startSets())); $run = $this->advance($run);
        $this->assertSame(1, $this->dnsWrites); $this->sourceReport($this->fixtures[0], true, time() + 1);
        $run = $this->finishSets($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(1, $this->dnsWrites); $this->assertSame('needs_review', \App\Models\MachineFailoverDnsRun::query()->first()->status);
        $this->assertSame('active', MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->value('status'));
    }
    public function test_candidate_address_challenge_is_not_reissued_after_a_worker_crash(): void
    {
        $run = $this->advance($this->startSets());
        $this->duringVerification = function ($challenge) {
            if ($challenge['schema'] !== 2) return;
            $proof = \App\Models\MachineNativeAddressProof::query()->findOrFail($challenge['challenge_id']);
            $this->assertSame('issued', $proof->state); $this->assertSame(0, DB::transactionLevel());
            $proof->fill(['state' => 'interrupted'])->save();
        };
        $run = $this->ready($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(2, $this->verifications);
        $attempt = Attempt::query()->first(); $instance = MachineOwnedInstance::query()->where('task_id', $attempt->task_id)->first();
        $this->code('native_intent_expired', fn () => app(\App\Services\ServerMachine\Cloud\MachineNativeAddressProofs::class)->ensure($attempt, $instance));
        $this->assertSame(2, $this->verifications);
    }
    public function test_all_live_native_and_http_gates_remain_closed_even_with_valid_simulated_receipts(): void
    {
        $run = $this->ready($this->advance($this->startSets())); $attempt = Attempt::query()->first();
        $instance = MachineOwnedInstance::query()->where('task_id', $attempt->task_id)->first(); $dns = \App\Models\MachineFailoverDnsRun::query()->first();
        app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests(); Http::fake();
        $this->code('orchestration_disabled', fn () => app(\App\Services\ServerMachine\Cloud\MachineNativeAddressProofs::class)->ensure($attempt, $instance));
        $this->code('orchestration_disabled', fn () => app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)->prepare($attempt, $instance));
        $this->code('orchestration_disabled', fn () => app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetExecution::class)->tick($dns->id, $this->admin->id));
        $this->code('orchestration_disabled', fn () => app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetHttpTransport::class)->inventory($dns->id, $dns->payload['snapshot']['set']));
        Http::assertNothingSent(); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(2, \App\Models\MachineNativeAddressProof::count()); $this->assertSame('running', Execution::query()->find($run['id'])->status);
    }
    public function test_prepare_interruption_between_sets_reuses_the_existing_child_and_address_proofs(): void
    {
        $run = $this->advance($this->startSets(['A', 'AAAA'], 'cloudflare', 2)); $task = $this->task();
        $this->assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh()->fill(['dispatched_at' => time() - 6, 'next_check_at' => 0])->save();
        $this->boundReports($this->fixtures[0], $task, $task->public_ips[0], true, time());
        $this->duringDnsRead = function () {
            if (\App\Models\MachineFailoverDnsRun::count() === 1) throw new ConnectionException('isolated preparation interruption');
        };
        try {
            // Invoke the step without the outer supervisor to model a worker dying between durable child commits.
            (new \ReflectionMethod(MachineFailoverNativeBridge::class, 'step'))->invoke(app(MachineFailoverNativeBridge::class), Member::query()->first(), Execution::query()->first());
            $this->fail('Expected interrupted read');
        } catch (\App\Services\ServerMachine\Dns\DnsRequestFailure $error) { $this->assertSame('provider_unavailable', $error->getMessage()); }
        $original = \App\Models\MachineFailoverDnsRun::query()->firstOrFail()->id;
        $this->assertSame(1, \App\Models\MachineFailoverDnsRun::count()); $this->assertSame(3, $this->verifications); $this->assertSame(0, $this->dnsWrites);
        $this->duringDnsRead = null; $run = $this->finishSets($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(2, \App\Models\MachineFailoverDnsRun::count());
        $this->assertNotNull(\App\Models\MachineFailoverDnsRun::query()->find($original));
        $this->assertSame(4, $this->dnsWrites); $this->assertSame(3, $this->verifications); $this->assertCount(1, $this->posts);
    }
    public function test_missing_source_dns_record_is_not_silently_created_or_adopted(): void
    {
        $run = $this->advance($this->startSets());
        foreach ($this->records as $id => $record) if (($record['name'] ?? null) === 'native-sets.example.test' && $record['type'] === 'AAAA') unset($this->records[$id]);
        $run = $this->ready($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame('native_dns_source_unverified', $run['members'][0]['reason']);
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(0, \App\Models\MachineFailoverDnsRun::count());
    }
    public function test_completed_dns_journal_or_simulation_cannot_replace_fresh_native_address_proofs(): void
    {
        $run = $this->ready($this->advance($this->startSets())); $dns = \App\Models\MachineFailoverDnsRun::query()->first();
        $p = $dns->payload; $p['native_binding']['origin'] = 'synthetic'; $dns->fill(['payload' => $p, 'status' => 'completed'])->save();
        $run = $this->finishSets($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertSame('awaiting_acceptance', $this->task()->status);
        $this->assertSame('active', MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->value('status'));
    }
    public function test_completed_flag_without_actual_provider_publication_cannot_activate_a_candidate(): void
    {
        $run = $this->ready($this->advance($this->startSets())); $dns = \App\Models\MachineFailoverDnsRun::query()->first();
        $p = $dns->payload; foreach ($p['plan']['actions'] as &$a) $a['state'] = 'verified'; unset($a);
        $dns->fill(['payload' => $p, 'status' => 'completed', 'cursor' => count($p['plan']['actions'])])->save();
        \App\Models\MachineDnsSetRuntime::query()->whereKey($dns->id)->update(['finished_at' => time()]);
        $run = $this->finishSets($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertSame('awaiting_acceptance', $this->task()->status);
    }
    public function test_dns_change_after_kernel_readback_is_rechecked_before_candidate_activation(): void
    {
        $run = $this->ready($this->advance($this->startSets()));
        for ($i = 0; $i < 10 && \App\Models\MachineFailoverDnsRun::query()->first()->status !== 'completed'; $i++) $run = $this->advance($run);
        $this->assertSame('completed', \App\Models\MachineFailoverDnsRun::query()->first()->status);
        foreach ($this->records as &$record) if (($record['name'] ?? null) === 'native-sets.example.test' && $record['type'] === 'A') $record['content'] = '1.0.0.1'; unset($record);
        $run = $this->finishSets($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(2, $this->dnsWrites); $this->assertSame('awaiting_acceptance', $this->task()->status);
        $this->assertSame('active', MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->value('status'));
    }
    public static function stopStages(): array { return [[false], [true]]; }
    #[DataProvider('stopStages')]
    public function test_parent_stop_fences_native_dns_children_without_replay_or_rollback(bool $written): void
    {
        $run = $this->ready($this->advance($this->startSets()));
        if ($written) $run = $this->advance($run);
        (require base_path('database/migrations/2026_11_07_220000_create_machine_failover_runtime.php'))->up();
        $runtime = \App\Models\MachineFailoverRuntime::query()->create(['execution_id' => $run['id']]);
        $view = app(\App\Services\ServerMachine\Cloud\MachineFailoverRunner::class)->stop($run['id'], $runtime->fresh()->revision, str_repeat('a', 32), $this->admin->id);
        $this->assertSame('stopped', $view['state']);
        $this->assertSame($written ? 'needs_review' : 'retained', Member::query()->first()->phase);
        $this->assertSame($written ? 'needs_review' : 'stopped', \App\Models\MachineFailoverDnsRun::query()->first()->status);
        $child = \App\Models\MachineDnsSetRuntime::query()->first(); $this->assertNotNull($child->stop_requested_at); $this->assertNull($child->lease_hash);
        app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetExecution::class)->tick($child->run_id, $this->admin->id);
        $this->assertSame($written ? 1 : 0, $this->dnsWrites); $this->assertCount(1, $this->posts);
        $this->assertSame('active', MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->value('status'));
    }
    public static function addressFailures(): array
    {
        return array_map(fn ($field) => [$field], ['legacy', 'address_family', 'target_ip', 'task_id', 'installation_id', 'attempt_id',
            'native_context_sha256', 'source_installation_id', 'session', 'binary_sha256', 'configuration_fingerprint', 'udp_missing', 'cleanup']);
    }
    #[DataProvider('addressFailures')]
    public function test_native_rejects_unbound_or_incomplete_address_receipts_before_dns(string $failure): void
    {
        $run = $this->advance($this->startSets()); $this->addressFailure = $failure; $run = $this->ready($run);
        $this->assertSame('needs_review', $run['status'], json_encode($run)); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(0, \App\Models\MachineFailoverDnsRun::count());
        $this->assertSame('failed', \App\Models\MachineNativeAddressProof::query()->first()->state);
        $this->assertSame('active', MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->value('status'));
        $calls = $this->verifications; $this->advance($run); $this->assertSame($calls, $this->verifications);
    }
    #[DataProvider('jsonProviders')]
    public function test_json_providers_complete_the_pinned_create_report_forwarding_dns_chain(string $provider): void
    {
        $this->fixtures = [$this->fixture(2, $provider)];
        $run = $this->advance($this->start()); $task = $this->task();
        $this->assertSame($provider, $task->payload['plan']['provider']); $this->assertCount(1, $this->posts, json_encode($run));
        $run = $this->ready($run); $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $this->assertSame(1, $this->verifications); $this->assertSame(0, $this->dnsWrites);
        $run = $this->advance($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame(1, $this->dnsWrites); $this->assertCount(1, $this->posts);
        $resource = \App\Models\MachineCloudResource::query()->findOrFail(MachineOwnedInstance::query()->where('task_id', $task->id)->value('resource_id'));
        $this->assertSame($provider, $resource->provider); $this->assertSame($task->external_id, $resource->external_id);
        $this->assertSame($task->installation_id, $resource->installation_id);
        $this->assertSame('retained', MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->value('status'));
        $this->assertArrayHasKey('forwarding_receipt', Attempt::query()->first()->payload); $this->assertArrayHasKey('dns_receipt', Attempt::query()->first()->payload);
        $this->assertSame($run, $this->advance($run));
        $this->assertStringNotContainsString('never-export-this', json_encode($run));
    }

    public static function jsonUnknowns(): array
    {
        return [['digitalocean', 'unknown_present'], ['digitalocean', 'unknown_absent'], ['vultr', 'unknown_present'], ['vultr', 'unknown_absent']];
    }
    #[DataProvider('jsonUnknowns')]
    public function test_json_provider_unknown_result_never_duplicates_or_switches_accounts(string $provider, string $mode): void
    {
        $this->fixtures = [$this->fixture(2, $provider)]; $this->mode = $mode;
        $run = $this->advance($this->start()); $task = $this->task(); $identity = $task->only(['id', 'account_id', 'installation_id', 'marker']);
        $this->assertSame('outcome_unknown', $task->status, json_encode($run));
        for ($i = 0; $i < 3; $i++) { $task->fill(['next_check_at' => 0])->save(); $run = $this->advance($run); }
        $this->assertSame($identity, $task->fresh()->only(array_keys($identity))); $this->assertCount(1, $this->posts);
        $this->assertSame($mode === 'unknown_present' ? 'waiting_initialization' : 'outcome_unknown', $task->fresh()->status, json_encode($run));
        $this->assertSame(1, Attempt::count()); $this->assertSame(0, $this->dnsWrites);
    }

    #[DataProvider('jsonProviders')]
    public function test_json_provider_bad_forwarding_receipt_cannot_switch_dns(string $provider): void
    {
        $this->fixtures = [$this->fixture(2, $provider)];
        $run = $this->advance($this->start()); $this->mode = 'bad_receipt';
        $run = $this->ready($run);
        $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertCount(1, $this->posts);
        $this->assertSame('active', MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->value('status'));
        $this->assertArrayNotHasKey('forwarding_receipt', Attempt::query()->first()->payload);
    }

    public function test_vultr_cannot_rotate_to_an_unproven_distinct_account_after_rejection(): void
    {
        $this->fixtures = [$this->fixture(2, 'vultr')]; $this->mode = 'reject';
        $run = $this->advance($this->start()); $original = $this->task(); $run = $this->advance($run);
        $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame('credential_group_exhausted', $run['members'][0]['reason']);
        $this->assertSame($original->id, $this->task()->id); $this->assertSame(1, Attempt::count());
        $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }

    private function code(string $reason, callable $work): void
    {
        try { $work(); $this->fail('Expected ' . $reason); }
        catch (CloudException $error) { $this->assertSame($reason, $error->getMessage()); }
    }

    public function test_hard_gate_cannot_be_armed_by_existing_settings_or_enqueue_native_intents(): void
    {
        $this->enable(); app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        config(['machine_failover.native_enabled' => true]);
        $gate = app(MachineFailoverExecutionGate::class);
        foreach (['start', 'advance', 'rotate', 'dns_write'] as $operation) $this->code('orchestration_disabled', fn () => $gate->assertAllowed($operation));
        $this->code('orchestration_disabled', fn () => app(MachineFailoverNativeBridge::class)->start(1, 1, [1], $this->release->id, str_repeat('a', 32), $this->admin->id));
        $this->code('orchestration_disabled', fn () => app(MachineProvisionService::class)->queueCoordinated([], str_repeat('a', 32), $this->admin->id, (string) Str::uuid()));
        $this->assertSame(0, Execution::count()); $this->assertSame(0, Attempt::count()); $this->assertSame([], $this->posts); Bus::assertNothingDispatched();
    }

    public function test_native_create_reports_forwarding_and_owned_dns_use_one_pinned_lineage(): void
    {
        $run = $this->start(); $run = $this->advance($run); $this->assertCount(1, $this->posts, json_encode($run));
        $run = $this->ready($run); $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $this->assertSame(1, $this->verifications); $this->assertSame(0, $this->dnsWrites);
        $run = $this->advance($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertCount(1, $this->posts); $this->assertSame(1, $this->dnsWrites); $this->assertSame(0, $run['reserved_cents']); $this->assertSame(1, $this->verifications);
        $this->assertSame('retained', MachineOwnedInstance::query()->where('task_id', $this->fixtures[0]['source']->id)->value('status'));
        $again = $this->advance($run); $this->assertSame($run, $again); $this->assertSame(1, $this->dnsWrites);
        $payload = Attempt::query()->first()->payload; $this->assertArrayHasKey('forwarding_receipt', $payload); $this->assertArrayHasKey('dns_receipt', $payload);
        $json = json_encode($run); foreach (['synthetic-token', 'synthetic-machine', 'root_pass', 'callback_hash', 'coordinated_attempt'] as $secret) $this->assertStringNotContainsString($secret, $json);
    }
    public function test_retirement_of_bound_source_requires_the_actual_new_installation_and_linked_entry(): void
    {
        $this->nodeReadiness = true;
        $run = $this->finishSets($this->ready($this->advance($this->startSets(legacyDns: false))));
        self::assertSame('completed',$run['status']);
        $old = MachineOwnedInstance::where('status','retained')->sole();
        $new = MachineOwnedInstance::where('status','active')->sole();
        $r = \App\Models\MachineCloudResource::findOrFail($old->resource_id);
        $account = \App\Models\MachineCloudAccount::findOrFail($r->account_id);
        $check = fn () => app(\App\Services\ServerMachine\Cloud\MachineCloudRetirement::class)->switchedSource($r,$account);
        $observer = \Mockery::mock(\App\Services\ServerMachine\Cloud\MachineFailoverObserver::class);
        $observer->shouldReceive('summary')->andReturn(['evidence_current'=>true, 'probe'=>[
            'state'=>'healthy','installation_id'=>$new->installation_id,'valid_until'=>now()->timestamp+90]]);
        app()->instance(\App\Services\ServerMachine\Cloud\MachineFailoverObserver::class,$observer);
        $nodes = DB::table('v2_server')->where('machine_id',$r->machine_id);
        $nodes->update(['host'=>'foreign.example.test']);
        self::assertNull($check());
        $nodes->update(['host'=>\App\Models\MachineFailoverDnsSet::query()->value('hostname')]);
        self::assertSame($old->policy_id,$check()['policy_id'] ?? null);
        foreach (['v2_node_entry_domain'=>'2026_12_11_180000_create_failover_entry_domains',
            'v2_node_report_address'=>'2026_12_12_210000_create_node_report_address',
            'v2_server_machine_binding'=>'2026_11_04_000001_create_server_machine_bindings'] as $table=>$migration) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($table)) (require database_path("migrations/$migration.php"))->up();
        }
        $node = (clone $nodes)->value('id');
        $set = \App\Models\MachineFailoverDnsSet::query()->firstOrFail();
        DB::table('v2_node_entry_domain')->insert(['node_id'=>$node,'set_id'=>$set->id,'hostname'=>'stale.example.test','admin_id'=>1]);
        self::assertNull($check());
        DB::table('v2_node_entry_domain')->where('node_id',$node)->update(['hostname'=>$set->hostname]);
        self::assertNotNull($check());
        DB::table('v2_node_report_address')->insert(['node_id'=>$node,'machine_id'=>$r->machine_id,'installation_id'=>$old->installation_id,'family'=>'ipv4']);
        self::assertNull($check());
        DB::table('v2_node_report_address')->where('node_id',$node)->delete();
        DB::table('v2_server_machine_binding')->insert(['server_id'=>$node,'machine_id'=>$r->machine_id+1,'created_at'=>time()]);
        self::assertNull($check());
        DB::table('v2_server_machine_binding')->where('server_id',$node)->delete();
        self::assertNotNull($check());
        $nodes->update(['enabled'=>false]);
        self::assertNull($check());
        $nodes->update(['enabled'=>true]);
        Cache::put('node_instances:'.$r->machine_id,[$old->installation_id=>['machine_id'=>$r->machine_id,
            'installation_id'=>$old->installation_id,'last_status_at'=>time()]],300);
        self::assertNull($check());
    }

    public function test_retirement_requires_the_sealed_prior_source_and_fresh_unbound_successor(): void
    {
        $run = $this->finishSets($this->ready($this->advance($this->startSets(legacyDns: false))));
        $this->assertSame('completed', $run['status']);
        $this->assertSame($this->fixtures[0]['source']->external_id, Attempt::query()->firstOrFail()->payload['native_completion']['retired_source']['task']['external_id']);
        $old = MachineOwnedInstance::query()->where('status','retained')->firstOrFail();
        $new = MachineOwnedInstance::query()->where('status','active')->firstOrFail();
        $r = \App\Models\MachineCloudResource::query()->findOrFail($old->resource_id);
        $a = \App\Models\MachineCloudAccount::query()->findOrFail($r->account_id);
        $retirement = app(\App\Services\ServerMachine\Cloud\MachineCloudRetirement::class);
        $this->assertNull($retirement->switchedSource($r, $a));
        DB::table('v2_server')->where('machine_id', $r->machine_id)->delete();
        $observer = \Mockery::mock(\App\Services\ServerMachine\Cloud\MachineFailoverObserver::class);
        $health = ['evidence_current'=>true, 'probe'=>['state'=>'healthy','installation_id'=>$new->installation_id,'valid_until'=>now()->timestamp+90]];
        $observer->shouldReceive('summary')->andReturn(array_replace($health, ['evidence_current'=>false]), $health);
        app()->instance(\App\Services\ServerMachine\Cloud\MachineFailoverObserver::class, $observer);
        $this->assertNull($retirement->switchedSource($r, $a));
        $this->assertNotNull($retirement->switchedSource($r, $a));
        $sent = clone $r;
        $sent->revision = $r->revision + 1;
        $sent->cleanup_meta = ['sent_at' => now()->timestamp];
        $this->assertSame($old->id, DB::transaction(fn () => $retirement->confirmedOwner($sent, $a))?->id);
        $attempt = Attempt::query()->firstOrFail(); $p = $attempt->payload;
        unset($p['native_completion']['retired_source']); $attempt->update(['payload'=>$p]);
        $this->assertNull($retirement->switchedSource($r, $a));
        $this->assertNull(DB::transaction(fn () => $retirement->confirmedOwner($sent, $a)));
    }
    public function test_initially_unreachable_source_completes_only_after_candidate_forwarding_and_owned_dns(): void
    {
        $this->fixtures = [$this->fixture(2, 'linode', true)];
        $plan = MachineFailoverPlan::query()->where('policy_id', $this->fixtures[0]['policy']->id)->latest('id')->firstOrFail();
        $this->assertNull($plan->evidence['baseline_at']);
        $run = $this->advance($this->start()); $this->assertCount(1, $this->posts);
        $this->assertSame(0, $this->verifications); $this->assertSame(0, $this->dnsWrites);
        $run = $this->ready($run); $this->assertSame('awaiting_dns', $run['members'][0]['phase']);
        $this->assertSame(1, $this->verifications); $this->assertSame(0, $this->dnsWrites);
        $run = $this->advance($run); $this->assertSame('completed', $run['status']);
        $this->assertSame(1, $this->dnsWrites); $this->assertCount(1, $this->posts);
        $this->assertSame($run, $this->advance($run));
        Bus::assertDispatched(\App\Jobs\MachineProvisionJob::class, fn ($job) => $job->taskId === $this->task()->id);
    }
    public function test_initially_unreachable_source_does_not_allow_an_unreachable_candidate_to_switch_dns(): void
    {
        $this->fixtures = [$this->fixture(2, 'linode', true)];
        $run = $this->advance($this->start()); $task = $this->task();
        $this->assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh()->fill(['dispatched_at' => time() - 6, 'next_check_at' => 0])->save();
        $this->boundReports($this->fixtures[0], $task, $task->public_ips[0], false, time());
        $run = $this->advance($run);
        $this->assertNotSame('completed', $run['status']); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(0, $this->verifications); $this->assertSame(0, MachineDnsTransition::count());
        $this->assertSame('waiting_ipv4_probe', $task->fresh()->status); $this->assertCount(1, $this->posts);
        Bus::assertDispatched(\App\Jobs\MachineProvisionJob::class, fn ($job) => $job->taskId === $task->id);
    }
    public function test_initially_unreachable_source_still_requires_a_valid_forwarding_receipt(): void
    {
        $this->fixtures = [$this->fixture(2, 'linode', true)];
        $run = $this->advance($this->start()); $this->mode = 'bad_receipt'; $run = $this->ready($run);
        $this->assertSame('needs_review', $run['status']); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(0, MachineDnsTransition::count()); $this->assertSame(1, $this->verifications);
        $this->advance($run); $this->assertCount(1, $this->posts); $this->assertSame(1, $this->verifications);
        Bus::assertDispatched(\App\Jobs\MachineProvisionJob::class, fn ($job) => $job->taskId === $this->task()->id);
    }

    public function test_definite_create_rejection_reserves_a_distinct_child_without_rebinding_the_first_task(): void
    {
        $this->mode = 'reject'; $run = $this->advance($this->start()); $first = $this->task();
        $this->assertSame('failed', $first->status); $this->assertSame('retry_ready', $run['members'][0]['phase'], json_encode($run));
        $oldIdentity = $first->only(['id', 'account_id', 'account_revision', 'installation_id', 'marker', 'plan_hash']);
        $run = $this->advance($run); $second = $this->task();
        $this->assertNotSame($first->id, $second->id); $this->assertNotSame($first->installation_id, $second->installation_id);
        $this->assertNotSame($first->account_id, $second->account_id); $this->assertSame($oldIdentity, $first->fresh()->only(array_keys($oldIdentity)));
        $this->assertCount(2, $this->posts); $this->assertSame(0, $run['reserved_cents']);
        $this->assertSame('waiting_initialization', $second->status, json_encode($run));
        $this->assertSame(1, Member::count()); $this->assertSame(2, Attempt::count());
        $this->assertSame(Attempt::query()->oldest('ordinal')->value('id'), Attempt::query()->latest('ordinal')->first()->payload['previous_attempt_id']);
    }

    #[DataProvider('unknownModes')]
    public function test_unknown_create_only_reconciles_original_task_and_never_rotates(string $mode): void
    {
        $this->mode = $mode; $run = $this->advance($this->start()); $original = $this->task();
        $this->assertSame('outcome_unknown', $original->status, json_encode($run));
        for ($i = 0; $i < 3; $i++) { $original->fill(['next_check_at' => 0])->save(); $run = $this->advance($run); }
        $this->assertSame($original->id, $this->task()->id); $this->assertSame(1, Attempt::count()); $this->assertCount(1, $this->posts);
        $this->assertSame($mode === 'unknown_absent' ? 'outcome_unknown' : 'waiting_initialization', $original->fresh()->status);
    }
    public static function unknownModes(): array { return [['unknown_present'], ['unknown_absent']]; }

    public function test_interruption_after_native_enqueue_reuses_the_atomic_task_binding(): void
    {
        $this->duringPost = function () { throw new ConnectionException('synthetic disconnect'); };
        $run = $this->advance($this->start()); $attempt = Attempt::query()->first(); $task = $this->task();
        $again = app(MachineProvisionService::class)->queueCoordinated($attempt->payload['plan'], $attempt->request_id, $this->admin->id, $attempt->id);
        $this->assertSame($task->id, $again['id']); $this->assertCount(1, $this->posts); $this->assertSame(1, Attempt::count());
        $this->assertSame('reconciling_create', $run['members'][0]['phase']);
    }

    public function test_rate_limit_keeps_original_credential_and_server_backoff(): void
    {
        $this->mode = 'rate'; $run = $this->advance($this->start()); $task = $this->task();
        $this->assertGreaterThanOrEqual(time() + 115, $task->next_check_at); $this->advance($run);
        $this->assertSame(1, Attempt::count()); $this->assertCount(1, $this->posts);
    }

    #[DataProvider('budgetCases')]
    public function test_shared_attempt_and_monthly_budgets_include_rejected_attempts(int $cap, int $limit, string $reason): void
    {
        $this->mode = 'reject'; $run = $this->advance($this->start($cap, 1, $limit)); $run = $this->advance($run);
        $this->assertSame('needs_review', $run['status']); $this->assertSame($reason, $run['members'][0]['reason'], json_encode($run));
        $this->assertSame(0, $run['reserved_cents']); $this->assertCount(1, $this->posts); $this->assertSame(1, Attempt::count());
    }
    public static function budgetCases(): array { return [[0, 1, 'attempt_budget'], [400, 1, 'attempt_budget']]; }

    public function test_parallel_limit_is_shared_by_members_and_unknown_results_keep_the_slot_reserved(): void
    {
        $this->fixtures[] = $this->fixture(2); $this->mode = 'unknown_absent'; $run = $this->advance($this->start());
        $this->assertCount(1, $this->posts); $this->assertSame(1, Attempt::count());
        $this->assertSame('reconciling_create', $run['members'][0]['phase']); $this->assertSame('ready', $run['members'][1]['phase']);
        $this->advance($run); $this->assertCount(1, $this->posts);
    }

    public function test_source_recovery_before_create_cancels_without_reserving_or_calling_provider(): void
    {
        $run = $this->start(); $this->sourceReport($this->fixtures[0], true);
        $run = $this->advance($run); $this->assertSame('cancelled', $run['status'], json_encode($run));
        $this->assertSame(0, Attempt::count()); $this->assertSame([], $this->posts); $this->assertSame(0, $this->dnsWrites);
    }

    public function test_source_recovery_after_creation_retains_candidate_without_dns_writes(): void
    {
        $run = $this->advance($this->start()); $run = $this->ready($run); $this->sourceReport($this->fixtures[0], true);
        $run = $this->advance($run); $this->assertSame('retained', $run['status'], json_encode($run));
        $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites); $this->assertSame(0, $run['reserved_cents']);
    }

    public function test_ambiguous_dns_write_is_read_back_once_without_a_second_patch_even_if_source_recovers(): void
    {
        $run = $this->advance($this->start()); $run = $this->ready($run); $this->mode = 'dns_unknown';
        $run = $this->advance($run); $this->assertSame('reconciling_dns', $run['members'][0]['phase'], json_encode($run));
        $this->assertSame(1, $this->dnsWrites); $this->mode = ''; $this->sourceReport($this->fixtures[0], true);
        MachineDnsTransition::query()->update(['next_check_at' => time() - 1]);
        $run = $this->advance($run); $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(1, $this->dnsWrites);
        $this->assertSame(1, MachineDnsTransition::count());
    }

    public function test_bad_signed_worker_receipt_cannot_authorize_dns(): void
    {
        $run = $this->advance($this->start()); $this->mode = 'bad_receipt'; $run = $this->ready($run);
        $this->assertSame('needs_review', $run['status']); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(0, MachineDnsTransition::count()); $this->assertSame(1, $this->verifications);
        $this->advance($run); $this->assertSame(1, $this->verifications);
    }

    #[DataProvider('identityChanges')]
    public function test_native_identity_and_release_changes_are_not_treated_as_valid_receipts(string $change): void
    {
        $run = $this->advance($this->start()); $task = $this->task();
        if ($change === 'release') $this->release->fill(['binary_sha256' => str_repeat('c', 64)])->save();
        elseif ($change === 'task') $task->fill(['account_id' => Account::query()->where('id', '!=', $task->account_id)->value('id')])->save();
        elseif ($change === 'installation') $task->fill(['installation_id' => str_repeat('f', 32)])->save();
        elseif ($change === 'marker') $task->fill(['marker' => 'keli-create-foreign'])->save();
        elseif ($change === 'bootstrap_request') { $payload = $task->payload; $payload['request']['metadata']['user_data'] = 'synthetic-foreign'; $task->payload = $payload; $task->save(); }
        else {
            $attempt = Attempt::query()->first(); $payload = $attempt->payload; $payload['plan']['size'] = 'g6-standard-8'; $attempt->payload = $payload; $attempt->save();
        }
        $run = $this->advance($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }
    public static function identityChanges(): array { return [['release'], ['task'], ['plan'], ['installation'], ['marker'], ['bootstrap_request']]; }

    public function test_two_members_complete_with_independent_native_tasks_and_receipts(): void
    {
        $this->fixtures[] = $this->fixture(2, templateSize: 'g6-standard-2'); $run = $this->advance($this->start(400, 2));
        $this->assertCount(2, $this->posts); $this->assertSame(2, Attempt::count());
        $this->assertSame('g6-standard-4', $this->task()->payload['request']['type']);
        $this->assertSame('g6-standard-2', $this->task(1)->payload['request']['type']);
        $run = $this->ready($run); $run = $this->ready($run, 1); $run = $this->advance($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(0, $run['reserved_cents']);
        $this->assertSame(2, $this->verifications); $this->assertSame(2, $this->dnsWrites);
        $this->assertCount(2, array_unique(Attempt::query()->get()->map(fn ($row) => $row->payload['forwarding_receipt'])->all()));
    }

    public function test_native_notification_hooks_accept_real_internal_receipts_without_extra_cloud_operations(): void
    {
        foreach (['2026_11_07_190000_create_machine_failover_finance.php', '2026_11_07_200000_create_machine_failover_review.php',
            '2026_11_07_210000_create_machine_failover_notice_state.php'] as $file) (require base_path('database/migrations/' . $file))->up();
        $notifier = new class extends \App\Services\ServerMachine\MachineOperationNotifier { protected function channelReady(): bool { return true; } };
        app()->instance(\App\Services\ServerMachine\MachineOperationNotifier::class, $notifier);
        $notifier->save('failover', true, 1, $this->admin->id);
        $run = $this->ready($this->advance($this->start())); $run = $this->advance($run);
        $this->assertSame('completed', $run['status']); $this->assertCount(1, $this->posts); $this->assertSame(1, $this->verifications); $this->assertSame(1, $this->dnsWrites);
        $notices = \App\Models\MachineOperationNotice::query()->where('scope', 'failover')->get();
        $this->assertTrue($notices->contains('phase', 'progress')); $this->assertTrue($notices->contains('phase', 'forwarding_verified'));
        $completion = $notices->firstWhere('phase', 'completed'); $this->assertNotNull($completion, $notices->toJson());
        $this->assertTrue(app(\App\Services\ServerMachine\MachineFailoverNoticeSource::class)->current($completion));
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\SendMachineOperationNoticeJob::class);
    }

    public function test_crash_after_dns_prepare_reattaches_the_same_intent_without_creating_a_second_one(): void
    {
        $run = $this->ready($this->advance($this->start())); $attempt = Attempt::query()->first();
        $payload = $attempt->payload; unset($payload['transition_id']); $attempt->payload = $payload; $attempt->save();
        $run = $this->advance($run); $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $this->assertSame(1, MachineDnsTransition::count()); $this->assertSame(0, $this->dnsWrites);
        $run = $this->advance($run); $this->assertSame('completed', $run['status']); $this->assertSame(1, $this->dnsWrites);
    }

    public function test_crash_after_verified_dns_acknowledges_persisted_receipt_without_reverification_or_rewrite(): void
    {
        $run = $this->ready($this->advance($this->start())); $attempt = Attempt::query()->first();
        app(MachineOwnedDnsService::class)->execute($attempt->payload['transition_id'], $this->admin->id);
        $this->assertSame(1, $this->dnsWrites); $this->assertSame('awaiting_dns', Member::query()->first()->phase);
        MachineOwnedInstance::query()->where('task_id', $attempt->task_id)->update(['verified_until' => time() - 1]);
        $run = $this->advance($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame(1, $this->dnsWrites); $this->assertSame(1, $this->verifications);
    }

    public function test_verification_boundary_without_a_receipt_never_sends_the_worker_challenge_twice(): void
    {
        $run = $this->advance($this->start()); $task = $this->task();
        $task->fill(['bootstrap_state' => 'succeeded', 'dispatched_at' => time() - 6, 'next_check_at' => 0])->save();
        $this->boundReports($this->fixtures[0], $task, $task->public_ips[0], true, time());
        app(MachineProvisionService::class)->process($task->id); $task->refresh(); $this->assertSame('awaiting_acceptance', $task->status);
        $attempt = Attempt::query()->first(); $payload = $attempt->payload; $payload['verification_started_at'] = time(); $attempt->payload = $payload; $attempt->save();
        $run = $this->advance($run); $this->assertSame('needs_review', $run['status']);
        $this->assertSame('verification_requires_review', $run['members'][0]['reason']); $this->assertSame(0, $this->verifications);
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(0, MachineAcceptanceCheck::count());
    }

    public function test_conflicting_duplicate_forwarding_receipt_is_not_overwritten(): void
    {
        $run = $this->ready($this->advance($this->start())); $attempt = Attempt::query()->first();
        $payload = $attempt->payload; $payload['forwarding_receipt'] = str_repeat('0', 64); $attempt->payload = $payload; $attempt->save();
        $run = $this->advance($run); $this->assertSame('needs_review', $run['status']);
        $this->assertSame('native_receipt_mismatch', $run['members'][0]['reason']); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(str_repeat('0', 64), $attempt->fresh()->payload['forwarding_receipt']);
    }

    public function test_another_dns_intent_or_recovery_cannot_be_submitted_for_the_pinned_candidate(): void
    {
        $run = $this->ready($this->advance($this->start())); $instance = MachineOwnedInstance::query()->where('task_id', $this->task()->id)->first();
        $this->code('native_receipt_mismatch', fn () => app(MachineOwnedDnsService::class)->prepare($instance->id, 1, $instance->revision,
            $this->fixtures[0]['dns']->zone, str_repeat('e', 32), null, $this->admin->id));
        $transition = MachineDnsTransition::query()->first(); $transition->fill(['request_key' => str_repeat('f', 64)])->save();
        $this->code('native_receipt_mismatch', fn () => app(MachineOwnedDnsService::class)->execute($transition->id, $this->admin->id));
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(1, MachineDnsTransition::count());
    }

    public function test_recovery_during_dns_preflight_is_rechecked_at_the_mutation_boundary(): void
    {
        $run = $this->ready($this->advance($this->start()));
        $f = $this->fixtures[0];
        $this->duringDnsRead = fn () => $this->report($f, $f['source'], $f['sourceIp'], true, time());
        $run = $this->advance($run); $this->assertSame('retained', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertNull(MachineDnsTransition::query()->first()->dispatched_at);
    }

    public function test_recovery_during_unknown_create_does_not_abandon_or_resend_the_original_mutation(): void
    {
        $this->mode = 'unknown_present'; $run = $this->advance($this->start()); $task = $this->task();
        $this->sourceReport($this->fixtures[0], true); $task->fill(['next_check_at' => 0])->save(); $run = $this->advance($run);
        $this->assertSame('waiting_initialization', $task->fresh()->status); $this->assertCount(1, $this->posts);
        $run = $this->ready($run); $this->assertSame('retained', $run['status'], json_encode($run));
        $this->assertSame(0, $this->dnsWrites); $this->assertSame(1, Attempt::count());
    }

    #[DataProvider('revocations')]
    public function test_create_preflight_rechecks_authority_and_the_closed_gate_before_post(string $kind): void
    {
        $run = $this->start();
        $this->duringPreflight = function () use ($kind) {
            if ($kind === 'gate') app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
            else $this->admin->fill(['banned' => true])->save();
        };
        if ($kind === 'admin') {
            $this->code('permission_revoked', fn () => $this->advance($run));
        } else $this->advance($run);
        $this->assertSame([], $this->posts); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame('failed', $this->task()->status);
    }
    public static function revocations(): array { return [['gate'], ['admin']]; }

    public function test_native_preflight_report_race_waits_without_rotating_or_replacing_the_intent(): void
    {
        $this->fixtures = [$this->fixture(2, 'linode', true, 7)]; $run = $this->start();
        $this->duringPreflight = function () {
            $this->duringPreflight = null;
            $f = $this->fixtures[0]; $this->report($f, $f['source'], $f['sourceIp'], false, time());
        };
        $run = $this->advance($run); $task = $this->task();
        $this->assertSame('running', $run['status']); $this->assertSame('queued', $task->status);
        $this->assertSame('replacement_evidence_pending', $task->reason); $this->assertNull($task->dispatched_at);
        $this->assertCount(0, $this->posts); $this->assertSame(1, Attempt::count());
        $id = $task->id; $attempt = Attempt::firstOrFail()->id;
        app(MachineFailoverObserver::class)->observe($this->fixtures[0]['policy']->id);
        $task->fill(['next_check_at' => 0])->save(); $this->advance($run);
        $this->assertSame($id, $this->task()->id); $this->assertSame($attempt, Attempt::firstOrFail()->id);
        $this->assertCount(1, $this->posts); $this->assertSame('waiting_initialization', $this->task()->status);
    }

    public function test_native_pending_before_reservation_does_not_create_an_attempt_or_task(): void
    {
        $this->fixtures = [$this->fixture(2, 'linode', true, 7)]; $run = $this->start(); $f = $this->fixtures[0];
        $this->report($f, $f['source'], $f['sourceIp'], false, time());
        $run = $this->advance($run);
        $this->assertSame('running', $run['status']); $this->assertSame('ready', $run['members'][0]['phase']);
        $this->assertSame(0, Attempt::count()); $this->assertCount(0, $this->posts);
        app(MachineFailoverObserver::class)->observe($f['policy']->id); $this->advance($run);
        $this->assertSame(1, Attempt::count()); $this->assertCount(1, $this->posts);
    }

    public function test_native_changed_context_before_task_keeps_field_diagnostics_in_public_report(): void
    {
        $run = $this->start(); $f = $this->fixtures[0];
        $this->report($f, $f['source'], '8.8.4.1', false, time()); $run = $this->advance($run);
        $this->assertSame('needs_review', $run['status']); $this->assertCount(0, $this->posts);
        $diagnostic = $run['members'][0]['replacement_diagnostic'];
        $this->assertSame('native_source', $diagnostic['guard']);
        $this->assertContains('context_matches', $diagnostic['failed_fields']);
        $this->assertSame(0, Attempt::count());
        $this->assertSame($diagnostic, $this->advance($run)['members'][0]['replacement_diagnostic']);
    }

    private function undispatchedFailure(): Task
    {
        $run = $this->start();
        $this->duringPreflight = function () {
            $this->duringPreflight = null; $f = $this->fixtures[0];
            $this->report($f, $f['source'], '8.8.4.1', false, time());
        };
        $this->advance($run); $task = $this->task();
        $this->assertSame('failed', $task->status); $this->assertNull($task->dispatched_at); $this->assertCount(0, $this->posts);
        return $task;
    }

    public function test_never_dispatched_candidate_exports_transactional_boundary_proof_and_safe_first_error(): void
    {
        $task = $this->undispatchedFailure();
        $snapshot = \App\Services\ServerMachine\Cloud\MachineProvisionTaskEvidence::snapshot($task);
        $this->assertNotContains(false, $snapshot['dispatch_evidence']['checks']);
        $this->assertSame('native_source', $snapshot['replacement_diagnostic']['guard']);
        $this->assertContains('context_matches', $snapshot['replacement_diagnostic']['failed_fields']);
        app(MachineProvisionService::class)->process($task->id);
        $this->assertSame($snapshot, \App\Services\ServerMachine\Cloud\MachineProvisionTaskEvidence::snapshot($task));
        foreach (['api_token', 'callback_hash', 'payload', 'synthetic-token', 'Bearer', 'source_installation_id'] as $secret)
            $this->assertStringNotContainsString($secret, json_encode($snapshot));
    }

    public static function dispatchProofChanges(): array
    {
        return array_map(fn ($value) => [$value], ['dispatch', 'external_id', 'created_at', 'bootstrap', 'step', 'missing_terminal', 'binding', 'active']);
    }

    #[DataProvider('dispatchProofChanges')]
    public function test_unknown_or_changed_candidate_never_exports_a_no_dispatch_proof(string $kind): void
    {
        $task = $this->undispatchedFailure();
        match ($kind) {
            'dispatch' => $task->fill(['dispatched_at' => time()])->save(),
            'external_id' => $task->fill(['external_id' => '123'])->save(),
            'created_at' => $task->fill(['provider_created_at' => gmdate('c')])->save(),
            'bootstrap' => $task->fill(['bootstrap_state' => 'succeeded'])->save(),
            'active' => $task->fill(['status' => 'queued'])->save(),
            'step' => DB::table('v2_machine_provision_step')->insert(['task_id' => $task->id, 'state' => 'dispatching', 'reason' => '', 'created_at' => time()]),
            'missing_terminal' => DB::table('v2_machine_provision_step')->where('task_id', $task->id)->where('state', 'failed')->delete(),
            'binding' => Attempt::query()->firstOrFail()->fill(['account_revision' => 99])->save(),
        };
        $snapshot = \App\Services\ServerMachine\Cloud\MachineProvisionTaskEvidence::snapshot($task);
        $this->assertContains(false, $snapshot['dispatch_evidence']['checks']);
        $this->assertCount(0, $this->posts);
    }

    public function test_registry_keeps_native_run_context_and_history_from_being_deleted_or_reset(): void
    {
        $run = $this->start(); $execution = Execution::query()->find($run['id']);
        $registry = app(MachineFailoverServiceRegistry::class);
        $this->code('service_in_use', fn () => $registry->drop($execution->service_id, 1, $this->admin->id));
        $this->code('run_active', fn () => $registry->save(['id' => $execution->service_id, 'expected_revision' => 1, 'name' => 'Edited',
            'max_parallel' => 1, 'attempt_limit' => 4, 'monthly_cap_usd' => 400, 'members' => array_map(fn ($f) => ['policy_id' => $f['policy']->id,
                'policy_revision' => 1, 'name' => 'Edited', 'priority' => 1, 'enabled' => true], $this->fixtures)], $this->admin->id));
        $same = app(MachineFailoverNativeBridge::class)->start($execution->service_id, 1, [MachineFailoverPlan::query()->latest('id')->value('id')], $this->release->id,
            str_repeat('d', 32), $this->admin->id);
        $this->assertSame($run, $same); $this->assertSame(1, Execution::count());
    }

    #[DataProvider('accountRejections')]
    public function test_billing_and_quota_only_rotate_to_verified_independent_accounts(string $mode): void
    {
        $this->mode = $mode; $run = $this->advance($this->start()); $first = $this->task();
        $this->assertSame('retry_ready', $run['members'][0]['phase'], json_encode($run));
        $run = $this->advance($run); $this->assertCount(2, $this->posts); $this->assertSame(2, Attempt::count());
        $this->assertNotSame($first->account_id, $this->task()->account_id); $this->assertSame(0, $run['reserved_cents']);
    }
    public static function accountRejections(): array { return [['billing'], ['quota']]; }

    public static function digitalOceanRejections(): array { return [['reject'], ['billing'], ['quota']]; }
    #[DataProvider('digitalOceanRejections')]
    public function test_digitalocean_rotation_and_dns_completion_preserve_both_attempt_identities(string $mode): void
    {
        $this->fixtures = [$this->fixture(2, 'digitalocean')]; $this->mode = $mode;
        $run = $this->advance($this->start()); $first = $this->task();
        $identity = $first->only(['id', 'account_id', 'installation_id', 'marker', 'plan_hash']);
        $run = $this->advance($run); $second = $this->task();
        $this->assertNotSame($first->account_id, $second->account_id); $this->assertCount(2, $this->posts, json_encode($run));
        $run = $this->ready($run); $run = $this->advance($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(1, $this->dnsWrites);
        $this->assertSame($identity, $first->fresh()->only(array_keys($identity)));
        $proof = Attempt::query()->latest('ordinal')->firstOrFail()->payload['rotation'];
        $this->assertSame($first->account_id, $proof['from_account_id']);
        $this->assertSame('definite_rejection_next_credential', $proof['reason']);
    }

    public function test_first_create_permission_does_not_authorize_a_rotation(): void
    {
        $this->mode = 'reject'; $run = $this->advance($this->start());
        config(['machine_failover.allow_rotation' => false]);
        $run = $this->advance($run);
        $this->assertSame('rotation_disabled', $run['members'][0]['reason']);
        $this->assertSame('needs_review', $run['status']); $this->assertSame(1, Attempt::count());
        $this->assertCount(1, $this->posts); $this->assertSame(0, $run['reserved_cents']);
    }

    public function test_rotation_revocation_during_preflight_blocks_the_child_post(): void
    {
        $this->mode = 'reject'; $run = $this->advance($this->start());
        $this->duringPreflight = fn () => config(['machine_failover.allow_rotation' => false]);
        $run = $this->advance($run);
        $this->assertSame('rotation_disabled', $this->task()->reason); $this->assertNull($this->task()->dispatched_at);
        $this->assertSame('needs_review', $run['status']); $this->assertSame(2, Attempt::count());
        $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }

    public function test_disabling_rotation_after_a_child_post_does_not_resend_or_abandon_its_original_reconciliation(): void
    {
        $this->mode = 'reject'; $run = $this->advance($this->start()); $this->mode = 'unknown_present';
        $run = $this->advance($run); $task = $this->task(); $this->assertSame('outcome_unknown', $task->status);
        config(['machine_failover.allow_rotation' => false]); $this->mode = ''; $task->fill(['next_check_at' => 0])->save();
        $run = $this->advance($run);
        $this->assertSame('waiting_initialization', $task->fresh()->status, json_encode($run));
        $this->assertCount(2, $this->posts); $this->assertSame(2, Attempt::count()); $this->assertSame(0, $this->dnsWrites);
    }

    public function test_full_member_history_prevents_a_b_a_rotation_even_after_health_and_cooldown_recover(): void
    {
        $this->fixtures = [$this->fixture(2)]; $this->mode = 'reject_all';
        $run = $this->advance($this->start()); $run = $this->advance($run); $this->assertCount(2, $this->posts);
        DB::table('v2_machine_credential_health')->update(['cleared_at' => time()]);
        foreach (Attempt::query()->get() as $attempt) Task::query()->whereKey($attempt->task_id)->update(['created_at' => time() - 86401]);
        $this->mode = ''; $run = $this->advance($run);
        $this->assertSame('credential_group_exhausted', $run['members'][0]['reason'], json_encode($run));
        $this->assertSame('needs_review', $run['status']); $this->assertCount(2, $this->posts); $this->assertSame(2, Attempt::count());
    }

    public function test_rotation_proof_cannot_survive_a_changed_rejection_or_ancestor_binding(): void
    {
        $this->mode = 'reject'; $run = $this->advance($this->advance($this->start()));
        $first = Attempt::query()->oldest('ordinal')->firstOrFail(); $task = Task::query()->findOrFail($first->task_id);
        $evidence = $task->evidence; $evidence['credential_failure']['kind'] = 'billing_locked'; $task->evidence = $evidence; $task->save();
        $run = $this->advance($run);
        $this->assertSame('native_lineage_changed', $run['members'][0]['reason'], json_encode($run));
        $this->assertCount(2, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }

    #[DataProvider('unsafeIdentities')]
    public function test_account_aliases_unknown_identity_and_duplicate_tokens_never_gain_a_new_attempt(string $kind): void
    {
        $accounts = $this->fixtures[0]['accounts'];
        if ($kind === 'unknown') DB::table('v2_machine_cloud_identity')->delete();
        elseif ($kind === 'alias') {
            $key = DB::table('v2_machine_cloud_identity')->where('account_id', $accounts[0]->id)->value('identity_key');
            DB::table('v2_machine_cloud_identity')->where('account_id', $accounts[1]->id)->update(['identity_key' => $key]);
        } else {
            $accounts[1]->credentials = $accounts[0]->credentials; $accounts[1]->save();
        }
        $this->mode = $kind === 'duplicate' ? 'reject' : 'billing'; $run = $this->advance($this->start()); $run = $this->advance($run);
        $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame(1, Attempt::count()); $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }
    public static function unsafeIdentities(): array { return [['alias'], ['unknown'], ['duplicate']]; }

    public function test_legacy_price_caps_do_not_block_an_independent_member_after_a_definite_rejection(): void
    {
        $this->fixtures[] = $this->fixture(2); $this->enable();
        $service = app(MachineFailoverServiceRegistry::class)->save(['name' => 'Shared native cap', 'max_parallel' => 1, 'attempt_limit' => 1,
            'monthly_cap_usd' => 100, 'members' => array_map(fn ($f) => ['policy_id' => $f['policy']->id, 'policy_revision' => 1,
                'name' => $f['machine']->name, 'priority' => $f['machine']->id, 'enabled' => true], $this->fixtures)], $this->admin->id);
        $plans = array_map(fn ($f) => MachineFailoverPlan::query()->where('policy_id', $f['policy']->id)->latest('id')->value('id'), $this->fixtures);
        $bridge = app(MachineFailoverNativeBridge::class); $this->mode = 'reject';
        $first = $bridge->start($service['id'], 1, [$plans[0]], $this->release->id, str_repeat('a', 32), $this->admin->id);
        $first = $this->advance($this->advance($first)); $this->assertSame('needs_review', $first['status']);
        $second = $bridge->start($service['id'], 1, [$plans[1]], $this->release->id, str_repeat('b', 32), $this->admin->id);
        $second = $this->advance($second); $this->assertNull($second['members'][0]['reason'], json_encode($second));
        $this->assertSame(2, Attempt::count()); $this->assertCount(2, $this->posts);
        $this->assertSame(0, $second['reserved_cents']);
    }

    public function test_revocation_while_post_is_in_flight_retains_review_instead_of_authorizing_a_child(): void
    {
        $this->mode = 'reject'; $run = $this->start();
        $this->duringPost = fn () => app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        $run = $this->advance($run); $this->assertSame('needs_review', $this->task()->status);
        $this->assertSame('needs_review', $run['status']); $this->assertCount(1, $this->posts); $this->assertSame(1, Attempt::count());
    }

    public function test_expired_forwarding_proof_after_unknown_dns_does_not_reverify_or_rewrite(): void
    {
        $run = $this->ready($this->advance($this->start())); $this->mode = 'dns_unknown'; $run = $this->advance($run);
        MachineOwnedInstance::query()->where('task_id', $this->task()->id)->update(['verified_until' => time() - 1]);
        MachineDnsTransition::query()->update(['next_check_at' => time() - 1]);
        $run = $this->advance($run); $this->assertSame('verification_requires_review', $run['members'][0]['reason'], json_encode($run));
        $this->assertSame(1, $this->dnsWrites); $this->assertSame(1, $this->verifications); $this->assertSame(1, MachineDnsTransition::count());
    }

    public function test_initialization_callback_is_bound_to_task_installation_secret_and_lineage(): void
    {
        $run = $this->advance($this->start()); $task = $this->task(); $secret = $this->callbackSecret($task);
        $provision = app(MachineProvisionService::class);
        $this->code('invalid_callback', fn () => $provision->callback($task->id, str_repeat('f', 32), $secret, 'succeeded'));
        $this->code('invalid_callback', fn () => $provision->callback($task->id, $task->installation_id, str_repeat('f', 64), 'succeeded'));
        $this->assertTrue($provision->callback($task->id, $task->installation_id, $secret, 'succeeded'));
        $this->assertTrue($provision->callback($task->id, $task->installation_id, $secret, 'succeeded'));
        $this->code('bootstrap_conflict', fn () => $provision->callback($task->id, $task->installation_id, $secret, 'failed'));
        $this->assertSame('succeeded', $task->fresh()->bootstrap_state); $this->assertSame(1, Attempt::count()); $this->assertCount(1, $this->posts);
    }

    public function test_failed_initialization_never_rotates_or_prepares_dns(): void
    {
        $run = $this->advance($this->start()); $task = $this->task();
        app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'failed');
        $run = $this->advance($run); $this->assertSame('needs_review', $run['status'], json_encode($run));
        $this->assertSame('initialization_failed', $run['members'][0]['reason']); $this->assertSame(1, Attempt::count());
        $this->assertCount(1, $this->posts); $this->assertSame(0, $this->verifications); $this->assertSame(0, MachineDnsTransition::count());
    }

    public function test_existing_manual_replacement_cannot_race_a_claimed_episode(): void
    {
        $this->start(); $plan = MachineFailoverPlan::query()->latest('id')->first();
        $this->code('replacement_episode_used', fn () => app(MachineReplacementService::class)->queue($plan->id, 1, str_repeat('e', 32), $this->admin->id));
        $this->assertSame([], $this->posts); $this->assertSame(1, Task::count());
    }

    public function test_journal_schema_downgrade_never_discards_existing_intents(): void
    {
        $this->start(); $this->expectException(\RuntimeException::class);
        (require base_path('database/migrations/2026_11_07_180000_create_machine_failover_native_journal.php'))->down();
    }

    private function realCostGuard(): \App\Services\ServerMachine\Cloud\MachineFailoverBudget
    {
        (require base_path('database/migrations/2026_11_07_190000_create_machine_failover_finance.php'))->up();
        app()->forgetInstance(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class);
        foreach ($this->fixtures as $index => $f) {
            $source = $f['source']; $plan = $source->payload['plan'];
            $request = ['label' => 'keli-' . str_replace('-', '', $source->id), 'tags' => [$source->marker],
                'region' => $plan['region'], 'type' => $plan['size'], 'image' => $plan['image']];
            $source->fill(['payload' => ['plan' => $plan, 'request' => $request], 'external_id' => (string) (900 + $index),
                'provider_created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 86401), 'dispatched_at' => time() - 86401])->save();
            $this->remote[900 + $index] = ['id' => 900 + $index, 'label' => $request['label'], 'tags' => $request['tags'], 'region' => $plan['region'],
                'type' => $plan['size'], 'image' => $plan['image'], 'created' => $source->provider_created_at, 'status' => 'running',
                'ipv4' => [$f['sourceIp']], 'ipv6' => '', 'backups' => ['enabled' => false]];
        }
        return app(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class);
    }

    public function test_native_reserve_does_not_require_a_cost_baseline_when_execution_is_test_injected(): void
    {
        $this->realCostGuard(); $run = $this->advance($this->start(0));
        $this->assertSame(1, Attempt::count()); $this->assertCount(1, $this->posts);
        $this->assertSame(0, $run['reserved_cents']); $this->assertSame('waiting_initialization', $this->task()->status);
    }

    public function test_native_rotation_uses_credential_availability_not_legacy_cost_capacity(): void
    {
        $this->realCostGuard(); $this->mode = 'reject'; $run = $this->start(0);
        $run = $this->advance($run); $run = $this->advance($run);
        $this->assertCount(2, $this->posts); $this->assertSame(2, Attempt::count());
        $this->assertSame(0, $run['reserved_cents']);
        $this->assertNotSame(Attempt::query()->first()->account_id, Attempt::query()->latest('ordinal')->first()->account_id);
    }

    private function runtimeSchema(): void
    {
        foreach (['2026_11_07_190000_create_machine_failover_finance.php', '2026_11_07_200000_create_machine_failover_review.php',
            '2026_11_07_220000_create_machine_failover_runtime.php'] as $file) (require base_path('database/migrations/' . $file))->up();
    }
    private function runner(): \App\Services\ServerMachine\Cloud\MachineFailoverRunner { return app(\App\Services\ServerMachine\Cloud\MachineFailoverRunner::class); }
    private function runtimeStart(int $parallel = 1): array
    {
        $this->runtimeSchema(); config(['machine_failover.runner_enabled' => true]); return $this->start(400, $parallel);
    }
    private function tick(array $run): array
    {
        \App\Models\MachineFailoverRuntime::query()->whereKey($run['id'])->update(['next_check_at' => 0]);
        Task::query()->whereIn('id', Attempt::query()->whereIn('execution_member_id', Member::query()->where('execution_id', $run['id'])->select('id'))->select('task_id'))->update(['next_check_at' => 0]);
        $this->runner()->advance();
        $job = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last(fn ($job) => $job->execution === $run['id']);
        $this->assertNotNull($job); $job->handle($this->runner());
        return app(MachineFailoverNativeBridge::class)->report($run['id'], $this->admin->id);
    }
    private function runtimeReady(array $run, int $member = 0): void
    {
        $task = $this->task($member); $this->assertSame('waiting_initialization', $task->status);
        $this->assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh()->fill(['dispatched_at' => time() - 6, 'next_check_at' => 0])->save();
        $this->boundReports($this->fixtures[$member], $task, $task->public_ips[0], true, time());
    }
    private function stopRuntime(array $run): array
    {
        $view = $this->runner()->view(Execution::query()->findOrFail($run['id']));
        return $this->runner()->stop($run['id'], $view['revision'], str_repeat('1', 32), $this->admin->id);
    }

    public function test_runner_defaults_off_and_configuration_alone_cannot_open_the_hard_execution_gate(): void
    {
        $this->runtimeSchema(); $run = $this->start();
        $this->assertSame(0, \App\Models\MachineFailoverRuntime::count());
        config(['machine_failover.runner_enabled' => true]); app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        $this->runner()->enroll($run['id']); $this->assertFalse($this->runner()->advance()['enabled']);
        $this->assertSame(0, \App\Models\MachineFailoverRuntime::count()); $this->assertSame([], $this->posts);
        Bus::assertNotDispatched(\App\Jobs\MachineFailoverRunJob::class);
        $job = new \App\Jobs\MachineFailoverRunJob($run['id'], 1, str_repeat('a', 48));
        $this->assertSame('redis_failover', $job->connection); $this->assertSame('machine_failover', $job->queue);
        $queue = require base_path('config/queue.php');
        $this->assertSame(1, $job->tries); $this->assertLessThan($queue['connections']['redis']['retry_after'], $job->timeout);
    }
    public function test_runner_completes_native_queue_callback_forwarding_and_dns_with_duplicate_jobs_ignored(): void
    {
        $run = $this->runtimeStart(); $first = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last();
        $run = $this->tick($run); $first->handle($this->runner()); $this->assertCount(1, $this->posts);
        Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
        $this->runtimeReady($run); $run = $this->tick($run); $this->assertSame('awaiting_dns', $run['members'][0]['phase']);
        $run = $this->tick($run); $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertSame('finished', $this->runner()->view(Execution::query()->find($run['id']))['state']);
        $this->assertCount(1, $this->posts); $this->assertSame(1, $this->dnsWrites); $this->assertSame($this->nodeReadiness ? 0 : 1, $this->verifications);
        $this->assertFalse(app()->bound(\App\Services\ServerMachine\Cloud\MachineFailoverLease::class));
    }
    public function test_runner_round_robins_members_under_the_shared_parallel_budget(): void
    {
        $this->fixtures[] = $this->fixture(2); $run = $this->runtimeStart(2);
        $run = $this->tick($run); $run = $this->tick($run); $this->assertCount(2, $this->posts);
        $this->runtimeReady($run); $this->runtimeReady($run, 1);
        for ($i = 0; $i < 4; $i++) $run = $this->tick($run);
        $this->assertSame('completed', $run['status'], json_encode($run)); $this->assertSame(2, $this->dnsWrites);
        $this->assertSame(2, Attempt::count());
    }
    public static function readinessRunnerPaths(): array
    {
        return array_map(fn ($name) => [$name], [
            'test_runner_completes_native_queue_callback_forwarding_and_dns_with_duplicate_jobs_ignored',
            'test_runner_round_robins_members_under_the_shared_parallel_budget',
            'test_runner_stop_before_create_is_local_and_stale_jobs_cannot_restart_it',
            'test_runner_stop_during_preflight_prevents_the_create_post',
            'test_runner_stop_after_post_preserves_the_paid_candidate_without_dns_or_more_mutations',
            'test_runner_unknown_create_stopped_during_post_stays_for_review_and_never_rotates',
            'test_runner_recovers_lost_queue_receipts_and_rejects_the_superseded_ticket',
            'test_runner_expired_worker_is_fenced_and_recovers_only_the_original_create_intent',
            'test_runner_stopping_a_prepared_dns_transition_cancels_only_local_unsubmitted_work',
            'test_runner_stop_is_available_with_hard_gates_closed_and_direct_child_jobs_are_fenced',
            'test_runner_stop_during_dns_preflight_prevents_the_patch',
            'test_runner_stop_during_an_inflight_dns_patch_preserves_uncertainty_without_reversal',
            'test_runner_expired_worker_recovers_an_unknown_post_without_creating_or_rotating_again',
            'test_runner_waits_for_an_old_member_lock_without_stopping_or_allocating_again',
            'test_runner_stop_request_survives_worker_death_with_execution_disabled',
        ]);
    }
    #[DataProvider('readinessRunnerPaths')]
    public function test_readiness_workflow_keeps_runner_fencing_and_stop_controls(string $path): void
    {
        $this->nodeReadiness = true;
        $this->{$path}();
        $this->assertSame(0, $this->verifications);
    }
    public function test_runner_stop_before_create_is_local_and_stale_jobs_cannot_restart_it(): void
    {
        $run = $this->runtimeStart(); $job = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last();
        $view = $this->runner()->view(Execution::query()->find($run['id'])); $stopped = $this->stopRuntime($run);
        $this->assertSame('stopped', $stopped['state']); $this->assertFalse($stopped['can_stop']);
        $again = $this->runner()->stop($run['id'], $view['revision'], str_repeat('1', 32), $this->admin->id);
        $this->assertEquals($stopped, $again); $job->handle($this->runner()); $this->runner()->advance();
        $this->assertSame('cancelled', Member::query()->first()->phase); $this->assertSame(0, Attempt::count());
        $this->assertSame([], $this->posts); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(1, DB::table('v2_machine_failover_runtime_event')->where('kind', 'stop_requested')->count());
    }
    public function test_runner_stop_during_preflight_prevents_the_create_post(): void
    {
        $run = $this->runtimeStart(); $this->duringPreflight = function () use ($run) {
            $this->duringPreflight = null; $this->assertSame('stopping', $this->stopRuntime($run)['state']);
        };
        $this->tick($run); $this->assertSame([], $this->posts); $this->assertSame('cancelled', $this->task()->status);
        $this->assertSame('stopped', $this->runner()->view(Execution::query()->find($run['id']))['state']);
        $this->assertSame(0, Attempt::query()->sum('reserved_cents')); $this->assertSame(0, \App\Models\MachineFailoverBudgetRelease::count());
    }
    public function test_runner_stop_after_post_preserves_the_paid_candidate_without_dns_or_more_mutations(): void
    {
        $run = $this->runtimeStart(); $this->duringPost = function () use ($run) { $this->duringPost = null; $this->stopRuntime($run); };
        $this->tick($run); $task = $this->task();
        $this->assertNotNull($task->external_id); $this->assertSame('needs_review', $task->status);
        $this->assertSame('retained', Member::query()->first()->phase); $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites);
        $this->runner()->advance(); $this->assertCount(1, $this->posts); $this->assertSame(0, \App\Models\MachineFailoverBudgetRelease::count());
        $this->assertFalse(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
    }
    public function test_runner_unknown_create_stopped_during_post_stays_for_review_and_never_rotates(): void
    {
        $this->mode = 'unknown_absent'; $run = $this->runtimeStart();
        $this->duringPost = function () use ($run) { $this->duringPost = null; $this->stopRuntime($run); };
        $this->tick($run); $this->assertSame('needs_review', Member::query()->first()->phase);
        $this->assertNull($this->task()->external_id); $this->assertSame('needs_review', $this->task()->status);
        $this->runner()->advance(); $this->assertCount(1, $this->posts); $this->assertSame(1, Attempt::count());
    }
    public function test_runner_recovers_lost_queue_receipts_and_rejects_the_superseded_ticket(): void
    {
        $run = $this->runtimeStart(); $old = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last();
        \App\Models\MachineFailoverRuntime::query()->whereKey($run['id'])->update(['next_dispatch_at' => time() - 1]);
        $this->assertSame(1, $this->runner()->advance()['queued']);
        $next = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last(); $this->assertGreaterThan($old->generation, $next->generation);
        $old->handle($this->runner()); $this->assertSame([], $this->posts);
        $next->handle($this->runner()); $this->assertCount(1, $this->posts);
    }
    public function test_runner_expired_worker_is_fenced_and_recovers_only_the_original_create_intent(): void
    {
        $run = $this->runtimeStart(); $old = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last();
        $this->duringPost = function () use ($run) {
            $this->duringPost = null; \App\Models\MachineFailoverRuntime::query()->whereKey($run['id'])->update(['lease_until' => time() - 1]);
        };
        $old->handle($this->runner()); $this->assertSame('processing', $this->runner()->view(Execution::query()->find($run['id']))['state']);
        $this->runner()->advance(); $new = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last();
        $old->handle($this->runner()); $new->handle($this->runner());
        $this->assertCount(1, $this->posts); $this->assertSame(1, Attempt::count()); $this->assertSame('waiting_initialization', $this->task()->status);
    }
    public function test_runner_deadline_or_revoked_owner_stops_locally_without_new_cloud_intents(): void
    {
        $run = $this->runtimeStart(); Execution::query()->whereKey($run['id'])->update(['deadline_at' => time() - 1]);
        $this->runner()->advance(); $this->assertSame('stopped', $this->runner()->view(Execution::query()->find($run['id']))['state']);
        $this->assertSame([], $this->posts); $this->assertSame(0, Attempt::count());
    }
    public function test_runner_banned_owner_cannot_dispatch_but_another_active_admin_can_stop_the_run(): void
    {
        $run = $this->runtimeStart(); $this->admin->banned = true; $this->admin->save();
        $this->runner()->advance(); $this->assertSame([], $this->posts);
        $this->assertSame('permission_revoked', $this->runner()->view(Execution::query()->find($run['id']))['reason']);
        $this->code('permission_revoked', fn () => $this->stopRuntime($run));
    }
    public function test_runner_stop_invalid_revision_and_request_conflict_do_not_change_or_resume_the_run(): void
    {
        $run = $this->runtimeStart(); $view = $this->runner()->view(Execution::query()->find($run['id']));
        $this->code('runtime_changed', fn () => $this->runner()->stop($run['id'], $view['revision'] + 1, str_repeat('1', 32), $this->admin->id));
        $this->assertNull($this->runner()->view(Execution::query()->find($run['id']))['stop_requested_at']);
        $this->stopRuntime($run);
        $this->code('request_conflict', fn () => $this->runner()->stop($run['id'], 999, str_repeat('1', 32), $this->admin->id));
        $this->assertSame([], $this->posts);
    }
    public function test_runner_stopping_a_prepared_dns_transition_cancels_only_local_unsubmitted_work(): void
    {
        $run = $this->tick($this->runtimeStart()); $this->runtimeReady($run); $run = $this->tick($run);
        $dns = MachineDnsTransition::query()->firstOrFail(); $this->assertSame('prepared', $dns->state);
        $view = $this->stopRuntime($run); $this->assertSame('stopped', $view['state']);
        $this->assertSame('cancelled', $dns->fresh()->state); $this->assertSame('retained', Member::query()->first()->phase);
        $this->assertSame(0, $this->dnsWrites); $this->assertSame($this->fixtures[0]['sourceIp'], $this->fixtures[0]['dns']->fresh()->ip);
    }
    public function test_runner_stop_is_available_with_hard_gates_closed_and_direct_child_jobs_are_fenced(): void
    {
        $run = $this->tick($this->runtimeStart()); $requests = Http::recorded()->count();
        $task = $this->task(); $task->next_check_at = 0; $task->save();
        (new \App\Jobs\MachineProvisionJob($task->id))->handle(app(MachineProvisionService::class));
        $this->assertSame($requests, Http::recorded()->count());
        config(['machine_failover.runner_enabled' => false]); app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        $this->assertSame('stopped', $this->stopRuntime($run)['state']);
        $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }
    public function test_runner_disabling_during_preflight_prevents_a_new_create_boundary(): void
    {
        $run = $this->runtimeStart(); $this->duringPreflight = function () { $this->duringPreflight = null; config(['machine_failover.runner_enabled' => false]); };
        $this->tick($run); $this->assertSame([], $this->posts);
        $view = $this->runner()->view(Execution::query()->find($run['id']));
        $this->assertSame('stopped', $view['state']); $this->assertSame('runner_disabled', $view['reason']);
    }
    public function test_runner_queue_failure_keeps_a_recoverable_ticket_and_hides_transport_errors(): void
    {
        $run = $this->runtimeStart(); $original = Bus::getFacadeRoot();
        $failed = \Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $failed->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('PRIVATE_QUEUE_URL'));
        Bus::swap($failed);
        \App\Models\MachineFailoverRuntime::query()->whereKey($run['id'])->update(['next_dispatch_at' => time() - 1]);
        $this->runner()->advance(); $view = $this->runner()->view(Execution::query()->find($run['id']));
        $this->assertSame('queued', $view['state']); $this->assertSame('queue_unavailable', $view['reason']);
        $this->assertStringNotContainsString('PRIVATE_QUEUE_URL', json_encode($view));
        Bus::swap($original); \App\Models\MachineFailoverRuntime::query()->whereKey($run['id'])->update(['next_dispatch_at' => time() - 1]);
        $this->tick($run); $this->assertCount(1, $this->posts);
    }
    public function test_runner_stop_during_dns_preflight_prevents_the_patch(): void
    {
        $run = $this->tick($this->runtimeStart()); $this->runtimeReady($run); $run = $this->tick($run);
        $this->duringDnsRead = function () use ($run) { $this->duringDnsRead = null; $this->stopRuntime($run); };
        $this->tick($run); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame('cancelled', MachineDnsTransition::query()->first()->state);
        $this->assertSame('retained', Member::query()->first()->phase);
    }
    public function test_runner_stop_during_an_inflight_dns_patch_preserves_uncertainty_without_reversal(): void
    {
        $run = $this->tick($this->runtimeStart()); $this->runtimeReady($run); $run = $this->tick($run);
        $this->duringDnsWrite = function () use ($run) { $this->duringDnsWrite = null; $this->stopRuntime($run); };
        $this->tick($run); $this->assertSame(1, $this->dnsWrites);
        $this->assertSame('needs_review', MachineDnsTransition::query()->first()->state);
        $this->assertSame('needs_review', Member::query()->first()->phase);
        $this->runner()->advance(); $this->assertSame(1, $this->dnsWrites);
        $this->assertSame($this->fixtures[0]['sourceIp'], $this->fixtures[0]['dns']->fresh()->ip);
    }
    public function test_runner_expired_worker_recovers_an_unknown_post_without_creating_or_rotating_again(): void
    {
        $this->mode = 'unknown_success'; $run = $this->runtimeStart();
        $this->duringPost = function () use ($run) { $this->duringPost = null; \App\Models\MachineFailoverRuntime::query()->whereKey($run['id'])->update(['lease_until' => time() - 1]); };
        $this->tick($run); $this->assertNull($this->task()->external_id);
        $this->tick($run); $this->assertNotNull($this->task()->external_id);
        $this->assertCount(1, $this->posts); $this->assertSame(1, Attempt::count());
    }
    public function test_runner_waits_for_an_old_member_lock_without_stopping_or_allocating_again(): void
    {
        $run = $this->runtimeStart(); $member = Member::query()->first();
        $lock = Cache::lock('machine-native:member:' . $member->id, 300); $this->assertTrue($lock->get());
        try {
            $this->tick($run); $view = $this->runner()->view(Execution::query()->find($run['id']));
            $this->assertNull($view['stop_requested_at']); $this->assertSame(0, Attempt::count()); $this->assertSame([], $this->posts);
            $this->assertTrue(DB::table('v2_machine_failover_runtime_event')->where('reason', 'worker_busy')->exists());
        } finally { $lock->release(); }
        $this->tick($run); $this->assertCount(1, $this->posts);
    }
    public function test_runner_stop_request_survives_worker_death_with_execution_disabled(): void
    {
        $run = $this->runtimeStart(); $lock = Cache::lock('machine-native:run:' . $run['id'], 120); $this->assertTrue($lock->get());
        try { $this->assertSame('stopping', $this->stopRuntime($run)['state']); } finally { $lock->release(); }
        config(['machine_failover.runner_enabled' => false]); app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        $result = $this->runner()->advance(true); $this->assertSame(1, $result['stopped']); $this->assertFalse($result['enabled']);
        $this->assertSame('stopped', $this->runner()->view(Execution::query()->find($run['id']))['state']);
        $this->assertSame([], $this->posts); $this->assertSame(0, Attempt::count());
    }
    public function test_runner_early_queue_delivery_cannot_execute_before_its_persisted_due_time(): void
    {
        $run = $this->tick($this->runtimeStart()); $job = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last();
        $before = Http::recorded()->count(); $job->handle($this->runner());
        $this->assertSame($before, Http::recorded()->count()); $this->assertCount(1, $this->posts);
        $view = $this->runner()->view(Execution::query()->find($run['id']));
        foreach (['ticket_hash', 'ticket', 'request_key', 'intent_hash', 'stop_requested_by'] as $secret) $this->assertArrayNotHasKey($secret, $view);
    }
    public function test_runner_scheduler_keeps_local_stop_recovery_separate_from_disabled_execution(): void
    {
        $this->runtimeSchema();
        app()->instance(\Illuminate\Console\Scheduling\EventMutex::class, $this->createMock(\Illuminate\Console\Scheduling\EventMutex::class));
        app()->instance(\Illuminate\Console\Scheduling\SchedulingMutex::class, $this->createMock(\Illuminate\Console\Scheduling\SchedulingMutex::class));
        $backup = $this->createMock(\App\Services\Backup\BackupService::class); $backup->method('settings')->willReturn(['enabled' => false]);
        app()->instance(\App\Services\Backup\BackupService::class, $backup);
        app()->instance(\App\Services\Plugin\PluginManager::class, $this->createMock(\App\Services\Plugin\PluginManager::class));
        app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        foreach ([false, true] as $enabled) {
            config(['machine_failover.runner_enabled' => $enabled]); $schedule = new \Illuminate\Console\Scheduling\Schedule();
            $kernel = new \App\Console\Kernel(app(), $this->createMock(\Illuminate\Contracts\Events\Dispatcher::class));
            (new \ReflectionMethod($kernel, 'schedule'))->invoke($kernel, $schedule);
            $events = array_values(array_filter($schedule->events(), fn ($event) => str_contains($event->command ?? '', 'machines:advance-native-failover')));
            $this->assertCount($enabled ? 2 : 1, $events);
            $this->assertCount(1, array_filter($events, fn ($event) => str_contains($event->command, '--stops-only')));
            foreach ($events as $event) { $this->assertTrue($event->onOneServer); $this->assertTrue($event->withoutOverlapping); }
            $command = new \App\Console\Commands\AdvanceMachineFailover(); $command->setLaravel(app());
            $output = new \Symfony\Component\Console\Output\BufferedOutput();
            $this->assertSame(0, $command->run(new \Symfony\Component\Console\Input\ArrayInput(['--stops-only' => true]), $output));
            $this->assertSame(['enabled' => false, 'queued' => 0, 'stopped' => 0], json_decode($output->fetch(), true));
            $this->assertFalse($this->runner()->advance()['enabled']);
        }
        $this->assertSame([], $this->posts); Bus::assertNotDispatched(\App\Jobs\MachineFailoverRunJob::class);
    }
    public function test_runner_missing_event_schema_never_turns_a_managed_task_into_a_legacy_worker(): void
    {
        $run = $this->tick($this->runtimeStart()); $task = $this->task(); $before = Http::recorded()->count();
        Schema::drop('v2_machine_failover_runtime_event');
        $this->assertSame($run['id'], $this->runner()->managed($task)); $this->assertFalse($this->runner()->workerOwns($task));
        $this->code('runtime_migration_required', fn () => $this->runner()->guard($run['id']));
        (new \App\Jobs\MachineProvisionJob($task->id))->handle(app(MachineProvisionService::class));
        $this->assertSame($before, Http::recorded()->count()); $this->assertFalse($this->runner()->view(Execution::query()->find($run['id']))['available']);
    }
    public function test_runner_missing_payload_marker_cannot_bypass_reverse_task_ownership(): void
    {
        $run = $this->tick($this->runtimeStart()); $task = $this->task(); $payload = $task->payload;
        unset($payload['coordinated_attempt']); $task->payload = $payload; $task->save(); $before = Http::recorded()->count();
        $this->assertSame($run['id'], $this->runner()->managed($task)); $this->assertFalse($this->runner()->workerOwns($task));
        (new \App\Jobs\MachineProvisionJob($task->id))->handle(app(MachineProvisionService::class));
        $this->stopRuntime($run); $this->assertSame('needs_review', Member::query()->first()->phase);
        $this->assertSame($before, Http::recorded()->count());
    }
    public static function brokenProvisionRoutes(): array
    {
        return [
            'missing reverse association' => ['unbound', 'native_lineage_changed'],
            'wrong marker' => ['wrong_marker', 'native_lineage_changed'],
            'null marker' => ['null_marker', 'native_lineage_changed'],
            'superseded attempt' => ['superseded', 'native_lineage_changed'],
            'missing runtime' => ['runtime', 'runtime_migration_required'],
            'missing runtime events' => ['events', 'runtime_migration_required'],
        ];
    }
    #[DataProvider('brokenProvisionRoutes')]
    public function test_runner_blocks_broken_provision_routes_without_using_the_legacy_queue(string $fault, string $reason): void
    {
        $run = $this->tick($this->runtimeStart());
        $task = $this->task(); $task->fill(['next_check_at' => 0])->save();
        $attempt = Attempt::query()->where('task_id', $task->id)->firstOrFail();
        match ($fault) {
            'unbound' => $attempt->update(['task_id' => null]),
            'wrong_marker', 'null_marker' => $task->update(['payload' => array_replace($task->payload,
                ['coordinated_attempt' => $fault === 'null_marker' ? null : (string) Str::uuid()])]),
            'superseded' => Member::query()->whereKey($attempt->execution_member_id)->update(['attempt_id' => null]),
            'runtime' => \App\Models\MachineFailoverRuntime::query()->whereKey($run['id'])->delete(),
            'events' => Schema::drop('v2_machine_failover_runtime_event'),
        };
        $before = $task->fresh()->only(['status', 'reason', 'dispatched_at', 'external_id']);
        $calls = Http::recorded()->count(); $service = app(MachineProvisionService::class);
        self::assertSame(['queued' => 1], $service->advance());
        self::assertSame(['queued' => 0], $service->advance());
        (new \App\Jobs\MachineProvisionJob($task->id))->handle($service);
        Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
        $steps = DB::table('v2_machine_provision_step')->where('task_id', $task->id)->where('state', 'routing_blocked');
        self::assertSame(1, $steps->count());
        self::assertSame($reason, $steps->value('reason'));
        self::assertSame($before, $task->fresh()->only(array_keys($before)));
        self::assertSame($calls, Http::recorded()->count());
    }
    public function test_runner_stop_does_not_cancel_a_dns_transition_with_changed_lineage(): void
    {
        $run = $this->tick($this->runtimeStart()); $this->runtimeReady($run); $run = $this->tick($run);
        $transition = MachineDnsTransition::query()->firstOrFail(); $transition->from_ip = '192.0.2.254'; $transition->save();
        $before = Http::recorded()->count(); $this->stopRuntime($run);
        $this->assertSame('prepared', $transition->fresh()->state); $this->assertSame('needs_review', Member::query()->first()->phase);
        $this->assertSame($before, Http::recorded()->count()); $this->assertSame(0, $this->dnsWrites);
    }
    public function test_runner_recovers_a_crash_after_terminal_run_commit_without_replaying_work(): void
    {
        $run = $this->runtimeStart(); $job = Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class)->last();
        Execution::query()->whereKey($run['id'])->update(['status' => 'needs_review']);
        $this->runner()->advance(); $this->assertSame('finished', $this->runner()->view(Execution::query()->find($run['id']))['state']);
        $job->handle($this->runner()); $this->assertSame([], $this->posts); $this->assertSame(0, Attempt::count());
    }
    public function test_runner_http_stop_and_metadata_require_admin_and_reject_execution_options(): void
    {
        $controller = new \App\Http\Controllers\V2\Admin\Server\MachineFailoverBudgetController();
        foreach (['stop', 'runtime'] as $method) {
            $request = \Illuminate\Http\Request::create('/synthetic', 'POST', ['passed' => true, 'enabled' => true]);
            $request->setUserResolver(fn () => $this->admin);
            $this->assertSame(422, $controller->{$method}($request, $this->runner())->getStatusCode());
            $request->setUserResolver(fn () => new User(['is_admin' => false]));
            try { $controller->{$method}($request, $this->runner()); $this->fail('Expected admin denial.'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) { $this->assertSame(403, $error->getStatusCode()); }
        }
        $this->assertSame([], $this->posts);
    }
    public function test_runner_migration_downgrade_preserves_durable_tickets_and_stop_audit(): void
    {
        $this->runtimeStart(); $this->expectException(\RuntimeException::class);
        (require base_path('database/migrations/2026_11_07_220000_create_machine_failover_runtime.php'))->down();
    }
    public function test_runner_late_readback_cannot_overwrite_a_stop_settled_after_its_lock_expired(): void
    {
        $run = $this->runtimeStart();
        $this->duringInstanceRead = function () use ($run) {
            $this->duringInstanceRead = null;
            Cache::lock('machine-native:run:' . $run['id'], 120)->forceRelease();
            $this->assertSame('stopped', $this->stopRuntime($run)['state']);
        };
        $this->tick($run);
        $this->assertSame('needs_review', $this->task()->status); $this->assertSame('retained', Attempt::query()->first()->status);
        $this->assertSame('retained', Member::query()->first()->phase); $this->assertSame(0, $this->dnsWrites); $this->assertCount(1, $this->posts);
        $bridge = app(MachineFailoverNativeBridge::class);
        $this->code('native_stop_requested', fn () => (new \ReflectionMethod($bridge, 'phase'))->invoke($bridge, Member::query()->first(), 'creating'));
        $this->code('native_stop_requested', fn () => (new \ReflectionMethod($bridge, 'attemptStatus'))->invoke($bridge, Attempt::query()->first(), 'dispatched'));
        $this->assertSame('retained', Attempt::query()->first()->status); $this->assertSame('retained', Member::query()->first()->phase);
    }
    public function test_runner_stop_after_a_simulated_rotation_preserves_the_original_definite_rejection(): void
    {
        $this->mode = 'reject'; $run = $this->tick($this->runtimeStart()); $first = Attempt::query()->firstOrFail();
        $task = Task::query()->findOrFail($first->task_id); $identity = $task->only(['id', 'account_id', 'installation_id', 'status', 'reason', 'evidence']);
        $this->assertSame('rejected', $first->status); $this->assertSame('retry_ready', Member::query()->first()->phase);
        $run = $this->tick($run); $this->stopRuntime($run);
        $this->assertSame('rejected', $first->fresh()->status); $this->assertSame($identity, $task->fresh()->only(array_keys($identity)));
        $this->assertSame('retained', Member::query()->first()->phase); $this->assertCount(2, $this->posts); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(0, Attempt::query()->sum('reserved_cents')); $this->assertSame(0, \App\Models\MachineFailoverBudgetRelease::count());
    }
    public function test_runner_accepts_mysql_object_key_normalization_without_relaxing_pinned_values(): void
    {
        $reorder = function ($value) use (&$reorder) {
            if (!is_array($value)) return $value;
            if (!array_is_list($value)) ksort($value, SORT_STRING);
            return array_map($reorder, $value);
        };
        $roundTrip = function () use ($reorder) {
            foreach ([Execution::class, Member::class, Attempt::class, Task::class] as $model) foreach ($model::query()->get() as $row) {
                $row->payload = $reorder($row->payload); $row->save();
            }
        };
        $run = $this->runtimeStart(); $roundTrip(); $run = $this->tick($run);
        $this->assertCount(1, $this->posts); $roundTrip(); $this->runtimeReady($run); $run = $this->tick($run);
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], $run['members'][0]['reason'] ?? 'no reason');
        $roundTrip(); $run = $this->tick($run); $this->assertSame('completed', $run['status']);
    }
    public function test_replacement_validation_preserves_native_pool_identity_after_json_key_reordering(): void
    {
        $this->advance($this->start()); $task = $this->task(); $attempt = Attempt::query()->firstOrFail();
        $input = ProvisionPlan::normalize($task->payload['plan']); $payload = $attempt->payload;
        $payload['plan']['credential_pool'] = array_reverse($payload['plan']['credential_pool'], true); $attempt->payload = $payload; $attempt->save();
        $member = Member::query()->firstOrFail();
        $result = app(MachineReplacementService::class)->validate($member->plan_id, $input, $task, $attempt->fresh());
        $this->assertSame($member->episode_key, $result['episode_key']); $this->assertCount(1, $this->posts);
    }

    private function automaticAdmission(): array
    {
        $this->runtimeSchema();
        (require base_path('database/migrations/2026_11_08_000000_create_machine_failover_trigger_previews.php'))->up();
        $this->enable(); config(['app.key' => str_repeat('g', 32), 'machine_failover.runner_enabled' => true, 'machine_failover.preview_enabled' => true]);
        $finance = app(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class);
        $finance->shouldReceive('available')->andReturnTrue();
        $finance->shouldReceive('forecast')->andReturn(['state' => 'verified', 'available_cents' => 100000, 'checked_at' => time(), 'valid_until' => time() + 300]);
        $registry = app(MachineFailoverServiceRegistry::class);
        $service = $registry->save(['name' => 'Automatic fixture', 'max_parallel' => 1, 'attempt_limit' => 2, 'monthly_cap_usd' => 400,
            'members' => array_map(fn ($f) => ['policy_id' => $f['policy']->id, 'policy_revision' => 1, 'name' => $f['machine']->name,
                'priority' => $f['machine']->id, 'enabled' => true], $this->fixtures)], $this->admin->id);
        $collected = app(\App\Services\ServerMachine\Cloud\MachineFailoverTriggerPreview::class)->collect();
        $this->assertSame(0, $collected['errors']);
        $pin = ['service_id' => $service['id'], 'service_revision' => 1, 'admin_id' => $this->admin->id,
            'issued_at' => time() - 1, 'expires_at' => time() + 600,
            'context_hash' => $registry->fingerprint($registry->snapshot($service['id'], 1)),
            'release' => $this->release->only(['id', 'component', 'platform', 'version', 'sha256', 'binary_sha256'])];
        config(['machine_failover.admission_enabled' => true, 'machine_failover.admission_authorizations' => [$pin]]);
        $result = app(\App\Services\ServerMachine\Cloud\MachineFailoverAdmission::class)->advance();
        $this->assertSame(1, $result['started'], json_encode($result));
        return app(MachineFailoverNativeBridge::class)->report($result['services'][0]['execution_id'], $this->admin->id);
    }
    public function test_automatic_admission_runs_the_real_bridge_runner_and_signed_receipts_with_mocked_transports(): void
    {
        $run = $this->automaticAdmission();
        $again = app(\App\Services\ServerMachine\Cloud\MachineFailoverAdmission::class)->advance();
        $this->assertSame(1, $again['resumed']); $this->assertSame(1, Execution::count());
        $this->assertSame($run['id'], $again['services'][0]['execution_id']);
        $this->assertCount(1, Bus::dispatched(\App\Jobs\MachineFailoverRunJob::class));
        $run = $this->tick($run); $this->runtimeReady($run); $run = $this->tick($run); $run = $this->tick($run);
        $this->assertSame('completed', $run['status'], json_encode($run));
        $this->assertCount(1, $this->posts); $this->assertSame(1, $this->verifications); $this->assertSame(1, $this->dnsWrites);
        $this->assertSame(1, Attempt::count()); Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
        $this->assertFalse(app()->bound(\App\Services\ServerMachine\Cloud\MachineFailoverLease::class));
    }
    public function test_automatic_authorization_revoked_during_create_preflight_prevents_the_post(): void
    {
        $run = $this->automaticAdmission();
        $this->duringPreflight = function () { $this->duringPreflight = null; config(['machine_failover.admission_authorizations' => []]); };
        $this->tick($run); $this->assertCount(0, $this->posts); $this->assertSame(0, $this->dnsWrites);
        $this->assertSame(1, Execution::count());
        $this->assertSame(0, app(\App\Services\ServerMachine\Cloud\MachineFailoverAdmission::class)->advance()['checked']);
    }
    public function test_automatic_authorization_revoked_during_dns_preflight_prevents_the_patch(): void
    {
        $run = $this->tick($this->automaticAdmission()); $this->runtimeReady($run); $run = $this->tick($run);
        $this->duringDnsRead = function () { $this->duringDnsRead = null; config(['machine_failover.admission_authorizations' => []]); };
        $this->tick($run); $this->assertSame(0, $this->dnsWrites); $this->assertCount(1, $this->posts);
        $this->assertSame(1, Execution::count()); $this->assertSame(1, Attempt::count());
    }
    public function test_archive_digest_change_cannot_reuse_a_native_release_pin(): void
    {
        $run = $this->start(); $this->release->fill(['sha256' => str_repeat('c', 64)])->save(); $run = $this->advance($run);
        $this->assertSame('needs_review', $run['status']); $this->assertSame('release_changed', $run['members'][0]['reason']);
        $this->assertCount(0, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }
}
