<?php
namespace Tests\Unit\Services;

use App\Models\MachineCloudAccount;
use App\Models\MachineCloudResource;
use App\Models\MachineDnsCredential;
use App\Models\MachineDnsSetRuntime as Runtime;
use App\Models\MachineDnsSetFixture as Fixture;
use App\Models\MachineFailoverDnsRun as Run;
use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverDnsSlot as Slot;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsInspection;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsSimulation;
use App\Services\ServerMachine\Cloud\MachineFailoverExistingSource;
use App\Services\ServerMachine\Cloud\MachineFailoverPolicyService;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetPlanner;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetProvider;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetExecution as Engine;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetSimulationTransport as Driver;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Support\Carbon;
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

class MachineFailoverDnsSetsTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private MachineFailoverDnsRegistry $dns;
    private MachineFailoverDnsSimulation $simulation;
    private array $service;
    private User $admin;
    private MachineDnsCredential $cf;
    private MachineDnsCredential $ali;

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpInMemoryDatabase(); $this->bindJsonResponseFactory();
        app()->instance('encrypter', new Encrypter(str_repeat('s', 32), 'AES-256-CBC'));
        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app())); Bus::fake();
        foreach (['machine_provision', 'machine_failover', 'machine_acceptance'] as $key) config([$key => require base_path('config/' . $key . '.php')]);
        foreach (['2026_11_05_170000_create_machine_cloud_tables.php', '2026_11_06_010000_add_machine_cloud_providers.php',
            '2026_11_06_020000_create_machine_cloud_groups.php', '2026_11_05_160000_create_machine_dns_tables.php',
            '2026_11_05_220000_create_machine_provision_tasks.php', '2026_11_06_030000_create_machine_failover_policies.php',
            '2026_11_07_120000_add_provider_groups_to_machine_failover.php', '2026_11_06_050000_create_machine_acceptance_tables.php',
            '2026_11_09_140000_add_machine_dns_readback_state.php', '2026_11_07_140000_create_machine_failover_services.php',
            '2026_11_09_180000_create_machine_failover_dns_sets.php', '2026_11_09_200000_create_machine_dns_set_runtime.php'] as $file) (require base_path('database/migrations/' . $file))->up();
        Schema::create('v2_user', function (Blueprint $t) { $t->id(); $t->boolean('is_admin'); $t->boolean('banned')->default(false); $t->timestamps(); });
        Schema::create('v2_server_machine', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('token'); $t->boolean('is_active'); $t->timestamps(); });
        Schema::create('v2_server', function (Blueprint $t) { $t->id(); $t->integer('machine_id'); $t->boolean('enabled'); });
        $this->admin = User::query()->create(['is_admin' => true]);
        $account = MachineCloudAccount::query()->create(['name' => 'Synthetic cloud', 'provider' => 'linode', 'revision' => 1, 'credentials' => ['api_token' => 'synthetic-cloud-secret']]);
        $this->cf = MachineDnsCredential::query()->create(['name' => 'CF fixture', 'provider' => 'cloudflare', 'revision' => 1, 'credentials' => ['api_token' => 'synthetic-dns-secret']]);
        $this->ali = MachineDnsCredential::query()->create(['name' => 'Ali fixture', 'provider' => 'aliyun', 'revision' => 1,
            'credentials' => ['access_key_id' => 'synthetic-id', 'access_key_secret' => 'synthetic-dns-secret']]);
        $members = [];
        for ($i = 1; $i <= 2; $i++) {
            $machine = ServerMachine::query()->create(['name' => 'Isolated ' . $i, 'token' => 'synthetic-machine-secret-' . $i, 'is_active' => true]);
            DB::table('v2_server')->insert(['machine_id' => $machine->id, 'enabled' => true]);
            $policy = app(MachineFailoverPolicyService::class)->save(['name' => 'Policy ' . $i, 'machine_id' => $machine->id, 'account_id' => $account->id,
                'region' => 'sg-sin-2', 'size' => 'g6-standard-4', 'image' => 'linode/debian12', 'failure_threshold' => 2,
                'stale_after_seconds' => 300, 'cooldown_seconds' => 1800, 'monthly_limit_usd' => 100, 'daily_limit' => 1,
                'dns_credential_id' => $this->cf->id, 'dns_hostname' => 'policy-' . $i . '.example.test', 'isolation_confirmed' => true], $this->admin->id);
            $members[] = ['policy_id' => $policy['id'], 'policy_revision' => $policy['revision'], 'name' => 'Member ' . $i, 'priority' => $i, 'enabled' => true];
        }
        $this->service = app(MachineFailoverServiceRegistry::class)->save(['name' => 'DNS set fixture', 'max_parallel' => 1,
            'attempt_limit' => 2, 'monthly_cap_usd' => 200, 'members' => $members], $this->admin->id);
        $this->dns = app(MachineFailoverDnsRegistry::class); $this->simulation = app(MachineFailoverDnsSimulation::class);
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests(); Http::fake();
    }
    private function input(string $provider = 'cloudflare', array $lines = ['default']): array
    {
        $credential = $provider === 'cloudflare' ? $this->cf : $this->ali;
        return ['service_id' => $this->service['id'], 'service_revision' => Service::query()->findOrFail($this->service['id'])->revision,
            'credential_id' => $credential->id, 'credential_revision' => $credential->revision,
            'zone' => $provider === 'cloudflare' ? str_repeat('a', 32) : 'example.test', 'zone_name' => 'example.test',
            'hostname' => 'shared.example.test', 'ttl' => $provider === 'cloudflare' ? 60 : 600,
            'members' => array_map(fn ($row) => ['member_id' => $row['id'], 'types' => ['A', 'AAAA'], 'lines' => $lines], $this->service['members'])];
    }
    private function configure(string $provider = 'cloudflare', array $lines = ['default']): array { return $this->dns->save($this->input($provider, $lines), $this->admin->id); }
    private function start(array $view, string $scenario, string $request = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): array
    {
        return $this->simulation->start($view['sets'][0]['id'], $view['sets'][0]['revision'], $view['service_revision'], $this->service['members'][0]['id'], $scenario, $request, $this->admin->id);
    }
    private function code(string $reason, callable $call): void
    {
        try { $call(); $this->fail('Expected ' . $reason); } catch (CloudException $error) { $this->assertSame($reason, $error->getMessage()); }
    }
    private function inert(): void
    {
        Http::assertNothingSent(); Bus::assertNothingDispatched();
        foreach (['cloud_task', 'provision_task', 'owned_instance', 'owned_dns', 'dns_transition', 'dns_binding'] as $table) $this->assertSame(0, DB::table('v2_machine_' . $table)->count());
        $this->assertFalse(config('machine_provision.allow_live')); $this->assertFalse(config('machine_failover.allow_rotation')); $this->assertFalse(config('machine_acceptance.allow_dns'));
    }

    public function test_paired_slots_only_extend_the_read_view_for_the_exact_existing_a_owners(): void
    {
        $pin = ['member_id'=>1,'slot_marker'=>'anchor'];
        $slots = [];
        foreach ([2,1] as $id) foreach (['AAAA','A'] as $type) $slots[] = ['id'=>count($slots)+1,'member_id'=>$id,
            'type'=>$type,'line'=>'default','marker'=>$id===1 && $type==='A' ? 'anchor' : 'peer'];
        $read = fn ($v) => \App\Services\ServerMachine\Cloud\MachineMemberAInspection::pairedSlots($pin,[2],$v);
        self::assertSame([2=>['AAAA'=>1,'A'=>2],1=>['AAAA'=>3,'A'=>4]],$read($slots));
        foreach ([['member_id'=>3],['line'=>'telecom'],['type'=>'AAAA'],['marker'=>'foreign']] as $change) {
            $bad=$slots; $bad[3]=array_replace($bad[3],$change); self::assertSame([],$read($bad));
        }
        self::assertSame([],$read(array_slice($slots,1)));
    }

    public function test_optional_ipv6_publications_preview_and_withdraw_only_verified_ids(): void
    {
        (require base_path('database/migrations/2026_12_04_180000_add_failover_member_ipv6.php'))->up();
        $input = $this->input('aliyun');
        foreach ($input['members'] as &$m) $m['types'] = ['A'];
        unset($m);
        $view = $this->dns->save($input,$this->admin->id);
        $set = DnsSet::query()->findOrFail($view['sets'][0]['id']);
        [$a,$b] = array_column($input['members'],'member_id');
        $sync = app(\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class);
        $configure = fn ($on,$generation,$proof=null) => $sync->configure($this->admin->id,$set->service_id,$view['service_revision'],
            $set->id,$set->revision,$generation,$on,$proof);
        self::assertFalse($view['sets'][0]['ipv6_sync']['enabled']);
        $sync::schedule(); Bus::assertNotDispatched(\App\Jobs\MachineMemberIpv6CheckJob::class);
        $proof = $configure(true,0)['proof']; $configure(true,0,$proof);
        $sync::schedule(); $sync::schedule();
        Bus::assertDispatchedTimes(\App\Jobs\MachineMemberIpv6CheckJob::class,1);
        Bus::assertDispatched(\App\Jobs\MachineMemberIpv6CheckJob::class,fn ($j) => $j->setId === $set->id
            && $j->generation === 1 && $j->connection === 'redis_failover_operator' && $j->queue === 'machine_failover_operator');
        $this->code('config_changed',fn () => $configure(true,0,$proof));
        self::assertSame($view['service_revision'],Service::query()->find($set->service_id)->revision);
        self::assertSame(1,$set->fresh()->revision);
        $base = ['DomainName'=>'example.test','RR'=>'shared','Line'=>'default','TTL'=>600,'Status'=>'ENABLE','Remark'=>''];
        $records = ['10'=>['RecordId'=>'10','Type'=>'A','Value'=>'1.1.1.1']+$base,
            '11'=>['RecordId'=>'11','Type'=>'AAAA','Value'=>'2606:4700::1111','Remark'=>'manual']+$base];
        $original = $records; $writes = []; $next = 12; $lost = false;
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use (&$records,$base,&$writes,&$next,&$lost) {
            $p = $request->data(); $action = $p['Action'];
            if ($action === 'DescribeSubDomainRecords') return Http::response(['TotalCount'=>count($records),'PageNumber'=>1,'PageSize'=>50,'DomainRecords'=>['Record'=>array_values($records)]]);
            $writes[] = $action;
            $id = $p['RecordId'] ?? (string)$next++;
            self::assertNotContains($id,['10','11']);
            if ($action === 'DeleteDomainRecord') { unset($records[$id]); return Http::response(['RequestId'=>'fixture']); }
            self::assertContains($action,['AddDomainRecord','UpdateDomainRecord']); self::assertSame('AAAA',$p['Type']);
            $records[$id] = ['RecordId'=>$id,'Type'=>'AAAA','Value'=>$p['Value']]+$base;
            if ($lost) throw new CloudException('dns_outcome_unknown');
            return Http::response(['RequestId'=>'fixture','RecordId'=>$id]);
        });
        $apply = fn ($m,$ip) => (new \ReflectionMethod($sync,'reconcile'))->invoke($sync,$set,$this->ali,$m,$ip);
        $apply($a,null); self::assertSame([],$writes);
        $this->code('dns_foreign_record',fn () => $apply($a,'2606:4700::1111'));
        $apply($a,'2606:4700::1112'); $apply($b,'2606:4700::1113');
        $apply($a,'2606:4700::1112'); $apply($b,'2606:4700::1114');
        self::assertSame(['AddDomainRecord','AddDomainRecord','UpdateDomainRecord'],$writes);
        $preview = $configure(false,1);
        self::assertSame(['12','13'],array_column($preview['records'],'id'));
        $records[13]['Remark'] = 'edited externally';
        $this->code('config_changed',fn () => $configure(false,1,$preview['proof']));
        $preview = $configure(false,1);
        self::assertSame(['12'],array_column($preview['records'],'id')); self::assertSame([$b],$preview['blocked']);
        $configure(false,1,$preview['proof']); $apply($a,null);
        self::assertSame($original, array_intersect_key($records,$original)); self::assertArrayHasKey(13,$records);
        self::assertSame('review',DB::table($sync::RECORDS)->where('member_id',$b)->value('state'));
        self::assertSame(['AddDomainRecord','AddDomainRecord','UpdateDomainRecord','DeleteDomainRecord'],$writes);
        $lost = true;
        try { $apply($a,'2606:4700::1115'); self::fail('Lost receipt'); }
        catch (\App\Services\ServerMachine\Dns\DnsRequestFailure $error) { self::assertSame('provider_unavailable',$error->getMessage()); }
        $this->code('ipv6_ownership_unconfirmed',fn () => $apply($a,'2606:4700::1115'));
        self::assertCount(5,$writes);
    }

    public static function ipv6Deliveries(): array
    {
        return [
            'dedicated worker' => ['redis_failover_operator', 'machine_failover_operator', true],
            'legacy connection, correct queue name' => ['redis_failover', 'machine_failover_operator', false],
            'dedicated connection, wrong queue' => ['redis_failover_operator', 'machine_failover', false],
            'not delivered by a worker' => [null, null, false],
        ];
    }

    public function test_ttl_only_edit_keeps_enabled_ipv6_ids_and_recovers_a_lost_reply_without_a_second_write(): void
    {
        foreach (['2026_12_04_180000_add_failover_member_ipv6','2026_11_18_000000_create_machine_failover_handover_grants',
            '2026_12_05_010000_track_managed_dns_ttl'] as $name) (require base_path("database/migrations/$name.php"))->up();
        $input=$this->input('aliyun');
        foreach ($input['members'] as &$m) $m['types']=['A'];
        unset($m);
        $view=$this->dns->save($input,$this->admin->id);
        $set=DnsSet::query()->findOrFail($view['sets'][0]['id']);
        $sync=\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class;
        $member=$input['members'][0]['member_id']; $ip='2606:4700::1112';
        DB::table($sync::SETTINGS)->insert(['set_id'=>$set->id,'enabled'=>true,'generation'=>3,'scope_hash'=>$sync::scope($set),'admin_id'=>$this->admin->id]);
        $ledger=DB::table($sync::RECORDS);
        $ledger->insert(['set_id'=>$set->id,'member_id'=>$member,'record_id'=>'111','state'=>'verified','address'=>$ip]);
        $base=['hostname'=>$set->hostname,'line'=>'default','type'=>'AAAA','locked'=>false,'proxied'=>false,'ttl'=>600,'marker'=>''];
        $manual=['id'=>'222','content'=>'2606:4700::1113','marker'=>'manual']+$base;
        $rows=[['id'=>'111','content'=>$ip]+$base,$manual];
        $client=$this->createMock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
        $client->method('aliyunDomainMinTtl')->willReturn(1);
        $client->method('inspectRecordSet')->willReturnCallback(function () use (&$rows) { return $rows; });
        $client->expects(self::once())->method('publishMemberIpv6')->willReturnCallback(function ($c,$wire,$action,$writer) use (&$rows,$ip) {
            $writer->consume($c,$wire,$action);
            $request=app(MachineDnsRecordSetProvider::class)->mutation($wire,$action);
            self::assertSame('UpdateDomainRecord',$request['action']);
            self::assertSame(['RecordId'=>'111','RR'=>'shared','Type'=>'AAAA','Value'=>$ip,'TTL'=>1,'Line'=>'default'],$request['parameters']);
            $rows[0]['ttl']=1;
            throw new CloudException('dns_outcome_unknown');
        });
        app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class,$client);
        $input['id']=$set->id; $input['service_revision']=$view['service_revision']; $input['expected_revision']=$set->revision; $input['ttl']=1;
        $different=$input; $different['members'][0]['lines']=['telecom'];
        $this->code('disable_ipv6_sync_first',fn () => $this->dns->save($different,$this->admin->id));
        $this->dns->save($input,$this->admin->id);
        $set->refresh();
        self::assertSame(1,$set->ttl);
        self::assertTrue($sync::view($set)['enabled']);
        self::assertSame(600,(int)$ledger->value('publication_ttl'));
        $apply=fn () => (new \ReflectionMethod($sync,'reconcile'))->invoke(app($sync),$set,$this->ali,$member,$ip);
        $rows[0]['marker']='foreign'; $this->code('dns_ownership_changed',$apply);
        $rows[0]['marker']=''; $rows[0]['ttl']=1; $this->code('dns_ownership_changed',$apply);
        $rows[0]['ttl']=600; $this->code('dns_outcome_unknown',$apply);
        self::assertSame(600,(int)$ledger->value('publication_ttl'));
        $rows[1]['ttl']=60; $this->code('dns_ttl_readback_unconfirmed',$apply);
        self::assertSame(600,(int)$ledger->value('publication_ttl'));
        $rows[1]=$manual; $apply(); $apply();
        self::assertSame(1,(int)$ledger->value('publication_ttl'));
        self::assertSame($manual,$rows[1]);
        self::assertFalse(DB::table(\App\Services\ServerMachine\Cloud\MachineManagedDnsTtl::PENDING)->exists());
    }

    #[DataProvider('ipv6Deliveries')]
    public function test_ipv6_check_only_reads_the_set_for_a_dedicated_delivery(?string $connection, ?string $queue, bool $accepted): void
    {
        $task = new \App\Jobs\MachineMemberIpv6CheckJob(999, 1);
        if ($connection !== null) {
            $receipt = $this->createStub(\Illuminate\Contracts\Queue\Job::class);
            $receipt->method('getConnectionName')->willReturn($connection);
            $receipt->method('getQueue')->willReturn($queue);
            $task->setJob($receipt);
        }
        $sync = app(\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class);
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $task->handle($sync);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        self::assertCount($accepted ? 1 : 0, $queries);
        if ($accepted) self::assertStringContainsString('v2_machine_failover_dns_set', $queries[0]['query']);
    }

    public function test_cloudflare_member_ipv6_withdrawal_requires_matching_id_and_comment(): void
    {
        (require base_path('database/migrations/2026_12_04_180000_add_failover_member_ipv6.php'))->up();
        $input = $this->input('cloudflare');
        foreach ($input['members'] as &$member) $member['types'] = ['A'];
        unset($member);
        $view = $this->dns->save($input,$this->admin->id);
        $set = DnsSet::query()->findOrFail($view['sets'][0]['id']);
        $sync = app(\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class);
        $member = $input['members'][0]['member_id']; $known = str_repeat('6',32); $manual = str_repeat('7',32);
        $records = [$manual=>['id'=>$manual,'name'=>$set->hostname,'type'=>'AAAA','content'=>'2606:4700::1115',
            'ttl'=>$set->ttl,'proxied'=>false,'comment'=>'manual']];
        $original = $records;
        $written = [];
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use (&$records,$set,$known,&$written) {
            $base = '/client/v4/zones/'.$set->zone.'/dns_records';
            $method = $request->method(); $path = parse_url($request->url(),PHP_URL_PATH);
            self::assertSame('api.cloudflare.com',parse_url($request->url(),PHP_URL_HOST));
            self::assertSame(in_array($method,['GET','POST'],true) ? $base : "$base/$known",$path);
            if ($method === 'GET') return Http::response($this->cloudflareInventory(array_values($records)));
            if ($method === 'DELETE') unset($records[$known]);
            elseif ($method === 'POST') {
                self::assertSame('AAAA',$request['type']);
                self::assertMatchesRegularExpression('/^keli-set-[a-f0-9]{48}$/D',$request['comment']);
                $records[$known] = ['id'=>$known]+$request->data();
            } else {
                self::assertSame('PATCH',$method); self::assertEqualsCanonicalizing(['content','ttl'],array_keys($request->data()));
                $records[$known] = array_replace($records[$known],$request->data());
            }
            $written[] = $method;
            return Http::response(['success'=>true,'result'=>['id'=>$known]]);
        });
        $apply = fn ($ip) => (new \ReflectionMethod($sync,'reconcile'))->invoke($sync,$set,$this->cf,$member,$ip);
        $apply('2606:4700::1111'); $apply('2606:4700::1112');
        $marker = $records[$known]['comment']; $records[$known]['comment'] = 'edited';
        $this->code('ipv6_ownership_unconfirmed',fn () => $apply(null));
        $records[$known]['comment'] = $marker; $apply(null);
        self::assertSame(['POST','PATCH','DELETE'],$written); self::assertSame($original,$records);
    }

    private function reportedSource(array $ips = ['8.8.4.4']): array
    {
        $policy = Policy::query()->findOrFail($this->service['members'][0]['policy_id']);
        $machine = ServerMachine::query()->findOrFail($policy->machine_id);
        $account = MachineCloudAccount::query()->findOrFail($policy->account_id);
        $installation = str_repeat('e', 32);
        $resource = MachineCloudResource::query()->create(['account_id' => $account->id, 'provider' => 'linode', 'external_id' => '123', 'label' => 'Isolated',
            'region' => 'sg-sin-2', 'size' => 'g6-standard-4', 'provider_created_at' => '2026-01-01T00:00:00Z', 'status' => 'running',
            'public_ips' => $ips, 'observed_at' => time(), 'machine_id' => $machine->id, 'installation_id' => $installation,
            'machine_authority' => hash('sha256', $machine->token)]);
        sort($ips, SORT_STRING);
        $proof = hash_hmac('sha256', json_encode([$machine->id, $resource->id, $account->id, $account->revision, $resource->provider,
            $resource->external_id, $resource->provider_created_at, $resource->region, $resource->size, $installation, $ips], JSON_THROW_ON_ERROR), $machine->token);
        $policy->fill(['slot' => MachineFailoverExistingSource::slot($proof)])->save();
        app(MachineAddressInventory::class)->record($machine, $installation, ['local' => $ips], time());
        return [$machine, $installation];
    }

    private function inspect(array $view): array
    {
        $set = $view['sets'][0];
        return app(MachineFailoverDnsInspection::class)->inspect($view['service_id'], $view['service_revision'], $set['id'], $set['revision'], $this->admin->id);
    }

    private function cloudflareInventory(array $rows): array
    {
        return ['success' => true, 'result' => $rows, 'result_info' => ['page' => 1, 'per_page' => 50, 'total_count' => count($rows), 'total_pages' => $rows ? 1 : 0]];
    }

    public function test_read_only_inspection_pins_scope_and_never_adopts_an_unmarked_address(): void
    {
        $view = $this->configure(); [$machine, $installation] = $this->reportedSource();
        $set = $view['sets'][0]; $slot = Slot::query()->findOrFail($set['slots'][0]['id']);
        $recordId = str_repeat('b', 32);
        $record = ['id' => $recordId, 'name' => $set['hostname'], 'type' => 'A', 'content' => '8.8.4.4', 'ttl' => 60, 'proxied' => false, 'comment' => $slot->marker];
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use (&$record, $set) {
            $this->assertSame('GET', $request->method());
            $this->assertSame('api.cloudflare.com', parse_url($request->url(), PHP_URL_HOST));
            $this->assertSame('/client/v4/zones/' . $set['zone'] . '/dns_records', parse_url($request->url(), PHP_URL_PATH));
            $this->assertStringContainsString('name.exact=shared.example.test', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer synthetic-dns-secret'));
            return Http::response($this->cloudflareInventory([$record]));
        });
        DB::enableQueryLog();
        try {
            $report = $this->inspect($view);
            foreach (DB::getQueryLog() as $query) $this->assertMatchesRegularExpression('/^(select|pragma)\b/i', $query['query']);
        } finally { DB::disableQueryLog(); }
        $this->assertTrue($report['read_only']); $this->assertSame(0, $report['dns_writes']); $this->assertSame(0, $report['cloud_writes']);
        $this->assertSame($set['credential_id'], $report['credential_id']); $this->assertSame($set['id'], $report['set_id']);
        $this->assertSame('match', $report['rows'][0]['state']);
        $this->assertSame('8.8.4.4', $report['rows'][0]['expected_ip']);
        $this->assertTrue($report['rows'][0]['panel_marker']);
        $this->assertNull($report['rows'][1]['expected_ip']);
        foreach ([$slot->marker, $recordId, 'synthetic-dns-secret', 'synthetic-machine-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($report));
        }
        unset($record['comment']);
        $row = $this->inspect($view)['rows'][0];
        $this->assertSame(['unconfirmed', 'ownership_unconfirmed', false], [$row['state'], $row['reason'], $row['panel_marker']]);
        $record['comment'] = $slot->marker;
        app(MachineAddressInventory::class)->record($machine, $installation, ['public_ipv4' => '8.8.4.4'], time() - 181);
        $row = $this->inspect($view)['rows'][0];
        $this->assertSame(['unconfirmed', 'address_unconfirmed', null], [$row['state'], $row['reason'], $row['expected_ip']]);
        Http::assertSentCount(3); Bus::assertNothingDispatched(); $this->assertSame(0, Run::query()->count());
    }

    public function test_read_only_inspection_reads_aliyun_remarks_for_the_same_line_and_family(): void
    {
        $view = $this->configure('aliyun', ['default', 'telecom']); $this->reportedSource(['8.8.4.4', '2606:4700::1001']);
        $slot = Slot::query()->where('member_id', $this->service['members'][0]['id'])->where('type', 'AAAA')->where('line', 'telecom')->firstOrFail();
        $record = ['RecordId' => '900000000000000000001', 'DomainName' => 'example.test', 'RR' => 'shared', 'Type' => 'AAAA',
            'Value' => '2606:4700:0:0::1001', 'TTL' => 600, 'Line' => 'telecom', 'Status' => 'Enable'];
        $actions = [];
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use ($slot, $record, &$actions) {
            $this->assertSame('https://alidns.aliyuncs.com/', $request->url());
            $this->assertSame('POST', $request->method()); $actions[] = $request['Action'];
            if ($request['Action'] === 'DescribeSubDomainRecords') {
                $this->assertSame('shared.example.test', $request['SubDomain']);
                $this->assertSame('example.test', $request['DomainName']);
                return Http::response(['TotalCount' => 1, 'PageNumber' => 1, 'PageSize' => 50, 'DomainRecords' => ['Record' => [$record]]]);
            }
            $this->assertSame('DescribeDomainRecordInfo', $request['Action']);
            $this->assertSame($record['RecordId'], $request['RecordId']);
            return Http::response($record + ['Remark' => MachineDnsRecordSetProvider::aliyunMarker($slot->marker)]);
        });
        $rows = array_column($this->inspect($view)['rows'], null, 'slot_id');
        $this->assertSame(['2606:4700::1001'], $rows[$slot->id]['observed_ips']); $this->assertSame('match', $rows[$slot->id]['state']);
        $this->assertSame(['missing_record'], array_values(array_unique(array_column(array_diff_key($rows, [$slot->id => true]), 'reason'))));
        $this->assertSame(['DescribeSubDomainRecords', 'DescribeDomainRecordInfo'], $actions); Bus::assertNothingDispatched();
    }

    public function test_read_only_inspection_rejects_unscoped_or_changed_configuration(): void
    {
        $view = $this->configure(); $set = $view['sets'][0]; $reader = app(MachineFailoverDnsInspection::class);
        $this->code('config_changed', fn () => $reader->inspect($view['service_id'], $view['service_revision'], $set['id'] + 1, $set['revision'], $this->admin->id));
        $this->code('config_changed', fn () => $reader->inspect($view['service_id'], $view['service_revision'], $set['id'], $set['revision'] + 1, $this->admin->id));
        $this->code('permission_revoked', fn () => $reader->inspect($view['service_id'], $view['service_revision'], $set['id'], $set['revision'], $this->admin->id + 1));
        $this->cf->update(['revision' => 2]);
        $this->code('dns_credential_changed', fn () => $this->inspect($view));
        Http::assertNothingSent();
        $this->cf->update(['revision' => 1]);
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function () use ($set) {
            DnsSet::query()->whereKey($set['id'])->update(['revision' => $set['revision'] + 1]);
            return Http::response($this->cloudflareInventory([]));
        });
        $this->code('config_changed', fn () => $this->inspect($view)); Http::assertSentCount(1); Bus::assertNothingDispatched();
    }

    public static function sharedInspectionModes(): array { return [[false,false],[true,false],[true,true],[true,true,'cloudflare']]; }

    #[DataProvider('sharedInspectionModes')]
    public function test_shared_machine_inspection_includes_scoped_publications_without_creating_slots(bool $checkIpv6,bool $paired,string $providerName='aliyun'): void
    {
        foreach (['2026_12_03_230000_scope_failover_members_to_independent_policies', '2026_12_01_000000_create_machine_failover_managed_records',
            '2026_12_04_120000_create_failover_member_a_publications'] as $name) (require base_path("database/migrations/$name.php"))->up();
        $cf = $providerName === 'cloudflare';
        $rid = fn (int $n) => $cf ? sprintf('%032x',$n) : (string)$n;
        $input = $this->input($providerName);
        $input['ttl'] = 600;
        $input['members'] = [['member_id' => $this->service['members'][0]['id'], 'types' => ['A'], 'lines' => ['default']]];
        $view = $this->dns->save($input, $this->admin->id);
        $set = $view['sets'][0]; $slot = Slot::query()->sole();
        $members = Member::query()->orderBy('id')->get(); [$a, $b] = $members->all();
        $machine = ServerMachine::findOrFail($a->machine_id);
        $b->update(['machine_id' => $machine->id]);
        $instances = []; $reports = []; $rows = [];
        foreach ($members as $index => $m) {
            $p = Policy::findOrFail($m->policy_id);
            $p->update(['machine_id' => $machine->id, 'machine_authority' => hash('sha256', $machine->token)]);
            $id = str_repeat((string)($index + 1), 32); $ip = ['8.8.4.4','9.9.9.9'][$index];
            $instances[$p->id] = \App\Models\MachineOwnedInstance::create(['policy_id' => $p->id, 'policy_revision' => $p->revision,
                'active_policy_id' => $p->id, 'status' => 'active', 'task_id' => "task-$id", 'ip' => $ip, 'release_id' => 1,
                'version' => '1', 'binary_sha256' => str_repeat('c', 64), 'installation_id' => $id]);
            $reports[$id] = ['installation_id' => $id, 'at' => time(), 'ips' => [['ip' => $ip, 'observed' => false]]];
            $rows[] = ['id' => $rid(500 + $index), 'hostname' => $set['hostname'], 'type' => 'A', 'line' => 'default',
                'ttl' => 600, 'content' => $ip, 'marker' => $index ? '' : 'original', 'proxied' => false, 'locked' => false];
        }
        $pin = ['id'=>$rid(500),'member_id'=>$a->id,'set_id'=>$set['id'],'set_revision'=>$set['revision'],'credential_id'=>$set['credential_id'],
            'credential_revision'=>1,'ttl'=>600,'hostname'=>$set['hostname'],'slot_marker'=>$slot->marker,'remark_hash'=>hash('sha256','original')];
        if ($cf) {
            $pin += ['provider'=>'cloudflare','zone'=>$input['zone']];
            $hash = \App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence::hash(\App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::scope($pin));
            $rows[1]['marker'] = 'keli-set-'.substr(hash('sha256',$hash.':'.$b->id),0,48);
        }
        \App\Models\MachineFailoverManagedRecord::create(['id'=>(string)\Illuminate\Support\Str::uuid(),'service_id'=>$a->service_id,
            'active_service_id'=>$a->service_id,'service_revision'=>$view['service_revision'],'admin_id'=>$this->admin->id,'enrolled_at'=>time(),
            'proof_hash'=>str_repeat('c',64),'context_hash'=>str_repeat('d',64),'payload'=>['pin'=>$pin]]);
        $ledger = DB::table(\App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::TABLE);
        $ledger->insert(['member_id'=>$b->id,'service_id'=>$b->service_id,'record_id'=>$rid(501),'task_id'=>$instances[$b->policy_id]->task_id,
            'published_ip'=>'9.9.9.9','desired_ip'=>'9.9.9.9','verified_at'=>time(),
            'scope_hash'=>\App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence::hash(\App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::scope($pin))]);
        $owned = $this->createMock(\App\Services\ServerMachine\Cloud\MachineInstanceOwnership::class);
        $owned->method('siblings')->willReturnCallback(fn ($machine, $pid) => collect($instances)->except([$pid])->values());
        app()->instance(\App\Services\ServerMachine\Cloud\MachineInstanceOwnership::class, $owned);
        $pinReader = $this->createMock(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class);
        $v6 = '2606:4700::1112';
        $v6ByPolicy = $checkIpv6 ? [$b->policy_id=>$v6] : [];
        $pinReader->method('sourcePin')->willReturnCallback(function ($p,$i) use (&$v6ByPolicy) {
            return ['installation'=>$i->installation_id,'task'=>$i->task_id,'addresses'=>['A'=>$i->ip]
                + (isset($v6ByPolicy[$p->id]) ? ['AAAA'=>$v6ByPolicy[$p->id]] : [])];
        });
        app()->instance(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class, $pinReader);
        $inventory = $this->createMock(MachineAddressInventory::class);
        $inventory->method('snapshots')->willReturnCallback(function () use ($machine, &$reports) { return [$machine->id=>$reports]; });
        app()->instance(MachineAddressInventory::class,$inventory);
        $provider = $this->createMock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
        $provider->expects(self::never())->method('publishMemberA');
        $provider->method('inspectRecordSet')->willReturnCallback(function () use (&$rows) { return $rows; });
        app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class,$provider);
        $summary = $this->dns->overview($a->service_id,$view['service_revision'],$this->admin->id)['sets'][0];
        self::assertSame([$b->id],$summary['publication_member_ids']); self::assertCount(1,$summary['slots']);
        $states = fn () => array_column($this->inspect($view)['rows'],'reason');
        self::assertSame(['exact_match','exact_match'],$states());
        if ($checkIpv6) {
            foreach (['2026_11_07_180000_create_machine_failover_native_journal','2026_11_18_000000_create_machine_failover_handover_grants',
                '2026_11_18_010000_add_machine_failover_handover_receipts','2026_12_04_180000_add_failover_member_ipv6'] as $name)
                (require base_path("database/migrations/$name.php"))->up();
            $sync = app(\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class);
            if ($paired) {
                DnsSet::whereKey($set['id'])->update(['ttl'=>$cf ? 120 : 1,'revision'=>$set['revision']+1]);
                foreach ([[$a,'AAAA'],[$b,'A'],[$b,'AAAA']] as [$m,$type])
                    Slot::create(['set_id'=>$set['id'],'member_id'=>$m->id,'type'=>$type,'line'=>'default','marker'=>'keli-set-'.bin2hex(random_bytes(24))]);
                $view=$this->dns->overview($a->service_id,$view['service_revision'],$this->admin->id);
                $set=$view['sets'][0]; self::assertFalse($set['ipv6_sync']['enabled']);
                self::assertSame([], $set['publication_member_ids']);
                $report = $this->inspect($view);
                self::assertSame(['exact_match','exact_match','missing_record','missing_record'],array_column($report['rows'],'reason'));
                self::assertEqualsCanonicalizing(array_column($set['slots'],'id'), array_column($report['rows'],'slot_id'));
                self::assertSame([], $report['ipv6_rows'] ?? []);
                $install = $instances[$b->policy_id]->installation_id;
                $reports[$install]['ips'][] = ['ip'=>$v6,'observed'=>false];
                $rows[] = ['id'=>'599','type'=>'AAAA','content'=>$v6,'marker'=>'manual']+$rows[0];
                $manual = $this->inspect($view);
                $v6row = collect($manual['rows'])->where('member_id',$b->id)->firstWhere('type','AAAA');
                self::assertSame('ownership_unconfirmed',$v6row['reason']);
                self::assertFalse($v6row['panel_marker']); self::assertSame([$v6],$v6row['observed_ips']);
                self::assertSame(1,$manual['unassigned_records']); self::assertSame(0,$manual['dns_writes']);
                array_pop($reports[$install]['ips']); array_pop($rows);
            }
            $change = fn ($on,$gen,$proof=null) => $sync->configure($this->admin->id,$a->service_id,$view['service_revision'],$set['id'],$set['revision'],$gen,$on,$proof);
            $writes = [];
            $provider->method('publishMemberIpv6')->willReturnCallback(function ($cred,$wire,$action,$publisher) use (&$rows,&$writes,$cf,$rid) {
                $publisher->consume($cred,$wire,$action);
                $id = $action['before']['id'] ?? $rid(500+count($rows));
                $index = $action['kind'] === 'create' ? count($rows) : array_search($id,array_column($rows,'id'),true);
                self::assertNotFalse($index);
                if ($action['kind'] === 'delete') array_splice($rows,$index,1);
                else $rows[$index] = ['id'=>$id,'marker'=>$cf ? $action['after']['marker'] : ''] + $action['after'];
                $writes[] = [$action['kind'],$id];
                return $id;
            });
            $change(true,0,$change(true,0)['proof']);
            config(['machine_failover.operator_enabled'=>true,'queue.connections.redis_failover'=>['driver'=>'redis','retry_after'=>90,'block_for'=>null]]);
            $tick = fn ($gen) => $sync->check($set['id'],$gen);
            $tick(0); $tick(1); $tick(1);
            self::assertCount(2,$rows); // Anchor has no IPv6, sibling has not reported its address.
            $reports[$instances[$b->policy_id]->installation_id]['ips'][] = ['ip'=>$v6,'observed'=>false];
            $tick(1); $tick(1); $tick(1); $tick(1);
            self::assertSame(['8.8.4.4','9.9.9.9',$v6],array_column($rows,'content'), (string)DB::table($sync::SETTINGS)->value('blocker'));
            self::assertSame($b->id,(int)DB::table($sync::RECORDS)->sole()->member_id);
            $inspected = $this->inspect($view);
            self::assertSame(0,$inspected['unassigned_records']);
            if ($paired) {
                self::assertCount(4,$inspected['rows']); self::assertSame([], $inspected['ipv6_rows'] ?? []);
                $published = collect($inspected['rows'])->where('member_id',$b->id)->firstWhere('type','AAAA');
                self::assertSame(collect($set['slots'])->where('member_id',$b->id)->firstWhere('type','AAAA')['id'],$published['slot_id']);
                self::assertSame('exact_match',$published['reason']); self::assertSame([$v6],$published['observed_ips']);
                $v6ByPolicy[$a->policy_id] = '2606:4700::1113';
                $reports[$instances[$a->policy_id]->installation_id]['ips'][] = ['ip'=>'2606:4700::1113','observed'=>false];
                $tick(1); $tick(1);
                self::assertCount(4,$rows);
                foreach ([[$a,0,3,'9.9.9.10','2606:4700::2223'],[$b,1,2,'8.8.8.9','2606:4700::2222']] as [$owner,$index,$v6index,$ip,$ipv6]) {
                    $before = $rows; $writes = [];
                    $instance = $instances[$owner->policy_id];
                    $instance->update(['ip'=>$ip]);
                    $v6ByPolicy[$owner->policy_id] = $ipv6;
                    $reports[$instance->installation_id]['ips'] = [['ip'=>$ip,'observed'=>false],['ip'=>$ipv6,'observed'=>false]];
                    // Acceptance alone is insufficient: until this member's new A matches, keep both AAAAs.
                    $tick(1); $tick(1); self::assertSame([], $writes);
                    $rows[$index]['content'] = $ip;
                    if ($owner->id === $b->id) $ledger->update(['published_ip'=>$ip,'desired_ip'=>$ip]);
                    $tick(1); $tick(1); $tick(1); $tick(1);
                    self::assertSame([['update',$before[$v6index]['id']]],$writes);
                    $before[$index]['content'] = $ip; $before[$v6index]['content'] = $ipv6;
                    self::assertSame($before,$rows);
                }
                $memberDns = \App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::class;
                self::assertSame([$rid(500)],array_column($memberDns::anchorRows($a->service_id,$pin,$rows),'id'));
                $changed = $rows; $changed[2]['marker'] = 'other-owner';
                self::assertSame([$rid(500)],array_column($memberDns::anchorRows($a->service_id,$pin,$changed,pinnedWrite:true),'id'));
                $this->code('ipv6_ownership_unconfirmed',fn () => $memberDns::anchorRows($a->service_id,$pin,$changed));
                $this->code('ipv6_ownership_unconfirmed',fn () => $memberDns::anchorRows($a->service_id,$pin,array_slice($rows,0,3)));
                (require base_path('database/migrations/2026_12_05_010000_track_managed_dns_ttl.php'))->up();
                $snapshot = ['dns_sets'=>[$set]];
                $pending = DB::table(\App\Services\ServerMachine\Cloud\MachineManagedDnsTtl::PENDING);
                $pending->insert(['set_id'=>$set['id'],'record_id'=>$rid(501),'scope_hash'=>str_repeat('c',64),'after_hash'=>str_repeat('d',64)]);
                $memberDns::assertAnchorReady($snapshot,$pin);
                $this->code('dns_ttl_readback_unconfirmed',fn () => $memberDns::checkReceipts($set,$a->service_id,$b->id,$pin['ttl']));
                $pending->update(['record_id'=>$pin['id']]);
                $this->code('dns_ttl_readback_unconfirmed',fn () => $memberDns::assertAnchorReady($snapshot,$pin));
                $pending->delete();
                $journal = DB::table($sync::RECORDS)->where('set_id',$set['id']);
                (clone $journal)->where('member_id',$b->id)->update(['state'=>'updating']);
                $memberDns::assertAnchorReady($snapshot,$pin);
                (clone $journal)->where('member_id',$a->id)->update(['state'=>'updating']);
                $this->code('ipv6_readback_unconfirmed',fn () => $memberDns::assertAnchorReady($snapshot,$pin));
                $journal->update(['state'=>'verified']);
            } else {
                self::assertSame([$b->id],array_column($inspected['ipv6_rows'],'member_id'));
                self::assertSame('exact_match',$inspected['ipv6_rows'][0]['reason']);
            }
            $change(false,1,$change(false,1)['proof']);
            $tick(1); self::assertCount($paired ? 4 : 3,$rows);
            $tick(2); if ($paired) $tick(2);
            self::assertSame($paired ? ['9.9.9.10','8.8.8.9'] : ['8.8.4.4','9.9.9.9'],array_column($rows,'content'));
            if ($paired) { self::assertSame([600,600],array_column($rows,'ttl')); return; }
            $rows[] = ['id'=>'599','type'=>'AAAA','content'=>'2606:4700::1115','marker'=>'manual']+$rows[0];
            $anchor = \App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::anchorRows($a->service_id,$pin,$rows);
            self::assertSame([$pin['id']],array_column($anchor,'id'));
            self::assertSame(1,$this->inspect($view)['unassigned_records']);
            return;
        }
        $rows[1]['id'] = '503';
        $report = $this->inspect($view);
        self::assertSame(1,$report['unassigned_records']); self::assertSame('missing_record',$report['rows'][1]['reason']);
        self::assertSame([], $report['rows'][1]['observed_ips']); self::assertNull($report['rows'][1]['slot_id']);
        $rows[1]['id'] = '501'; $rows[1]['ttl'] = 1;
        self::assertSame(['exact_match','ttl_mismatch'],$states());
        $rows[1]['ttl'] = 600;
        $reports['unknown'] = ['installation_id'=>'unknown','at'=>time()];
        self::assertSame(['address_unconfirmed','address_unconfirmed'],$states());
        unset($reports['unknown']); $reports[$instances[$b->policy_id]->installation_id]['at'] = time()-181;
        self::assertSame(['exact_match','address_unconfirmed'],$states());
        $reports[$instances[$b->policy_id]->installation_id]['at'] = time();
        $ledger->update(['task_id'=>'previous-task']);
        self::assertSame(['exact_match','ownership_unconfirmed'],$states());
        $ledger->update(['record_id'=>null]);
        $lost = $this->inspect($view);
        self::assertSame('ownership_unconfirmed',$lost['rows'][1]['reason']);
        self::assertSame([], $lost['rows'][1]['observed_ips']); self::assertSame(1,$lost['unassigned_records']);
        $ledger->update(['scope_hash'=>str_repeat('0',64)]);
        $this->code('member_dns_scope_changed',fn () => $this->inspect($view));
        self::assertSame([], $this->dns->overview($a->service_id,$view['service_revision'],$this->admin->id)['sets'][0]['publication_member_ids']);
        self::assertSame(1,Slot::count()); Bus::assertNothingDispatched();
    }

    public function test_aliyun_low_ttl_requires_a_fresh_verified_minimum_for_the_exact_domain_on_save(): void
    {
        $response = ['DomainName' => 'example.test', 'MinTtl' => 1];
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use (&$response) {
            $this->assertSame('https://alidns.aliyuncs.com/', $request->url());
            $this->assertSame('DescribeDomainInfo', $request['Action']);
            $this->assertSame('example.test', $request['DomainName']);
            $this->assertSame('true', $request['NeedDetailAttributes']);
            return Http::response($response);
        });
        $policy = fn () => $this->dns->ttlPolicy($this->ali->id, 1, 'example.test', $this->admin->id);
        $input = array_replace($this->input('aliyun'), ['ttl' => 1]);
        $this->code('dns_credential_changed', fn () => $this->dns->ttlPolicy($this->ali->id, 2, 'example.test', $this->admin->id));
        $this->code('permission_revoked', fn () => $this->dns->ttlPolicy($this->ali->id, 1, 'example.test', $this->admin->id + 1));
        Http::assertNothingSent();
        $this->assertSame(['credential_id' => $this->ali->id, 'credential_revision' => 1, 'provider' => 'aliyun', 'zone' => 'example.test',
            'min_ttl' => 1, 'max_ttl' => 86400, 'verified' => true], $policy());
        $response = ['DomainName' => 'foreign.test', 'MinTtl' => 1];
        $this->code('dns_ttl_unverified', fn () => $this->dns->save($input, $this->admin->id));
        $response = ['DomainName' => 'example.test', 'MinTtl' => 600];
        $this->code('dns_ttl_below_minimum', fn () => $this->dns->save($input, $this->admin->id));
        $response = ['Code' => 'Forbidden'];
        $fallback = $policy();
        $this->assertFalse($fallback['verified']); $this->assertSame(600, $fallback['min_ttl']);
        $this->assertSame(0, DnsSet::query()->count());
        $response = ['DomainName' => 'example.test', 'MinTtl' => 1];
        $view = $this->dns->save($input, $this->admin->id);
        $this->assertSame(1, $view['sets'][0]['ttl']);
        $this->assertTrue($view['ttl_policy_available']);
        $run = $this->simulation->advance($this->start($view, 'replace')['id'], $this->admin->id);
        $this->assertSame('completed', $run['status']); $this->assertSame(0, $run['dns_writes']);
        Http::assertSentCount(5); Bus::assertNothingDispatched();
    }

    public function test_native_low_ttl_preflight_is_read_only_and_rejects_a_downgraded_domain(): void
    {
        app()->instance(\App\Services\ServerMachine\Cloud\MachineFailoverExecutionGate::class,
            new class extends \App\Services\ServerMachine\Cloud\MachineFailoverExecutionGate {
                public function assertAllowed(string $operation): void {}
            });
        $transport = app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetHttpTransport::class);
        $set = $this->input('aliyun') + ['provider' => 'aliyun'];
        $minimum = 600;
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use (&$minimum) {
            $this->assertSame('DescribeDomainInfo', $request['Action']); $this->assertSame('example.test', $request['DomainName']);
            return Http::response(['DomainName' => 'example.test', 'MinTtl' => $minimum]);
        });
        $transport->verifyTtl($set, ['parameters' => ['TTL' => 600]]);
        $transport->verifyTtl($set, ['parameters' => ['RecordId' => '9001']]);
        Http::assertNothingSent();
        $wire = ['parameters' => ['TTL' => 1]];
        try { $transport->verifyTtl($set, $wire); $this->fail('Expected a minimum error'); }
        catch (\App\Services\ServerMachine\Dns\DnsException $e) { $this->assertSame('dns_ttl_below_minimum', $e->getMessage()); }
        $minimum = null;
        try { $transport->verifyTtl($set, $wire); $this->fail('Expected an unverified policy'); }
        catch (\App\Services\ServerMachine\Dns\DnsException $e) { $this->assertSame('dns_ttl_unverified', $e->getMessage()); }
        $minimum = 1;
        $transport->verifyTtl($set, $wire);
        Http::assertSentCount(3); Bus::assertNothingDispatched();
    }

    public static function scenarios(): array
    {
        $result = [];
        foreach (['cloudflare', 'aliyun'] as $provider) foreach ([['replace', 'completed', null], ['bootstrap', 'completed', null], ['detach', 'completed', null],
            ['restore', 'completed', null], ['source_recovered', 'retained', 'source_recovered'], ['missing_ipv6', 'blocked', 'dns_address_missing'],
            ['foreign_record', 'blocked', 'dns_foreign_record'], ['ownership_changed', 'blocked', 'dns_ownership_changed'], ['duplicate_record', 'blocked', 'dns_ownership_changed'],
            ['inventory_incomplete', 'blocked', 'dns_inventory_incomplete'], ['record_changed', 'blocked', 'dns_record_changed'],
            ['partial_failure', 'needs_review', 'dns_partial_failure'], ['permission_denied', 'needs_review', 'provider_forbidden'],
            ['unknown_applied', 'completed', null], ['unknown_unresolved', 'needs_review', 'dns_original_intent_only'],
            ['claim_unknown', 'completed', null], ['readback_rate_limited', 'completed', null]] as $row) $result[$provider . ':' . $row[0]] = [$provider, ...$row];
        $result['cloudflare:create_unknown'] = ['cloudflare', 'create_unknown', 'completed', null];
        $result['aliyun:create_unknown'] = ['aliyun', 'create_unknown', 'needs_review', 'dns_unclaimed_record'];
        return $result;
    }
    #[DataProvider('scenarios')]
    public function test_provider_member_line_dual_stack_and_failure_matrix(string $provider, string $scenario, string $status, ?string $reason): void
    {
        $view = $this->configure($provider); $run = $this->start($view, $scenario);
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame($status, $result['status']); $this->assertSame($reason, $result['reason']);
        $this->assertSame($result, $this->simulation->advance($run['id'], $this->admin->id));
        $this->assertSame($result['id'], $this->start($view, $scenario)['id']);
        foreach (['execution_enabled', 'automatic_rotation', 'dns_cutover', 'business_verified', 'propagation_verified'] as $key) $this->assertFalse($result[$key]);
        $this->assertSame(0, $result['dns_writes']); $this->assertSame('synthetic', $result['evidence_origin']);
        if ($scenario === 'readback_rate_limited') $this->assertSame(120, $result['virtual_wait_seconds']);
        if ($scenario === 'partial_failure') $this->assertSame(1, $result['simulated_writes']);
        if (in_array($scenario, ['replace', 'detach', 'restore', 'unknown_applied'], true)) {
            $this->assertSame([$this->service['members'][0]['id']], array_values(array_unique(array_column($result['actions'], 'member_id'))));
            $payload = Run::query()->findOrFail($run['id'])->payload;
            foreach ($payload['plan']['protected'] as $before) $this->assertContains($before, $payload['records']);
        }
        foreach (['synthetic-dns-secret', 'synthetic-cloud-secret', 'synthetic-machine-secret', 'marker', 'parameters', 'context_hash'] as $secret)
            $this->assertStringNotContainsString($secret, json_encode($result));
        $this->inert();
    }

    public function test_two_members_share_a_hostname_and_three_aliyun_lines_with_distinct_record_slots(): void
    {
        $view = $this->configure('aliyun', ['default', 'telecom', 'unicom']);
        $this->assertCount(12, $view['sets'][0]['slots']); $this->assertSame(2, $view['service_revision']);
        $slots = Slot::query()->get(); $this->assertCount(12, $slots->pluck('marker')->unique());
        $run = $this->simulation->advance($this->start($view, 'replace')['id'], $this->admin->id);
        $this->assertSame('completed', $run['status']); $this->assertCount(6, $run['actions']); $this->assertCount(12, $run['records']);
        $this->assertSame(['default', 'telecom', 'unicom'], array_values(array_unique(array_column($run['records'], 'line'))));
        $this->inert();
    }
    public static function propagationScenarios(): array
    {
        return [['ttl_wait', 'waiting_ttl'], ['converged', 'converged'], ['old_cache', 'waiting_ttl'], ['nxdomain', 'waiting_ttl'],
            ['timeout', 'unknown'], ['mixed', 'waiting_ttl'], ['cname', 'unknown'], ['servfail', 'unknown']];
    }
    #[DataProvider('propagationScenarios')]
    public function test_external_propagation_rehearsal_does_not_repeat_dns_writes(string $scenario, string $state): void
    {
        $view = $this->configure(); $run = $this->simulation->advance($this->start($view, 'replace')['id'], $this->admin->id);
        $before = app(Driver::class)->metrics($run['id']);
        $result = $this->simulation->propagation($run['id'], $scenario, $this->admin->id);
        $this->assertSame($state, $result['propagation']['state']); $this->assertSame(1, $result['propagation']['checks']);
        $this->assertSame('synthetic', $result['propagation']['evidence_origin']); $this->assertSame(0, $result['propagation']['network_queries']);
        $this->assertFalse($result['propagation_verified']); $this->assertFalse($result['propagation']['propagation_verified']);
        $this->assertFalse($result['propagation']['global_propagation_verified']); $this->assertCount(4, $result['propagation']['rows']);
        $this->assertSame($before, app(Driver::class)->metrics($run['id']));
        $this->assertSame($result, $this->simulation->report($run['id'], $this->admin->id)); $this->inert();
    }
    public function test_aliyun_nondefault_lines_are_not_certified_by_global_recursive_observations(): void
    {
        $view = $this->configure('aliyun', ['default', 'telecom', 'unicom']);
        $run = $this->simulation->advance($this->start($view, 'replace')['id'], $this->admin->id);
        $result = $this->simulation->propagation($run['id'], 'converged', $this->admin->id);
        $this->assertSame('partial_scope', $result['propagation']['state']);
        $this->assertSame(['telecom', 'unicom'], $result['propagation']['unobserved_lines']); $this->inert();
    }
    public function test_propagation_preserves_original_ttl_wait_across_process_reconstruction_and_bounds_checks(): void
    {
        $view = $this->configure(); $run = $this->simulation->advance($this->start($view, 'replace')['id'], $this->admin->id);
        $first = $this->simulation->propagation($run['id'], 'nxdomain', $this->admin->id)['propagation'];
        $result = app(MachineFailoverDnsSimulation::class)->propagation($run['id'], 'converged', $this->admin->id)['propagation'];
        $this->assertGreaterThanOrEqual($first['wait_until'], $result['checked_at']); $this->assertSame('converged', $result['state']);
        for ($i = 2; $i < 12; $i++) $this->simulation->propagation($run['id'], 'converged', $this->admin->id);
        $this->code('dns_propagation_limit', fn () => $this->simulation->propagation($run['id'], 'converged', $this->admin->id));
        $this->inert();
    }
    public function test_propagation_rejects_incomplete_stopped_stale_foreign_and_freeform_contexts(): void
    {
        $view = $this->configure(); $run = $this->start($view, 'replace');
        $this->code('dns_propagation_not_ready', fn () => $this->simulation->propagation($run['id'], 'converged', $this->admin->id));
        $this->simulation->advance($run['id'], $this->admin->id);
        $this->code('invalid_dns_propagation', fn () => $this->simulation->propagation($run['id'], 'http://127.0.0.1', $this->admin->id));
        $request = Request::create('/', 'POST', ['id' => $run['id'], 'scenario' => 'converged', 'hostname' => 'other.example.test']);
        $request->setUserResolver(fn () => $this->admin);
        $this->assertSame(422, (new \App\Http\Controllers\V2\Admin\Server\MachineFailoverDnsController())->propagation($request, $this->simulation)->getStatusCode());
        Service::query()->whereKey($this->service['id'])->increment('revision');
        $this->code('config_changed', fn () => $this->simulation->propagation($run['id'], 'converged', $this->admin->id));
        $this->inert();
    }

    public function test_create_claim_interruption_resumes_with_original_id_without_a_second_add(): void
    {
        $view = $this->configure('aliyun'); $run = $this->start($view, 'bootstrap');
        $first = $this->simulation->advance($run['id'], $this->admin->id, 1);
        $this->assertSame('awaiting_claim', $first['actions'][0]['state']); $this->assertSame(1, $first['simulated_writes']);
        $known = Run::query()->findOrFail($run['id'])->payload['plan']['actions'][0]['known_id'];
        $result = app(MachineFailoverDnsSimulation::class)->advance($run['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']);
        $action = Run::query()->findOrFail($run['id'])->payload['plan']['actions'][0];
        $this->assertSame($known, $action['known_id']);
        $this->assertSame(['AddDomainRecord', 'UpdateDomainRecordRemark'], array_column($action['requests'], 'action'));
        $this->assertSame($known, $action['requests'][1]['parameters']['RecordId']); $this->inert();
    }

    public function test_stop_and_context_changes_never_resend_or_complete_an_unverified_intent(): void
    {
        $view = $this->configure(); $run = $this->start($view, 'replace');
        $first = $this->simulation->advance($run['id'], $this->admin->id, 1); $this->assertSame('awaiting_readback', $first['actions'][0]['state']);
        $stopped = $this->simulation->stop($run['id'], $this->admin->id);
        $this->assertSame('stopped', $stopped['status']); $this->assertSame($stopped, $this->simulation->advance($run['id'], $this->admin->id));
        $run = $this->start($view, 'replace', str_repeat('b', 32));
        $this->simulation->advance($run['id'], $this->admin->id, 1);
        DnsSet::query()->whereKey($view['sets'][0]['id'])->increment('revision');
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertSame('config_changed', $result['reason']);
        $this->assertSame(1, $result['simulated_writes']); $this->inert();
    }

    public function test_saved_dns_draft_invalidates_service_revision_and_preserves_slot_markers(): void
    {
        $view = $this->configure(); $before = Slot::query()->pluck('marker', 'id')->all(); $input = $this->input();
        $input += ['id' => $view['sets'][0]['id'], 'expected_revision' => 1]; $input['ttl'] = 120;
        $view = $this->dns->save($input, $this->admin->id);
        $this->assertSame(3, $view['service_revision']); $this->assertSame(2, $view['sets'][0]['revision']); $this->assertSame($before, Slot::query()->pluck('marker', 'id')->all());
        $this->code('config_changed', fn () => $this->dns->save($input, $this->admin->id));
        $this->code('dns_set_in_use', fn () => app(MachineFailoverServiceRegistry::class)->drop($this->service['id'], 3, $this->admin->id)); $this->inert();
    }

    public function test_invalid_provider_lines_members_domains_and_live_flags_are_rejected_atomically(): void
    {
        $input = $this->input();
        foreach ([['members', [['member_id' => 999, 'types' => ['A'], 'lines' => ['default']]], 'invalid_dns_members'],
            ['hostname', 'other.test', 'invalid_dns_set'], ['ttl', 1, 'invalid_dns_set'], ['zone', 'https://example.test', 'invalid_dns_set'],
            ['members', [['member_id' => 1, 'types' => ['A', 'A'], 'lines' => ['default']]], 'invalid_dns_members'],
            ['members', [['member_id' => 1, 'types' => ['A'], 'lines' => ['telecom']]], 'invalid_dns_members'],
            ['dns_cutover', true, 'invalid_dns_set']] as [$key, $value, $reason]) {
            $this->code($reason, fn () => $this->dns->save(array_replace($input, [$key => $value]), $this->admin->id));
            $this->assertSame(0, DnsSet::query()->count()); $this->assertSame(1, Service::query()->first()->revision);
        }
        $this->inert();
    }

    public function test_permission_original_admin_request_binding_and_audit_retention(): void
    {
        $view = $this->configure(); $run = $this->start($view, 'replace');
        $other = User::query()->create(['is_admin' => true]);
        $this->code('permission_revoked', fn () => $this->simulation->report($run['id'], $other->id));
        $this->code('request_conflict', fn () => $this->start($view, 'detach'));
        $this->simulation->advance($run['id'], $this->admin->id);
        $this->code('dns_set_audit_retained', fn () => $this->dns->drop($view['sets'][0]['id'], 1, $this->service['id'], 2, $this->admin->id));
        $this->admin->banned = true; $this->admin->save();
        $this->code('permission_revoked', fn () => $this->simulation->report($run['id'], $this->admin->id));
        $this->inert();
    }

    public function test_record_set_scope_conflicts_with_legacy_policy_and_credential_delete_is_blocked(): void
    {
        $this->code('dns_record_conflict', fn () => $this->dns->save(array_replace($this->input(), ['hostname' => 'policy-1.example.test']), $this->admin->id));
        $this->configure('aliyun');
        try { app(\App\Services\ServerMachine\Dns\MachineDnsService::class)->deleteCredential($this->ali->id, 1, $this->admin->id); $this->fail('Expected credential in use'); }
        catch (\App\Services\ServerMachine\Dns\DnsException $error) { $this->assertSame('credential_in_use', $error->getMessage()); }
        $this->inert();
    }

    public function test_missing_migration_and_downgrade_preserve_the_offline_boundary(): void
    {
        $migration = require base_path('database/migrations/2026_11_09_180000_create_machine_failover_dns_sets.php');
        $migration->down(); $this->assertFalse($this->dns->available());
        $this->code('migration_required', fn () => $this->dns->save($this->input(), $this->admin->id));
        $migration->up(); $this->configure();
        try { $migration->down(); $this->fail('Expected retained draft'); } catch (\RuntimeException $error) { $this->assertStringContainsString('retained', $error->getMessage()); }
        $this->code('dns_set_simulation_only', fn () => $this->simulation->executeLive()); $this->inert();
    }

    public function test_legacy_single_record_rehearsal_and_native_bridge_cannot_adopt_record_sets(): void
    {
        $view = $this->configure();
        $this->code('dns_set_rehearsal_required', fn () => app(\App\Services\ServerMachine\Cloud\MachineFailoverSimulation::class)
            ->start($this->service['id'], $view['service_revision'], 'replace', null, str_repeat('c', 32), $this->admin->id));
        $this->assertSame(0, \App\Models\MachineFailoverRun::query()->count());
        $this->code('orchestration_disabled', fn () => app(\App\Services\ServerMachine\Cloud\MachineFailoverNativeBridge::class)
            ->start($this->service['id'], $view['service_revision'], [1], 1, str_repeat('d', 32), $this->admin->id));
        $this->inert();
    }

    public function test_bound_member_removal_is_blocked_and_parent_downgrade_cannot_orphan_slots(): void
    {
        $view = $this->configure(); $registry = app(MachineFailoverServiceRegistry::class);
        $service = $registry->present(Service::query()->first());
        $input = array_intersect_key($service, array_flip(['name', 'max_parallel', 'attempt_limit', 'monthly_cap_usd']));
        $input += ['id' => $service['id'], 'expected_revision' => $service['revision'], 'members' => array_map(fn ($r) => array_intersect_key($r,
            array_flip(['policy_id', 'policy_revision', 'name', 'priority', 'enabled'])), array_slice($service['members'], 0, 1))];
        $this->code('dns_member_in_use', fn () => $registry->save($input, $this->admin->id));
        try { (require base_path('database/migrations/2026_11_07_140000_create_machine_failover_services.php'))->down(); $this->fail('Expected retained DNS draft'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('record-set', $e->getMessage()); }
        $this->assertCount(4, $this->dns->overview($service['id'], $view['service_revision'], $this->admin->id)['sets'][0]['slots']); $this->inert();
    }

    public function test_record_set_identity_cannot_move_after_auditing_and_credential_revision_invalidates_continuation(): void
    {
        $view = $this->configure(); $run = $this->start($view, 'replace'); $this->simulation->advance($run['id'], $this->admin->id);
        $input = $this->input() + ['id' => $view['sets'][0]['id'], 'expected_revision' => 1]; $input['hostname'] = 'other.example.test';
        $this->code('dns_set_identity_locked', fn () => $this->dns->save($input, $this->admin->id));
        $run = $this->start($view, 'replace', str_repeat('b', 32));
        MachineDnsCredential::query()->whereKey($this->cf->id)->increment('revision');
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('blocked', $result['status']); $this->assertSame('dns_credential_changed', $result['reason']); $this->assertSame(0, $result['simulated_writes']); $this->inert();
    }

    public function test_unknown_post_crash_state_is_read_only_and_never_sends_the_same_action_twice(): void
    {
        $view = $this->configure(); $run = $this->start($view, 'replace'); $this->simulation->advance($run['id'], $this->admin->id, 1);
        $row = Run::query()->findOrFail($run['id']); $payload = $row->payload; $payload['plan']['actions'][0]['state'] = 'dispatched'; $row->payload = $payload; $row->save();
        $result = app(MachineFailoverDnsSimulation::class)->advance($run['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertSame(1, $result['actions'][0]['request_count']); $this->assertSame(2, $result['simulated_writes']); $this->inert();
    }

    public function test_detach_does_not_remove_the_last_enabled_member_but_can_remove_a_disabled_member(): void
    {
        $view = $this->configure(); Member::query()->whereKey($this->service['members'][1]['id'])->update(['enabled' => false]);
        $run = $this->start($view, 'detach'); $this->assertSame('blocked', $run['status']); $this->assertSame('dns_last_member', $run['reason']);
        $target = $this->service['members'][1]['id'];
        $run = $this->simulation->start($view['sets'][0]['id'], 1, $view['service_revision'], $target, 'detach', str_repeat('b', 32), $this->admin->id);
        $result = $this->simulation->advance($run['id'], $this->admin->id); $this->assertSame('completed', $result['status']); $this->assertCount(2, $result['records']); $this->inert();
    }

    public function test_admin_controller_rejects_forged_live_flags_and_returns_the_same_synthetic_intent(): void
    {
        $controller = new \App\Http\Controllers\V2\Admin\Server\MachineFailoverDnsController();
        $view = $this->configure('aliyun');
        $request = Request::create('/synthetic', 'POST', ['allow_live' => true, 'receipt' => ['verified' => true]]); $request->setUserResolver(fn () => $this->admin);
        $this->assertSame(422, $controller->simulate($request, $this->simulation)->getStatusCode()); $this->assertSame(0, Run::query()->count());
        foreach ([null, (object) ['is_admin' => false, 'banned' => false], (object) ['is_admin' => true, 'banned' => true]] as $actor) {
            $request->setUserResolver(fn () => $actor);
            try { $controller->simulate($request, $this->simulation); $this->fail('Expected forbidden'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        }
        $input = ['set_id' => $view['sets'][0]['id'], 'set_revision' => 1, 'service_revision' => $view['service_revision'], 'member_id' => $this->service['members'][0]['id'], 'scenario' => 'replace', 'request_id' => str_repeat('a', 32)];
        $request = Request::create('/synthetic', 'POST', $input); $request->setUserResolver(fn () => $this->admin);
        $body = $controller->simulate($request, $this->simulation)->getData(true); $this->assertSame('completed', $body['data']['status']); $this->assertSame('success', $body['status']);
        $lookup = Request::create('/synthetic', 'GET', ['service_id' => $this->service['id'], 'request_id' => $input['request_id']]); $lookup->setUserResolver(fn () => $this->admin);
        $this->assertSame($body['data']['id'], $controller->report($lookup, $this->simulation)->getData(true)['data']['id']); $this->assertSame(1, Run::query()->count()); $this->inert();
    }

    public function test_one_member_single_stack_change_does_not_prune_another_members_ipv6(): void
    {
        $input = $this->input('aliyun', ['default', 'mobile']); $input['members'][0]['types'] = ['A'];
        $view = $this->dns->save($input, $this->admin->id); $run = $this->simulation->advance($this->start($view, 'replace')['id'], $this->admin->id);
        $this->assertSame('completed', $run['status']); $this->assertCount(2, $run['actions']);
        $other = array_filter($run['records'], fn ($r) => $r['type'] === 'AAAA'); $this->assertCount(2, $other); $this->assertSame(['2001:db8:2::1'], array_values(array_unique(array_column($other, 'content')))); $this->inert();
    }

    public function test_partial_schema_never_falls_back_to_a_legacy_single_record_plan(): void
    {
        $view = $this->configure(); Schema::drop('v2_machine_failover_dns_slot');
        $this->assertFalse($this->dns->available());
        $this->code('migration_required', fn () => app(MachineFailoverServiceRegistry::class)->snapshot($this->service['id'], $view['service_revision']));
        $this->code('migration_required', fn () => app(\App\Services\ServerMachine\Cloud\MachineFailoverSimulation::class)
            ->start($this->service['id'], $view['service_revision'], 'replace', null, str_repeat('c', 32), $this->admin->id));
        $this->inert();
    }

    private function hook(?\Closure $read = null, ?\Closure $write = null): void
    {
        $driver = new class(app(MachineDnsRecordSetProvider::class), $read, $write) extends Driver {
            public function __construct($provider, private ?\Closure $read, private ?\Closure $write) { parent::__construct($provider); }
            public function inventory(string $run, array $set): array
            {
                $rows = parent::inventory($run, $set); $hook = $this->read; $this->read = null; $hook?->__invoke($run); return $rows;
            }
            public function write(string $run, array $set, array $action, ?string $knownId = null): string
            {
                $id = parent::write($run, $set, $action, $knownId); $hook = $this->write; $this->write = null; $hook?->__invoke($run); return $id;
            }
        };
        app()->instance(Driver::class, $driver); $this->simulation = app(MachineFailoverDnsSimulation::class);
    }
    private function calls(string $run, string $kind): array
    {
        return array_values(array_filter(Fixture::query()->findOrFail($run)->payload['calls'], fn ($r) => $r['kind'] === $kind));
    }
    public function test_execution_provider_state_is_independent_from_the_journal_and_preserves_other_members(): void
    {
        $view = $this->configure('aliyun', ['default', 'telecom', 'unicom']); $run = $this->start($view, 'replace');
        $before = Run::query()->findOrFail($run['id'])->payload['records'];
        app(Engine::class)->tick($run['id'], $this->admin->id);
        $this->assertSame($before, Run::query()->findOrFail($run['id'])->payload['records']);
        $this->assertNotSame($before, Fixture::query()->findOrFail($run['id'])->payload['records']);
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertSame(6, $result['verified_actions']);
        $this->assertCount(6, $this->calls($run['id'], 'update')); $this->assertCount(12, $result['records']);
        $this->assertNotNull(Runtime::query()->findOrFail($run['id'])->finished_at); $this->inert();
    }
    public function test_execution_restart_after_provider_applied_a_write_only_reads_back_the_original_action(): void
    {
        $this->hook(write: fn () => throw new \RuntimeException('simulated process interruption'));
        $run = $this->start($this->configure('aliyun', ['default', 'mobile']), 'replace');
        try { app(Engine::class)->tick($run['id'], $this->admin->id); $this->fail('Expected interruption'); } catch (\RuntimeException $e) { $this->assertSame('simulated process interruption', $e->getMessage()); }
        $this->assertSame('dispatched', Run::query()->findOrFail($run['id'])->payload['plan']['actions'][0]['state']);
        $result = app(MachineFailoverDnsSimulation::class)->advance($run['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertCount(4, $this->calls($run['id'], 'update'));
        $this->assertSame(1, $result['actions'][0]['request_count']); $this->inert();
    }
    public function test_execution_unknown_aliyun_create_cannot_be_adopted_after_a_crash(): void
    {
        $this->hook(write: fn () => throw new \RuntimeException('simulated process interruption'));
        $run = $this->start($this->configure('aliyun'), 'bootstrap');
        try { app(Engine::class)->tick($run['id'], $this->admin->id); } catch (\RuntimeException) {}
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertSame('dns_unclaimed_record', $result['reason']);
        $this->assertCount(1, $this->calls($run['id'], 'create')); $this->assertCount(0, $this->calls($run['id'], 'claim')); $this->inert();
    }
    public function test_execution_claim_crash_keeps_the_acknowledged_record_id_and_does_not_add_again(): void
    {
        $run = $this->start($this->configure('aliyun'), 'bootstrap'); app(Engine::class)->tick($run['id'], $this->admin->id);
        $known = Run::query()->findOrFail($run['id'])->payload['plan']['actions'][0]['known_id'];
        $this->hook(write: fn () => throw new \RuntimeException('simulated claim interruption'));
        try { app(Engine::class)->tick($run['id'], $this->admin->id); } catch (\RuntimeException) {}
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertCount(4, $this->calls($run['id'], 'create')); $this->assertCount(4, $this->calls($run['id'], 'claim'));
        $this->assertSame($known, $this->calls($run['id'], 'claim')[0]['wire']['parameters']['RecordId']); $this->inert();
    }
    public function test_execution_busy_worker_does_no_io_and_expired_lease_can_resume(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-09 12:00:00', 'UTC'));
        $run = $this->start($this->configure('aliyun'), 'replace');
        Runtime::query()->whereKey($run['id'])->update(['generation' => 8, 'lease_hash' => hash('sha256', 'other-worker'), 'lease_until' => Carbon::now()->timestamp + 120]);
        $this->assertFalse(app(Engine::class)->tick($run['id'], $this->admin->id)); $this->assertCount(0, Fixture::query()->findOrFail($run['id'])->payload['calls']);
        Carbon::setTestNow(Carbon::now()->addSeconds(121)); $this->assertTrue(app(Engine::class)->tick($run['id'], $this->admin->id));
        $this->assertSame(9, Runtime::query()->findOrFail($run['id'])->generation); $this->assertCount(1, $this->calls($run['id'], 'update')); $this->inert();
    }
    public function test_execution_stale_worker_cannot_commit_or_release_a_newer_workers_lease(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-09 12:00:00', 'UTC'));
        $this->hook(write: function ($id) { Runtime::query()->whereKey($id)->update(['generation' => 99, 'lease_hash' => hash('sha256', 'successor'), 'lease_until' => Carbon::now()->timestamp + 120]); });
        $run = $this->start($this->configure('aliyun'), 'replace'); app(Engine::class)->tick($run['id'], $this->admin->id);
        $r = Runtime::query()->findOrFail($run['id']); $this->assertSame(99, $r->generation); $this->assertSame(hash('sha256', 'successor'), $r->lease_hash);
        $this->assertSame('dispatched', Run::query()->findOrFail($run['id'])->payload['plan']['actions'][0]['state']);
        Carbon::setTestNow(Carbon::now()->addSeconds(121));
        $this->assertSame('completed', $this->simulation->advance($run['id'], $this->admin->id)['status']);
        $this->assertCount(2, $this->calls($run['id'], 'update')); $this->inert();
    }
    public function test_execution_stop_during_preflight_prevents_the_first_write_without_waiting_on_the_worker_lock(): void
    {
        $this->hook(read: fn ($id) => app(Engine::class)->stop($id, $this->admin->id));
        $run = $this->start($this->configure('aliyun'), 'replace'); app(Engine::class)->tick($run['id'], $this->admin->id);
        $this->assertNotNull(Runtime::query()->findOrFail($run['id'])->stop_requested_at);
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('stopped', $result['status']); $this->assertSame(0, $result['simulated_writes']); $this->assertCount(0, $this->calls($run['id'], 'update')); $this->inert();
    }
    public function test_execution_stop_during_inflight_write_settles_read_only_and_never_rolls_back_or_advances_other_lines(): void
    {
        $this->hook(write: fn ($id) => app(Engine::class)->stop($id, $this->admin->id));
        $run = $this->start($this->configure('aliyun', ['default', 'telecom', 'unicom']), 'replace');
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('stopped', $result['status']); $this->assertTrue($result['stop_requested']);
        $this->assertSame(1, $result['verified_actions']); $this->assertSame(1, $result['simulated_writes']);
        $this->assertCount(1, $this->calls($run['id'], 'update')); $this->assertCount(0, $this->calls($run['id'], 'delete'));
        $this->assertSame($result, $this->simulation->advance($run['id'], $this->admin->id)); $this->inert();
    }
    public function test_execution_stop_between_add_and_remark_keeps_the_unclaimed_record_for_review(): void
    {
        $run = $this->start($this->configure('aliyun'), 'bootstrap'); app(Engine::class)->tick($run['id'], $this->admin->id);
        $result = $this->simulation->stop($run['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertSame('dns_unclaimed_record', $result['reason']);
        $this->assertCount(1, $this->calls($run['id'], 'create')); $this->assertCount(0, $this->calls($run['id'], 'claim')); $this->assertCount(0, $this->calls($run['id'], 'delete')); $this->inert();
    }
    public function test_execution_backoff_and_read_budget_are_persisted_and_do_not_reissue_mutations(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-09 12:00:00', 'UTC'));
        $run = $this->start($this->configure('aliyun'), 'readback_rate_limited'); $engine = app(Engine::class);
        $engine->tick($run['id'], $this->admin->id); $engine->tick($run['id'], $this->admin->id);
        $this->assertSame(Carbon::now()->timestamp + 120, Runtime::query()->findOrFail($run['id'])->next_check_at);
        $calls = count($this->calls($run['id'], 'inventory')); $this->assertFalse($engine->tick($run['id'], $this->admin->id)); $this->assertCount($calls, $this->calls($run['id'], 'inventory'));
        Carbon::setTestNow(Carbon::now()->addSeconds(121)); $engine->tick($run['id'], $this->admin->id); $this->assertCount(1, $this->calls($run['id'], 'update'));
        $this->simulation->advance($run['id'], $this->admin->id);
        $run = $this->start($this->dns->overview($this->service['id'], 2, $this->admin->id), 'unknown_unresolved', str_repeat('b', 32));
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertSame(12, Run::query()->findOrFail($run['id'])->payload['plan']['actions'][0]['readback_attempts']);
        $this->assertCount(1, $this->calls($run['id'], 'update')); $this->inert();
    }
    public function test_execution_rechecks_authority_after_preflight_before_dispatch_and_at_final_completion(): void
    {
        $this->hook(read: fn () => MachineDnsCredential::query()->whereKey($this->ali->id)->increment('revision'));
        $run = $this->start($this->configure('aliyun'), 'replace');
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('blocked', $result['status']); $this->assertSame('dns_credential_changed', $result['reason']);
        $this->assertSame(0, $result['simulated_writes']); $this->inert();
    }
    public function test_execution_final_inventory_cannot_complete_after_credential_revision_changes(): void
    {
        $run = $this->start($this->configure('aliyun'), 'replace');
        for ($i = 0; $i < 4; $i++) app(Engine::class)->tick($run['id'], $this->admin->id);
        $this->assertSame(2, Run::query()->findOrFail($run['id'])->cursor);
        $this->hook(read: fn () => MachineDnsCredential::query()->whereKey($this->ali->id)->increment('revision'));
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertNull(Runtime::query()->findOrFail($run['id'])->fresh()->next_check_at); $this->inert();
    }
    public function test_execution_tampered_journal_and_legacy_history_cannot_be_redispatched(): void
    {
        $run = $this->start($this->configure('aliyun'), 'replace'); $row = Run::query()->findOrFail($run['id']); $p = $row->payload;
        $p['plan']['actions'][0]['after']['content'] = '203.0.113.250'; $row->payload = $p; $row->save();
        $result = $this->simulation->advance($run['id'], $this->admin->id); $this->assertSame('dns_journal_changed', $result['reason']); $this->assertSame(0, $result['simulated_writes']);
        Runtime::query()->whereKey($run['id'])->delete(); Fixture::query()->whereKey($run['id'])->delete();
        $this->assertSame('legacy_plan_v1', $this->simulation->report($run['id'], $this->admin->id)['execution_engine']);
        $this->code('dns_legacy_read_only', fn () => app(Engine::class)->tick($run['id'], $this->admin->id)); $this->inert();
    }
    public function test_execution_driver_downgrade_and_live_entry_points_remain_closed(): void
    {
        $run = $this->start($this->configure('aliyun'), 'replace');
        try { (require base_path('database/migrations/2026_11_09_200000_create_machine_dns_set_runtime.php'))->down(); $this->fail('Expected retained execution'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('retained', $e->getMessage()); }
        config(['machine_provision.allow_live' => true, 'machine_acceptance.allow_dns' => true, 'machine_failover.allow_rotation' => true]);
        $this->code('orchestration_disabled', fn () => app(Engine::class)->initialize(Run::query()->findOrFail($run['id'])));
        $set = Run::query()->findOrFail($run['id'])->payload['snapshot']['set'];
        $this->code('orchestration_disabled', fn () => app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetHttpTransport::class)->inventory($run['id'], $set));
        $this->code('orchestration_disabled', fn () => app(\App\Services\ServerMachine\Dns\DnsProviderClient::class)->recordSetInventory($this->ali, $set));
        config(['machine_provision.allow_live' => false, 'machine_acceptance.allow_dns' => false, 'machine_failover.allow_rotation' => false]); $this->inert();
    }
    public static function executionLines(): array { return array_map(fn ($s) => [$s], ['replace', 'bootstrap', 'detach', 'restore', 'unknown_applied', 'claim_unknown']); }
    #[DataProvider('executionLines')]
    public function test_execution_all_six_aliyun_lines_and_both_families_complete_without_pruning_another_member(string $scenario): void
    {
        $view = $this->configure('aliyun', MachineDnsRecordSetProvider::LINES); $run = $this->start($view, $scenario);
        $result = $this->simulation->advance($run['id'], $this->admin->id);
        $this->assertSame('completed', $result['status']); $this->assertCount($scenario === 'detach' ? 12 : 24, $result['records']);
        $this->assertSame($scenario === 'detach' ? ['delete'] : ($scenario === 'bootstrap' || $scenario === 'claim_unknown' ? ['create'] : ['update']), array_values(array_unique(array_column($result['actions'], 'kind'))));
        $this->assertSame(['A', 'AAAA'], array_values(array_unique(array_column($result['actions'][0]['kind'] === 'delete'
            ? array_column($result['actions'], 'before') : array_column($result['actions'], 'after'), 'type'))));
        $this->assertSame(MachineDnsRecordSetProvider::LINES, array_values(array_unique(array_column($result['records'], 'line'))));
        $this->assertSame(count($result['actions']), $result['verified_actions']); $this->inert();
    }
    public function test_execution_transient_preflight_read_is_delayed_and_recovered_without_a_write_retry(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-09 12:00:00', 'UTC'));
        $this->hook(read: fn () => throw new \App\Services\ServerMachine\Dns\DnsRequestFailure('provider_unavailable', 30));
        $run = $this->start($this->configure('aliyun'), 'replace'); app(Engine::class)->tick($run['id'], $this->admin->id);
        $this->assertSame('running', Run::query()->findOrFail($run['id'])->status);
        $this->assertSame(Carbon::now()->timestamp + 30, Runtime::query()->findOrFail($run['id'])->next_check_at);
        $this->assertCount(0, $this->calls($run['id'], 'update'));
        Carbon::setTestNow(Carbon::now()->addSeconds(31));
        $this->assertSame('completed', $this->simulation->advance($run['id'], $this->admin->id)['status']);
        $this->assertCount(2, $this->calls($run['id'], 'update')); $this->inert();
    }
    public function test_execution_stop_after_unknown_unapplied_write_never_retries_or_reports_a_clean_stop(): void
    {
        $run = $this->start($this->configure('aliyun'), 'unknown_unresolved'); app(Engine::class)->tick($run['id'], $this->admin->id);
        $result = $this->simulation->stop($run['id'], $this->admin->id);
        $this->assertSame('needs_review', $result['status']); $this->assertTrue($result['stop_requested']);
        $this->assertSame(0, $result['simulated_writes']); $this->assertCount(1, $this->calls($run['id'], 'update')); $this->inert();
    }
    public function test_execution_revoked_admin_after_inventory_prevents_dispatch_and_a_changed_wire_journal_cannot_be_accepted(): void
    {
        $this->hook(read: fn () => User::query()->whereKey($this->admin->id)->update(['banned' => true]));
        $run = $this->start($this->configure('aliyun'), 'replace'); app(Engine::class)->tick($run['id'], $this->admin->id);
        $this->assertSame('blocked', Run::query()->findOrFail($run['id'])->status); $this->assertCount(0, $this->calls($run['id'], 'update'));
        User::query()->whereKey($this->admin->id)->update(['banned' => false]);
        $run = $this->start($this->dns->overview($this->service['id'], 2, $this->admin->id), 'replace', str_repeat('b', 32));
        app(Engine::class)->tick($run['id'], $this->admin->id); $row = Run::query()->findOrFail($run['id']); $p = $row->payload;
        $p['plan']['actions'][0]['requests'][0]['parameters']['RecordId'] = '999999999999'; $row->payload = $p; $row->save();
        $result = $this->simulation->advance($run['id'], $this->admin->id); $this->assertSame('dns_journal_changed', $result['reason']);
        $this->assertSame('needs_review', $result['status']); $this->assertCount(1, $this->calls($run['id'], 'update')); $this->inert();
    }
    public function test_execution_fixture_does_not_hide_an_accidental_duplicate_create(): void
    {
        $run = $this->start($this->configure(), 'bootstrap'); $p = Run::query()->findOrFail($run['id'])->payload;
        $driver = app(Driver::class); $first = $driver->write($run['id'], $p['snapshot']['set'], $p['plan']['actions'][0]);
        $second = $driver->write($run['id'], $p['snapshot']['set'], $p['plan']['actions'][0]);
        $this->assertNotSame($first, $second); $this->assertCount(2, Fixture::query()->findOrFail($run['id'])->payload['records']);
        $this->assertCount(2, $this->calls($run['id'], 'create'));
        $result = $this->simulation->advance($run['id'], $this->admin->id); $this->assertSame('blocked', $result['status']);
        $this->assertCount(2, $this->calls($run['id'], 'create')); $this->inert();
    }
}
