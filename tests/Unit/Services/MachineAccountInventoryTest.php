<?php

namespace Tests\Unit\Services;

use App\Models\MachineCloudAccount;
use App\Services\ServerMachine\Cloud\MachineInstanceLogins;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

class MachineAccountInventoryTest extends TestCase
{
    use InteractsWithInMemoryDatabase;

    public function test_pages_are_credential_scoped_and_ownership_is_not_inferred_from_ip_or_agent(): void
    {
        $this->setUpInMemoryDatabase();
        foreach (['2026_11_05_170000_create_machine_cloud_tables','2026_11_06_010000_add_machine_cloud_providers',
            '2026_11_06_050000_create_machine_acceptance_tables','2026_11_07_140000_create_machine_failover_services',
            '2026_12_03_000002_create_machine_instance_logins'] as $name) {
            (require base_path('database/migrations/'.$name.'.php'))->up();
        }
        $times = ['created_at' => time(), 'updated_at' => time()];
        foreach ([1,2] as $n) DB::table('v2_machine_cloud_account')->insert($times + ['id' => $n, 'name' => 'account'.$n, 'credentials' => 'unused']);
        foreach (range(1,27) as $n) DB::table('v2_machine_cloud_resource')->insert($times + ['id' => $n, 'account_id' => $n===27 ? 2 : 1,
            'provider' => 'linode','external_id' => (string) $n, 'label' => 'instance'.$n,'region' => 'test','size' => 'test',
            'provider_created_at' => '2026-01-01T00:00:00', 'status' => 'running','public_ips' => '["192.0.2.1"]','observed_at' => time()]);
        DB::table('v2_machine_failover_service')->insert($times + ['id' => 1,'name' => 'service-A','updated_by' => 1]);
        DB::table('v2_machine_failover_member')->insert($times + ['id' => 1,'name' => 'member-A','service_id' => 1,'policy_id' => 5,'policy_revision' => 1,'machine_id' => 9,'priority' => 1]);
        DB::table('v2_machine_owned_instance')->insert($times + ['policy_id' => 5,'policy_revision' => 1,'active_policy_id' => 5,'task_id' => 'synthetic-task',
            'installation_id' => str_repeat('a',32),'release_id' => 1,'binary_sha256' => str_repeat('a',64),'version' => 'test','ip' => '192.0.2.1','status' => 'active','resource_id' => 26]);
        $account = MachineCloudAccount::findOrFail(1); $service = new MachineInstanceLogins();
        $first = $service->inventory($account,1); $second=$service->inventory($account,2);
        $this->assertSame(26,$first['total']); $this->assertCount(25,$first['items']);
        $this->assertCount(0,array_filter(array_column($first['items'],'ownership')));
        $this->assertCount(1,$second['items']); $this->assertSame('service-A',$second['items'][0]['ownership']->service);
        $this->assertSame('member-A',$second['items'][0]['ownership']->member); $this->assertSame('unbound',$second['items'][0]['agent']);
        $this->assertFalse($second['items'][0]['password_saved']);
    }
}
