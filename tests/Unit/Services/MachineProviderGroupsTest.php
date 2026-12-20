<?php
namespace Tests\Unit\Services;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudGroup as Group;
use App\Models\MachineCloudResource as Resource;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineCloudCatalog;
use App\Services\ServerMachine\Cloud\MachineCloudGroupService;
use App\Services\ServerMachine\Cloud\MachineFailoverCredentials;
use App\Services\ServerMachine\Cloud\MachineFailoverExistingSource;
use App\Services\ServerMachine\Cloud\MachineFailoverPolicyService;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry;
use App\Services\ServerMachine\Cloud\MachineProvisionService;
use App\Services\ServerMachine\Cloud\DigitalOceanProvisionClient;
use App\Services\ServerMachine\Cloud\MachineFailoverObserver;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit;
use App\Services\ServerMachine\Cloud\MachineProvisionLimits;
use App\Services\ServerMachine\Cloud\ProvisionPlan;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

class MachineProviderGroupsTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private Group $group;
    private Account $linode;
    private Account $second;
    private User $admin;
    private ServerMachine $machine;
    private ?string $fault = null;
    private bool $childCredentialRetry = false;
    private bool $replenishCredential = false;
    private bool $preflightRejected = false;
    private bool $legacyPreflight = false;
    private bool $unreachableChild = false;
    private bool $stopDuringCleanup = false;

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpInMemoryDatabase(); $this->bindJsonResponseFactory();
        app()->instance('encrypter', new Encrypter(str_repeat('p', 32), 'AES-256-CBC'));
        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app())); Bus::fake();
        $this->bindTestSettings(['app_url' => 'https://panel.example.test']);
        config(['machine_provision' => require base_path('config/machine_provision.php'),
            'machine_failover' => require base_path('config/machine_failover.php'),
            'machine_acceptance' => require base_path('config/machine_acceptance.php')]);
        foreach (['2026_11_05_170000_create_machine_cloud_tables.php', '2026_11_06_010000_add_machine_cloud_providers.php',
            '2026_11_06_020000_create_machine_cloud_groups.php', '2026_11_05_160000_create_machine_dns_tables.php',
            '2026_11_05_220000_create_machine_provision_tasks.php', '2026_11_06_030000_create_machine_failover_policies.php',
            '2026_11_07_120000_add_provider_groups_to_machine_failover.php'] as $file) (require base_path('database/migrations/' . $file))->up();
        Schema::create('v2_user', function (Blueprint $t) { $t->id(); $t->boolean('is_admin'); $t->boolean('banned')->default(false); $t->timestamps(); });
        Schema::create('v2_server_machine', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('token'); $t->boolean('is_active'); $t->timestamps(); });
        Schema::create('v2_server', function (Blueprint $t) { $t->id(); $t->integer('machine_id'); $t->boolean('enabled'); $t->string('type'); $t->integer('port'); $t->integer('server_port'); });
        $this->admin = User::query()->create(['is_admin' => true]);
        $this->machine = ServerMachine::query()->create(['name' => 'Synthetic isolated', 'token' => 'synthetic-machine-secret', 'is_active' => true]);
        DB::table('v2_server')->insert(['id' => 10, 'machine_id' => $this->machine->id, 'enabled' => true, 'type' => 'hysteria', 'port' => 8443, 'server_port' => 8443]);
        $this->group = app(MachineCloudGroupService::class)->save(['name' => 'Mixed synthetic']);
        $this->linode = $this->account('linode'); $this->second = $this->account('linode');
        $this->account('digitalocean'); $this->account('vultr');
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) {
            $this->assertSame('GET', $request->method());
            if ($this->fault === 'forbidden') return Http::response([], 403);
            if (str_starts_with($this->fault ?? '', 'primary_') && $request->hasHeader('Authorization','Bearer synthetic-never-output-secret'))
                return Http::response([], (int) substr($this->fault,8));
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v4/linode/instances/123') {
                return Http::response(['id' => 123, 'status' => 'running', 'region' => 'sg-sin-2', 'type' => 'g6-standard-2',
                    'created' => '2026-01-01T00:00:00', 'ipv4' => ['8.8.4.4']]);
            }
            $provider = str_contains($request->url(), 'api.linode.com') ? 'linode' : (str_contains($request->url(), 'api.digitalocean.com') ? 'digitalocean' : 'vultr');
            $collections = $this->rows($provider); $key = basename($path);
            $items = $collections[$key] ?? throw new \RuntimeException('Unexpected catalog URL');
            if ($this->fault === 'duplicate') $items[] = $items[0];
            if ($this->fault === 'malformed') $items = ['invalid'];
            if ($this->fault === 'move') Account::query()->whereKey($this->linode->id)->update(['group_revision' => 2]);
            $result = $provider === 'linode' ? ['data' => $items, 'pages' => 1, 'page' => 1, 'results' => count($items)]
                : [$key => $items, 'meta' => ['total' => count($items)]];
            if ($this->fault === 'incomplete') {
                if ($provider === 'linode') $result['pages'] = 4;
                else $result['meta']['total'] = 301;
            }
            if ($this->fault === 'miscount' && $provider !== 'linode') $result['meta']['total'] = 0;
            if ($this->fault === 'next' && $provider === 'digitalocean') $result['links']['pages']['next'] = 'https://untrusted.example.test/next';
            return Http::response($result);
        });
    }

    private function account(string $provider): Account
    {
        return Account::query()->create(['name' => 'Synthetic ' . $provider, 'provider' => $provider, 'revision' => 1,
            'group_id' => $this->group->id, 'group_revision' => 1, 'credentials' => ['api_token' => 'synthetic-never-output-secret']]);
    }
    private function rows(string $provider): array
    {
        return match ($provider) {
            'linode' => ['availability' => [], 'regions' => [['id' => 'sg-sin-2', 'label' => 'Singapore', 'status' => 'ok', 'site_type' => 'core', 'capabilities' => ['Linodes', 'Metadata']],
                ['id' => 'distributed-site', 'label' => 'Distributed', 'status' => 'ok', 'site_type' => 'distributed', 'capabilities' => ['Linodes', 'Metadata']]],
                'types' => [['id' => 'g6-standard-4', 'class' => 'standard', 'vcpus' => 4, 'memory' => 8192, 'disk' => 163840, 'price' => ['monthly' => 48]],
                    ['id' => 'g6-standard-2', 'class' => 'standard', 'vcpus' => 2, 'memory' => 4096, 'disk' => 81920]],
                'images' => [['id' => 'linode/debian12', 'label' => 'Debian 12', 'is_public' => true, 'deprecated' => false, 'status' => 'available', 'capabilities' => ['cloud-init']],
                    ['id' => $this->fault === 'invalid_image_id' ? 'linode/ubuntu..24' : 'linode/ubuntu24.04', 'label' => 'Ubuntu 24.04 LTS',
                        'is_public' => true, 'deprecated' => false, 'status' => 'available', 'capabilities' => ['cloud-init']]]],
            'digitalocean' => ['regions' => [['slug' => 'sgp1', 'name' => 'Singapore', 'available' => true], ['slug' => 'ams3', 'name' => 'Amsterdam', 'available' => true]],
                'sizes' => [['slug' => $this->fault === 'first_instance_catalog' ? 's-1vcpu-2gb' : 's-1vcpu-1gb',
                    'available' => true, 'vcpus' => 1, 'memory' => $this->fault === 'first_instance_catalog' ? 2048 : 1024,
                    'disk' => 25, 'price_monthly' => 6, 'regions' => ['sgp1']]],
                'images' => [['slug' => 'debian-12-x64', 'name' => 'Debian 12', 'public' => true, 'status' => 'available', 'type' => 'base', 'regions' => ['sgp1'], 'min_disk_size' => 10],
                    ['slug' => null, 'name' => 'Private snapshot', 'public' => false]]],
            'vultr' => ['regions' => [['id' => 'sgp', 'city' => 'Singapore']],
                'plans' => [['id' => 'vc2-1c-1gb', 'type' => 'vc2', 'vcpu_count' => 1, 'ram' => 1024, 'disk' => 25, 'monthly_cost' => 5, 'locations' => ['sgp']]],
                'os' => [['id' => 2136, 'name' => 'Debian 12', 'arch' => 'x64', 'family' => 'debian']]],
        };
    }
    private function catalog(string $provider = 'linode', bool $refresh = false): array { return app(MachineCloudCatalog::class)->read($this->group->id, $provider, $refresh); }

    private function enrolledSource(): Resource
    {
        $installation = str_repeat('e', 32);
        $resource = Resource::query()->create(['account_id' => $this->linode->id, 'provider' => 'linode',
            'external_id' => '123', 'label' => 'us1do fixture', 'region' => 'sg-sin-2', 'size' => 'g6-standard-2',
            'provider_created_at' => '2026-01-01T00:00:00Z', 'status' => 'running', 'observed_at' => time(),
            'public_ips' => ['8.8.4.4'], 'machine_id' => $this->machine->id, 'installation_id' => $installation,
            'machine_authority' => hash('sha256', $this->machine->token)]);
        app(MachineAddressInventory::class)->record($this->machine, $installation, ['public_ipv4' => '8.8.4.4'], time());
        return $resource;
    }

    #[DataProvider('catalogCredentialFailures')]
    public function test_catalog_retries_only_an_unusable_group_credential(string $provider, int $status): void
    {
        $backup = $provider === 'linode' ? $this->second : $this->account($provider);
        $backup->fill(['credentials' => ['api_token' => 'catalog-fixture-backup']])->save();
        $this->fault = 'primary_'.$status;
        if (in_array($status, [403,422], true)) {
            $catalog = $this->catalog($provider,true);
            self::assertSame($backup->id,$catalog['source_account_id']);
            self::assertNotEmpty($catalog['images']);
            self::assertSame($catalog,$this->catalog($provider));
            self::assertCount(1,Http::recorded(fn ($r) => $r->hasHeader('Authorization','Bearer synthetic-never-output-secret')));
        } else {
            $this->code($status === 429 ? 'provider_rate_limited' : 'provider_unavailable',fn () => $this->catalog($provider,true));
            Http::assertNotSent(fn ($r) => $r->hasHeader('Authorization','Bearer catalog-fixture-backup'));
        }
    }

    public static function catalogCredentialFailures(): iterable
    {
        foreach (['linode','digitalocean','vultr'] as $provider)
            foreach ([403,422,429,503] as $status) yield "$provider-$status" => [$provider,$status];
    }

    public function test_catalog_skips_a_token_alias_and_never_uses_another_group(): void
    {
        $foreign = $this->account('linode');
        $foreign->update(['credentials'=>['api_token'=>'outside-fixture-token'],
            'group_id'=>app(MachineCloudGroupService::class)->save(['name'=>'Outside fixture group'])->id]);
        $this->fault='primary_403';
        $this->code('provider_forbidden', fn () => $this->catalog('linode',true));
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => $r->hasHeader('Authorization','Bearer outside-fixture-token'));
    }
    public function test_existing_source_can_use_grouped_replacement_template_without_changing_source(): void
    {
        $resource = $this->enrolledSource();
        $review = app(MachineFailoverExistingSource::class)->inspect($this->machine->id);
        $input = array_replace($this->input($this->catalog()), ['isolation_confirmed' => false,
            'dns_credential_id' => null, 'dns_hostname' => '', 'existing_source_proof' => $review['proof']]);
        $saved = app(MachineFailoverPolicyService::class)->save($input, $this->admin->id);
        $this->assertTrue($saved['existing_source_draft']);
        $this->assertSame($this->group->id, $saved['credential_group_id']);
        $this->assertSame('g6-standard-4', $saved['size']);
        $this->assertSame('g6-standard-2', $resource->fresh()->size);
        $this->assertSame(str_repeat('e', 32), $resource->fresh()->installation_id);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET'); Bus::assertNothingDispatched();
    }

    public function test_service_detail_reuses_source_policy_and_updates_template_atomically(): void
    {
        config(['machine_provision.supported_sizes' => ['g6-standard-4'],
            'machine_provision.providers.digitalocean.sizes' => ['s-1vcpu-1gb'], 'machine_provision.providers.vultr.sizes' => ['vc2-1c-1gb']]);
        $resource = $this->enrolledSource(); $bound = $resource->fresh()->getRawOriginal();
        (require base_path('database/migrations/2026_11_07_140000_create_machine_failover_services.php'))->up();
        $sources = app(MachineFailoverExistingSource::class); $policies = app(MachineFailoverPolicyService::class);
        $registry = app(MachineFailoverServiceRegistry::class);
        $input = array_replace($this->input($this->catalog()), ['name' => 'Legacy source', 'size' => 'g6-standard-2', 'failure_threshold' => 4,
            'isolation_confirmed' => false, 'dns_credential_id' => null, 'dns_hostname' => '', 'existing_source_proof' => $sources->inspect($this->machine->id)['proof']]);
        $original = $policies->save($input, $this->admin->id);
        $target = $registry->save(['name' => 'Source service'], $this->admin->id);
        $request = ['service_id' => $target['id'], 'expected_revision' => 1, 'policy' => $input + ['id' => $original['id'], 'expected_revision' => 1]];
        $absent = $request; $absent['policy']['size'] = 'g6-no-such-plan';
        $this->code('provider_template_mismatch', fn () => $registry->addSourceMember($absent, $this->admin->id));
        $this->assertSame(1, Policy::query()->findOrFail($original['id'])->revision);
        $this->assertSame([], $registry->overview()['services'][0]['members']);
        $request['policy']['size'] = 'g6-standard-4';
        $stale = $request; $stale['policy']['expected_revision'] = 2;
        $this->code('config_changed', fn () => $registry->addSourceMember($stale, $this->admin->id));
        $result = $registry->addSourceMember($request, $this->admin->id);
        $this->assertSame(2, $result['revision']); $this->assertCount(1, $result['members']);
        $this->assertSame($original['id'], $result['members'][0]['policy_id']);
        $this->assertSame(2, $result['members'][0]['policy_revision']);
        $this->assertTrue($result['members'][0]['policy_current']);
        $saved = Policy::query()->findOrFail($original['id']);
        $this->assertSame(1, Policy::query()->count()); $this->assertSame($original['slot'], $saved->slot);
        $this->assertSame('Legacy source', $saved->name); $this->assertSame(4, $saved->failure_threshold);
        $this->assertSame('g6-standard-4', $saved->size); $this->assertSame($bound, $resource->fresh()->getRawOriginal());
        $other = $registry->save(['name' => 'Other service'], $this->admin->id);
        $request['service_id'] = $other['id']; $request['policy']['expected_revision'] = 2;
        $this->code('member_in_use', fn () => $registry->addSourceMember($request, $this->admin->id));
        $this->assertSame(2, $saved->fresh()->revision);
        $overview = $policies->overview();
        foreach (['linode','digitalocean','vultr'] as $provider)
            self::assertTrue($overview['replacement_templates'][$provider]['credential_catalog']);
        $this->assertFalse($result['execution_enabled']); $this->assertFalse($result['dns_cutover']);
        $this->assertSame(0, Task::query()->count());
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET'); Bus::assertNothingDispatched();
    }
    public function test_shared_machine_can_keep_an_independent_pending_template_without_execution_rights(): void
    {
        foreach (['2026_11_07_140000_create_machine_failover_services', '2026_12_03_230000_scope_failover_members_to_independent_policies',
            '2026_12_03_230001_add_failover_pending_member_templates'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $registry = app(MachineFailoverServiceRegistry::class);
        $resource = $this->enrolledSource();
        $source = array_replace($this->input($this->catalog()), ['name' => 'A', 'isolation_confirmed' => false]);
        $service = $registry->save(['name' => 'shared'], $this->admin->id);
        $a = $registry->addSourceMember(['service_id' => $service['id'], 'expected_revision' => 1, 'policy' => $source], $this->admin->id, true);
        $a = $registry->overview()['services'][0];
        $request = ['service_id' => $service['id'], 'expected_revision' => $a['revision'], 'mode' => 'template',
            'policy' => array_replace($this->input($this->catalog('digitalocean')), ['isolation_confirmed' => false, 'name' => 'B'])];
        $before = $resource->fresh()->getRawOriginal(); $requests = count(Http::recorded());
        $saved = $registry->addSourceMember($request, $this->admin->id, true);
        [$b] = $saved['pending_members'];
        self::assertSame($request['policy']['size'], $b['policy']['size']);
        self::assertArrayNotHasKey('catalog_fingerprint', $b['policy']);
        self::assertSame($a['revision'], $saved['revision']);
        self::assertSame($a['members'], $saved['members']);
        self::assertSame([$b], $registry->addSourceMember($request, $this->admin->id, true)['pending_members']);
        $edit = $request + ['pending_id' => $b['id'], 'pending_revision' => 1];
        $forged = $edit; $forged['policy']['id'] = $a['members'][0]['policy_id'];
        $this->code('invalid_policy', fn () => $registry->addSourceMember($forged, $this->admin->id, true));
        $invalid = $request; $invalid['policy']['image'] = 'unknown';
        $this->code('provider_template_mismatch', fn () => $registry->addSourceMember($invalid, $this->admin->id, true));
        $other = $registry->save(['name' => 'another service'], $this->admin->id);
        $this->code('member_in_use', fn () => $registry->addSourceMember(array_replace($request,
            ['service_id' => $other['id'], 'expected_revision' => 1]), $this->admin->id, true));
        $edit['policy']['name'] = 'B2';
        self::assertSame(2, $registry->addSourceMember($edit, $this->admin->id, true)['pending_members'][0]['revision']);
        $this->code('config_changed', fn () => $registry->addSourceMember($edit, $this->admin->id, true));
        $this->code('config_changed', fn () => $registry->addSourceMember(array_replace($edit, ['mode' => 'discard']), $this->admin->id, true));
        self::assertSame(1, Policy::query()->count()); self::assertSame(0, Task::query()->count());
        self::assertSame($before, $resource->fresh()->getRawOriginal()); self::assertSame($requests, count(Http::recorded()));
        $after = $registry->addSourceMember(array_replace($edit, ['mode' => 'discard', 'pending_revision' => 2]), $this->admin->id, true);
        self::assertNull($after['pending_members']); self::assertSame($a['members'], $after['members']); Bus::assertNothingDispatched();
    }

    public function test_pool_schedule_fifty_due_services_once_and_skip_disabled(): void
    {
        foreach (['2026_11_07_140000_create_machine_failover_services','2026_12_03_000001_create_machine_failover_service_auto'] as $file)
            (require base_path("database/migrations/$file.php"))->up();
        config(['queue.connections.redis_failover_operator'=>['driver'=>'redis']]);
        $due = time()-100;
        foreach (range(1,51) as $id) {
            DB::table('v2_machine_failover_service')->insert(['id'=>$id,'name'=>'svc-'.$id,
                'updated_by'=>1,'created_at'=>$due,'updated_at'=>$due]);
            DB::table(MachineFailoverServiceAuto::TABLE)->insert(['service_id'=>$id,'enabled'=>$id!==51,
                'admin_id'=>1,'generation'=>1,'service_revision'=>1,'changed_at'=>$due,'next_check_at'=>$due-$id]);
        }
        $job = \App\Jobs\MachineFailoverServiceAutoCheckJob::class;
        for ($i=1;$i<=6;++$i) {
            app(MachineFailoverServiceAuto::class)->schedule();
            self::assertCount(min(50,10*$i),Bus::dispatched($job));
        }
        self::assertSame(range(50,1), Bus::dispatched($job)->pluck('service')->all());
        self::assertCount(50,Bus::dispatched($job)->pluck('ticket')->unique());
        self::assertSame(['redis_failover_operator'],Bus::dispatched($job)->pluck('connection')->unique()->values()->all());
        $row = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',50);
        $ticket = $row->first()->scan_ticket;
        $now = now()->timestamp;
        $row->update(['next_check_at'=>$now+2]);
        DB::enableQueryLog();
        $auto = app(MachineFailoverServiceAuto::class);
        $auto->check(50,1,$ticket);
        $claim = collect(DB::getQueryLog())->first(fn ($q) =>
            str_starts_with($q['query'],'update') && in_array($ticket,$q['bindings'],true));
        DB::disableQueryLog();
        self::assertGreaterThanOrEqual($now+180,$claim['bindings'][1]);
        $read = fn () => DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',50)->first();
        $finished = $read();
        self::assertSame(50, $finished->service_id);
        self::assertNull($finished->scan_ticket);
        self::assertLessThan($now+180,$finished->next_check_at);
        $auto->check(50,1,$ticket);
        self::assertEquals($finished,$read());
    }

    public function test_pool_slots_scope_dns_legacy_exclusion_and_revision(): void
    {
        foreach (['2026_11_18_000000_create_machine_failover_handover_grants',
            '2026_11_18_010000_add_machine_failover_handover_receipts',
            '2026_12_07_000002_create_machine_failover_pool'] as $file) {
            (require base_path("database/migrations/$file.php"))->up();
        }
        $pool = \App\Services\ServerMachine\Cloud\MachineFailoverPool::class;
        $grant = \App\Models\MachineFailoverHandoverGrant::class;
        self::assertSame(['parallelism'=>5,'revision'=>1],$pool::settings());
        $reserve = fn ($id,$host) => DB::transaction(fn () => $pool::reserve($id,$host));
        $admit = function ($id,$host) use ($reserve,$grant) {
            $slot = $reserve($id,$host);
            return $grant::create(['id'=>(string)\Illuminate\Support\Str::uuid(),'service_id'=>$id,'service_revision'=>1,
                'admin_id'=>1,'release'=>[],'context_hash'=>str_repeat('1',64),'evidence_sha256'=>bin2hex(random_bytes(32)),
                'writer_slot'=>$slot['slot'],'issued_at'=>time(),'expires_at'=>time()+60,
                'stop_receipt'=>['managed_record_id'=>'fixture-'.$id,'pool'=>$slot]]);
        };
        $a = $admit(1,'a.example.test');
        $this->code('handover_slot_held',fn ()=>$reserve(2,'A.example.test.'));
        $this->code('handover_slot_held',fn ()=>$reserve(1,'b.example.test'));
        foreach (range(2,5) as $id) $admit($id,"$id.example.test");
        $this->code('handover_slot_held',fn ()=>$reserve(6,'f.example.test'));
        $pool::configure(2,1,1);
        $this->code('config_changed',fn ()=>$pool::configure(5,1,1));
        $this->code('invalid_pool_settings',fn ()=>$pool::configure(11,2,1));
        self::assertSame(5,$grant::whereNotNull('writer_slot')->count());
        $grant::where('service_id','>',1)->update(['writer_slot'=>null]);
        self::assertSame(3,$reserve(6,'f.example.test')['slot']);
        $a->update(['writer_slot'=>1,'stop_receipt'=>[]]);
        $this->code('handover_slot_held',fn ()=>$reserve(6,'f.example.test'));
    }

    public function test_pool_processes_drain_before_reuse_and_replace_only_missing_slots(): void
    {
        $pool = new \App\Services\ServerMachine\Cloud\MachineFailoverWorkerPool();
        $children = [];
        $start = function ($id) use (&$children) {
            return $children[] = new class($id) {
                public bool $alive=true;
                public array $signals=[];
                public function __construct(public int $slot) {}
                public function isRunning(): bool { return $this->alive; }
                public function signal($signal): void { $this->signals[]=$signal; }
            };
        };
        $pool->resize(5,$start);
        $pool->resize(2,$start);
        $pool->resize(2,$start);
        self::assertSame([[],[],[15],[15],[15]],array_column($children,'signals'));
        $pool->resize(5,$start);
        self::assertCount(5,$children);
        $children[3]->alive=false;
        $pool->resize(5,$start);
        self::assertSame([1,2,3,4,5,4],array_column($children,'slot'));
    }

    public static function firstScans(): array { return [['lost_receipt'], ['disabled_during_preflight'], ['lost_lock'], ['ready'], ['receipt_review'], ['member_a_set'],
        'waiting sibling and unavailable source do not suppress a new child'=>['blocked_peer'],
        'locked source observation does not suppress a new child'=>['locked_source'],
        'first member resumes after a preflight 422'=>['first_preflight_422'],
        'first member never rotates after a create 422'=>['first_create_422'],
        'first failure confirmed while disabled then retry'=>['first_cleanup'],
        'fresh first build gets the released slot before a retry'=>['first_cleanup_peer'],
        'pool_planned_inherited_cleanup'=>['member_a_set',false,false,true,true,'aliyun',false,true],
        'admin stops child during cleanup'=>['member_a_set',false,false,true,true,'aliyun',false,true,true],
        'automatic child cleanup before yielding to sibling'=>['member_a_set',true,false,false,false,'aliyun',false,true],
        'planned child from healthy source with service automation disabled'=>['member_a_set',false,false,false,true],
        'planned child retries a proven absent droplet'=>['member_a_set',false,false,false,true,'aliyun',true],
        'automatic child retries a proven absent droplet with one candidate slot'=>['member_a_set',false,false,false,false,'aliyun',true],
        'automatic child sleeps then resumes with a replenished group'=>['member_a_set',false,false,false,false,'aliyun',true,false,false,true],
        'automatic child resumes after a preflight 422 with a new token'=>['member_a_set',false,false,false,false,'aliyun',true,false,false,true,'attached'],
        'automatic child resumes a released legacy preflight 422 without a second create'=>['member_a_set',false,false,false,false,'aliyun',true,false,false,true,'released'],
        'planned child with automation enabled and inherited DNS slots'=>['member_a_set',false,false,true,true],
        'rotate inherited member with explicit dual-stack slots'=>['member_a_set',true],
        'first publication into existing dual-stack layout'=>['member_a_set',false,true],
        'cloudflare first publication into existing dual-stack layout'=>['member_a_set',false,true,false,false,'cloudflare'],
        'linsg11 existing two members, one default A, no deployment allowlist'=>['member_a_set',false,true,true,false,'aliyun',false,false,false,false,'',true],
        'linsg11 both members checked before first enrollment'=>['member_a_set',true,true,true,false,'aliyun',false,false,false,false,'',true],
        'linsg11 stale dual stack and lost response'=>['member_a_set',false,true,true,false,'aliyun',false,false,false,false,'',true,'stale'],
        'linsg11 fill missing and keep exact match'=>['member_a_set',false,true,true,false,'aliyun',false,false,false,false,'',true,'missing'],
        'linsg11 unknown create never repeats'=>['member_a_set',false,true,true,false,'aliyun',false,false,false,false,'',true,'unknown'],
        'linsg11 cloudflare update and keep other records'=>['member_a_set',false,true,true,false,'cloudflare',false,false,false,false,'',true,'stale'],
        'cloudflare record set enrollment without a service allowlist'=>['member_a_set',false,true,true,false,'cloudflare',false,false,false,false,'',true],
        'first publication with only the enrolled anchor'=>['member_a_set',false,true,true]]; }

    #[DataProvider('firstScans')]
    public function test_auto_scan_bootstraps_a_preexisting_child_without_a_failed_source(string $scenario,bool $paired=false,bool $firstInLayout=false,bool $onlyAnchor=false,bool $manual=false,string $dnsProvider='aliyun',bool $retryCredential=false,bool $cleanup=false,bool $stopDuringCleanup=false,bool $replenish=false,string $preflight='',bool $enroll=false,string $enrollmentCase=''): void
    {
        $this->preflightRejected = $preflight !== '';
        $this->legacyPreflight = $preflight === 'released';
        $this->unreachableChild = $cleanup;
        $this->stopDuringCleanup = $stopDuringCleanup;
        if (!$manual && ($cleanup || $retryCredential)) {
            (require base_path('database/migrations/2026_11_18_000000_create_machine_failover_handover_grants.php'))->up();
            (require base_path('database/migrations/2026_12_07_000002_create_machine_failover_pool.php'))->up();
        }
        if ($manual && $onlyAnchor) {
            (require base_path('database/migrations/2026_12_03_000004_create_global_cloud_instance_cleanup.php'))->up();
            Schema::table('v2_server', fn (Blueprint $t) => $t->string('host')->nullable());
        }
        if ($cleanup) config(['app.key'=>str_repeat('a',32)]);
        $this->childCredentialRetry = $retryCredential && !$this->preflightRejected;
        $this->replenishCredential = $replenish;
        if ($retryCredential && !$replenish) $this->account('digitalocean')->update(['credentials'=>['api_token'=>'child-fixture-backup']]);
        if ($scenario === 'member_a_set')
            (require base_path('database/migrations/2026_12_04_180000_add_failover_member_ipv6.php'))->up();
        foreach (['2026_11_07_140000_create_machine_failover_services', '2026_12_03_230000_scope_failover_members_to_independent_policies',
            '2026_12_03_230001_add_failover_pending_member_templates', '2026_12_03_000001_create_machine_failover_service_auto',
            '2026_12_03_000003_add_machine_failover_check_timing', '2026_11_07_160000_create_machine_credential_health',
            '2026_11_06_040000_create_machine_failover_observations'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        if ($retryCredential) {
            foreach (Account::where('provider','digitalocean')->get() as $credential)
                DB::table('v2_machine_cloud_identity')->insert(['account_id'=>$credential->id,'provider'=>'digitalocean',
                    'credential_key'=>app(\App\Services\ServerMachine\Cloud\MachineCloudCredentialHealth::class)->credentialKey($credential),
                    'identity_key'=>hash('sha256','fixture-account-'.$credential->id),'verified_at'=>time(),'checked_at'=>time()]);
        }
        if ($scenario === 'receipt_review')
            (require base_path('database/migrations/2026_12_04_000001_add_failover_member_auto_enrollment.php'))->up();
        config(['machine_failover.operator_enabled' => true,
            'queue.connections.redis_failover' => ['driver' => 'redis', 'retry_after' => 90, 'block_for' => null]]);
        $registry = app(MachineFailoverServiceRegistry::class);
        $resource = $this->enrolledSource();
        $service = $registry->save(['name' => '123'] + (($retryCredential || $cleanup) && !$manual ? ['attempt_limit'=>1] : []), $this->admin->id);
        $sid = $service['id'];
        $a = $registry->addSourceMember(['service_id' => $sid, 'expected_revision' => 1,
            'policy' => array_replace($this->input($this->catalog()), ['name' => 'original', 'isolation_confirmed' => false])], $this->admin->id, true);
        (require base_path('database/migrations/2026_11_09_180000_create_machine_failover_dns_sets.php'))->up();
        $time = ['created_at' => time(), 'updated_at' => time()];
        $set = DB::table('v2_machine_failover_dns_set')->insertGetId($time + ['service_id' => $sid, 'credential_id' => 99,
            'credential_revision' => 1, 'provider' => $dnsProvider, 'zone' => $dnsProvider === 'cloudflare' ? str_repeat('c',32) : 'example.test', 'zone_name' => 'example.test',
            'hostname' => 'original.example.test', 'scope' => str_repeat('f',64), 'ttl' => 600, 'updated_by' => $this->admin->id]);
        DB::table('v2_machine_failover_dns_slot')->insert($time + ['set_id' => $set,'member_id' => $a['members'][0]['id'],
            'type' => 'A', 'line' => 'default', 'marker' => 'keli-set-'.str_repeat('c',48)]);
        $original = $resource->fresh()->getRawOriginal(); $scope = $registry->snapshot($sid, $a['revision']);
        self::assertCount(1, $scope['dns_sets'][0]['slots']);
        $this->fault = 'first_instance_catalog';
        $request = ['service_id' => $sid, 'expected_revision' => $a['revision'], 'mode' => 'template',
            'policy' => array_replace($this->input($this->catalog('digitalocean')), ['isolation_confirmed' => false, 'name' => '1231'])];
        if ($scenario === 'member_a_set') $request['policy']['create_ipv6'] = $manual;
        if (str_starts_with($scenario, 'first_cleanup')) {
            $request['policy']['daily_limit'] = 3;
            config(['app.key'=>str_repeat('z',32)]);
        }
        if ($cleanup || $retryCredential || $scenario === 'first_preflight_422') $request['policy']['daily_limit'] = 1;
        $child = $registry->addSourceMember($request, $this->admin->id, true)['pending_members'][0];
        if ($scenario === 'blocked_peer') {
            $waiting = $child;
            $waiting['id'] = (string)\Illuminate\Support\Str::uuid();
            $waiting['policy']['name'] = 'waiting';
            $waiting['policy']['credential_group_id'] = 99999;
            $svc = \App\Models\MachineFailoverService::findOrFail($sid);
            $svc->pending_members = [$waiting,$child];
            $svc->save();
        }
        foreach (['2026_11_06_050000_create_machine_acceptance_tables', '2026_06_12_000002_create_v2_server_machine_release_table',
            '2026_07_14_000001_add_binary_sha256_to_server_machine_release'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $binary = str_repeat('b', 64);
        config(['machine_provision.new_machine_version' => 'v0.1.392']);
        $release = \App\Models\ServerMachineRelease::query()->create(['version' => 'v1', 'binary_sha256' => $binary, 'sha256' => $binary,
            'component' => 'kelinode-rs', 'platform' => 'linux-x86_64', 'manifest_path' => 'synthetic', 'archive_path' => 'synthetic', 'is_default' => true]);
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $sid);
        $tick = function (int $generation = 1) use ($auto, $sid) {
            $ticket = bin2hex(random_bytes(16));
            $auto->update(['next_check_at' => time() + 180, 'scan_ticket' => $ticket]);
            app(MachineFailoverServiceAuto::class)->check($sid, $generation, $ticket);
        };
        $tick(); self::assertSame(0, Task::query()->count());
        $auto->update(['enabled' => true, 'generation' => 1, 'service_revision' => $a['revision'], 'context_hash' => $registry->fingerprint($scope)]);
        $observer = $this->createMock(MachineFailoverObserver::class);
        $checked = []; $failedChild = null;
        $observer->method('latestRegistered')->willReturnCallback(function ($id) use (&$checked, &$failedChild, $scenario) {
            $checked[] = $id;
            if ($scenario === 'blocked_peer') throw new CloudException('source_identity_unverified');
            if ($scenario === 'locked_source') throw new \Illuminate\Contracts\Cache\LockTimeoutException();
            return ['state' => $id === $failedChild ? 'failed' : 'healthy', 'threshold_reached' => $id === $failedChild];
        });
        app()->instance(MachineFailoverObserver::class, $observer);
        $limits = $this->getMockBuilder(MachineProvisionLimits::class)->onlyMethods(['assertDispatch'])->getMock();
        $limits->method('assertDispatch')->willReturnCallback(fn ($acct, $task) => $limits->assertAvailable($acct, $task->id));
        app()->instance(MachineProvisionLimits::class, $limits);
        $provider = $this->getMockBuilder(DigitalOceanProvisionClient::class)->onlyMethods(['preflight','create','instance','reconcile'])->getMock();
        app()->instance(DigitalOceanProvisionClient::class, $provider);
        $seen = 0; $remote = ['external_id' => '789', 'provider_created_at' => '2026-01-02T00:00:00Z', 'public_ips' => ['8.8.8.8'], 'status' => 'running'];
        $preflights = 0;
        $provider->method('preflight')->willReturnCallback(function () use ($auto, $scenario, &$preflights) {
            $preflights++;
            if ($scenario === 'first_preflight_422' && $preflights === 1)
                throw new \App\Services\ServerMachine\Cloud\CloudRequestFailure(
                    app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('digitalocean','GET',422));
            if ($scenario === 'disabled_during_preflight' && (int) (clone $auto)->value('generation') === 1)
                $auto->update(['enabled' => false, 'generation' => 2]);
            if ($scenario === 'lost_lock') {
                // A competing worker committed dispatch after this worker had already read the queued task.
                Task::query()->whereNull('dispatched_at')->update(['dispatched_at' => time(), 'status' => 'dispatching']);
            }
        });
        $provider->method('create')->willReturnCallback(function ($account, $request, $since) use (&$seen, $scenario, $remote, $manual) {
            self::assertTrue(MachineFailoverOperatorPermit::allowsCreate($account, $request, $since));
            self::assertFalse(MachineFailoverOperatorPermit::allowsCreate($account, $request, $since));
            self::assertSame(['sgp1','s-1vcpu-2gb','debian-12-x64'], [$request['region'],$request['size'],$request['image']]);
            self::assertSame($scenario !== 'member_a_set' || $manual,$request['ipv6']);
            $seen++; if ($scenario === 'lost_receipt') throw new CloudException('outcome_uncertain');
            if ($scenario === 'first_create_422') throw new \App\Services\ServerMachine\Cloud\CloudRequestFailure(
                app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('digitalocean','POST',422));
            return $seen === 1 ? $remote : ['external_id'=>'791','public_ips'=>['8.8.8.9']] + $remote;
        });
        $provider->method('reconcile')->willReturn($remote); $provider->method('instance')->willReturn($remote);
        $tick();
        self::assertSame(1, Task::query()->count(), (string) (clone $auto)->value('blocker'));
        self::assertSame($release->id, Task::query()->sole()->payload['agent_release']['id']);
        $task = Task::query()->sole();
        self::assertSame($child['id'], $task->payload['pending_source']['id']);
        if ($scenario === 'locked_source') {
            // This fixture has a DNS set but no writer authorization. The
            // actionable issue outranks the lock timeout on the original source.
            self::assertContains($scope['members'][0]['policy_id'], $checked);
            self::assertSame('automatic_dns_not_authorized', (clone $auto)->value('blocker'));
            $tick(); $tick();
            self::assertSame(1,$seen);
            self::assertSame($task->id,Task::query()->sole()->id);
            return;
        }
        if ($scenario === 'blocked_peer') {
            self::assertSame('source_identity_unverified',(clone $auto)->value('blocker'));
            [$left,$right] = $svc->refresh()->pending_members;
            self::assertSame($waiting,$left);
            self::assertSame($task->id,$right['first_task_id']);
            self::assertSame(1,$seen);
        }
        if (in_array($scenario,['first_preflight_422','first_create_422'],true)) {
            $posted = $scenario === 'first_create_422';
            self::assertSame($posted, $task->dispatched_at !== null);
            self::assertSame($posted ? 'needs_review' : 'failed',$task->status);
            self::assertSame((int)$posted, Task::query()->creationAttempts()->count());
            $this->account('digitalocean'); // Duplicate token invalidates the catalog, but cannot wake the task.
            $reads = Http::recorded()->count();
            $tick(); $tick();
            self::assertSame($reads,Http::recorded()->count());
            self::assertSame(1,$preflights);
            self::assertSame(1,Task::count());
            $next = $this->account('digitalocean');
            $next->update(['credentials'=>['api_token'=>'new-first-test-key']]);
            $tick(); $tick();
            self::assertSame(1,$seen);
            self::assertSame($posted ? 1 : 2,Task::count());
            self::assertSame($posted ? $task->account_id : $next->id,Task::whereNotNull('dispatched_at')->sole()->account_id);
            self::assertSame($posted ? 1 : 2,$preflights);
            return;
        }
        if ($scenario === 'disabled_during_preflight') {
            self::assertNull($task->dispatched_at); self::assertSame(0, $seen);
            $tick(2); self::assertSame(0, $seen);
            $auto->update(['enabled' => true, 'generation' => 3]);
            $tick(3); self::assertSame('789', $task->fresh()->external_id, json_encode([$task->fresh()->status, $task->fresh()->reason, (clone $auto)->first()])); self::assertSame(1, $seen);
        } elseif ($scenario === 'lost_lock') {
            self::assertNotNull($task->dispatched_at); $tick(); $tick();
            self::assertSame(0, $seen); self::assertSame('789', $task->fresh()->external_id);
        } else {
            self::assertSame(1, $seen, json_encode([$task->status,$task->reason,$task->evidence]));
            self::assertSame($scenario === 'lost_receipt' ? null : '789', $task->external_id);
            Bus::assertDispatched(\App\Jobs\MachineFailoverFirstInstanceJob::class, fn ($job) =>
                $job->taskId === $task->id && $job->connection === 'redis_failover' && $job->queue === 'machine_failover_operator');
            $this->code('task_active', fn () => $registry->addSourceMember($request + ['pending_id' => $child['id'], 'pending_revision' => 1], $this->admin->id));
            $task->fill(['next_check_at' => 0])->save();
            $job = new \App\Jobs\MachineFailoverFirstInstanceJob($task->id);
            self::assertSame(['redis_failover','machine_failover_operator'], [$job->connection, $job->queue]);
            $job->handle(app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class));
            $tick(); $tick();
            self::assertSame('789', $task->fresh()->external_id); self::assertSame(1, $seen);
        }
        self::assertSame(1, Task::query()->count()); self::assertSame($scope, $registry->snapshot($sid, $a['revision']));
        self::assertSame($original, $resource->fresh()->getRawOriginal()); Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
        self::assertFalse(config('machine_provision.allow_live')); self::assertFalse(config('machine_acceptance.allow_dns'));
        if (!in_array($scenario, ['ready','receipt_review','member_a_set','first_cleanup'], true)) return;
        // The existing source and the new child use one panel machine but independent installation IDs and credentials.
        $policy = Policy::query()->findOrFail($a['members'][0]['policy_id']);
        $source = $this->history($policy, $this->linode, 'accepted');
        $source->fill(['external_id' => $resource->external_id, 'installation_id' => $resource->installation_id, 'provider_created_at' => $resource->provider_created_at,
            'payload' => ['plan' => ['provider' => 'linode', 'account_id' => $this->linode->id,
                'credential_pool' => ['provider' => 'linode', 'group_id' => $this->group->id]]]])->save();
        $owned = \App\Models\MachineOwnedInstance::query()->create(['policy_id' => $policy->id, 'policy_revision' => $policy->revision,
            'active_policy_id' => $policy->id, 'installation_id' => $source->installation_id, 'resource_id' => $resource->id, 'ip' => '8.8.4.4',
            'task_id' => $source->id, 'status' => 'active', 'version' => 'v1', 'binary_sha256' => $binary, 'release_id' => $release->id]);
        $oldOwned = $owned->fresh()->getRawOriginal();
        DB::table('v2_server')->delete();
        $now = time(); $secret = bin2hex(random_bytes(32)); $ip = '8.8.8.8';
        $task->refresh()->fill(['callback_hash' => hash('sha256', $secret), 'dispatched_at' => $now - 20])->save();
        self::assertTrue($task->payload['candidate_probe']);
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $secret, 'succeeded'));
        $report = ['installation_id' => $task->installation_id, 'at' => $now, 'ips' => [['ip' => $ip, 'observed' => false]],
            'entry_probe'=>['state'=>'ready','checked_at'=>$now,'candidate_session'=>str_repeat('1',32),'candidate_elapsed_seconds'=>90],
            'runtime' => ['binary_sha256' => $binary, 'version' => 'v1', 'observation_session' => str_repeat('1',32),
                'configured_nodes' => [], 'observation_uptime' => 100],
            'report_streak' => ['at' => [$now-10,$now-5,$now], 'uptime'=>100, 'ipv4' => $ip]];
        $inventory = $this->createMock(MachineAddressInventory::class);
        app()->instance(MachineAddressInventory::class, $inventory);
        if (str_starts_with($scenario, 'first_cleanup')) {
            $this->firstFailure($task,$report,$remote,$inventory,$tick,$auto,$sid,$scenario === 'first_cleanup_peer');
            self::assertSame(2,$seen);
            self::assertSame($oldOwned,$owned->fresh()->getRawOriginal());
            self::assertSame($original,$resource->fresh()->getRawOriginal());
            return;
        }
        $probeState = 'reachable';
        $inventory->method('probes')->willReturnCallback(function () use ($task,$now,$ip,&$probeState) {
            return [$task->installation_id => ['status' => $probeState, 'checked_at' => $now,'valid_until'=>$now+120,
                'address_installation_id' => $task->installation_id,'addresses' => [$ip => ['status' => $probeState]]]];
        });
        if ($scenario === 'receipt_review') {
            (require base_path('database/migrations/2026_11_18_000000_create_machine_failover_handover_grants.php'))->up();
            $task->refresh()->fill(['status' => 'needs_review', 'reason' => 'reports_timeout', 'bootstrap_at' => $now-3, 'deadline_at' => $now-2, 'finished_at' => $now-1])->save();
            $pin = $task->payload['pending_source']; $next=$task->installation_id; $origin=$owned->installation_id;
            $review = app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class);
            $open=fn ($external) => $review->openReceiptReview($task->id,$external,$sid,$child['id'],$this->admin->id);
            $this->code('initial_source_scope_changed', fn () => $open('999'));
            $open('789');
            $this->code('initial_source_scope_changed', fn () => $open('789'));
            $expired = clone $task->fresh();
            $proof=$expired->evidence; $proof['first_receipt_review']['until']=$now-1; $expired->evidence=$proof;
            self::assertFalse($review::reviewActive($expired,$pin));
            $redis = $this->reportRedis();
            $conflict=\App\Services\ServerMachine\Cloud\MachineFailoverReportConflict::class;
            $conflict::observe($redis,$this->machine->id,180,[$origin,$next]);
            $old=[$origin=>['installation_id'=>$origin,'at'=>$now]]; $private=$old;
            $publish=function ($packet) use ($conflict,$redis,$next,&$private) {
                $private=$conflict::mergeReports($redis,$this->machine,$private,fn () => [$next=>$packet],$next);
            };
            $publish(['installation_id'=>$origin]+$report); self::assertSame($old,$private);
            $publish(['ips'=>[['ip'=>'8.8.4.4','observed'=>false]]]+$report); self::assertSame($old,$private);
            $third=str_repeat('a',32); $conflict::observe($redis,$this->machine->id,180,[$origin,$next,$third]);
            $conflict::observe($redis,$this->machine->id,180,[$origin,$next]); $publish($report); self::assertSame($old,$private);
            unset($redis->map['state:conflict:'.$this->machine->id.':ambiguous']);
            $two=$report; array_shift($two['report_streak']['at']); $publish($two);
            $read=function () use ($conflict,$redis,&$private) {return $conflict::workerReports($redis,$this->machine,fn ()=>$private);};
            self::assertSame([], $read());
            self::assertSame([], MachineFailoverOperatorPermit::pending(['id'=>'wrong']+$pin,$read));
            self::assertSame([$next=>$two], MachineFailoverOperatorPermit::pending($pin,$read));
            self::assertSame($old[$origin],$private[$origin]);
            $inventory->method('snapshots')->willReturnCallback(fn () => [$this->machine->id=>$read()]);
            $tick(); self::assertSame('needs_review',$task->fresh()->status);
            $publish($report); $probeState='unreachable'; $tick();
            self::assertSame('needs_review',$task->fresh()->status); self::assertSame(1,$seen);
            $probeState='reachable';
        } else {
            $inventory->method('snapshots')->willReturn([$this->machine->id => [$task->installation_id => $report]]);
        }
        app(\App\Services\ServerMachine\Cloud\MachineInstanceOwnership::class)->assertExclusive($policy);
        $tick();
        self::assertSame('accepted', $task->fresh()->status, json_encode([$task->fresh()->reason, $auto->value('blocker'), $task->fresh()->evidence]));
        if ($scenario==='receipt_review') {
            self::assertSame($now-2,$task->fresh()->deadline_at);
            self::assertSame('reports_timeout',$task->fresh()->evidence['first_receipt_review']['old_reason']);
            self::assertSame($report['report_streak']['at'],$task->fresh()->evidence['first_report_times']);
            self::assertSame(['ready'=>true,'agent'=>'fresh','nodes'=>'not_bound'],$task->fresh()->evidence['reports']);
        }
        $accepted = \App\Models\MachineFailoverMember::query()->where('service_id',$sid)->where('name','1231')->sole();
        self::assertSame($scope,$registry->snapshot($sid,$a['revision']));
        $checked = [];
        $tick(); self::assertSame(1, $seen); self::assertSame(2, Task::query()->count()); self::assertSame(2, Resource::query()->count());
        if ($scenario === 'receipt_review') {
            self::assertTrue($accepted->enabled);
            $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid)->sole();
            self::assertSame('automatic_dns_not_authorized',$prefs->blocker);
            self::assertTrue((bool)$prefs->enabled);
            self::assertEqualsCanonicalizing([$policy->id,$accepted->policy_id],$checked);
            $packet = ['at' => time()] + $report;
            $publish($packet);
            $reader = \App\Services\ServerMachine\Cloud\MachineFailoverAcceptedReports::class;
            self::assertSame([], $read());
            self::assertSame([], $reader::forObservation($policy->id, $read));
            self::assertSame([$next=>$packet], $reader::forObservation($accepted->policy_id, $read));
            self::assertSame($old[$origin],$private[$origin]);
            self::assertSame([$next=>$packet], $reader::forDnsObservation($accepted->policy_id, $read));
            self::assertSame([], $reader::forDnsObservation($policy->id, $read));
            self::assertNull($reader::reading());
            $bad = $packet; $bad['runtime']['binary_sha256'] = str_repeat('0',64); $publish($bad);
            self::assertSame([$next=>$packet], $reader::forObservation($accepted->policy_id, $read));
            $this->assertIndependentMonitoring($sid,$owned,$accepted,$inventory,$private,$packet);
            $conflict::observe($redis,$this->machine->id,180,[$origin,$next,str_repeat('f',32)]);
            self::assertSame([], $reader::forObservation($accepted->policy_id, $read));
            self::assertSame([], $reader::forMonitoring($accepted->policy_id, $read));
            $failedChild = $accepted->policy_id; $checked = []; $tick();
            self::assertSame('replacement_evidence_changed', DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid)->value('blocker'));
            self::assertEqualsCanonicalizing([$policy->id,$accepted->policy_id],$checked);
            self::assertSame(1,$seen); self::assertSame(2,Task::query()->count());
            $auto->update(['enabled'=>false]); $checked = []; $tick(); self::assertSame([], $checked);
        } else {
            self::assertFalse($accepted->enabled);
            self::assertSame([$policy->id],$checked);
            (require base_path('database/migrations/2026_12_04_000001_add_failover_member_auto_enrollment.php'))->up();
            $join = fn ($external) => app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class)
                ->joinAccepted($sid, $accepted->id, $task->id, $external, 1);
            $this->code('initial_source_scope_changed', fn () => $join('wrong'));
            $probeState = 'unreachable';
            $this->code('ipv4_not_verified', fn () => $join('789'));
            $probeState = 'reachable';
            self::assertFalse($accepted->fresh()->enabled);
            $tick(); self::assertTrue($accepted->fresh()->enabled);
            $joined = $accepted->fresh()->getRawOriginal();
            $join('789'); self::assertSame($joined,$accepted->fresh()->getRawOriginal());
            self::assertSame($scope,$registry->snapshot($sid,$a['revision']));
            $checked = []; $tick(); self::assertEqualsCanonicalizing([$policy->id,$accepted->policy_id],$checked);
            if ($scenario === 'member_a_set') $this->enableMemberASet($sid,$scope,$owned,$release,$firstInLayout,$manual);
            if ($firstInLayout) {
                $this->exerciseFirstPublication($sid,$scope,$accepted,$task->fresh(),$owned,$tick,$report,$onlyAnchor,$enroll,$paired,$enrollmentCase);
                self::assertSame($oldOwned,$owned->fresh()->getRawOriginal());
                self::assertSame(1,$seen);
                return;
            }
            $afterPublish = function () use ($sid,$scope,$accepted,$auto,$registry) {
                $set = $scope['dns_sets'][0]; $anchor = $set['slots'][0]['member_id'];
                self::assertSame('501', DB::table(\App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::TABLE)->sole()->record_id);
                // This legacy fixture has no TTL receipt migration. Adding slots must
                // not also introduce an unrelated, unconfirmed change from 600 to 1.
                DB::table('v2_machine_failover_dns_set')->where('id',$set['id'])->update(['revision'=>$set['revision']+1]);
                $saved = \App\Models\MachineFailoverDnsSet::query()->findOrFail($set['id']);
                DB::table(\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::SETTINGS)->insert([
                    'set_id'=>$saved->id,'enabled'=>true,'generation'=>1,'admin_id'=>$this->admin->id,
                    'scope_hash'=>\App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence::hash(
                        $saved->only(['id','service_id','revision','credential_id','credential_revision','provider','zone','hostname','ttl']))]);
                foreach ([[$anchor,'AAAA'],[$accepted->id,'A'],[$accepted->id,'AAAA']] as [$owner,$type])
                    \App\Models\MachineFailoverDnsSlot::create(['set_id'=>$set['id'],'member_id'=>$owner,'line'=>'default','type'=>$type,'marker'=>'keli-set-'.bin2hex(random_bytes(24))]);
                $auth = $registry->latestSnapshot($sid);
                self::assertSame('501',$auth['member_dns_scope']['owners'][$accepted->id]);
                self::assertEmpty(config('machine_failover.member_a_sets'));
                self::assertTrue(\App\Services\ServerMachine\Cloud\MachineMemberDnsExecutionScope::allowsChild($auth,$accepted));
                $hash = $registry->fingerprint($auth);
                DB::table('v2_machine_failover_managed_record')->where('service_id',$sid)->update(['context_hash'=>$hash]);
                $auto->update(['context_hash'=>$hash]);
            };
            $this->exerciseNoDnsRotation($sid,$accepted->fresh(),$task,$owned,$report,$tick,$paired ? $afterPublish : null,$manual,$onlyAnchor);
            if ($cleanup) return;
            if ($scenario === 'member_a_set') {
                $publication = DB::table(\App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::TABLE)->sole();
                self::assertSame($accepted->id,(int)$publication->member_id);
                self::assertSame('501',$publication->record_id);
                self::assertSame(\App\Models\MachineOwnedInstance::query()->where('active_policy_id',$accepted->policy_id)->sole()->ip,$publication->published_ip);
            }
            $accepted->fresh()->update(['enabled'=>false]);
            $this->code($manual && !$onlyAnchor ? 'config_changed' : ($paired ? 'member_dns_scope_changed' : 'ownership_mismatch'), fn () => $join('789'));
        }
        if (!$paired && !$manual) self::assertSame($scope, $registry->snapshot($sid, $a['revision']));
        self::assertSame($oldOwned, $owned->fresh()->getRawOriginal()); self::assertSame($original, $resource->fresh()->getRawOriginal());
        app(\App\Services\ServerMachine\Cloud\MachineInstanceOwnership::class)->assertExclusive($policy);
        self::assertNull(\App\Models\MachineFailoverService::query()->findOrFail($sid)->pending_members);
        self::assertSame(0, DB::table('v2_machine_owned_dns')->count()); Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
    }

    private function firstFailure(Task $task,array $report,array $remote,$inventory,callable $tick,$auto,int $sid,bool $freshPeer): void
    {
        $this->bindTestSettings(['app_url'=>'https://panel.example.test','server_entry_probe_enable'=>true,
            'server_entry_probe_interval'=>5,'server_entry_probe_targets'=>['1.1.1.1','9.9.9.9']]);
        $config = app(\App\Services\ServerMachine\MachineEntryProbe::class)->configuration();
        $clock = new class extends \App\Services\ServerMachine\Cloud\MachineCandidateRetry {
            public int $at;
            protected function clock(): int { return $this->at; }
        };
        app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateRetry::class,$clock);
        $client = $this->createMock(\App\Services\ServerMachine\Cloud\MachineCandidateCleanupClient::class);
        $client->expects(self::exactly(3))->method('inspect')->willReturnOnConsecutiveCalls($remote,null,null);
        $client->expects(self::once())->method('delete')->willReturnCallback(function($candidate,$guard) use ($task) {
            self::assertSame([$task->id,'789'],[$candidate->id,$candidate->external_id]);
            $guard();
            throw new CloudException('outcome_uncertain');
        });
        app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateCleanupClient::class,$client);
        $task->refresh()->update(['created_at'=>time()-151,'dispatched_at'=>time()-150]);
        $ip = '8.8.8.8';
        $inventory->method('snapshots')->willReturnCallback(function () use ($task,$clock,$config,$ip,$report) {
            $at = $clock->at;
            $probe = ['schema'=>1,'revision'=>$config['revision'],'checked_at'=>$at,'state'=>'ready',
                'targets'=>array_map(fn ($t)=>['id'=>$t['id'],'status'=>'unreachable','source_ip'=>$ip],$config['targets']),
                'failed_target_attempts'=>3,'source_failures'=>[$ip=>2],'consecutive_failures'=>2] + $report['entry_probe'];
            return [$task->machine_id=>[$task->installation_id=>['at'=>$at, 'entry_probe'=>$probe,'entry_probe_updated_at'=>$at,
                'report_streak'=>['at'=>[$at-8,$at-4,$at],'uptime'=>100,'ipv4'=>$ip]] + $report]];
        });
        $inventory->method('probes')->willReturnCallback(fn () => [$task->installation_id=>['configured_targets'=>count($config['targets']),
            'checked_at'=>$clock->at,'valid_until'=>$clock->at+120,'status'=>'unreachable','address_installation_id'=>$task->installation_id,
            'addresses'=>[$ip=>['status'=>'unreachable']]]]);
        $base = time()-72;
        $pending = fn () => \App\Models\MachineFailoverService::findOrFail($sid)->pending_members[0];
        foreach ([0,25,55,60] as $offset) {
            $clock->at=$base+$offset;
            $task->refresh()->update(['next_check_at'=>0]);
            $tick();
            $journal=$task->fresh()->payload['auto_candidate_cleanup'] ?? [];
            self::assertSame($offset===60?'confirming':'observing',$journal['state']??null,
                json_encode([$task->fresh()->status,$task->fresh()->reason,$journal,$auto->value('blocker')]));
        }
        $this->code('candidate_cleanup_unconfirmed', fn ()=>$clock->assertCleanupClear($sid));
        $auto->update(['enabled'=>false,'generation'=>2]);
        $task->refresh()->update(['next_check_at'=>0]);
        config(['queue.connections.redis_failover_operator'=>config('queue.connections.redis_failover')]);
        $scheduler = app(MachineFailoverServiceAuto::class);
        $scheduler->schedule();
        $scheduler->schedule();
        $job = Bus::dispatched(\App\Jobs\MachineFailoverFirstInstanceJob::class)
            ->filter(fn ($ticket) => $ticket->confirmationOnly && $ticket->taskId === $task->id)->sole();
        self::assertSame('redis_failover_operator',$job->connection);
        $worker=app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class);
        $job->handle($worker); $job->handle($worker);
        self::assertCount(1,$task->fresh()->payload['auto_candidate_cleanup']['absent_at']);
        self::assertSame($task->id,$pending()['first_task_id']);
        $clock->at+=10;
        $job->handle($worker);
        $proof=$clock->confirmedChild($task->fresh());
        self::assertCount(2,$proof['absent_at']);
        self::assertArrayNotHasKey('first_task_id',$pending());
        self::assertSame($task->id,$pending()['retry_after_task']);
        $clock->assertCleanupClear($sid);
        $auto->update(['enabled'=>true,'generation'=>3]);
        $clock->at=$proof['retry_at']-1;
        $tick(3);
        self::assertArrayNotHasKey('first_task_id',$pending());
        $clock->at++;
        DB::beginTransaction();
        try {
            $closed = $task->fresh();
            $payload = $closed->payload;
            $payload['auto_candidate_cleanup']['absent_at'][1]--;
            $closed->update(['payload'=>$payload]);
            $this->code('candidate_cleanup_unconfirmed', fn () => $clock->confirmedChild($closed->fresh()));
            $tick(3);
            self::assertSame('candidate_cleanup_unconfirmed', DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid)->first()->blocker);
            self::assertArrayNotHasKey('first_task_id', $pending());
        } finally { DB::rollBack(); }
        if ($freshPeer) {
            $service = \App\Models\MachineFailoverService::findOrFail($sid);
            $retry = $pending();
            $peer = ['id'=>(string)\Illuminate\Support\Str::uuid(), 'revision'=>1,
                'policy'=>['name'=>'fresh-sibling'] + $retry['policy']];
            $service->update(['pending_members'=>[$retry,$peer]]);
            self::assertSame(1,$service->max_parallel);
            $tick(3); $tick(3);
            [$waiting,$issued] = $service->refresh()->pending_members;
            self::assertSame($retry,$waiting);
            self::assertNotEmpty($issued['first_task_id'] ?? null,(string)$auto->value('blocker'));
            self::assertSame($peer['id'], Task::findOrFail($issued['first_task_id'])->payload['pending_source']['id']);
            self::assertSame(1,Task::where('slot',$task->slot)->count());
            return;
        }
        $tick(3); $tick(3);
        self::assertNotEmpty($pending()['first_task_id'] ?? null,(string)$auto->value('blocker'));
        self::assertNotSame($task->id,$pending()['first_task_id']);
        self::assertSame(2,Task::where('slot',$task->slot)->count());
    }

    private function reportRedis(): \Illuminate\Redis\Connections\Connection
    {
        return new class extends \Illuminate\Redis\Connections\Connection {
            public array $map=[];
            public function createSubscription($channels,\Closure $callback,$method='subscribe') {}
            public function command($method,array $parameters=[]) { return match ($method) {
                'get' => $this->map[$parameters[0]]??false,'setex' => $this->map[$parameters[0]]=$parameters[2],
                default => throw new \LogicException('unexpected Redis operation')}; }
        };
    }

    private function panelDnsRead(callable $read): mixed
    {
        $console=new \ReflectionProperty(app(),'isRunningInConsole');
        $wasConsole=$console->getValue(app());
        try {
            $console->setValue(app(),false);
            return $read();
        } finally {
            $console->setValue(app(),$wasConsole);
            self::assertNull(\App\Services\ServerMachine\Cloud\MachineFailoverAcceptedReports::reading());
        }
    }

    private function exerciseDnsAdoption($sid,$scope,$task,$anchor,$scan,$report,$set,$base,$rid,$scenario): void
    {
        (require base_path('database/migrations/2026_12_05_010000_track_managed_dns_ttl.php'))->up();
        $sync=\App\Services\ServerMachine\Cloud\MachineDnsEnrollmentSync::class;
        $v6=\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class;
        $a=\App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::class;
        $managed=\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class;
        $auto=DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid);
        DB::table($v6::SETTINGS)->where('set_id',$set->id)->update(['enabled'=>true]);
        $source=Task::findOrFail($anchor->task_id);
        $source->update(['slot'=>'admitted-source','evidence'=>['ipv4_probe'=>'reachable']]);
        Policy::whereKey($anchor->policy_id)->update(['slot'=>$source->slot,'isolation_confirmed'=>true]);
        $registry=app(MachineFailoverServiceRegistry::class);
        $auto->update(['context_hash'=>$registry->fingerprint($registry->latestSnapshot($sid))]);
        $expected=[$anchor->ip,'2606:4700::1113',$report['report_streak']['ipv4'],'2606:4700::1114'];
        // DNS reads the next report after admission, not the sample used to admit the child.
        $report['at']=time();
        $reports=[];
        foreach ([[$source,$anchor->resource_id,0],[$task,$task->evidence['first_resource_id'],2]] as [$t,$resource,$start]) {
            $ips=array_slice($expected,$start,2);
            $t->update(['public_ips'=>$ips]);
            Resource::whereKey($resource)->update(['public_ips'=>json_encode($ips)]);
            $reports[$t->installation_id]=['installation_id'=>$t->installation_id,'ips'=>array_map(fn($ip)=>['ip'=>$ip,'observed'=>false],$ips)]+$report;
        }
        $inventory=$this->createMock(MachineAddressInventory::class);
        if ($scenario==='stale') {
            // The private report store only exposes the verified installation for the requested policy.
            $redis=$this->reportRedis();
            $conflict=\App\Services\ServerMachine\Cloud\MachineFailoverReportConflict::class;
            $conflict::observe($redis,$this->machine->id,180,array_keys($reports));
            $read=function () use ($conflict,$redis,&$reports) {
                return $conflict::workerReports($redis,$this->machine,fn()=>$reports);
            };
            self::assertSame([],$read());
            $inventory->method('snapshots')->willReturnCallback(fn()=>[$this->machine->id=>$read()]);
        } else {
            $inventory->method('snapshots')->willReturn([$this->machine->id=>$reports]);
        }
        app()->instance(MachineAddressInventory::class,$inventory);
        $class=\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class;
        $admission=$this->getMockBuilder($class)->setConstructorArgs([app(\App\Services\ServerMachine\Cloud\MachineFailoverExecutionGate::class)])
            ->onlyMethods(['pinSources','acceptedReportSince'])->getMock();
        $admission->method('acceptedReportSince')->willReturn($report['at']-10);
        $admission->method('pinSources')->willReturnCallback(fn($s)=>[$s['members'][0]['id']=>$admission->sourcePin(Policy::findOrFail($anchor->policy_id),$anchor)]);
        app()->instance($class,$admission);

        $manual=[['id'=>$rid(505),'content'=>'1.1.1.1','marker'=>'manual']+$base,
            ['id'=>$rid(506),'content'=>'9.9.9.9','line'=>'telecom']+$base];
        $rows=$scenario!=='stale' ? [['id'=>$rid(501),'content'=>$expected[2]]+$base] : [
            ['id'=>$rid(500),'content'=>'104.64.216.248','ttl'=>600]+$base,
            ['id'=>$rid(501),'content'=>'104.64.215.157']+$base,
            ['id'=>$rid(502),'type'=>'AAAA','content'=>'2600:3c15::2000:76ff:fe05:307f']+$base,
            ['id'=>$rid(503),'type'=>'AAAA','content'=>'2600:3c15::2000:b5ff:fe45:9c73']+$base];
        array_push($rows,...$manual);
        $writes=[];
        $provider=$this->createMock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
        $provider->method('inspectRecordSet')->willReturnCallback(function () use (&$rows) {return array_reverse($rows);});
        $provider->method('entryDomainWrite')->willReturnCallback(function ($credential,$wire,$action,$writer) use (&$rows,&$writes,$rid,$scenario) {
            $writer->consume($credential,$wire,$action);
            $before=$action['before'];
            $id=$before['id'] ?? $rid(510+count($writes));
            app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetProvider::class)->mutation($wire,$action,$before['id'] ?? null);
            $i=$before ? array_search($id,array_column($rows,'id'),true) : count($rows);
            self::assertSame($before,$rows[$i] ?? null);
            self::assertNotContains($id,$writes);
            $writes[]=$id;
            $rows[$i]=['id'=>$id,'marker'=>$wire['provider']==='aliyun' ? '' : $action['after']['marker']]+$action['after'];
            if ($scenario!=='missing' && count($writes)===1) throw new \App\Services\ServerMachine\Dns\DnsException('dns_outcome_unknown');
            return $id;
        });
        app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class,$provider);
        $operator=app(\App\Services\ServerMachine\Cloud\MachineFailoverOperator::class);
        $review=fn()=>$this->panelDnsRead(fn()=>$operator->reviewEnrollment($sid,$scope['service']['revision'],$set->id,$set->revision,$this->admin->id));
        $enroll=fn($v)=>$this->panelDnsRead(fn()=>$operator->enroll($sid,$v['confirmation'],$this->admin->id));
        $view=$review();
        self::assertSame($expected,array_column($view['changes'],'address'));
        if ($scenario==='stale') {
            $members=array_column($view['changes'],'member_id');
            self::assertSame([$members[0],$members[0],$members[2],$members[2]],$members);
            self::assertNotSame($members[0],$members[2]);
            self::assertSame(['A','AAAA','A','AAAA'],array_column($view['changes'],'type'));
            // Losing one verified reporter leaves two old AAAAs for a single target. Never guess.
            $saved=$reports;
            $reports[$source->installation_id]['at']=time()-181;
            $this->code('enrollment_ambiguous',$review);
            $reports=$saved;
            $reports[$task->installation_id]['installation_id']=$source->installation_id;
            $this->code('enrollment_ambiguous',$review);
            $reports=$saved;
            self::assertNull($sync::pending($sid));
            self::assertSame([],$writes);
        }
        self::assertSame(2,$view['preserved']);
        self::assertSame($scenario!=='stale' ? ['create','create','keep','create'] : array_fill(0,4,'update'),array_column($view['changes'],'action'));
        $rows[0]['ttl']++;
        $this->code('managed_dns_scope_changed',fn()=>$enroll($view));
        $rows[0]['ttl']--;
        self::assertSame(['managed'=>false,'pending'=>true],$enroll($view));
        self::assertSame(['managed'=>false,'pending'=>true],$enroll($view));
        if ($scenario==='missing') {
            $rows[1]['ttl']++;
            $scan();
            self::assertSame('managed_dns_scope_changed',$auto->value('blocker'));
            self::assertNull($sync::pending($sid));
            $rows[1]['ttl']--;
            $this->code('managed_dns_scope_changed',fn()=>$enroll($view));
            $switch=fn($generation,$enabled)=>app(MachineFailoverServiceAuto::class)
                ->configure($sid,$scope['service']['revision'],$generation,$enabled,$this->admin->id);
            $switch(1,false);
            $off=$review();
            self::assertFalse($off['automatic']);
            self::assertSame(['managed'=>false,'pending'=>true],$enroll($off));
            $scan(2);
            self::assertFalse((bool)$auto->value('enabled'));
            \Illuminate\Support\Facades\Cache::put(\App\Services\ServerMachine\Cloud\MachineFailoverQueue::OPERATOR_HEARTBEAT,str_repeat('b',32),60);
            $switch(2,true);
            $scan=fn()=>$scan(3);
        }
        self::assertNull(app($managed)->find($sid));
        self::assertSame([],$writes);
        $scan();
        if ($scenario==='unknown') {
            $scan(); $scan();
            self::assertSame('entry_write_unconfirmed',$auto->value('blocker'));
            self::assertCount(1,$writes);
            self::assertNull(app($managed)->find($sid));
            self::assertNotNull($sync::pending($sid));
            self::assertNull($auto->value('binding_id'));
            return;
        }
        if ($scenario==='stale') {
            self::assertSame('dns_outcome_unknown',$auto->value('blocker'));
            self::assertCount(1,$writes);
            self::assertNull($auto->value('binding_id'));
            $scan();
        }
        self::assertNull($sync::pending($sid)?->id,(string)$auto->value('blocker'));
        self::assertSame(app($managed)->find($sid)->id,$auto->value('binding_id'));
        $snapshot=app(MachineFailoverServiceRegistry::class)->latestSnapshot($sid);
        app(MachineFailoverServiceAuto::class)->replacementAuthority($snapshot,$this->admin->id,$auto->value('binding_id'));
        $check=$this->panelDnsRead(fn()=>app(\App\Services\ServerMachine\Cloud\MachineFailoverDnsInspection::class)->inspect(
            $sid,$scope['service']['revision'],$set->id,$set->revision,$this->admin->id));
        $inspected=[...$check['rows'],...$check['ipv6_rows']];
        self::assertSame(array_fill(0,4,'match'),array_column($inspected,'state'),json_encode($inspected));
        app($v6)->check($set->id,1);
        app($v6)->check($set->id,1);
        self::assertNull(DB::table($v6::SETTINGS)->where('set_id',$set->id)->value('blocker'));
        $scan();
        self::assertCount($scenario==='missing' ? 3 : 4,$writes);
        self::assertEqualsCanonicalizing([...$expected,'1.1.1.1','9.9.9.9'],array_column($rows,'content'));
        self::assertSame([$set->ttl],array_values(array_unique(array_column($rows,'ttl'))));
        foreach ($manual as $record) self::assertContains($record,$rows);
        self::assertSame($expected[2],DB::table($a::TABLE)->sole()->published_ip);
        self::assertEqualsCanonicalizing([$expected[1],$expected[3]],DB::table($v6::RECORDS)->where('state','verified')->pluck('address')->all());
    }

    private function enableMemberASet($sid,$scope,$anchor,$release,bool $customInventory=false,bool $manual=false): void
    {
        foreach (['2026_12_01_000000_create_machine_failover_managed_records','2026_12_04_120000_create_failover_member_a_publications',
            '2026_11_07_180000_create_machine_failover_native_journal'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $set = $scope['dns_sets'][0];
        DB::table('v2_machine_dns_credential')->insert(['id'=>99,'name'=>'synthetic','provider'=>$set['provider'],'credentials'=>'unused',
            'revision'=>1,'created_at'=>time(),'updated_at'=>time()]);
        $pin = ['id'=>'500','set_id'=>$set['id'],'set_revision'=>$set['revision'],'member_id'=>$set['slots'][0]['member_id'],
            'hostname'=>$set['hostname'],'credential_id'=>99,'credential_revision'=>1,'ttl'=>600,
            'remark_hash'=>hash('sha256','original'),'slot_marker'=>$set['slots'][0]['marker']];
        if ($set['provider'] === 'cloudflare') $pin = ['id'=>sprintf('%032x',500),'provider'=>'cloudflare','zone'=>$set['zone']]+$pin;
        $binding = \App\Models\MachineFailoverManagedRecord::query()->create(['id'=>(string)Str::uuid(),'service_id'=>$sid,'active_service_id'=>$sid,
            'service_revision'=>$scope['service']['revision'],'admin_id'=>$this->admin->id,'enrolled_at'=>time(),
            'context_hash'=>app(MachineFailoverServiceRegistry::class)->fingerprint($scope),'proof_hash'=>str_repeat('c',64),
            'payload'=>['pin'=>$pin,'release'=>$release->fresh()->only(['id','version','sha256','binary_sha256'])]]);
        DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid)->update(['binding_id'=>$binding->id]);
        $admission = $this->getMockBuilder(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)
            ->setConstructorArgs([app(\App\Services\ServerMachine\Cloud\MachineFailoverExecutionGate::class)])->onlyMethods(['pinSources'])->getMock();
        $admission->method('pinSources')->willReturn([$pin['member_id']=>['instance'=>['id'=>$anchor->id],'addresses'=>['A'=>$anchor->ip]]]);
        app()->instance(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class,$admission);
        if ($customInventory) return;
        $rows = [['id'=>'500','hostname'=>$set['hostname'],'type'=>'A','line'=>'default','ttl'=>600,'marker'=>'original',
            'content'=>$anchor->ip,'proxied'=>false,'locked'=>false]];
        $client = $this->createMock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
        $client->method('inspectRecordSet')->willReturnCallback(function () use (&$rows) { return $rows; });
        $client->expects(self::exactly($manual || $this->unreachableChild ? 1 : 2))->method('publishMemberA')->willReturnCallback(function ($c,$s,$a,$publisher) use (&$rows) {
            $publisher->consume($c,$s,$a);
            self::assertSame(isset($rows[1]) ? 'update' : 'create',$a['kind']);
            if (isset($rows[1])) self::assertSame('501',$a['before']['id']);
            $rows[1] = ['id'=>'501','marker'=>''] + $a['after'];
            return '501';
        });
        app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class,$client);
    }

    private function exerciseFirstPublication($sid,$scope,$child,$task,$anchor,callable $scan,array $report,bool $onlyAnchor,bool $enroll,bool $paired,string $enrollmentCase): void
    {
        foreach (['2026_11_09_200000_create_machine_dns_set_runtime','2026_11_18_000000_create_machine_failover_handover_grants','2026_11_18_010000_add_machine_failover_handover_receipts',
            '2026_12_04_233000_track_inherited_member_a'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $registry = app(MachineFailoverServiceRegistry::class);
        $publisher = \App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::class;
        $ipv6 = \App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class;
        $set = \App\Models\MachineFailoverDnsSet::query()->sole();
        $binding = \App\Models\MachineFailoverManagedRecord::query()->sole();
        $pin = $binding->payload['pin'];
        $ledger = DB::table($publisher::TABLE);
        $cf = $set->provider === 'cloudflare';
        $ttl = $cf ? 120 : 1;
        $rid = fn (int $n) => $cf ? sprintf('%032x',$n) : (string)$n;
        $slots=$enroll ? [] : [[$pin['member_id'],'AAAA']];
        if ($enroll && $paired) $slots[]=[$child->id,'A'];
        if ($enroll) $set->update(['hostname'=>'linsg11.'.$set->zone_name]);
        if (!$onlyAnchor) {
            $p = Policy::findOrFail($child->policy_id)->replicate(); $p->slot='existing-peer'; $p->save();
            $peer = $child->fresh()->replicate(); $peer->policy_id=$p->id; $peer->save();
            $ledger->insert(['member_id'=>$peer->id,'service_id'=>$sid,'record_id'=>$rid(501),'task_id'=>'previous-task','verified_at'=>time(),
                'scope_hash'=>\App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence::hash($publisher::scope($pin)),
                'published_ip'=>'9.9.9.9','desired_ip'=>'9.9.9.9']);
            array_push($slots,[$peer->id,'A'],[$peer->id,'AAAA']);
        } else {
            $pin['ttl']=$ttl; $binding->update(['payload'=>['pin'=>$pin]+$binding->payload]);
        }
        foreach ($slots as [$owner,$type])
            \App\Models\MachineFailoverDnsSlot::create(['set_id'=>$set->id,'member_id'=>$owner,'line'=>'default','type'=>$type,'marker'=>'keli-set-'.bin2hex(random_bytes(24))]);
        $set->update(['ttl'=>$ttl,'revision'=>$set->revision+1]);
        $settings = DB::table($ipv6::SETTINGS)->where('set_id',$set->id);
        $settings->insert(['set_id'=>$set->id,'scope_hash'=>$ipv6::scope($set),'enabled'=>false,'generation'=>1,'admin_id'=>$this->admin->id]);
        if ($enroll) $binding->delete();
        $context = $registry->fingerprint($registry->latestSnapshot($sid));
        if (!$enroll) $binding->update(['context_hash'=>$context]);
        $auto=DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid);
        $auto->update(['context_hash'=>$context,'binding_id'=>$enroll ? null : $binding->id]);
        $base=['hostname'=>$set->hostname,'line'=>'default','type'=>'A','ttl'=>$pin['ttl'],'locked'=>false,'proxied'=>false,'marker'=>''];
        $rows=[
            ['id'=>$pin['id'],'content'=>$anchor->ip,'marker'=>'original']+$base, ['id'=>$rid(501),'content'=>'9.9.9.9']+$base,
            ['id'=>$rid(502),'content'=>'1.1.1.1','marker'=>'manual','ttl'=>900]+$base,
            ['id'=>$rid(503),'type'=>'AAAA','content'=>'2606:4700::1112','marker'=>'manual']+$base,
        ];
        if ($cf && isset($peer)) $rows[1]['marker'] = $publisher::marker($ledger->value('scope_hash'),$peer->id);
        if ($enrollmentCase) {
            $this->exerciseDnsAdoption($sid,$scope,$task,$anchor,$scan,$report,$set,$base,$rid,$enrollmentCase);
            return;
        }
        $original=$rows; $writes=[]; $duringRead=null;
        $provider=$this->createMock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
        $provider->method('inspectRecordSet')->willReturnCallback(function () use (&$rows,&$duringRead) {
            if ($duringRead) $duringRead();
            return $rows;
        });
        $create=function ($c,$wire,$action,$writer) use (&$rows,&$writes,$cf,$rid,$ttl) {
            self::assertFalse(\App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry::credentialLock($c->id)->get());
            $writer->consume($c,$wire,$action);
            self::assertSame(['create',null,$ttl],[$action['kind'],$action['before'],$action['after']['ttl']]);
            $request=app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetProvider::class)->mutation($wire,$action);
            if ($cf) {
                self::assertSame(['POST','/zones/'.$wire['zone'].'/dns_records'],[$request['method'],$request['path']]);
                self::assertSame(['type'=>$action['after']['type'],'name'=>$wire['hostname'],'content'=>$action['after']['content'],
                    'ttl'=>$ttl,'proxied'=>false,'comment'=>$action['after']['marker']],$request['parameters']);
            } else {
                self::assertSame('AddDomainRecord',$request['action']);
                self::assertSame(['DomainName'=>$wire['zone'],'RR'=>substr($wire['hostname'],0,-strlen('.'.$wire['zone'])),
                    'Type'=>$action['after']['type'],'Value'=>$action['after']['content'],'TTL'=>1,'Line'=>'default'],$request['parameters']);
            }
            $id=$rid(510+count($writes)); $writes[]=$action['after']['type'];
            $rows[]=['id'=>$id,'marker'=>$cf ? $action['after']['marker'] : '']+$action['after']; return $id;
        };
        $provider->method('publishMemberA')->willReturnCallback($create);
        $provider->method('publishMemberIpv6')->willReturnCallback($create);
        app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class,$provider);
        if ($enroll) {
            $scan();
            self::assertSame([],$writes);
            self::assertSame(0,$ledger->count());
            $operator=app(\App\Services\ServerMachine\Cloud\MachineFailoverOperator::class);
            $admin=$this->admin->id;
            $view=$operator->reviewEnrollment($sid,$scope['service']['revision'],$set->id,$set->revision,$admin);
            self::assertSame($rid(500),$view['record_id']);
            $settings->update(['generation'=>2,'enabled'=>true]);
            $this->code('managed_dns_scope_changed',fn () => $operator->enroll($sid,$view['confirmation'],$admin));
            self::assertNull($auto->value('binding_id'));
            $settings->update(['generation'=>3,'enabled'=>false]);
            $view=$operator->reviewEnrollment($sid,$scope['service']['revision'],$set->id,$set->revision,$admin);
            self::assertSame(['managed'=>true],$operator->enroll($sid,$view['confirmation'],$admin));
            $context=$registry->fingerprint($registry->latestSnapshot($sid));
            self::assertSame($context,$auto->value('context_hash'));
            if ($paired) {
                $check=app(\App\Services\ServerMachine\Cloud\MachineFailoverDnsInspection::class)->inspect($sid,$scope['service']['revision'],$set->id,$set->revision,$admin);
                self::assertSame('ownership_unconfirmed',collect($check['rows'])->firstWhere('member_id',$child->id)['reason']);
            }
            self::assertSame([],$writes);
        }
        $e=$task->evidence;
        $task->update(['evidence'=>['first_report_times'=>array_slice($e['first_report_times'],0,2)]+$e]);
        $scan(); self::assertSame([],$writes);
        $task->update(['evidence'=>$e]);
        $rows[]=['id'=>'504','content'=>$report['report_streak']['ipv4'],'marker'=>'manual']+$base;
        $scan(); self::assertSame([],$writes); self::assertFalse((clone $ledger)->where('member_id',$child->id)->exists());
        array_pop($rows);
        $scan(); $scan();
        self::assertSame(['A'],$writes,(string)$auto->value('blocker'));
        self::assertSame($context,$registry->fingerprint($registry->latestSnapshot($sid)));
        self::assertSame(1,(int)(clone $ledger)->where('member_id',$child->id)->value('inherited'));
        $check=function () use ($settings,$ipv6,$set,$child) {
            $settings->update(['cursor'=>$child->id-1]);
            app($ipv6)->check($set->id,(int)(clone $settings)->value('generation'));
        };
        $check(); self::assertSame(['A'],$writes);
        $settings->update(['enabled'=>true,'generation'=>2]); $check();
        self::assertSame(['A'],$writes); // No assigned IPv6.
        $v6='2606:4700::1113'; $ips=[$report['report_streak']['ipv4'],$v6];
        $task->update(['public_ips'=>$ips]);
        Resource::whereKey($task->evidence['first_resource_id'])->update(['public_ips'=>json_encode($ips)]);
        $check(); self::assertSame(['A'],$writes); // Cloud address alone is not Agent evidence.
        $report['ips'][]=['ip'=>$v6,'observed'=>false];
        $inventory=$this->createMock(MachineAddressInventory::class);
        $inventory->method('snapshots')->willReturn([$this->machine->id=>[$task->installation_id=>$report]]);
        app()->instance(MachineAddressInventory::class,$inventory);
        $settings->update(['enabled'=>false,'generation'=>3]); $check(); self::assertSame(['A'],$writes);
        $settings->update(['enabled'=>true,'generation'=>4]);
        $check();
        // Simulate another service on the same credential during both periodic reads.
        $otherChecks = 0;
        $duringRead = function () use ($registry,$set,&$otherChecks) {
            $registry->withDnsLocks('peer.example.test',$set->credential_id,function () use (&$otherChecks) { ++$otherChecks; });
        };
        $check();
        self::assertSame(1,$otherChecks);
        (clone $ledger)->where('member_id',$child->id)->update(['verified_at'=>1]); $scan();
        self::assertSame(2,$otherChecks);
        $duringRead = null;
        self::assertGreaterThan(1,(int)(clone $ledger)->where('member_id',$child->id)->value('verified_at'));
        if ($enroll && !$paired) {
            // A newer verification wins even when the previous provider reply arrives last.
            $receipt = (clone $ledger)->where('member_id',$child->id);
            $receipt->update(['verified_at'=>1]);
            $duringRead = fn () => $receipt->update(['verified_at'=>2]);
            $this->code('dns_writer_busy',fn () => app($publisher)->sync($child,$auto->first()));
            self::assertSame(2,(int)$receipt->value('verified_at'));
            // Changing the IPv6 generation while reading must not clear a newer diagnosis.
            $duringRead = fn () => $settings->update(['generation'=>5,'blocker'=>'dns_ownership_changed']);
            $check();
            self::assertSame('dns_ownership_changed',$settings->value('blocker'));
            $duringRead = null;
        }
        self::assertSame(['A','AAAA'],$writes,json_encode((clone $settings)->first()));
        self::assertSame($original,array_slice($rows,0,4)); self::assertSame($ips,array_column(array_slice($rows,4),'content'));
        $inspection=app(\App\Services\ServerMachine\Cloud\MachineFailoverDnsInspection::class)->inspect($sid,$scope['service']['revision'],$set->id,$set->revision,$this->admin->id);
        self::assertCount($enroll ? 2 : ($onlyAnchor ? 3 : 5),$inspection['rows']);
        if (!$enroll) self::assertCount(1,$inspection['ipv6_rows']);
        self::assertSame(['A'=>'match','AAAA'=>'match'],collect([...$inspection['rows'],...$inspection['ipv6_rows']])
            ->where('member_id',$child->id)->pluck('state','type')->all());
        if ($enroll) return;
        if ($onlyAnchor) {
            // Legacy paired layout: both A receipts are at 600, the saved set and owned AAAA are already at 1.
            (require base_path('database/migrations/2026_12_05_010000_track_managed_dns_ttl.php'))->up();
            $pin['ttl']=600;
            $allowed=$publisher::scope($pin);
            foreach (['A','AAAA'] as $type)
                \App\Models\MachineFailoverDnsSlot::create(['set_id'=>$set->id,'member_id'=>$child->id,'line'=>'default',
                    'type'=>$type,'marker'=>'keli-set-'.bin2hex(random_bytes(24))]);
            $ledger->update(['inherited'=>false,'publication_ttl'=>null,
                'scope_hash'=>\App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence::hash($allowed)]);
            $binding->update(['payload'=>['pin'=>$pin]+$binding->payload]);
            $context=$registry->fingerprint($registry->latestSnapshot($sid));
            $binding->update(['context_hash'=>$context]); $auto->update(['context_hash'=>$context]);
            $rows[0]['ttl']=$rows[4]['ttl']=600;
            $v6Ledger=DB::table($ipv6::RECORDS);
            $v6Ledger->insert(['set_id'=>$set->id,'member_id'=>$pin['member_id'],'record_id'=>'512','state'=>'verified','address'=>'2606:4700::1114']);
            $rows[]=['id'=>'512','type'=>'AAAA','content'=>'2606:4700::1114','ttl'=>1]+$base;
            $expected=$rows; $expected[0]['ttl']=$expected[4]['ttl']=1;
            $updates=[];
            $client=$this->createMock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
            $client->method('inspectRecordSet')->willReturnCallback(function () use (&$rows) { return array_reverse($rows); });
            $client->expects(self::never())->method('publishMemberIpv6');
            $minimum=null;
            $client->method('aliyunDomainMinTtl')->willReturnCallback(function () use (&$minimum) { return $minimum; });
            $client->method('publishMemberA')->willReturnCallback(function ($c,$wire,$action,$writer) use (&$updates,&$rows) {
                $writer->consume($c,$wire,$action);
                $request=app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetProvider::class)->mutation($wire,$action);
                self::assertSame('UpdateDomainRecord',$request['action']);
                $p=$request['parameters']; self::assertArrayNotHasKey('Remark',$p);
                $id=$p['RecordId']; $index=array_search($id,array_column($rows,'id'),true);
                self::assertSame([$rows[$index]['content'],'default',1],[$p['Value'],$p['Line'],$p['TTL']]);
                $rows[$index]['ttl']=$p['TTL']; $updates[]=$id; return $id;
            });
            app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class,$client);
            $scan(); self::assertSame([],$updates);
            self::assertSame('dns_ttl_unverified',DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid)->first()->blocker);
            $minimum=60; $scan(); self::assertSame([],$updates);
            self::assertSame('dns_ttl_below_minimum',DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid)->first()->blocker);
            $minimum=1; $rows[0]['marker']='manual takeover'; $scan();
            self::assertSame([],$updates);
            self::assertSame('dns_ownership_changed',DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$sid)->first()->blocker);
            $rows[0]['marker']=$expected[0]['marker']; $scan();
            self::assertSame(['500'],$updates);
            self::assertNull($ledger->value('publication_ttl'));
            $scan(); $scan(); $check();
            $credential=\App\Models\MachineDnsCredential::query()->findOrFail($set->credential_id);
            foreach ([$pin['member_id']=>'2606:4700::1114',$child->id=>$v6] as $id=>$address)
                (new \ReflectionMethod($ipv6,'reconcile'))->invoke(app($ipv6),$set,$credential,$id,$address);
            self::assertSame(['500','510'],$updates,(string)$auto->value('blocker'));
            self::assertSame($expected,$rows);
            self::assertSame(1,$binding->fresh()->payload['publication_ttl']);
            self::assertSame($pin,$binding->fresh()->payload['pin']);
            self::assertSame(1,(int)$ledger->value('publication_ttl'));
            self::assertSame($context,$registry->fingerprint($registry->latestSnapshot($sid)));
            $wire=app(\App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry::class)
                ->snapshot($set->id,$scope['service']['revision'],$pin['set_revision'],native:true);
            self::assertSame(1,$wire['set']['ttl']);
            $update=['kind'=>'update','member_id'=>$pin['member_id'],'before'=>$rows[0],
                'after'=>array_replace($rows[0],['content'=>'8.8.4.4','marker'=>$pin['slot_marker']])];
            $managed=app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class);
            $managed->assertUpdate($binding->fresh(),$wire['set'],$update);
            $update['after']['ttl']=600;
            $this->code('managed_dns_identity_changed',fn () => $managed->assertUpdate($binding->fresh(),$wire['set'],$update));
        }
    }

    private function assertIndependentMonitoring($sid,$anchor,$child,$inventory,array &$private,array $packet): void
    {
        $this->bindTestSettings(['server_entry_probe_enable'=>true, 'server_entry_probe_interval'=>5,
            'server_entry_probe_targets'=>['1.1.1.1','9.9.9.9']]);
        $now=time();
        $first=$anchor->policy_id; $second=$child->policy_id;
        $original=$private;
        $observer=app(MachineFailoverObserver::class);
        $admission=\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class;
        $reader=\App\Services\ServerMachine\Cloud\MachineFailoverAcceptedReports::class;
        $probe=app(\App\Services\ServerMachine\MachineEntryProbe::class);
        $config=$probe->configuration();
        $real=new MachineFailoverObserver($inventory,$probe);
        DB::beginTransaction();
        try {
            $stamp=$this->createMock($admission);
            $stamp->method('acceptedReportSince')->willReturn($now-100);
            $stamp->method('sourcePin')->willReturn(['instance'=>['id'=>$anchor->id]]);
            app()->instance($admission,$stamp);
            app()->instance(MachineFailoverObserver::class,$real);
            $slot='adopted-operator:'.$first;
            Policy::whereKey($first)->update(['slot'=>$slot]);
            Task::findOrFail($anchor->task_id)->update(['slot'=>$slot,'evidence'=>['ipv4_probe'=>'reachable']]);
            Policy::whereIn('id',[$first,$second])->update(['created_at'=>$now-100,'failure_threshold'=>2]);
            $child->fresh()->update(['auto_joined_at'=>$now-90]);
            $make=static function ($id,$ip,$at,$status) use ($config,$packet) {
                return ['installation_id'=>$id,'at'=>$at,'ips'=>[['ip'=>$ip,'observed'=>false]],
                    'entry_probe_updated_at'=>$at,'entry_probe'=>['schema'=>1,'state'=>'ready','revision'=>$config['revision'],
                        'checked_at'=>$at,'targets'=>array_map(fn ($t)=>['id'=>$t['id'],'source_ip'=>$ip,'status'=>$status],$config['targets'])]]+$packet;
            };
            $a=$anchor->installation_id; $b=$packet['installation_id'];
            $private=[$a=>$make($a,$anchor->ip,$now-12,'reachable'),$b=>$make($b,'8.8.8.8',$now-11,'reachable')];
            $service=\App\Models\MachineFailoverService::findOrFail($sid);
            $view=fn()=>array_column(app(MachineFailoverServiceRegistry::class)->present($service,true)['members'],'check_evidence','policy_id');
            $member=\App\Models\MachineFailoverMember::where('service_id',$sid)->where('policy_id',$first)->sole();
            $snapshot=['service'=>['id'=>$sid],'members'=>[['id'=>$member->id,'policy_id'=>$first,'policy_revision'=>$member->policy_revision,
                'policy'=>['slot'=>$slot]]], 'dns_sets'=>[['slots'=>[['member_id'=>$member->id,'type'=>'A']]]]];
            $inspect=fn()=>app(\App\Services\ServerMachine\Cloud\MachineFailoverPlannedReplacement::class)->inspect($snapshot,$member->id);
            self::assertSame($a,$inspect()['pin']['source_installation_id']);
            self::assertNull($reader::reading());
            $this->code('observation_scope_changed',fn()=>$reader::forMonitoring($second,$inspect));
            self::assertNull($reader::reading());
            foreach ([$first,$second] as $id) {
                $sample=$real->observeRegistered($id);
                self::assertSame('healthy',$sample['state'],$sample['reason']);
            }
            $private[$a]=$make($a,$anchor->ip,$now-6,'unreachable');
            $pending=$view()[$first];
            self::assertSame('pending',$pending['collection']);
            self::assertNull($pending['failures']);
            self::assertSame(0,$pending['previous_failures']);
            $real->observeRegistered($first);
            $real->observeRegistered($first);
            $both=$view();
            self::assertSame([1,0],[$both[$first]['failures'],$both[$second]['failures']]);
            self::assertSame([0,2],[$both[$first]['reachable'],$both[$second]['reachable']]);
            self::assertSame([$now-6,$now-11],[$both[$first]['probe_at'],$both[$second]['probe_at']]);
            unset($private[$a]);
            $this->code('planned_source_unverified',$inspect);
            self::assertNull($reader::reading());
            $lost=$view();
            self::assertSame($now-6,$lost[$first]['probe_at']);
            self::assertNull($lost[$first]['valid_until']);
            self::assertSame('interrupted',$lost[$first]['collection']);
            self::assertSame(0,$lost[$first]['targets']);
            self::assertSame($now-6,$lost[$first]['last_probe_at']);
            self::assertNull($lost[$first]['failures']);
            self::assertSame(0,$lost[$second]['failures']);
            $alert=fn()=>app(MachineFailoverServiceRegistry::class)->overview()['services'][0]['collection_interrupted'];
            self::assertFalse($alert());
            DB::table('v2_machine_failover_observation')->where('policy_id',$first)->update(['valid_until'=>$now-1]);
            self::assertTrue($alert());
            $this->code('observation_scope_changed',fn()=>$reader::forMonitoring($first,fn()=>$reader::forMonitoring($second,fn()=>[])));
            self::assertNull($reader::reading());
        } finally {
            DB::rollBack();
            $private=$original;
            app()->instance(MachineFailoverObserver::class,$observer);
            app()->forgetInstance($admission);
        }
    }

    private function exerciseNoDnsRotation($service,$member,$seed,$sibling,array $report,callable $scan,?callable $afterPublish=null,bool $manual=false,bool $inherited=false): void
    {
        if (!Schema::hasTable('v2_machine_failover_handover_grant'))
            (require base_path('database/migrations/2026_11_18_000000_create_machine_failover_handover_grants.php'))->up();
        $this->bindTestSettings(['app_url' => 'https://panel.example.test', 'server_entry_probe_enable' => true,
            'server_entry_probe_interval' => 5,'server_entry_probe_targets' => ['1.1.1.1','9.9.9.9']]);
        $now = time(); $machine = $this->machine;
        // A recent first machine on the same token must not block either replacement path.
        DB::table('v2_machine_provision_task')->where('id',$seed->id)->update(['created_at'=>$now-180,'dispatched_at'=>$now-179]);
        DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service)->update(['changed_at'=>$now-100]);
        $member->auto_joined_at=$now-60; $member->save();
        $policy = Policy::query()->findOrFail($member->policy_id);
        $policy->update(['created_at'=>$now-90]);
        if (!$manual && ($this->unreachableChild || $this->childCredentialRetry))
            self::assertTrue(app(MachineProvisionLimits::class)->policyReached($policy));
        $source = \App\Models\MachineOwnedInstance::query()->where('active_policy_id',$policy->id)->sole();
        $probe = app(\App\Services\ServerMachine\MachineEntryProbe::class);
        $config = $probe->configuration();
        $candidateBuild = [];
        $packet = function ($id,$ip,$at,$reachable,$count=3) use ($config,$report,$manual,$source,&$candidateBuild) {
            $raw = ['schema'=>1,'revision'=>$config['revision'],'checked_at'=>$at,'state'=>'ready',
                'targets'=>array_map(fn ($t)=>['id'=>$t['id'],'status'=>$reachable?'reachable':'unreachable','source_ip'=>$ip],$config['targets'])];
            if ($id !== $source->installation_id) {
                $report['runtime'] = $candidateBuild + $report['runtime'];
                $raw += ['candidate_session'=>$report['runtime']['observation_session'],'candidate_elapsed_seconds'=>90];
                if (!$reachable) $raw += ['failed_target_attempts'=>3,'source_failures'=>[$ip=>2],'consecutive_failures'=>2];
            }
            $ips=[['ip'=>$ip,'observed'=>false]];
            if ($manual && $ip==='8.8.8.9') $ips[]=['ip'=>'2606:4700::1115','observed'=>false];
            return ['at'=>$at,'installation_id'=>$id,'ips'=>$ips,
                'report_streak'=>['at'=>array_slice([$at-6,$at-3,$at],-$count),'uptime'=>100,'ipv4'=>$ip],
                'entry_probe'=>$raw,'entry_probe_updated_at'=>$at]+$report;
        };
        $redis = new class extends \Illuminate\Redis\Connections\Connection {
            public array $map=[];
            public function createSubscription($channels,\Closure $callback,$method='subscribe') {}
            public function command($method,array $parameters=[]) { return match ($method) {
                'get'=>$this->map[$parameters[0]]??false,'setex'=>$this->map[$parameters[0]]=$parameters[2],
                default=>throw new \LogicException('unexpected Redis operation')}; }
        };
        $conflict = \App\Services\ServerMachine\Cloud\MachineFailoverReportConflict::class;
        $ids=[$sibling->installation_id,$source->installation_id];
        $conflict::observe($redis,$machine->id,180,$ids);
        $private=[$sibling->installation_id=>['installation_id'=>$sibling->installation_id,'at'=>$now-30]];
        $oldSibling=$private[$sibling->installation_id];
        $publish = function ($p) use (&$private,$redis,$machine,$conflict) {
            $private=$conflict::mergeReports($redis,$machine,$private,fn () => [$p['installation_id']=>$p],$p['installation_id']);
        };
        $inventory=$this->getMockBuilder(MachineAddressInventory::class)->onlyMethods(['snapshots'])->getMock();
        $inventory->method('snapshots')->willReturnCallback(function () use (&$private,$redis,$machine,$conflict) {
            return [$machine->id=>$conflict::workerReports($redis,$machine,fn ()=>$private)];
        });
        app()->instance(MachineAddressInventory::class,$inventory);
        $real=new MachineFailoverObserver($inventory,$probe);
        $observer=$this->createMock(MachineFailoverObserver::class);
        $siblingWaiting = false;
        $execute = $scan;
        $scan = function (...$args) use ($execute, $policy, $real) {
            \App\Services\ServerMachine\Cloud\MachineFailoverAcceptedReports::forObservation($policy->id, fn () => $real->observeRegistered($policy->id));
            return $execute(...$args);
        };
        $observer->method('latestRegistered')->willReturnCallback(function ($id) use ($policy,$real,&$siblingWaiting) {
            return $id === $policy->id ? $real->latestRegistered($id)
                : ['state'=>$siblingWaiting ? 'failed' : 'healthy','threshold_reached'=>$siblingWaiting];
        });
        $observer->method('summary')->willReturnCallback(fn ($p,$at)=>$real->summary($p,$at));
        app()->instance(MachineFailoverObserver::class,$observer);
        $provider=$this->getMockBuilder(DigitalOceanProvisionClient::class)->onlyMethods(['preflight','create','instance','reconcile'])->getMock();
        app()->instance(DigitalOceanProvisionClient::class,$provider);
        $remote=['external_id'=>'790','provider_created_at'=>'2026-01-03T00:00:00Z','public_ips'=>['8.8.8.9'],'status'=>'running'];
        if ($manual) $remote['public_ips'][]='2606:4700::1115';
        $creates=0; $credentials=[];
        $preflights=0;
        $provider->method('preflight')->willReturnCallback(function () use (&$preflights) {
            $preflights++;
            if ($this->preflightRejected && $preflights === 1)
                throw new \App\Services\ServerMachine\Cloud\CloudRequestFailure(
                    app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('digitalocean','GET',422));
        });
        $provider->method('create')->willReturnCallback(function ($account,$request,$since) use (&$creates,&$credentials) {
            self::assertTrue(MachineFailoverOperatorPermit::allowsCreate($account,$request,$since));
            self::assertFalse(MachineFailoverOperatorPermit::allowsCreate($account,$request,$since));
            self::assertSame(['sgp1','s-1vcpu-2gb','debian-12-x64'],[$request['region'],$request['size'],$request['image']]);
            $creates++;
            $credentials[]=$account->id;
            if ($this->childCredentialRetry && $creates===1)
                throw new \App\Services\ServerMachine\Cloud\CloudRequestFailure(
                    app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('digitalocean','POST',403));
            throw new CloudException('outcome_uncertain');
        });
        $provider->method('instance')->willReturn($remote);
        $readback=$remote;
        $provider->method('reconcile')->willReturnCallback(function ($account) use (&$readback,&$credentials){
            self::assertSame(end($credentials),$account->id);
            return $this->childCredentialRetry && count($credentials)===1 ? null : $readback;
        });
        $publish($packet($source->installation_id,$source->ip,$now-20,$manual));
        self::assertArrayHasKey($source->installation_id,$private); $scan(); $scan();
        self::assertNull($member->fresh()->auto_task_id); self::assertSame(0,$creates);
        if ($afterPublish) $afterPublish();
        $publish($packet($source->installation_id,$source->ip,$now-14,$manual));
        if ($manual) {
            foreach (['2026_11_05_200000_create_machine_operation_notices','2026_11_18_010000_add_machine_failover_handover_receipts','2026_11_07_220000_create_machine_failover_runtime',
                '2026_11_07_090000_create_machine_replacement_tasks','2026_11_09_140000_add_machine_dns_readback_state','2026_11_09_200000_create_machine_dns_set_runtime',
                '2026_12_04_233000_track_inherited_member_a','2026_12_05_010000_track_managed_dns_ttl'] as $name)
                (require base_path("database/migrations/$name.php"))->up();
            $binding=\App\Models\MachineFailoverManagedRecord::query()->sole();
            $release=\App\Models\ServerMachineRelease::query()->sole();
            $set=\App\Models\MachineFailoverDnsSet::query()->sole();
            $set->update(['revision'=>$set->revision+1,'ttl'=>1]);
            $v6=\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class;
            DB::table($v6::SETTINGS)->insert(['set_id'=>$set->id,'enabled'=>true,'generation'=>1,'admin_id'=>$this->admin->id,'scope_hash'=>$v6::scope($set)]);
            $anchor=$binding->payload['pin']['member_id'];
            $slots = $inherited ? [[$anchor,'AAAA']] : [[$anchor,'AAAA'],[$member->id,'A'],[$member->id,'AAAA']];
            foreach ($slots as [$owner,$type])
                \App\Models\MachineFailoverDnsSlot::create(['set_id'=>$set->id,'member_id'=>$owner,'line'=>'default','type'=>$type,'marker'=>'keli-set-'.bin2hex(random_bytes(24))]);
            DB::table(\App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::TABLE)->where('member_id',$member->id)->update(['publication_ttl'=>1,'inherited'=>$inherited]);
            $base=['hostname'=>$set->hostname,'line'=>'default','ttl'=>1,'locked'=>false,'proxied'=>false,'marker'=>''];
            $rows=[['id'=>'500','type'=>'A','content'=>$sibling->ip,'marker'=>'original']+$base,
                ['id'=>'501','type'=>'A','content'=>$source->ip]+$base,
                ['id'=>'502','type'=>'AAAA','content'=>'2606:4700::1113']+$base,
                ['id'=>'503','type'=>'AAAA','content'=>'2606:4700::1114']+$base,
                ['id'=>'504','type'=>'AAAA','content'=>'2606:4700::1110','marker'=>'manual']+$base];
            foreach ([[$anchor,2],[$member->id,3]] as [$owner,$n])
                DB::table($v6::RECORDS)->insert(['set_id'=>$set->id,'member_id'=>$owner,'record_id'=>$rows[$n]['id'],'address'=>$rows[$n]['content'],'state'=>'verified','publication_ttl'=>1]);
            $expected=$rows; $expected[1]['content']='8.8.8.9'; $expected[3]['content']='2606:4700::1115'; $writes=[];
            $provider=$this->createMock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
            $provider->method('inspectRecordSet')->willReturnCallback(function () use (&$rows) { return $rows; });
            $update=function ($c,$wire,$action,$writer) use (&$rows,&$writes,$member) {
                $new = \App\Models\MachineOwnedInstance::where('active_policy_id',$member->policy_id)->sole();
                $pending = Task::findOrFail($new->task_id)->payload['child_retirement'];
                self::assertArrayNotHasKey('completed_at', $pending);
                $writer->consume($c,$wire,$action); $id=$action['before']['id'];
                self::assertSame('update',$action['kind']); self::assertContains($id,['501','503']); self::assertSame(1,$action['after']['ttl']);
                $n=array_search($id,array_column($rows,'id'),true); $rows[$n]['content']=$action['after']['content']; $writes[]=$id; return $id;
            };
            foreach (['publishMemberA','publishMemberIpv6'] as $method) $provider->expects(self::exactly($this->unreachableChild ? 0 : 1))->method($method)->willReturnCallback($update);
            app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class,$provider);
            $registry=app(MachineFailoverServiceRegistry::class);
            $webPolicy=['service_id'=>$service,'admin_id'=>$this->admin->id,'hostname'=>$set->hostname];
            config(['machine_failover.manual_record_enrollment_scopes'=>[$service=>$webPolicy]]);
            $binding->update(['context_hash'=>$registry->fingerprint($registry->latestSnapshot($service)),
                'payload'=>array_replace($binding->payload,['publication_ttl'=>1,'release'=>$release->only(['id','component','platform','version','sha256','binary_sha256']),
                'authority_sha256'=>\App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence::hash($webPolicy),
                'stop_receipt'=>['manual_attestation_sha256'=>$binding->proof_hash]])]);
            $auto=DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service);
            $auto->update(['enabled'=>$inherited,'context_hash'=>$binding->context_hash,'binding_id'=>$binding->id]); $settings=(array)$auto->first();
            config(['machine_failover.workflow'=>\App\Services\ServerMachine\Cloud\MachineFailoverWorkflow::READINESS]);
            \Illuminate\Support\Facades\Cache::put(\App\Services\ServerMachine\Cloud\MachineFailoverQueue::OPERATOR_HEARTBEAT,str_repeat('c',32),120);
            $op=app(\App\Services\ServerMachine\Cloud\MachineFailoverOperator::class);
            $rev=\App\Models\MachineFailoverService::findOrFail($service)->revision;
            $view=$op->preview($service,$rev,$this->admin->id,$member->id);
            self::assertNull($view['blocker']); self::assertSame([$member->id],array_column($view['members'],'id')); self::assertSame(0,$creates);
            $missing=$op->preview($service,$rev,$this->admin->id,$member->id+10000);
            self::assertSame('member_missing',$missing['blocker']); self::assertNull($missing['confirmation']);
            $v6receipt=DB::table($v6::RECORDS)->where('set_id',$set->id)->where('member_id',$member->id);
            $v6receipt->update(['publication_ttl'=>600]);
            $this->code('dns_ttl_readback_unconfirmed',fn ()=>$op->start($service,$view['confirmation'],$this->admin->id));
            $v6receipt->update(['publication_ttl'=>1]);
            $original=$seed->fresh()->evidence;
            $seed->update(['evidence'=>array_replace($original,['first_report_times'=>array_slice($original['first_report_times'],0,2)])]);
            $this->code('source_ownership_unverified',fn ()=>$op->start($service,$view['confirmation'],$this->admin->id));
            self::assertNull($op->receipt($service,$view['request_id'],$this->admin->id)['execution_id']);
            $seed->update(['evidence'=>$original]);
            if ($inherited) {
                (require base_path('database/migrations/2026_12_07_000001_create_failover_operator_requests.php'))->up();
                (require base_path('database/migrations/2026_12_07_000002_create_machine_failover_pool.php'))->up();
                // An unrelated stalled execution owns the first slot throughout the replacement.
                $other = DB::transaction(fn () => \App\Services\ServerMachine\Cloud\MachineFailoverPool::reserve(82,'other.example.test'));
                $held = \App\Models\MachineFailoverHandoverGrant::create([
                    'id'=>(string)\Illuminate\Support\Str::uuid(),'execution_id'=>(string)\Illuminate\Support\Str::uuid(),
                    'service_id'=>82,'service_revision'=>1,'admin_id'=>1,'release'=>[],
                    'context_hash'=>str_repeat('2',64),'evidence_sha256'=>bin2hex(random_bytes(32)),
                    'writer_slot'=>$other['slot'],'issued_at'=>time(),'expires_at'=>time()+600,
                    'stop_receipt'=>['managed_record_id'=>'other','pool'=>$other]]);
                config(['queue.connections.redis_failover_operator'=>['driver'=>'redis','queue'=>'machine_failover_operator',
                    'connection'=>'failover_operator','retry_after'=>90]]);
                $view=$op->preview($service,$rev,$this->admin->id,$member->id);
            }
            if ($this->unreachableChild) self::assertSame(60,$view['retry_cooldown'] ?? null);
            $confirmation=$view[$this->unreachableChild?'retry_confirmation':'confirmation'];
            $reply=$op->start($service,$confirmation,$this->admin->id);
            self::assertSame($reply,$op->start($service,$confirmation,$this->admin->id)); self::assertSame(0,$creates);
            if ($inherited) {
                self::assertSame('queued',$reply['status']);
                config(['machine_failover.manual_record_enrollment_scopes'=>[]]);
                $job=Bus::dispatched(\App\Jobs\MachineFailoverOperatorStartJob::class)->sole();
                $delivery=$this->createStub(\Illuminate\Contracts\Queue\Job::class);
                $delivery->method('getConnectionName')->willReturn('redis_failover_operator');
                $delivery->method('getQueue')->willReturn('machine_failover_operator');
                $job->setJob($delivery);
                $job->handle($op);
                $reply=$op->receipt($service,$view['request_id'],$this->admin->id);
                self::assertNotNull($reply['execution_id'],json_encode($reply));
            }
            $runId=$reply['execution_id'];
            config(['machine_failover.manual_record_enrollment_scopes'=>[]]); // The dedicated worker never gets the Web enrollment policy.
            $run=\App\Models\MachineFailoverExecution::findOrFail($runId);
            $grant=\App\Models\MachineFailoverHandoverGrant::where('execution_id',$runId)->sole();
            if ($inherited) {
                self::assertSame(3,$grant->writer_slot);
                self::assertSame(0,app(\App\Services\ServerMachine\Cloud\MachineFailoverRunner::class)
                    ->advanceOperator(false,$held->id)['queued']);
            }
            $this->code('handover_not_authorized',fn ()=>\App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit::worker($run,fn ()=>null));
            $changed=clone $run; $payload=$run->payload; $payload['manual_child']['member']=$anchor; $changed->payload=$payload;
            $this->code('handover_execution_changed',fn ()=>app(\App\Services\ServerMachine\Cloud\MachineFailoverHandover::class)->assertOriginal($grant,$changed));
            $scan=function () use ($runId) {
                \App\Models\MachineFailoverRuntime::whereKey($runId)->update(['next_check_at'=>0]);
                $runner=app(\App\Services\ServerMachine\Cloud\MachineFailoverRunner::class);
                $runner->advanceOperator();
                $job=Bus::dispatched(\App\Jobs\MachineFailoverOperatorRunJob::class)->last();
                $job->handle($runner); $job->handle($runner);
            };
        }
        $dns=DB::table('v2_machine_failover_dns_slot')->get()->toArray(); $scan();
        if ($this->preflightRejected) {
            (require base_path('database/migrations/2026_12_10_120000_add_failover_member_credential_wait.php'))->up();
            $failed=Task::query()->findOrFail($member->fresh()->auto_task_id);
            self::assertNull($failed->dispatched_at);
            self::assertSame('failed',$failed->status);
            self::assertSame('preflight',$failed->evidence['credential_failure_operation']);
            self::assertSame('request_rejected',$failed->evidence['credential_failure']['kind']);
            self::assertFalse(\App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::proven($failed));
            if ($this->legacyPreflight) {
                // Before the fix a failed preflight released the member but kept the request key.
                $member->fresh()->update(['auto_task_id'=>null]);
            }
            $n=Task::count();
            $this->account('digitalocean');
            $scan(); $scan(); $scan();
            self::assertSame(0,$creates);
            self::assertSame(1,$preflights);
            self::assertSame($n,Task::count());
            self::assertNull($member->fresh()->auto_task_id);
            self::assertSame($failed->id,$member->fresh()->credential_wait_task_id);
            self::assertSame('waiting_for_credential',DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service)->value('blocker'));
            $new = $this->account('digitalocean');
            $new->update(['credentials'=>['api_token'=>'new-digitalocean-test-key']]);
            $saved = $private;
            DB::beginTransaction();
            try {
                $autoState = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service);
                $autoState->update(['enabled'=>false]);
                $execute();
                self::assertSame($failed->id,$member->fresh()->credential_wait_task_id);
                $autoState->update(['enabled'=>true]);
                $publish($packet($source->installation_id,$source->ip,$now-2,true));
                $scan();
                self::assertNull($member->fresh()->credential_wait_task_id);
                self::assertSame($n,Task::count());
                self::assertSame(1,$preflights);
                self::assertSame(0,$creates);
            } finally { DB::rollBack(); $private = $saved; }
            $scan();
            self::assertSame([$new->id],$credentials,json_encode(DB::table(MachineFailoverServiceAuto::TABLE)->pluck('blocker')));
            self::assertSame(2,$preflights);
            self::assertSame($n+1,Task::count());
            self::assertNull($member->fresh()->credential_wait_task_id);
            $restarted=Task::findOrFail($member->fresh()->auto_task_id);
            self::assertSame($failed->id,$restarted->payload['pending_source']['credential_resume_after']);
            self::assertNotNull($restarted->dispatched_at);
            self::assertSame('outcome_unknown',$restarted->status);
            $scan(); $scan();
            self::assertSame(1,$creates);
            self::assertSame($n+1,Task::count());
            self::assertEquals($dns,DB::table('v2_machine_failover_dns_slot')->get()->toArray());
        }
        self::assertSame(1,$creates, json_encode([DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service)->value('blocker'),
            DB::table('v2_machine_provision_task')->pluck('reason'),DB::table('v2_machine_failover_observation')->get(['state','reason','consecutive_failures'])]));
        $task=Task::query()->findOrFail($member->fresh()->auto_task_id);
        self::assertNotNull($task->dispatched_at); self::assertNull($task->external_id);
        $expectedCreates=$this->childCredentialRetry ? 2 : 1;
        if ($this->childCredentialRetry) {
            $old=$task;
            if ($this->replenishCredential)
                (require base_path('database/migrations/2026_12_10_120000_add_failover_member_credential_wait.php'))->up();
            self::assertTrue(\App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::proven($old));
            if (!$manual) {
                // A proved refusal can be retired on fresh recovery, never on a stale or invented healthy sample.
                $saved=$private;
                DB::beginTransaction();
                try {
                    $autoRow=DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service)->first();
                    $child=app(\App\Services\ServerMachine\Cloud\MachineFailoverChildReplacement::class);
                    $child->advance($member->fresh(),$autoRow,['state'=>'healthy']);
                    self::assertSame($old->id,$member->fresh()->auto_task_id);
                    $publish($packet($source->installation_id,$source->ip,$now-2,true));
                    $scan();
                    self::assertNull($member->fresh()->auto_task_id);
                    self::assertSame(1,$creates);
                } finally { DB::rollBack(); $private=$saved; }
            }
            if ($this->replenishCredential) {
                $scan();
                self::assertNull($member->fresh()->auto_task_id,json_encode([DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service)->value('blocker'),$old->evidence['credential_failure']['kind'],Task::count()]));
                self::assertSame($old->id,$member->fresh()->credential_wait_task_id);
                $this->account('digitalocean'); // Alias for the same rejected token.
                $n = Task::count();
                $checks = $preflights;
                $scan(); $scan();
                self::assertSame('waiting_for_credential',DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service)->value('blocker'));
                self::assertSame($n,Task::count());
                self::assertSame($checks,$preflights);
                self::assertSame(1,$creates);
                $newAccount = $this->account('digitalocean');
                $newAccount->update(['credentials'=>['api_token'=>'replenished-test-credential']]);
                DB::table('v2_machine_cloud_identity')->insert(['account_id'=>$newAccount->id,'provider'=>'digitalocean',
                    'credential_key'=>app(\App\Services\ServerMachine\Cloud\MachineCloudCredentialHealth::class)->credentialKey($newAccount),
                    'identity_key'=>hash('sha256','fixture-account-'.$newAccount->id),'verified_at'=>time(),'checked_at'=>time()]);
                $saved=$private;
                DB::beginTransaction();
                try {
                    $autoState=DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service);
                    $autoState->update(['enabled'=>false]);
                    $execute();
                    self::assertSame($n,Task::count());
                    $autoState->update(['enabled'=>true]);
                    $publish($packet($source->installation_id,$source->ip,$now-2,true));
                    $scan();
                    self::assertSame($checks,$preflights);
                    self::assertSame($n,Task::count());
                    self::assertNull($member->fresh()->credential_wait_task_id);
                } finally { DB::rollBack(); $private=$saved; }
            }
            // A manual retry belongs to the same execution. An automatic child has a new task, not a parent execution.
            $firstBuild = $old->payload['agent_release'];
            $previous = \App\Models\ServerMachineRelease::findOrFail($firstBuild['id']);
            $previous->update(['is_default'=>false]);
            $nextBuild = $previous->replicate();
            $nextBuild->fill(['is_default'=>true,'version'=>'v2','sha256'=>str_repeat('c',64),'binary_sha256'=>str_repeat('d',64)])->save();
            if (!$manual) $candidateBuild = $nextBuild->only(['version','binary_sha256']);
            $scan();
            $task=Task::query()->findOrFail($member->fresh()->auto_task_id);
            self::assertSame($firstBuild, $old->fresh()->payload['agent_release']);
            self::assertEquals($manual ? $firstBuild : $nextBuild->only(array_keys($firstBuild)), $task->payload['agent_release']);
            self::assertCount(2,$credentials,json_encode([$manual ? \App\Models\MachineFailoverExecutionMember::where('execution_id',$runId)->value('reason') : DB::table(MachineFailoverServiceAuto::TABLE)->value('blocker'),$task->reason]));
            self::assertNotSame($credentials[0],$credentials[1]);
            self::assertSame($old->id,$this->replenishCredential ? $task->payload['pending_source']['credential_resume_after']
                : $task->payload[$manual ? 'manual_child_previous' : 'auto_child_previous']);
            if ($this->replenishCredential) {
                self::assertNull($member->fresh()->credential_wait_task_id);
                self::assertSame($newAccount->id,$task->account_id);
            }
        }
        if ($manual) {
            if ($settings['enabled']) {
                app(\App\Services\ServerMachine\Cloud\MachineFailoverChildReplacement::class)->advance($member->fresh(),(object)$settings,['state'=>'healthy']);
                app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class)->resume($task->id);
                self::assertSame($task->id,$member->fresh()->auto_task_id); self::assertSame(1,$creates);
            }
            foreach ([true,false] as $undispatched) {
                DB::beginTransaction();
                try {
                    if ($undispatched) $task->fresh()->update(['status'=>'queued','dispatched_at'=>null]);
                    $runtime=\App\Models\MachineFailoverRuntime::findOrFail($runId);
                    app(\App\Services\ServerMachine\Cloud\MachineFailoverRunner::class)->stop($runId,$runtime->revision,bin2hex(random_bytes(16)),$this->admin->id);
                    self::assertSame($undispatched?'cancelled':'needs_review',\App\Models\MachineFailoverExecutionMember::where('execution_id',$runId)->value('phase'));
                    self::assertSame($undispatched?null:$task->id,$member->fresh()->auto_task_id);
                    self::assertSame($undispatched,$grant->fresh()->writer_slot === null);
                    self::assertSame('active',$source->fresh()->status); self::assertSame([],$writes);
                } finally { DB::rollBack(); }
            }
        }
        $task->update(['next_check_at'=>0]); $scan();
        self::assertSame($remote['external_id'],$task->refresh()->external_id); self::assertSame($expectedCreates,$creates);
        $new=$task->installation_id; $ip=$remote['public_ips'][0]; $secret=bin2hex(random_bytes(32));
        $task->update(['dispatched_at'=>$now-15,'callback_hash'=>hash('sha256',$secret)]);
        if (!$manual) {
            DB::beginTransaction();
            try {
                $switch=DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service);
                $switch->update(['enabled'=>false,'generation'=>DB::raw('generation+1')]);
                $scheduled = Bus::dispatched(\App\Jobs\MachineFailoverFirstInstanceJob::class)->count();
                $provision = app(MachineProvisionService::class);
                $this->code('invalid_callback',fn ()=>$provision->callback($task->id,$source->installation_id,$secret,'succeeded'));
                self::assertTrue($provision->callback($task->id,$new,$secret,'succeeded'));
                self::assertSame('succeeded',$task->fresh()->bootstrap_state);
                self::assertSame($scheduled,Bus::dispatched(\App\Jobs\MachineFailoverFirstInstanceJob::class)->count());
                self::assertSame($task->id,$member->fresh()->auto_task_id);
            } finally { DB::rollBack(); }
        }
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id,$new,$secret,'succeeded'));
        $ids[]=$new; $conflict::observe($redis,$machine->id,180,$ids);
        $step=function () use ($task,$scan){$task->refresh()->update(['next_check_at'=>0]);$scan();};
        $at = time();
        if ($this->unreachableChild) {
            // Both the creation and the subsequent cleanup are recent.
            $at -= 100;
            $task->update(['dispatched_at'=>time()-170,'created_at'=>time()-171]);
            $clock = new class extends \App\Services\ServerMachine\Cloud\MachineCandidateRetry {
                public int $at;
                protected function clock(): int { return $this->at; }
            };
            $clock->at = $at + 15;
            app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateRetry::class,$clock);
        }
        self::assertTrue($task->fresh()->payload['candidate_probe']);
        $received = $this->unreachableChild ? $clock->at : $at;
        $publish($packet($new,$ip,$received-1,true,2)); $step();
        self::assertSame('waiting_agent',$task->fresh()->status); self::assertSame('active',$source->fresh()->status);
        $failed = $packet($new,$ip,$received,false);
        $failed['entry_probe']['checked_at'] = $at;
        $publish($failed); $step();
        self::assertSame('waiting_ipv4_probe',$task->fresh()->status); self::assertSame('active',$source->fresh()->status);
        if ($this->unreachableChild) {
            $cleanup = $this->createMock(\App\Services\ServerMachine\Cloud\MachineCandidateCleanupClient::class);
            $cleanup->expects(self::exactly(5))->method('inspect')->willReturnOnConsecutiveCalls($remote,null,$remote,null,null);
            $cleanup->expects(self::once())->method('delete')->willReturnCallback(function($candidate,$guard) use ($task) {
                self::assertSame($task->id,$candidate->id);
                self::assertSame('790',$candidate->external_id);
                self::assertNotEmpty($candidate->fresh()->payload['auto_candidate_cleanup']['delete_dispatched_at']);
                $guard();
                throw new CloudException('outcome_uncertain');
            });
            app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateCleanupClient::class,$cleanup);
            $journal = fn () => $task->fresh()->payload['auto_candidate_cleanup'] ?? [];
            $step(); $step();
            self::assertSame(1,$journal()['failures'] ?? null,json_encode($journal()));
            foreach ([25,55] as $offset) {
                $clock->at = $at+$offset;
                $publish($packet($new,$ip,$clock->at,false)); $step();
                self::assertSame('observing',$journal()['state']);
                self::assertArrayNotHasKey('delete_dispatched_at',$journal());
            }
            $clock->at = $at+60;
            $publish($packet($new,$ip,$clock->at,false)); $step();
            self::assertSame('confirming',$journal()['state'],json_encode([$journal(),DB::table(MachineFailoverServiceAuto::TABLE)->value('blocker')]));
            $this->code('candidate_cleanup_unconfirmed',fn ()=>$clock->assertCleanupClear($service));
            if ($manual) {
                $step();
                self::assertCount(1,$journal()['absent_at']);
                if ($this->stopDuringCleanup) {
                    $runner = app(\App\Services\ServerMachine\Cloud\MachineFailoverRunner::class);
                    $runner->stop($runId,$runner->view($run->fresh())['revision'],bin2hex(random_bytes(16)),$this->admin->id);
                    $step = fn () => $runner->advanceOperator();
                }
                foreach ([0,1,2] as $n) {
                    self::assertSame($task->id,$member->fresh()->auto_task_id);
                    self::assertNotNull($grant->fresh()->writer_slot);
                    $clock->at+=10;
                    $step();
                    self::assertCount($n,$journal()['absent_at']);
                }
                self::assertSame($this->stopDuringCleanup ? 'stopped' : 'cancelled',$run->fresh()->status);
                self::assertNull($member->fresh()->auto_task_id);
                self::assertNull($grant->fresh()->writer_slot);
                self::assertSame('candidate_cleaned',$grant->fresh()->closure_receipt['result']);
                self::assertSame('active',$source->fresh()->status);
                self::assertSame([],$writes);
                if ($this->stopDuringCleanup) {
                    $clock->at+=61;
                    $op->continuePlanned($auto->first(),[['id'=>$member->id]]);
                    self::assertSame(1,\App\Models\MachineFailoverExecution::count());
                    self::assertSame(1,$creates);
                    return;
                }
                $clock->at+=59;
                $op->continuePlanned($auto->first(),[['id'=>$member->id]]);
                self::assertSame(1,\App\Models\MachineFailoverExecution::count());
                $clock->at++;
                // A failed peer with no usable credential cannot monopolize the scan.
                // Resume the selected member through the real service tick, not a direct retry.
                $siblingWaiting = true;
                $shadow = $this->createMock(\App\Services\ServerMachine\Cloud\MachineFailoverShadow::class);
                $shadow->expects(self::once())->method('report')->willReturn(['members'=>[[
                    'policy_id'=>$sibling->policy_id,'decision'=>'blocked','blockers'=>['waiting_for_credential'],
                ]]]);
                app()->instance(\App\Services\ServerMachine\Cloud\MachineFailoverShadow::class,$shadow);
                $execute((int)$auto->value('generation'));
                self::assertSame('waiting_for_credential',$auto->value('blocker'));
                self::assertSame(2,\App\Models\MachineFailoverExecution::count());
                self::assertSame(1,$creates);
                $next = Bus::dispatched(\App\Jobs\MachineFailoverOperatorRunJob::class)->last();
                $runner = app(\App\Services\ServerMachine\Cloud\MachineFailoverRunner::class);
                $next->handle($runner); $next->handle($runner);
                self::assertSame(2,$creates,json_encode(\App\Models\MachineFailoverExecutionMember::pluck('reason')));
                self::assertNotSame($task->id,$member->fresh()->auto_task_id);
                self::assertSame([],$writes);
                return;
            }
            $siblingWaiting = true;
            $shadow = $this->createMock(\App\Services\ServerMachine\Cloud\MachineFailoverShadow::class);
            // The normal member is ready to start. Stub only the plan and dispatch boundary.
            $samples = \App\Models\MachineFailoverObservation::where('policy_id',$policy->id)->where('state','failed')->orderBy('id')->take(2)->get();
            foreach ($samples as $observation) {
                $copy = $observation->replicate()->fill(['policy_id'=>$sibling->policy_id,'installation_id'=>$sibling->installation_id,
                    'sample_key'=>hash('sha256','sibling-'.$observation->id),'context_key'=>hash('sha256','sibling')]);
                $copy->save();
            }
            $plan = new \App\Models\MachineFailoverPlan(['policy_id'=>$sibling->policy_id,'policy_revision'=>1,'observation_id'=>$copy->id]);
            $plan->id=901;
            $preview = $this->createMock(\App\Services\ServerMachine\Cloud\MachineFailoverTriggerPreview::class);
            $preview->method('qualifiedPlan')->willReturn($plan);
            app()->instance(\App\Services\ServerMachine\Cloud\MachineFailoverTriggerPreview::class,$preview);
            $bridge = $this->createMock(\App\Services\ServerMachine\Cloud\MachineFailoverNativeBridge::class);
            $starts = 0;
            $bridge->expects(self::once())->method('startAutomatic')->with($service,self::anything(),901)
                ->willReturnCallback(function () use (&$starts,$member,$task) {
                    self::assertNull($member->fresh()->auto_task_id);
                    self::assertSame('failed',$task->fresh()->status);
                    $starts++;
                    return [];
                });
            app()->instance(\App\Services\ServerMachine\Cloud\MachineFailoverNativeBridge::class,$bridge);
            $checks = 0;
            $shadow->method('report')->willReturnCallback(function () use ($member,$sibling,&$checks,&$creates) {
                self::assertNull($member->fresh()->auto_task_id);
                self::assertSame(1,$creates);
                $checks++;
                if ($checks === 1) return ['members'=>[['policy_id'=>$sibling->policy_id,'decision'=>'would_replace','source'=>['required_failures'=>2]]]];
                return ['members'=>[['policy_id'=>$sibling->policy_id,'decision'=>'blocked','blockers'=>['credential_health_blocked']]]];
            });
            app()->instance(\App\Services\ServerMachine\Cloud\MachineFailoverShadow::class,$shadow);
            $publish($packet($new,$ip,time(),true));
            $step(); $step();
            self::assertCount(1,$journal()['absent_at']);
            $pool = \App\Services\ServerMachine\Cloud\MachineFailoverPool::class;
            $pool::configure(1,1,$this->admin->id);
            $reserve = fn () => DB::transaction(fn () => $pool::reserve(82,'other.example.test'));
            foreach ([0,1,2] as $count) {
                $this->code('handover_slot_held',$reserve);
                self::assertSame($task->id,$member->fresh()->auto_task_id);
                self::assertSame('waiting_ipv4_probe',$task->fresh()->status);
                self::assertSame(0,$checks);
                $clock->at+=10;
                $step();
                self::assertCount($count,$journal()['absent_at']);
            }
            self::assertSame('outcome_uncertain',$journal()['first_error']);
            self::assertSame(1,$checks);
            self::assertSame(1,$starts);
            self::assertNull($member->fresh()->auto_task_id);
            self::assertSame('failed',$task->fresh()->status);
            $clock->assertCleanupClear($service);
            self::assertSame(2,$reserve()['slot']);
            self::assertSame($clock->at+$policy->cooldown_seconds,$clock->lastAutomatic($policy)['retry_at']);
            self::assertNotContains('790',app(MachineProvisionLimits::class)->usage(Account::findOrFail($task->account_id))['external_ids']);
            // The deleted child is still present in the last three-Agent roster.
            $conflict::observe($redis,$machine->id,180,$ids);
            self::assertSame($ids,$conflict::pair($redis,$machine->id));
            self::assertTrue($clock->recentlyCleaned($machine,$service,$new));
            self::assertFalse($clock->recentlyCleaned($machine,$service+1,$new));
            foreach ([1,6] as $delta) {
                $publish($packet($source->installation_id,$source->ip,$clock->at+$delta,false));
                $scan();
            }
            // The sibling's credentials require intervention even while this
            // member is cooling. Verify the actual retry clock independently.
            self::assertTrue($clock->cooling($clock->lastAutomatic($policy)));
            self::assertGreaterThan(1, $checks);
            self::assertSame('credential_health_blocked',DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service)->value('blocker'));
            self::assertSame(1,$creates);
            self::assertSame('active',$source->fresh()->status);
            self::assertSame('active',$sibling->fresh()->status);
            self::assertEquals($dns,DB::table('v2_machine_failover_dns_slot')->get()->toArray());
            // The fake Redis does not expire its 180s roster during the cooldown.
            $conflict::observe($redis,$machine->id,180,[$sibling->installation_id,$source->installation_id]);
            $clock->at=$journal()['retry_at']-1;
            $scan();
            self::assertSame(1,$creates);
            $before=$checks;
            $clock->at++;
            $scan();
            self::assertSame($before+1,$checks);
            self::assertSame(2,$creates,json_encode(DB::table(MachineFailoverServiceAuto::TABLE)->first()));
            self::assertNotSame($task->id,$member->fresh()->auto_task_id);
            $scan();
            self::assertSame(2,$creates);
            $proof=$journal(); $proof['absent_at']=[];
            $task->refresh()->update(['payload'=>array_replace($task->payload,['auto_candidate_cleanup'=>$proof])]);
            self::assertFalse($clock->recentlyCleaned($machine,$service,$new));
            $this->code('candidate_cleanup_unconfirmed',fn ()=>$clock->lastAutomatic($policy));
            return;
        }
        $publish($packet($new,$ip,time(),true));
        if ($manual) {
            self::assertSame([],$writes);
            $step(); $scan();
            self::assertSame('accepted',$task->fresh()->status);
            self::assertSame('completed',\App\Models\MachineFailoverExecution::findOrFail($runId)->status,
                json_encode([$writes,DB::table('v2_machine_failover_execution_member')->value('reason')]));
            self::assertSame('retained',$source->fresh()->status); self::assertSame('active',$sibling->fresh()->status);
            self::assertSame($expectedCreates,$creates); self::assertEquals($settings,(array)$auto->first());
            self::assertSame(['501','503'],$writes); self::assertSame($expected,$rows);
            self::assertNull($grant->fresh()->writer_slot); self::assertNotNull($grant->fresh()->closure_receipt);
            config(['machine_failover.manual_record_enrollment_scopes'=>[$service=>$webPolicy]]);
            self::assertNull($op->preview($service,$rev,$this->admin->id,$member->id)['blocker']);
            self::assertSame($expectedCreates,$creates);
            if ($inherited) $this->verifyChildRetirement($task, $source, $sibling, $rows, $held);
            return;
        }
        $readback['external_id']='wrong'; $step();
        self::assertSame('active',$source->fresh()->status); self::assertSame($task->id,$member->fresh()->auto_task_id);
        $readback=$remote;
        // A stale job cannot promote. A new service scan can resume only the already bound instance.
        DB::beginTransaction();
        try {
            $switch=DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service);
            $generation=(int)(clone $switch)->value('generation');
            $switch->update(['enabled'=>false,'generation'=>$generation+1]);
            $worker=app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class);
            $worker->resume($task->id);
            self::assertSame('active',$source->fresh()->status);
            $switch->update(['enabled'=>true,'generation'=>$generation+2]);
            $worker->resume($task->id);
            self::assertSame('active',$source->fresh()->status);
            self::assertSame($task->id,$member->fresh()->auto_task_id); self::assertSame($expectedCreates,$creates);
            $scan($generation+2);
            self::assertSame('accepted',$task->fresh()->status, (string)$switch->value('blocker'));
            self::assertNull($member->fresh()->auto_task_id);
            self::assertSame($expectedCreates,$creates);
        } finally { DB::rollBack(); }
        $step(); $scan();
        self::assertSame('accepted',$task->fresh()->status); self::assertNull($member->fresh()->auto_task_id);
        if ($afterPublish) self::assertArrayNotHasKey('completed_at', $task->fresh()->payload['child_retirement'] ?? []);
        elseif (\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::memberAllowance($service)) {
            $proof = $task->fresh()->payload['child_retirement'];
            self::assertNotEmpty($proof['completed_at']);
            self::assertNull($proof['published']['aaaa']);
            $old = Resource::findOrFail($source->resource_id);
            $retirement = app(\App\Services\ServerMachine\Cloud\MachineCloudRetirement::class);
            $account = Account::findOrFail($old->account_id);
            self::assertSame($proof,$retirement->switchedSource($old,$account)['child']);
            $account->revision++;
            self::assertNull($retirement->switchedSource($old,$account));
        } else self::assertArrayNotHasKey('child_retirement', $task->fresh()->payload);
        self::assertSame('retained',$source->fresh()->status);
        self::assertSame($new,\App\Models\MachineOwnedInstance::query()->where('active_policy_id',$policy->id)->sole()->installation_id);
        $last=\App\Models\MachineFailoverObservation::query()->where('policy_id',$policy->id)->latest('id')->firstOrFail();
        self::assertSame([$new,'healthy',0],[$last->installation_id,$last->state,$last->consecutive_failures]);
        self::assertSame($oldSibling,$private[$sibling->installation_id]); self::assertEquals($dns,DB::table('v2_machine_failover_dns_slot')->get()->toArray());
        self::assertSame($expectedCreates,$creates); self::assertSame(2+$expectedCreates+(int)$this->preflightRejected,Task::query()->count()); Http::assertNotSent(fn ($request)=>$request->method()!=='GET');
    }

    private function verifyChildRetirement(Task $task, $source, $sibling, array &$rows, $held): void
    {
        $proof = $task->fresh()->payload['child_retirement'];
        self::assertSame('503', $proof['published']['aaaa']);
        self::assertSame($source->id, $proof['source']['instance']['id']);
        $old = Resource::findOrFail($source->resource_id);
        $account = Account::findOrFail($old->account_id);
        $new = \App\Models\MachineOwnedInstance::where('task_id',$task->id)->sole();
        $retire = app(\App\Services\ServerMachine\Cloud\MachineCloudRetirement::class);
        $health = ['evidence_current'=>true,'probe'=>['state'=>'healthy','installation_id'=>$new->installation_id,'valid_until'=>time()+100]];
        $observer = $this->createMock(MachineFailoverObserver::class);
        $observer->method('summary')->willReturnCallback(function () use (&$health) { return $health; });
        app()->instance(MachineFailoverObserver::class, $observer);
        self::assertSame($proof['completed_at'], $retire->switchedSource($old,$account)['completed_at']);
        $this->verifyConsecutiveRetirements($retire,$proof,$source,$old,$account,$health);
        $remote = $old->only(['external_id','label','size','region','provider_created_at','public_ips','status']);
        $missing = false;
        $readError = false;
        $reads = 0;
        $client = $this->createMock(\App\Services\ServerMachine\Cloud\CloudClient::class);
        $client->method('inventory')->willReturnCallback(function ($a) use (&$missing,$old) {
            $items = Resource::where('account_id',$a->id)->get()->reject(fn ($r) => $missing && $r->id === $old->id)
                ->map(fn ($r) => $r->only(['external_id','provider_created_at']))->values()->all();
            return ['resources'=>$items,'pages'=>1,'total'=>count($items)];
        });
        $client->method('instance')->willReturnCallback(function ($a,$id) use ($old,&$missing,&$reads,&$remote,&$readError) {
            self::assertSame([$old->account_id,$old->external_id],[$a->id,$id]);
            if (!$missing) return $remote;
            ++$reads;
            if ($readError) throw new \App\Services\ServerMachine\Cloud\CloudRequestFailure(['code'=>'unavailable','http_status'=>503,'kind'=>'unavailable']);
            throw new \App\Services\ServerMachine\Cloud\CloudRequestFailure(['code'=>'missing','http_status'=>404,'kind'=>'resource_missing']);
        });
        $cloud = $this->getMockBuilder(\App\Services\ServerMachine\Cloud\MachineCloudService::class)
            ->disableOriginalConstructor()->onlyMethods(['provider'])->getMock();
        $cloud->method('provider')->willReturn($client);
        app()->instance(\App\Services\ServerMachine\Cloud\MachineCloudService::class, $cloud);
        $cleanup = app(\App\Services\ServerMachine\Cloud\MachineCloudCleanup::class);
        $deletes = 0;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$deletes,$old) {
            self::assertSame('DELETE',$request->method());
            self::assertSame('https://api.digitalocean.com/v2/droplets/'.$old->external_id,$request->url());
            self::assertSame('delete_pending',$old->fresh()->cleanup_state);
            ++$deletes;
            return Http::response([],503);
        });
        $clock = \Illuminate\Support\Carbon::class;
        try {
            $cleanup->settings(true, 24, 1, $this->admin->id);
            $start = max($proof['completed_at'],$cleanup::policy()['enabled_since']);
            $clock::setTestNow($clock::createFromTimestamp($start+86399));
            $member = \App\Models\MachineFailoverMember::findOrFail($proof['scope']['member']);
            \App\Services\ServerMachine\Cloud\MachineChildRetirement::published($task->fresh(),$member,$proof['scope']['set'],true);
            self::assertSame($proof, $task->fresh()->payload['child_retirement']);
            $health['probe']['valid_until'] = $start+86500;
            $cleanup->run();
            self::assertSame(0,$deletes);
            $clock::setTestNow(now()->addSeconds(1));
            $health['probe']['state'] = 'failed';
            $cleanup->run();
            $health['probe']['state'] = 'healthy';
            $health['probe']['installation_id'] = $sibling->installation_id;
            $cleanup->run();
            $health['probe']['installation_id'] = $new->installation_id;
            $health['probe']['valid_until'] = $start+86400;
            $cleanup->run();
            $health['probe']['valid_until'] = $start+86500;
            $rows[] = ['id'=>'599','type'=>'A','content'=>$source->ip];
            $cleanup->run();
            array_pop($rows);
            // Same-service writers still block; a different service keeps its own slot throughout.
            $otherService = $held->service_id;
            $scope = $held->stop_receipt;
            $held->update(['service_id'=>$member->service_id,'stop_receipt'=>array_replace_recursive($scope,['pool'=>['service'=>$member->service_id]])]);
            $cleanup->run();
            self::assertSame(0,$deletes);
            self::assertSame(2,$held->fresh()->writer_slot);
            $held->update(['service_id'=>$otherService,'stop_receipt'=>array_replace_recursive($scope,['pool'=>['hostname'=>'original.example.test']])]);
            $cleanup->run();
            self::assertSame(0,$deletes);
            $held->update(['stop_receipt'=>$scope]);
            $denied = $this->history(Policy::findOrFail($source->policy_id),$account);
            $denied->update(['dispatched_at'=>time()-100,'external_id'=>null,'provider_created_at'=>null,
                'bootstrap_at'=>null,'bootstrap_state'=>null,'public_ips'=>[],'payload'=>['plan'=>['provider'=>$account->provider]]]);
            $denied->refresh();
            $failure = ['provider'=>$account->provider,'kind'=>'auth_invalid','http_status'=>401,'outcome'=>'rejected',
                'requires_review'=>false,'rotation_candidate'=>true];
            $evidence = ['credential_failure'=>$failure,'credential_failure_operation'=>'create'];
            $denied->update(['evidence'=>$evidence + ['manual_no_create'=>'invalid']]);
            $cleanup->run();
            self::assertSame(0,$deletes);
            $denied->update(['evidence'=>$evidence + ['manual_no_create'=>
                \App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::seal($denied,'create',$failure)]]);
            $rows[3]['id'] = '599';
            $cleanup->run();
            $rows[3]['id'] = '503';
            $rows[1]['content'] = '1.1.1.1';
            $cleanup->run();
            $rows[1]['content'] = $new->ip;
            $remote['provider_created_at'] = '2026-01-03T00:00:00Z';
            $cleanup->run();
            self::assertSame(0,$deletes);
            $remote['provider_created_at'] = $old->provider_created_at;
            $cleanup->run();
            self::assertSame(1,$deletes);
            $cleanup->run();
            $missing = true;
            $cleanup->run();
            self::assertSame('checking',$old->fresh()->cleanup_state);
            self::assertSame('retained',$source->fresh()->status);
            $clock::setTestNow(now()->addSeconds(3599));
            $cleanup->run();
            self::assertSame('checking',$old->fresh()->cleanup_state);
            self::assertSame('retained',$source->fresh()->status);
            $clock::setTestNow(now()->addSecond());
            $readError = true;
            self::assertSame(1,$cleanup->run()['errors']);
            self::assertSame('retained',$source->fresh()->status);
            self::assertSame('checking',$old->fresh()->cleanup_state);
            $readError = false;
            $readsBefore = $reads;
            $this->verifyRetirementCloseoutBranches($old, $source, $account, $task, $cleanup);
            self::assertGreaterThan($readsBefore,$reads);
            $readsBefore = $reads;
            $cleanup->run();
            self::assertSame($readsBefore+1,$reads);
            self::assertSame('missing',$old->fresh()->cleanup_state);
            self::assertSame('absent',$source->fresh()->status);
            $cleanup->run();
            self::assertSame(1,DB::table('v2_machine_cleanup_event')->where('resource_id',$old->id)
                ->where('action','retirement_closed')->count());
            self::assertSame(1,$deletes);
            self::assertSame('active',$sibling->fresh()->status);
            self::assertSame('active',$new->fresh()->status);
        } finally {
            $clock::setTestNow();
        }
    }

    private function verifyRetirementCloseoutBranches(Resource $old, $source, Account $account, Task $next, $cleanup): void
    {
        $meta = $old->fresh()->cleanup_meta;
        self::assertArrayHasKey('owner_seal',$meta);
        $cases = ['legacy missing'=>true, 'wrong predecessor'=>false, 'different delete intent'=>false,
            'no first read'=>false, 'raw missing flag'=>false, 'invalid seal'=>false, 'rotated credential'=>false];
        foreach ($cases as $case => $expected) {
            $time = now();
            DB::beginTransaction();
            try {
                $m = $meta;
                if ($case === 'invalid seal') $m['owner_seal'] = '';
                else unset($m['owner_seal']);
                if ($case === 'raw missing flag') unset($m['sent_at']);
                $old->fresh()->update(['cleanup_state'=>'missing', 'cleanup_meta'=>$m]);
                if ($case === 'wrong predecessor') {
                    $payload = $next->fresh()->payload;
                    $payload['child_retirement']['source']['instance']['installation_id'] = 'another-installation';
                    $next->fresh()->update(['payload'=>$payload]);
                }
                $events = DB::table('v2_machine_cleanup_event')->where('resource_id',$old->id);
                if ($case === 'different delete intent') (clone $events)->where('action','delete_intent')->update(['external_id'=>'999999']);
                if ($case === 'no first read') (clone $events)->where('action','first_absence')->delete();
                if ($case === 'rotated credential') {
                    $account->fresh()->increment('revision');
                    $cleanup->run();
                    \Illuminate\Support\Carbon::setTestNow(now()->addHour());
                }
                self::assertSame(0,$cleanup->run()['errors'],$case);
                self::assertSame($expected?'absent':'retained',$source->fresh()->status,$case);
                self::assertSame((int)$expected,(clone $events)->where('action','retirement_closed')->count(),$case);
                if ($expected) {
                    $receipt = $old->fresh()->cleanup_meta['retirement_receipt'];
                    self::assertEquals(['owner_id'=>$source->id,'task_id'=>$source->task_id,'account_revision'=>$account->revision,
                        'sent_at'=>$m['sent_at'],'first_absence'=>$m['missing_at'],'second_absence'=>now()->timestamp],$receipt);
                    $cleanup->run();
                    self::assertSame($receipt,$old->fresh()->cleanup_meta['retirement_receipt']);
                } else self::assertArrayNotHasKey('retirement_receipt',$old->fresh()->cleanup_meta);
            } finally {
                DB::rollBack();
                \Illuminate\Support\Carbon::setTestNow($time);
            }
        }
    }

    // Insert the preceding A -> B link behind the fixture's real B -> C handover.
    private function verifyConsecutiveRetirements($retire,array $latest,$middle,$resource,$account,array &$health): void
    {
        DB::beginTransaction();
        try {
            $b = Task::findOrFail($middle->task_id);
            $a = $b->replicate();
            $id = bin2hex(random_bytes(16));
            $a->forceFill(['id'=>(string)\Illuminate\Support\Str::uuid(),'request_key'=>hash('sha256',$id),
                'marker'=>'keli-create-'.substr($id,0,24),'installation_id'=>$id,'external_id'=>'788','public_ips'=>['8.8.8.7']])->save();
            $r = $resource->replicate();
            $r->forceFill(['installation_id'=>$id,'external_id'=>'788','public_ips'=>['8.8.8.7']])->save();
            $prior = $middle->fresh()->replicate();
            $prior->forceFill(['task_id'=>$a->id,'resource_id'=>$r->id,'installation_id'=>$id,'ip'=>'8.8.8.7'])->save();
            $active = clone $prior;
            $active->forceFill(['active_policy_id'=>$middle->policy_id,'status'=>'active']);
            $from = app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)
                ->sourcePin(Policy::findOrFail($middle->policy_id),$active);
            $time = $latest['completed_at']-600;
            $first = ['source'=>$from,'task'=>$b->id,'completed_at'=>$time,'scope'=>$latest['scope'],
                'published'=>['target'=>$latest['source'],'aaaa'=>null],'pin'=>$retire::pin($r,$account)];
            $pin = ['operation'=>\App\Services\ServerMachine\Cloud\MachineFailoverChildReplacement::MODE,
                'source'=>$prior->id,'member'=>$latest['scope']['member'],'service'=>$latest['scope']['service']];
            $b->update(['finished_at'=>$time-1,'payload'=>array_replace($b->payload,['pending_source'=>$pin,'child_retirement'=>$first]),
                'evidence'=>array_replace($b->evidence,['replaced_source_id'=>$prior->id])]);
            $proof = $retire->switchedSource($r,$account);
            self::assertSame($time,$proof['completed_at']);
            self::assertSame($latest['completed_at'],$proof['published_at']);
            self::assertSame($latest,$proof['child']);
            self::assertSame($latest['completed_at'],$retire->switchedSource($resource,$account)['completed_at']);
            $resource->update(['cleanup_state'=>'missing']);
            self::assertSame($proof,$retire->switchedSource($r,$account));
            $middle->fresh()->update(['status'=>'absent']);
            self::assertNull($retire->switchedSource($r,$account));
            $sent = $latest['completed_at'] + 1;
            $closed = ['owner_id'=>$middle->id,'task_id'=>$b->id,'account_revision'=>$b->account_revision,
                'sent_at'=>$sent,'first_absence'=>$sent+1,'second_absence'=>$sent+3601];
            $resource->update(['cleanup_meta'=>['retirement_receipt'=>$closed,'missing_revision'=>$b->account_revision,
                'sent_at'=>$sent,'missing_at'=>$sent+1]]);
            $now = \Illuminate\Support\Carbon::getTestNow();
            $expires = $health['probe']['valid_until'];
            try {
                \Illuminate\Support\Carbon::setTestNow(now()->addHours(2));
                self::assertNull($retire->switchedSource($r,$account));
                $health['probe']['valid_until'] = now()->timestamp+100;
                self::assertSame($proof,$retire->switchedSource($r,$account));
            } finally {
                $health['probe']['valid_until'] = $expires;
                \Illuminate\Support\Carbon::setTestNow($now);
            }
            $middle->fresh()->update(['status'=>'retained']);
            $first['published']['target']['instance']['installation_id'] = $id;
            $b->update(['payload'=>array_replace($b->payload,['child_retirement'=>$first])]);
            self::assertNull($retire->switchedSource($r,$account));
        } finally { DB::rollBack(); }
    }

    private function input(array $catalog): array
    {
        return ['name' => 'Independent group', 'provider' => $catalog['provider'], 'credential_group_id' => $this->group->id,
            'catalog_fingerprint' => $catalog['fingerprint'], 'machine_id' => $this->machine->id,
            'region' => $catalog['regions'][0]['id'], 'size' => $catalog['sizes'][0]['id'], 'image' => $catalog['images'][0]['id'],
            'failure_threshold' => 2, 'stale_after_seconds' => 300, 'cooldown_seconds' => 1800, 'monthly_limit_usd' => 100,
            'daily_limit' => 1, 'dns_credential_id' => null, 'dns_hostname' => '', 'isolation_confirmed' => true];
    }
    private function policy(): Policy
    {
        $row = app(MachineFailoverPolicyService::class)->save($this->input($this->catalog()), $this->admin->id);
        return Policy::query()->findOrFail($row['id']);
    }

    public static function credentialWaitReasons(): array
    {
        return [
            'revoked token'=>[401,'waiting_for_credential','auth_invalid'],
            'insufficient token permissions'=>[403,'waiting_for_credential','permission_denied'],
            'unclassified preflight refusal'=>[422,'credential_group_exhausted','request_rejected'],
            'invalid size'=>[422,'credential_group_exhausted','template_invalid',['errors'=>[['field'=>'type','reason'=>'invalid size']]]],
            'rate limit'=>[429,'credential_group_exhausted','rate_limited'],
            'provider outage'=>[503,'credential_group_exhausted','provider_unavailable'],
        ];
    }

    #[DataProvider('credentialWaitReasons')]
    public function test_only_confirmed_credential_refusals_are_reported_as_waiting_for_a_token(int $status,string $expected,string $kind,?array $body=null): void
    {
        $policy = $this->policy();
        (require base_path('database/migrations/2026_11_07_160000_create_machine_credential_health.php'))->up();
        $decision = app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('linode','GET',$status,$body);
        $health = app(\App\Services\ServerMachine\Cloud\MachineCloudCredentialHealth::class);
        $plan = $policy->only(['region','size','image']);
        $health->record($this->linode, new \App\Services\ServerMachine\Cloud\CloudRequestFailure($decision),'preflight','fixture',$plan);
        $this->code($expected,fn () => app(MachineFailoverCredentials::class)->selection($policy,describeCredentialWait:true));
        self::assertSame([['kind'=>$kind,'operation'=>'preflight','http_status'=>$status]], $health->groupBlockers($this->group->id,'linode',$plan));
        self::assertSame([], $health->groupBlockers($this->group->id,'digitalocean',$plan));
        if ($status === 422) self::assertSame([], $health->groupBlockers($this->group->id,'linode',['region'=>'other'] + $plan));
        $this->second->update(['credentials'=>['api_token'=>'independent-token']]);
        $isolated = in_array($kind,['auth_invalid','permission_denied','request_rejected'],true);
        self::assertSame($isolated,$health->status($this->second,$plan)['eligible']);
        self::assertSame($isolated,$health->groupBlockers($this->group->id,'linode',$plan) === []);
        DB::table('v2_machine_credential_health')->update($status === 429 || $status === 503 ? ['blocked_until'=>time()-1] : ['cleared_at'=>time()]);
        self::assertSame([], $health->groupBlockers($this->group->id,'linode',$plan));
        self::assertSame(0,Task::count());
    }

    public function test_digitalocean_preflight_refusal_only_appears_on_1231_without_secrets_or_another_cloud_read(): void
    {
        $source = $this->policy();
        foreach (['2026_11_07_160000_create_machine_credential_health','2026_11_07_140000_create_machine_failover_services',
            '2026_12_03_000001_create_machine_failover_service_auto','2026_12_03_000003_add_machine_failover_check_timing',
            '2026_12_03_230000_scope_failover_members_to_independent_policies'] as $file)
            (require base_path('database/migrations/'.$file.'.php'))->up();
        $registry = app(MachineFailoverServiceRegistry::class);
        $service = $registry->save(['name'=>'123','members'=>[['policy_id'=>$source->id,'policy_revision'=>$source->revision,
            'enabled'=>true,'priority'=>1,'name'=>'123']]], $this->admin->id);
        $plan = ['region'=>'sgp1','size'=>'s-1vcpu-2gb','image'=>'debian-12-x64'];
        $child = $source->replicate();
        $child->fill($plan + ['name'=>'1231','slot'=>'child-1231','provider'=>'digitalocean'])->save();
        DB::table('v2_machine_failover_member')->insert(['service_id'=>$service['id'],'policy_id'=>$child->id,
            'policy_revision'=>$child->revision,'machine_id'=>$source->machine_id,'priority'=>2,'name'=>'1231',
            'created_at'=>time(),'updated_at'=>time()]);
        DB::table(MachineFailoverServiceAuto::TABLE)->update(['enabled'=>true,'blocker'=>'credential_group_exhausted']);
        $account = Account::query()->where('provider','digitalocean')->firstOrFail();
        $health = app(\App\Services\ServerMachine\Cloud\MachineCloudCredentialHealth::class);
        $decision = app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('digitalocean','GET',422,
            ['message'=>'raw-provider-message']);
        $health->record($account,new \App\Services\ServerMachine\Cloud\CloudRequestFailure($decision),'preflight','case-1231',$plan);
        $reads = Http::recorded()->count();
        $result = $registry->overview($service['id']);
        [$first,$second] = $result['services'][0]['members'];
        self::assertArrayNotHasKey('credential_blockers',$first);
        self::assertSame('1231',$second['name']);
        self::assertSame([['kind'=>'request_rejected','operation'=>'preflight','http_status'=>422]],$second['credential_blockers']);
        foreach (['synthetic-never-output-secret','raw-provider-message',$health->credentialKey($account)] as $secret)
            self::assertStringNotContainsString($secret,json_encode($result,JSON_THROW_ON_ERROR));
        $same = $this->account('digitalocean');
        self::assertFalse($health->status($same,$plan)['eligible']);
        self::assertTrue($health->status($same,['region'=>'ams3'] + $plan)['eligible']);
        $other = $this->account('digitalocean');
        $other->update(['credentials'=>['api_token'=>'another-key'],
            'group_id'=>app(MachineCloudGroupService::class)->save(['name'=>'Independent group'])->id]);
        self::assertTrue($health->status($other,$plan)['eligible']);
        self::assertSame([],$health->groupBlockers($other->group_id,'digitalocean',$plan));
        $same->update(['revision'=>2,'credentials'=>['api_token'=>'new-key']]);
        self::assertSame($same->id,app(MachineFailoverCredentials::class)->selection($child,describeCredentialWait:true)['account_id']);
        self::assertArrayNotHasKey('credential_blockers',$registry->overview($service['id'])['services'][0]['members'][1]);
        self::assertFalse($health->status($account,$plan)['eligible']);
        self::assertSame($reads,Http::recorded()->count());
        self::assertSame(0,Task::count());
    }

    public function test_credential_diagnosis_is_scoped_to_the_expanded_blocked_service_and_current_tokens(): void
    {
        $policy = $this->policy();
        foreach (['2026_11_07_160000_create_machine_credential_health','2026_11_07_140000_create_machine_failover_services',
            '2026_12_03_000001_create_machine_failover_service_auto','2026_12_03_000003_add_machine_failover_check_timing'] as $file)
            (require base_path('database/migrations/'.$file.'.php'))->up();
        $registry = app(MachineFailoverServiceRegistry::class);
        $service = $registry->save(['name'=>'123','members'=>[['policy_id'=>$policy->id,'policy_revision'=>$policy->revision,
            'enabled'=>true,'priority'=>1,'name'=>'1231']]], $this->admin->id);
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service['id']);
        $auto->update(['enabled'=>true,'blocker'=>'waiting_for_credential']);
        $view = fn (?int $id) => $registry->overview($id)['services'][0]['members'][0];
        $this->second->update(['credentials'=>['api_token'=>'alternate-test-token']]);
        $record = function (Account $account, int $status) {
            $decision = app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('linode','GET',$status);
            app(\App\Services\ServerMachine\Cloud\MachineCloudCredentialHealth::class)->record($account,
                new \App\Services\ServerMachine\Cloud\CloudRequestFailure($decision),'preflight','test-'.$status);
        };
        $record($this->linode,401);
        $id = $service['id'];
        self::assertArrayNotHasKey('credential_blockers',$view($id));
        $record($this->second,403);
        self::assertArrayNotHasKey('credential_blockers',$view(null));
        self::assertEqualsCanonicalizing(['permission_denied','auth_invalid'],array_column($view($id)['credential_blockers'],'kind'));
        $auto->update(['enabled'=>false]);
        self::assertArrayNotHasKey('credential_blockers',$view($id));
        $auto->update(['enabled'=>true,'blocker'=>'replacement_cooldown']);
        self::assertArrayNotHasKey('credential_blockers',$view($id));
        $auto->update(['blocker'=>'credential_group_exhausted']);
        $this->second->update(['credentials'=>['api_token'=>'replenished-test-token']]);
        self::assertArrayNotHasKey('credential_blockers',$view($id));
        self::assertSame(0,Task::count());
    }
    private function code(string $expected, callable $work): void
    {
        try { $work(); $this->fail('Expected ' . $expected); }
        catch (CloudException $error) { $this->assertSame($expected, $error->getMessage()); }
    }
    private function history(Policy $policy, Account $account, string $status = 'failed', ?string $slot = null): Task
    {
        $id = (string) Str::uuid();
        return Task::query()->create(['id' => $id, 'request_key' => hash('sha256', $id), 'admin_id' => $this->admin->id,
            'account_id' => $account->id, 'account_revision' => 1, 'machine_id' => $policy->machine_id,
            'machine_authority' => $policy->machine_authority, 'plan_hash' => hash('sha256', $id), 'slot' => $slot ?? $policy->slot,
            'installation_id' => bin2hex(random_bytes(16)), 'callback_hash' => hash('sha256', 'callback' . $id),
            'payload' => ['plan' => ['account_id' => $account->id]], 'marker' => hash('sha256', 'marker' . $id),
            'status' => $status, 'deadline_at' => time() + 900]);
    }

    public static function providers(): array { return [['linode', 'sg-sin-2', 'g6-standard-4', 'linode/debian12'], ['digitalocean', 'sgp1', 's-1vcpu-1gb', 'debian-12-x64'], ['vultr', 'sgp', 'vc2-1c-1gb', '2136']]; }
    #[DataProvider('providers')]
    public function test_native_catalog_and_group_policy_do_not_select_or_create_a_cloud_instance(string $provider, string $region, string $size, string $image): void
    {
        $catalog = $this->catalog($provider);
        $this->assertTrue($catalog['creation_provider_supported']);
        $this->assertSame($region, $catalog['regions'][0]['id']); $this->assertSame($size, $catalog['sizes'][0]['id']); $this->assertSame($image, $catalog['images'][0]['id']);
        $this->assertSame([$region], $catalog['sizes'][0]['regions']); $this->assertFalse($catalog['inventory_guaranteed']);
        $input = $this->input($catalog); $saved = app(MachineFailoverPolicyService::class)->save($input, $this->admin->id);
        $this->assertNull($saved['account_id']); $this->assertSame($this->group->id, $saved['credential_group_id']);
        $policy = Policy::query()->findOrFail($saved['id']); $this->assertNull($policy->account_revision);
        $this->assertSame($provider, $saved['provider']); $this->assertFalse($saved['execution_enabled']);
        $this->assertStringNotContainsString('synthetic-never-output-secret', json_encode([$catalog, $saved]));
        $this->assertStringNotContainsString('Private snapshot', json_encode($catalog));
        $this->assertSame($catalog, $this->catalog($provider)); Http::assertSentCount($provider === 'linode' ? 4 : 3);
        $result = app(MachineFailoverPolicyService::class)->rehearse($policy->id, $policy->revision, 'initial_setup');
        $this->assertNotContains('provider_creation_unsupported', array_column($result['checks'], 'code'));
        $this->assertNotContains('template_unsupported', array_column($result['checks'], 'code'));
        $this->assertFalse($result['executed']); Http::assertSentCount($provider === 'linode' ? 4 : 3);
        $this->assertSame(0, Task::query()->count()); Bus::assertNothingDispatched();
        $this->assertFalse(config('machine_provision.allow_live')); $this->assertFalse(config('machine_acceptance.allow_dns')); $this->assertFalse(config('machine_failover.allow_replacement'));
    }

    public function test_linode_versioned_image_ids_do_not_hide_debian_and_can_be_saved_as_catalog_options(): void
    {
        $catalog = $this->catalog();
        $this->assertSame(['linode/debian12', 'linode/ubuntu24.04'], array_column($catalog['images'], 'id'));
        $saved = app(MachineFailoverPolicyService::class)->save(array_replace($this->input($catalog), ['image' => 'linode/ubuntu24.04']), $this->admin->id);
        $this->assertSame('linode/ubuntu24.04', $saved['image']);
        $this->assertFalse($saved['execution_enabled']);
        $this->assertNotContains($saved['image'], config('machine_provision.supported_images'));
        Http::assertSentCount(4); Bus::assertNothingDispatched();
    }

    public function test_linode_catalog_still_rejects_malformed_image_ids(): void
    {
        $this->fault = 'invalid_image_id';
        $this->code('provider_invalid', fn () => $this->catalog());
        Http::assertSentCount(4); Bus::assertNothingDispatched();
    }

    public function test_region_size_and_image_are_validated_against_the_same_provider_snapshot(): void
    {
        $do = $this->input($this->catalog('digitalocean'));
        $service = app(MachineFailoverPolicyService::class);
        foreach (['region' => 'sg-sin-2', 'size' => 'g6-standard-4', 'image' => 'linode-debian12', 'region2' => 'ams3'] as $key => $value) {
            $this->code('provider_template_mismatch', fn () => $service->save(array_replace($do, [str_starts_with($key, 'region') ? 'region' : $key => $value]), $this->admin->id));
        }
        $this->code('catalog_expired', fn () => $service->save(array_replace($do, ['provider' => 'vultr']), $this->admin->id));
        $this->code('invalid_policy', fn () => $service->save($do + ['account_id' => $this->linode->id], $this->admin->id));
        $this->assertSame(0, Policy::query()->count());
    }

    public function test_catalog_endpoint_requires_admin_and_rejects_extra_authority_fields(): void
    {
        $controller = new \App\Http\Controllers\V2\Admin\Server\MachineFailoverController();
        foreach ([null, (object) ['is_admin' => false, 'banned' => false], (object) ['is_admin' => true, 'banned' => true]] as $actor) {
            $request = \Illuminate\Http\Request::create('/synthetic', 'GET'); $request->setUserResolver(fn () => $actor);
            try { $controller->catalog($request, app(MachineCloudCatalog::class)); $this->fail('Expected forbidden'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) { $this->assertSame(403, $error->getStatusCode()); }
        }
        $request = \Illuminate\Http\Request::create('/synthetic', 'GET', ['provider' => 'linode', 'credential_group_id' => $this->group->id, 'allow_live' => true]);
        $request->setUserResolver(fn () => $this->admin);
        $this->assertSame(422, $controller->catalog($request, app(MachineCloudCatalog::class))->getStatusCode()); Http::assertNothingSent();
    }

    public function test_image_minimum_disk_is_rechecked_on_the_backend(): void
    {
        $catalog = $this->catalog('digitalocean'); $input = $this->input($catalog);
        $catalog['images'][0]['min_disk_gib'] = 80;
        Cache::put('machine-cloud:catalog:v2:' . $catalog['pool_fingerprint'], $catalog, 600);
        $this->code('provider_template_mismatch', fn () => app(MachineCloudCatalog::class)->validate($input));
        $this->assertSame(0, Policy::query()->count());
    }

    public function test_expired_or_changed_group_catalog_cannot_authorize_a_new_template(): void
    {
        $catalog = $this->catalog(); $input = $this->input($catalog);
        $key = 'machine-cloud:catalog:v2:' . $catalog['pool_fingerprint'];
        Cache::put($key, array_replace($catalog, ['expires_at' => time() - 1]), 600);
        $this->code('catalog_expired', fn () => app(MachineCloudCatalog::class)->validate($input));
        $catalog = $this->catalog('linode', true); $input = $this->input($catalog);
        $this->linode->fill(['group_revision' => 2])->save();
        $this->code('catalog_expired', fn () => app(MachineCloudCatalog::class)->validate($input));
        $this->assertSame(0, Policy::query()->count());
    }

    public function test_saved_policy_runtime_refreshes_expired_catalog_without_changing_policy_or_editor_gate(): void
    {
        $policy = $this->policy(); $before = $policy->getAttributes();
        $pool = app(MachineFailoverCredentials::class)->pool($this->group->id, 'linode');
        Cache::forget('machine-cloud:catalog:v2:' . $pool['fingerprint']);
        $checks = app(MachineFailoverPolicyService::class)->localChecks($policy);
        $this->assertContains(['code' => 'provider_template_valid', 'status' => 'passed'], $checks);
        $this->assertNotContains('catalog_expired', array_column($checks, 'code'));
        $this->assertSame($before, $policy->fresh()->getAttributes());
        Http::assertSentCount(8);
        app(MachineFailoverPolicyService::class)->localChecks($policy);
        Http::assertSentCount(8);
        $this->code('catalog_expired', fn () => app(MachineCloudCatalog::class)->validate(array_replace($policy->toArray(), ['catalog_fingerprint' => str_repeat('0', 64)])));
        $this->assertSame(0, Task::query()->count()); Bus::assertNothingDispatched();
    }

    public static function savedTemplateProviders(): array { return [['linode'], ['digitalocean'], ['vultr']]; }

    public function test_saved_template_refresh_does_not_reenter_the_callers_group_lock(): void
    {
        $policy = $this->policy();
        $pool = app(MachineFailoverCredentials::class)->pool($this->group->id, 'linode');
        Cache::forget('machine-cloud:catalog:v2:' . $pool['fingerprint']);
        $before = Http::recorded()->count();
        $checks = app(MachineFailoverPolicyService::class)->localChecks($policy, observationOnly: true);
        self::assertContains('provider_not_checked', array_column($checks, 'code'));
        self::assertNotContains('provider_template_valid', array_column($checks, 'code'));
        Http::assertSentCount($before);
        $catalog = app(MachineCloudGroupService::class)->withGroup($this->group->id,
            fn () => app(MachineCloudCatalog::class)->validateSavedTemplate($policy));
        $this->assertSame($pool['fingerprint'], $catalog['pool_fingerprint']);
        Http::assertSentCount(8);
        $this->assertSame(0, Task::query()->count()); Bus::assertNothingDispatched();
    }

    public function test_saved_template_refresh_rejects_a_pool_change_during_read(): void
    {
        $policy = $this->policy(); $before = $policy->getAttributes();
        $pool = app(MachineFailoverCredentials::class)->pool($this->group->id, 'linode');
        $key = 'machine-cloud:catalog:v2:' . $pool['fingerprint']; Cache::forget($key);
        $this->fault = 'move';
        $this->code('credential_group_changed', fn () => app(MachineCloudCatalog::class)->validateSavedTemplate($policy));
        $this->assertNull(Cache::get($key));
        $this->assertSame($before, $policy->fresh()->getAttributes());
        $this->assertSame(0, Task::query()->count()); Bus::assertNothingDispatched();
    }

    #[DataProvider('savedTemplateProviders')]
    public function test_saved_template_refresh_rejects_removed_options_and_provider_errors(string $provider): void
    {
        $catalog = $this->catalog($provider); $input = $this->input($catalog);
        $saved = app(MachineFailoverPolicyService::class)->save($input, $this->admin->id);
        $policy = Policy::query()->findOrFail($saved['id']); $before = $policy->getAttributes();
        $key = 'machine-cloud:catalog:v2:' . $catalog['pool_fingerprint'];
        $catalog['sizes'] = [];
        Cache::put($key, $catalog, 600);
        $this->code('provider_template_mismatch', fn () => app(MachineCloudCatalog::class)->validateSavedTemplate($policy));
        Cache::forget($key); $this->fault = 'forbidden';
        $this->code('provider_forbidden', fn () => app(MachineCloudCatalog::class)->validateSavedTemplate($policy));
        $this->assertNull(Cache::get($key));
        $this->assertSame($before, $policy->fresh()->getAttributes());
        $this->assertSame(0, Task::query()->count()); Bus::assertNothingDispatched();
    }

    public static function catalogFaults(): array { return [['forbidden', 'provider_forbidden'], ['duplicate', 'catalog_incomplete'], ['malformed', 'provider_invalid'], ['incomplete', 'catalog_incomplete'], ['miscount', 'catalog_incomplete'], ['next', 'catalog_incomplete']]; }
    #[DataProvider('catalogFaults')]
    public function test_failed_catalog_refresh_discards_previous_proof_and_never_uses_foreign_options(string $fault, string $expected): void
    {
        $input = $this->input($this->catalog('digitalocean')); $this->fault = $fault;
        $this->code($expected, fn () => $this->catalog('digitalocean', true));
        $this->code('catalog_expired', fn () => app(MachineCloudCatalog::class)->validate($input));
        Http::assertNotSent(fn ($request) => !str_starts_with($request->url(), 'https://api.digitalocean.com/v2/'));
    }

    public function test_credential_edits_during_catalog_read_cannot_publish_a_valid_snapshot(): void
    {
        $this->fault = 'move'; $this->code('credential_group_changed', fn () => $this->catalog());
        $this->assertSame(0, Policy::query()->count());
    }

    public function test_group_selection_skips_busy_members_and_never_uses_other_providers(): void
    {
        (require base_path('database/migrations/2026_11_07_140000_create_machine_failover_services.php'))->up();
        (require base_path('database/migrations/2026_11_16_120000_add_machine_provision_limits.php'))->up();
        $policy = $this->policy(); $credentials = app(MachineFailoverCredentials::class);
        $this->assertSame($this->linode->id, $credentials->selection($policy)['account_id']);
        $this->history($policy, $this->linode, 'outcome_unknown', 'different-slot');
        $choice = $credentials->selection($policy); $this->assertSame($this->second->id, $choice['account_id']);
        $other = $this->history($policy, $this->second, 'accepted', 'different-slot');
        $other->update(['external_id'=>'8801', 'dispatched_at'=>time()-1]);
        $this->assertSame($this->second->id, $credentials->selection($policy)['account_id']);
        $this->second->forceFill(['provision_limits'=>['max_instances'=>1]])->save();
        $this->code('credential_capacity_full', fn () => app(MachineProvisionLimits::class)->assertAvailable($this->second->fresh()));
        $this->code('credential_group_exhausted', fn () => $credentials->selection($policy));
        $empty = app(MachineCloudGroupService::class)->save(['name' => 'Empty']);
        $this->code('credential_group_empty', fn () => $credentials->pool($empty->id, 'linode'));
    }

    public function test_preflight_refusal_leaves_the_same_creation_budget_for_selection_and_rotation(): void
    {
        $policy = $this->policy();
        $policy->daily_limit = 1;
        $this->second->update(['credentials'=>['api_token'=>'new-test-token']]);
        (require base_path('database/migrations/2026_11_07_160000_create_machine_credential_health.php'))->up();
        $credentials = app(MachineFailoverCredentials::class);
        $plan = $credentials->selection($policy) + $policy->only(['region','size','image']);
        $failure = app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('linode','GET',401);
        $task = $this->history($policy,$this->linode);
        $task->update(['payload'=>['plan'=>$plan],'reason'=>'provider_forbidden',
            'evidence'=>['credential_failure'=>$failure,'credential_failure_operation'=>'preflight']]);
        $this->history($policy, $this->second, 'accepted', 'sibling-slot')
            ->update(['external_id'=>'8802','dispatched_at'=>time()-1]);
        app(\App\Services\ServerMachine\Cloud\MachineCloudCredentialHealth::class)->record($this->linode,
            new \App\Services\ServerMachine\Cloud\CloudRequestFailure($failure),'preflight',$task->id,$plan);
        self::assertSame($this->second->id,$credentials->selection($policy)['account_id']);
        self::assertSame($this->second->id,$credentials->rotationPlan($policy,$task,$failure)['next_account_id']);
        $task->update(['dispatched_at'=>time()]);
        $this->code('credential_group_daily_budget',fn () => $credentials->selection($policy));
        self::assertNull($credentials->rotationPlan($policy,$task,$failure)['next_account_id']);
    }

    public function test_unknown_account_alias_requires_no_create_proof_only_for_the_original_post(): void
    {
        (require base_path('database/migrations/2026_11_07_160000_create_machine_credential_health.php'))->up();
        $this->second->update(['credentials'=>['api_token'=>'different-fixture-token']]);
        $policy = $this->policy();
        $credentials = app(MachineFailoverCredentials::class);
        $plan = $credentials->selection($policy) + $policy->only(['region','size','image']);
        $failure = app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)->response('linode','POST',401);
        $evidence = ['credential_failure'=>$failure, 'credential_failure_operation'=>'create'];
        $task = $this->history($policy, $this->linode);
        $task->update(['payload'=>['plan'=>$plan], 'dispatched_at'=>time()-1, 'evidence'=>$evidence]);
        $next = fn () => $credentials->rotationPlan($policy, $task, $failure, manual:true)['next_account_id'];
        self::assertNull($next());
        $evidence['manual_no_create'] = \App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::seal($task,'create',$failure);
        $task->update(['evidence'=>$evidence]);
        self::assertSame($this->second->id, $next());
        $task->update(['dispatched_at'=>$task->dispatched_at-1]);
        self::assertNull($next());
    }

    public function test_group_cannot_multiply_the_policy_daily_budget_across_tokens(): void
    {
        $policy = $this->policy(); $this->history($policy, $this->linode);
        $this->code('credential_group_daily_budget', fn () => app(MachineFailoverCredentials::class)->selection($policy));
    }

    public function test_child_replacement_budget_exception_does_not_cover_first_creation_or_another_member(): void
    {
        config(['machine_failover.operator_enabled' => true,
            'queue.connections.redis_failover' => ['driver' => 'redis', 'retry_after' => 90, 'block_for' => null]]);
        $policy = $this->policy();
        $this->history($policy, $this->linode);
        $blocked = fn () => app(MachineProvisionLimits::class)->memberDailyLimitBlocksReplacement($policy);
        $pin = ['generation' => 1, 'policy' => $policy->id];
        $operation = ['operation' => \App\Services\ServerMachine\Cloud\MachineFailoverChildReplacement::MODE];
        self::assertTrue(MachineFailoverOperatorPermit::pending($pin, $blocked));
        self::assertTrue(MachineFailoverOperatorPermit::pending(['policy' => $policy->id + 1] + $pin + $operation, $blocked));
        self::assertFalse(MachineFailoverOperatorPermit::pending($pin + $operation, $blocked));
        self::assertTrue($blocked());
    }

    public function test_first_retry_excludes_only_a_proven_refusal_for_the_same_template(): void
    {
        config(['machine_failover.operator_enabled'=>true,
            'queue.connections.redis_failover'=>['driver'=>'redis','retry_after'=>90,'block_for'=>null]]);
        $pin = ['id'=>(string)Str::uuid(),'revision'=>1,'service'=>12,'generation'=>1,'template'=>hash('sha256','template')];
        $policy = $this->policy();
        $policy->slot = \App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::slot($pin);
        $task = $this->history($policy,$this->linode);
        $task->update(['payload'=>['pending_source'=>$pin,'plan'=>['provider'=>'linode']],'dispatched_at'=>time()-100]);
        $next = ['retry_after_task'=>$task->id]+$pin;
        $count = fn () => app(MachineProvisionLimits::class)->policyCount($policy);
        self::assertSame(1,MachineFailoverOperatorPermit::pending($next,$count));
        $failure = ['provider'=>'linode','kind'=>'permission_denied','http_status'=>403,'outcome'=>'rejected',
            'requires_review'=>false,'rotation_candidate'=>true];
        $task->update(['evidence'=>['credential_failure'=>$failure,'credential_failure_operation'=>'create',
            'manual_no_create'=>\App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::seal($task,'create',$failure)]]);
        self::assertSame(0,MachineFailoverOperatorPermit::pending($next,$count));
        self::assertSame(1,MachineFailoverOperatorPermit::pending(['service'=>13]+$next,$count));
        self::assertSame(1,MachineFailoverOperatorPermit::pending(['revision'=>2]+$next,$count));
        $task->update(['external_id'=>'789']);
        self::assertSame(1,MachineFailoverOperatorPermit::pending($next,$count));
    }

    public function test_captured_task_credential_is_not_reselected_after_dispatch_or_group_change(): void
    {
        $policy = $this->policy(); $credentials = app(MachineFailoverCredentials::class);
        $choice = $credentials->selection($policy); $task = $this->history($policy, $this->linode, 'outcome_unknown');
        $task->fill(['payload' => ['plan' => array_reverse($choice,true)], 'dispatched_at' => time()])->save();
        $this->linode->fill(['group_id' => null, 'group_revision' => 2])->save();
        $this->assertTrue($credentials->owns($policy, $task));
        $this->assertSame($this->linode->id, $credentials->context($policy, $task)['account_id']);
        self::assertSame($choice,$credentials->context($policy,$task));
        $this->code('credential_group_changed', fn () => $credentials->assertPlan($choice));
        $task->fill(['dispatched_at' => null])->save();
        $this->code('credential_group_changed', fn () => $credentials->context($policy, $task));
    }

    public function test_group_cannot_be_deleted_while_referenced_and_rename_does_not_change_membership_proof(): void
    {
        $this->policy(); $groups = app(MachineCloudGroupService::class);
        $before = app(MachineFailoverCredentials::class)->pool($this->group->id, 'linode')['fingerprint'];
        $groups->save(['id' => $this->group->id, 'expected_revision' => 1, 'name' => 'Renamed']);
        $this->assertSame($before, app(MachineFailoverCredentials::class)->pool($this->group->id, 'linode')['fingerprint']);
        $this->code('group_in_use', fn () => $groups->delete($this->group->id, 2));
        $this->expectException(\RuntimeException::class);
        (require base_path('database/migrations/2026_11_07_120000_add_provider_groups_to_machine_failover.php'))->down();
    }

    public function test_legacy_account_policies_survive_upgrade_and_downgrade(): void
    {
        $input = $this->input($this->catalog()); unset($input['credential_group_id'], $input['provider'], $input['catalog_fingerprint']);
        $input['account_id'] = $this->linode->id;
        $saved = app(MachineFailoverPolicyService::class)->save($input, $this->admin->id); $this->assertSame($this->linode->id, $saved['account_id']);
        $migration = require base_path('database/migrations/2026_11_07_120000_add_provider_groups_to_machine_failover.php');
        $migration->down(); $this->assertFalse(Schema::hasColumn('v2_machine_failover_policy', 'credential_group_id'));
        $migration->up(); $this->assertSame($this->linode->id, Policy::query()->findOrFail($saved['id'])->account_id);
        $this->assertNull(Policy::query()->findOrFail($saved['id'])->credential_group_id);
    }

    public function test_explicit_conversion_to_legacy_does_not_retain_a_stale_group_scope(): void
    {
        $policy = $this->policy(); $input = $this->input($this->catalog());
        unset($input['credential_group_id'], $input['provider'], $input['catalog_fingerprint']);
        $input += ['id' => $policy->id, 'expected_revision' => $policy->revision, 'account_id' => $this->linode->id];
        $saved = app(MachineFailoverPolicyService::class)->save($input, $this->admin->id);
        $this->assertSame($this->linode->id, $saved['account_id']); $this->assertNull($saved['credential_group_id']);
        $this->assertNull($policy->fresh()->catalog_fingerprint);
    }

    public function test_ipv6_template_persists_and_reaches_the_provider_request_without_changing_legacy_defaults(): void
    {
        (require base_path('database/migrations/2026_12_04_180000_add_failover_member_ipv6.php'))->up();
        $catalog = $this->catalog('digitalocean');
        $saved = app(MachineFailoverPolicyService::class)->save($this->input($catalog) + ['create_ipv6'=>false],$this->admin->id);
        self::assertFalse($saved['create_ipv6']);
        $p = Policy::query()->findOrFail($saved['id']);
        $input = app(MachineFailoverCredentials::class)->selection($p) + ['slot'=>$p->slot,'machine_id'=>$p->machine_id,
            'region'=>$p->region,'size'=>$p->size,'image'=>$p->image,'panel_origin'=>'https://panel.example.test'];
        $plan = ProvisionPlan::normalize($input);
        self::assertFalse($plan['create_ipv6']);
        $credentials = app(MachineFailoverCredentials::class);
        $task = new Task(['account_id'=>$plan['account_id'],'payload'=>['plan'=>$plan]]);
        self::assertSame($credentials->selection($p),$credentials->context($p,$task));
        $this->code('invalid_plan',fn () => ProvisionPlan::normalize(array_replace($input,['create_ipv6'=>'false'])));
        $this->code('invalid_policy',fn () => app(MachineFailoverPolicyService::class)->save($this->input($this->catalog()) + ['create_ipv6'=>false],$this->admin->id));
        foreach (['digitalocean'=>[DigitalOceanProvisionClient::class,'ipv6'],'vultr'=>[\App\Services\ServerMachine\Cloud\VultrProvisionClient::class,'enable_ipv6']] as $provider=>[$class,$key]) {
            $client = app($class);
            $wire = fn ($v) => $client->buildRequest($v,'00000000-0000-0000-0000-000000000001','keli-create-'.str_repeat('a',24),'packages: []');
            $v = array_replace($plan,['image'=>$provider === 'vultr' ? '2136' : 'debian-12-x64']);
            foreach ([false,true] as $choice) {
                $request = $wire(array_replace($v,['create_ipv6'=>$choice]));
                self::assertSame($choice,$request[$key]);
                (new \ReflectionMethod($client,'creationRequest'))->invoke($client,$request,false);
            }
            unset($v['create_ipv6']); self::assertTrue($wire($v)[$key]);
        }
        self::assertSame(0,Task::query()->count()); Bus::assertNothingDispatched();
    }

    public function test_group_plan_preserves_native_provider_and_rejects_mismatched_provenance(): void
    {
        $policy = $this->policy(); $choice = app(MachineFailoverCredentials::class)->selection($policy);
        $plan = $choice + ['machine_id' => $policy->machine_id, 'slot' => $policy->slot, 'panel_origin' => 'https://panel.example.test',
            'region' => $policy->region, 'size' => $policy->size, 'image' => $policy->image, 'authorized_keys' => [], 'monthly_limit_usd' => 100];
        $normalized = ProvisionPlan::normalize($plan); $this->assertSame($choice['credential_pool'], $normalized['credential_pool']);
        $this->code('invalid_plan', fn () => ProvisionPlan::normalize(array_replace($plan, ['credential_pool' => array_replace($choice['credential_pool'], ['provider' => 'vultr'])])));
        $this->code('provisioning_disabled', fn () => app(MachineProvisionService::class)->queue($plan, str_repeat('r', 32), $this->admin->id));
        config(['machine_provision.allow_live' => true]);
        $this->code('invalid_plan', fn () => app(MachineProvisionService::class)->queue($plan, str_repeat('a', 32), $this->admin->id));
        $this->assertSame(0, Task::query()->count()); Bus::assertNothingDispatched();
    }
}
