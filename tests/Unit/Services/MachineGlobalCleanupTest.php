<?php

namespace Tests\Unit\Services;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Services\ServerMachine\Cloud\MachineCloudCleanup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class MachineGlobalCleanupTest extends TestCase
{
    use InteractsWithInMemoryDatabase;

    private MachineCloudCleanup $service;
    private Resource $r;
    private int $list = 200, $get = 200, $total = 1, $deletes = 0, $lookups = 0;
    private array $vm = ['id'=>123,'label'=>'fixture','region'=>'test','type'=>'fixture-size','status'=>'offline',
        'ipv4'=>['1.1.1.1'],'created'=>'2026-01-01T00:00:00'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInMemoryDatabase();
        app()->instance('encrypter', new Encrypter(str_repeat('f', 32), 'AES-256-CBC'));
        foreach (['2026_11_05_170000_create_machine_cloud_tables','2026_11_06_010000_add_machine_cloud_providers',
            '2026_11_05_160000_create_machine_dns_tables','2026_11_06_050000_create_machine_acceptance_tables',
            '2026_11_09_180000_create_machine_failover_dns_sets','2026_12_03_000004_create_global_cloud_instance_cleanup'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        Schema::create('v2_server', fn (Blueprint $t) => $t->string('host'));
        Schema::create('v2_machine_provision_task', function (Blueprint $t) {
            $t->integer('account_id'); $t->string('external_id')->nullable(); $t->integer('dispatched_at')->nullable(); $t->string('status');
        });
        Schema::create('v2_machine_failover_handover_grant', fn (Blueprint $t) => $t->integer('writer_slot')->nullable());
        Schema::create('v2_machine_failover_execution', fn (Blueprint $t) => $t->string('status'));
        $a = Account::query()->create(['provider'=>'linode','name'=>'fixture','credentials'=>['api_token'=>'fictional'],'revision'=>1]);
        $this->r = Resource::query()->create(['account_id'=>$a->id,'provider'=>'linode','external_id'=>'123','label'=>'fixture',
            'region'=>'test','size'=>'fixture-size','status'=>'offline','public_ips'=>['1.1.1.1'],
            'provider_created_at'=>'2026-01-01T00:00:00Z','observed_at'=>time()])->fresh();
        $this->service = app(MachineCloudCleanup::class);
        Http::fake(function ($request) {
            if ($request->method() === 'DELETE') {
                $this->assertSame('https://api.linode.com/v4/linode/instances/123', $request->url());
                ++$this->deletes; return Http::response([], 503);
            }
            if (str_contains($request->url(), '?')) return Http::response(['data'=>$this->total ? [$this->vm] : [],
                'pages'=>1,'results'=>$this->total], $this->list);
            ++$this->lookups;
            return Http::response($this->vm, $this->get);
        });
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function later(int $seconds): void { Carbon::setTestNow(now()->addSeconds($seconds)); }
    private function sweep(int $errors = 0): void { $this->assertSame($errors, $this->service->run()['errors']); }

    public function test_resource_capacity_requires_both_observations_and_reappearance_cancels_absence(): void
    {
        $this->r->fill(['dns_hold' => true])->save();
        $absent = fn () => MachineCloudCleanup::confirmedMissing(Resource::query()->get()->keyBy('id'));
        $this->total = 0;
        $this->get = 404;
        $this->sweep();
        self::assertSame([], $absent());
        $this->later(3601);
        $this->sweep();
        self::assertSame('missing', $this->r->fresh()->cleanup_state);
        self::assertArrayHasKey($this->r->id, $absent());
        $this->total = 1;
        $this->get = 200;
        $this->sweep();
        self::assertSame([], $absent());
        self::assertSame(0, $this->deletes);
    }

    public function test_two_separated_exact_absences_archive_without_deleting_history_and_positive_read_restores(): void
    {
        $this->total = 0; $this->get = 404; $this->sweep(); $this->sweep();
        $this->assertSame('checking', $this->r->fresh()->cleanup_state);
        $this->later(3601); $this->sweep();
        $this->assertSame(0, Resource::inventoryQuery()->count());
        $this->assertSame('archived', $this->r->fresh()->cleanup_state);
        $this->total = 1; $this->get = 200; $this->sweep();
        $this->assertSame(1, Resource::inventoryQuery()->count());
        $this->assertNull($this->r->fresh()->cleanup_state);
        $this->assertSame(['first_absence','archived','seen_again'], DB::table('v2_machine_cleanup_event')->orderBy('id')->pluck('action')->all());
        $this->assertSame(0, $this->deletes);
    }

    public function test_incomplete_pagination_permission_errors_and_positive_detail_are_not_absence(): void
    {
        $this->total = 2; $this->sweep(1); $this->assertSame(0, $this->lookups);
        $this->total = 0; $this->list = 403; $this->sweep(1);
        $this->list = 200; $this->get = 429; $this->sweep(1);
        $this->get = 200; $this->sweep(); $this->assertNull($this->r->fresh()->cleanup_state);
        $this->assertSame(0, $this->deletes);
    }

    public function test_global_sweep_includes_another_credential_with_no_service_or_group(): void
    {
        $second = Account::query()->create(['provider'=>'linode','name'=>'ungrouped','credentials'=>['api_token'=>'fixture2'],'revision'=>1]);
        $copy = $this->r->replicate()->fill(['external_id'=>'456','account_id'=>$second->id]); $copy->save();
        $this->total = 0; $this->get = 404;
        $this->assertSame(['accounts'=>2,'errors'=>0], $this->service->run());
        $this->later(3601); $this->sweep();
        $this->assertSame(0, Resource::inventoryQuery()->count());
        $this->assertSame(2, Resource::query()->count()); $this->assertSame(0, $this->deletes);
    }

    public function test_retirement_stops_on_writer_then_on_changed_cloud_identity(): void
    {
        $this->service->settings(true, 1, 1, 7); $this->service->mark($this->r->id, 1, true, 7);
        $this->later(3601); DB::table('v2_machine_failover_handover_grant')->insert(['writer_slot'=>1]);
        $this->sweep(1); DB::table('v2_machine_failover_handover_grant')->delete();
        $this->vm['ipv4'] = ['9.9.9.9']; $this->sweep(1);
        $this->assertSame('retiring', $this->r->fresh()->cleanup_state); $this->assertSame(0, $this->deletes);
    }

    public function test_live_dns_reference_or_unreadable_dns_keeps_the_instance(): void
    {
        $credential = \App\Models\MachineDnsCredential::create(['name'=>'test','provider'=>'aliyun','credentials'=>['fixture'=>'x'],'revision'=>1]);
        \App\Models\MachineFailoverDnsSet::create(['service_id'=>2,'credential_id'=>$credential->id,'credential_revision'=>1,
            'provider'=>'aliyun','zone'=>'example.test','zone_name'=>'example.test','hostname'=>'old.example.test','scope'=>'fixture','ttl'=>600,'updated_by'=>7]);
        $dns = \Mockery::mock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
        $dns->shouldReceive('inspectRecordSet')->once()->ordered()->andReturn([['type'=>'A','content'=>'1.1.1.1']]);
        $dns->shouldReceive('inspectRecordSet')->once()->ordered()->andThrow(new \RuntimeException('simulated unavailable'));
        app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class, $dns);
        $this->service->settings(true, 1, 1, 7); $this->service->mark($this->r->id, 1, true, 7);
        $this->later(3601); $this->sweep(1); $this->sweep(1); $this->assertSame(0, $this->deletes);
        $this->assertSame(0, DB::table('v2_machine_cleanup_event')->where('action','delete_intent')->count());
    }

    public function test_referenced_missing_instance_remains_visible_and_rotated_credentials_restart_confirmation(): void
    {
        $this->r->fill(['machine_id'=>41])->save();
        $this->total = 0; $this->get = 404; $this->sweep();
        Account::query()->increment('revision'); $this->later(3601); $this->sweep();
        $this->assertSame('checking', $this->r->fresh()->cleanup_state);
        $this->later(3601); $this->sweep();
        $this->assertSame(1, Resource::inventoryQuery()->count());
        $this->assertSame('missing', $this->r->fresh()->cleanup_state);
        $this->assertSame(41, $this->r->fresh()->machine_id);
    }

    public function test_retirement_recognizes_equivalent_ipv6_in_another_record(): void
    {
        $this->r->update(['public_ips'=>['1.1.1.1','2606:4700::1111']]);
        $credential = \App\Models\MachineDnsCredential::create(['name'=>'test','provider'=>'aliyun','credentials'=>['fixture'=>'x'],'revision'=>1]);
        \App\Models\MachineFailoverDnsSet::create(['service_id'=>2,'credential_id'=>$credential->id,'credential_revision'=>1,
            'provider'=>'aliyun','zone'=>'example.test','zone_name'=>'example.test','hostname'=>'old.example.test','scope'=>'fixture','ttl'=>600,'updated_by'=>7]);
        $dns = \Mockery::mock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
        $dns->shouldReceive('inspectRecordSet')->once()->andReturn([['type'=>'AAAA','content'=>'2606:4700:0:0:0:0:0:1111']]);
        app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class, $dns);
        $this->service->settings(true, 1, 1, 7);
        $this->service->mark($this->r->id, 1, true, 7);
        $this->later(3601);
        $this->sweep(1);
        self::assertSame(0,$this->lookups);
        self::assertSame(0,$this->deletes);
    }

    public function test_offline_never_nominates_machine_and_retirement_requires_grace_and_no_references(): void
    {
        $this->service->settings(true, 24, 1, 7); $this->later(90000); $this->sweep();
        $this->assertSame(0, $this->deletes);
        $this->service->mark($this->r->id, 1, true, 7); $this->sweep();
        $this->assertSame(0, $this->deletes);
        $this->later(86401); DB::table('v2_server')->insert(['host'=>'1.1.1.1']); $this->sweep();
        $this->assertSame(0, $this->deletes);
        DB::table('v2_server')->delete();
        $this->service->mark($this->r->id, 2, false, 7); $this->sweep();
        $this->assertSame(0, $this->deletes);
    }

    public function test_ambiguous_dispatch_persists_intent_and_never_resends(): void
    {
        $this->assertFalse($this->service::policy()['enabled']);
        $this->service->mark($this->r->id, 1, true, 7);
        $this->later(90000); $this->sweep(); $this->assertSame(0, $this->deletes);
        $this->service->settings(true, 1, 1, 7); $this->sweep(); $this->assertSame(0, $this->deletes);
        $this->later(3601); $this->sweep(1); $this->sweep(); $this->later(90000); $this->sweep();
        $this->assertSame(1, $this->deletes);
        $this->assertSame('delete_pending', $this->r->fresh()->cleanup_state);
        $this->total = 0; $this->get = 404; $this->sweep(); $this->later(3601); $this->sweep();
        $this->assertSame('archived', $this->r->fresh()->cleanup_state);
        $this->assertSame(1, DB::table('v2_machine_cleanup_event')->where('action','delete_intent')->count());
    }
}
