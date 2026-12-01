<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\MachineCloudResource;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverHandoverGrant;
use App\Models\MachineFailoverObservation;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverExistingSource;
use App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence;
use App\Services\ServerMachine\Cloud\MachineFailoverObserver;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorControl;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry;
use App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\HandoverEvidenceFixture;

final class MachineFailoverOperatorSourceTest extends MachineFailoverShadowTest
{
    public static function sourceKinds(): array
    {
        return ['17 distributed' => [17, false], '17 private' => [17, true],
            '41 distributed' => [41, false], '41 private' => [41, true],
            '17 existing retry' => [17, false, 'retry'], '17 enabled on save' => [17, false, 'enable'],
            '17 saved existing member' => [17, false, 'edit'], '17 configuration drift' => [17, false, 'drift'],
            '17 policy newer than saved member' => [17, false, 'edit-stale'],
            '17 member revision must not be downgraded' => [17, false, 'edit-future'],
            '41 new member' => [41, false, 'add']];
    }

    #[DataProvider('sourceKinds')]
    public function test_operator_adopts_and_observes_only_a_verified_existing_source_without_enabling_writes(int $machineId, bool $private, string $flow = 'cli'): void
    {
        foreach (['2026_11_07_180000_create_machine_failover_native_journal.php', '2026_11_18_000000_create_machine_failover_handover_grants.php',
            '2026_06_12_000002_create_v2_server_machine_release_table.php', '2026_07_14_000001_add_binary_sha256_to_server_machine_release.php'] as $file)
            (require base_path('database/migrations/' . $file))->up();
        config(['app.key' => str_repeat('x', 32)]);
        $machine = new ServerMachine(['name' => 'Synthetic existing source', 'token' => 'existing-fixture', 'is_active' => true]);
        $machine->id = $machineId;
        $machine->save();
        $release = ServerMachineRelease::query()->create(['component' => 'kelinode-rs', 'version' => 'v0.1.388', 'platform' => 'linux-x86_64',
            'manifest_path' => 'fixture/manifest.json', 'archive_path' => 'fixture/node.tar.gz',
            'sha256' => str_repeat('a', 64), 'binary_sha256' => str_repeat('b', 64), 'status' => 'active']);
        $ip = '8.26.56.26';
        $resource = MachineCloudResource::query()->create(['account_id' => $this->account->id, 'provider' => 'linode',
            'machine_id' => $machine->id, 'installation_id' => str_repeat('a', 32), 'external_id' => '8181',
            'provider_created_at' => '2026-11-18T01:02:03Z', 'public_ips' => [$ip], 'label' => 'fixture-source',
            'machine_authority' => hash('sha256', $machine->token), 'region' => 'sg-sin-2', 'size' => 'g6-standard-4',
            'status' => 'running', 'observed_at' => time()]);
        $binary = $private ? str_repeat('d', 64) : $release->binary_sha256;
        $runtime = ['version' => $release->version, 'binary_sha256' => $binary, 'observation_session' => str_repeat('c', 32)];
        $sample = function (bool $reachable, array $change = []) use ($machine, $resource, $ip, $runtime) {
            $config = app(MachineEntryProbe::class)->configuration();
            $probe = ['schema' => 1, 'revision' => $config['revision'], 'state' => 'ready', 'checked_at' => $this->clock,
                'targets' => array_map(fn ($t, $i) => ['id' => $t['id'], 'status' => $reachable && $i === 0 ? 'reachable' : 'unreachable',
                    'source_ip' => $ip], $config['targets'], array_keys($config['targets']))];
            app(MachineAddressInventory::class)->record($machine, $resource->installation_id, ['public_ipv4' => $ip],
                $this->clock, $change + $runtime, $probe);
        };
        $sample(true);
        $proof = hash_hmac('sha256', json_encode([$machine->id, $resource->id, $this->account->id, $this->account->revision, 'linode',
            '8181', $resource->provider_created_at, $resource->region, $resource->size, $resource->installation_id, [$ip]], JSON_THROW_ON_ERROR), $machine->token);
        $policy = $this->policies[0]->replicate();
        $policy->fill(['machine_id' => $machine->id, 'machine_authority' => $resource->machine_authority,
            'slot' => MachineFailoverExistingSource::slot($proof), 'dns_credential_id' => null,
            'dns_credential_revision' => null, 'dns_hostname' => '', 'dns_scope' => null, 'isolation_confirmed' => false]);
        if ($flow !== 'add') $policy->save();
        $registry = app(MachineFailoverServiceRegistry::class);
        $member = ['policy_id' => $policy->id, 'policy_revision' => 1, 'name' => 'Source', 'priority' => 1, 'enabled' => $flow !== 'enable'];
        $settings = ['name' => 'Generic standby fixture', 'max_parallel' => 1, 'attempt_limit' => 2];
        $service = $registry->save($settings + ['members' => $flow === 'add' ? [] : [$member]], $this->admin->id);
        $input = ['service_id' => $service['id'], 'service_revision' => 1, 'member_id' => $service['members'][0]['id'] ?? 0,
            'machine_id' => $machine->id, 'release_id' => $release->id, 'admin_id' => $this->admin->id];
        $control = app(MachineFailoverOperatorControl::class);
        if ($flow !== 'add') {
            $wrongScope = array_replace($input, ['machine_id' => $this->machines[0]->id]);
            try { $control->execute($wrongScope, 'source-review', []); self::fail('The selected source must match the service member.'); }
            catch (CloudException $error) { self::assertSame($flow === 'enable' ? 'enabled_member_required' : 'operator_scope_changed', $error->getMessage()); }
        }
        try { $control->execute($input, 'issue', []); self::fail('Admission scope cannot issue a writer grant.'); }
        catch (CloudException $error) { self::assertSame('invalid_operator_control_request', $error->getMessage()); }
        if ($private) {
            try { $control->execute($input, 'source-review', []); self::fail('Private artifact must require an explicit pin.'); }
            catch (CloudException $error) { self::assertSame('source_release_unverified', $error->getMessage()); }
            $input['source_binary_sha256'] = $binary;
        }
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        $fails = $flow === 'retry'; $drift = $flow === 'drift';
        Http::fake(['https://api.linode.com/v4/linode/instances/8181*' => function () use (&$fails, &$drift, $resource, $ip, $service) {
            if ($drift) DB::table('v2_machine_failover_service')->where('id', $service['id'])->increment('revision');
            return $fails ? Http::response([], 503) : Http::response(['id' => 8181, 'label' => $resource->label,
                'status' => 'running', 'created' => $resource->provider_created_at, 'region' => $resource->region,
                'type' => $resource->size, 'ipv4' => [$ip]]);
        }]);
        $sourceRequest = ['service_id' => $service['id'], 'expected_revision' => 1, 'member_id' => $input['member_id']];
        if ($flow === 'cli') {
            $checked = $control->execute($input, 'source-review', []);
            self::assertFalse(MachineOwnedInstance::query()->where('policy_id', $policy->id)->exists());
            $result = $control->execute($input, 'source-admit', ['scope_sha256' => $checked['scope_sha256']]);
            self::assertTrue($result['admitted']);
            self::assertFalse($result['dispatched']);
            self::assertSame($machineId, $result['machine_id']);
            $revision = $result['service_revision'];
        } else {
            if (in_array($flow, ['retry', 'drift'], true)) {
                (require base_path('database/migrations/2026_11_09_180000_create_machine_failover_dns_sets.php'))->up();
                $set = DB::table('v2_machine_failover_dns_set')->insertGetId(['service_id' => $service['id'],
                    'credential_id' => 1, 'credential_revision' => 1, 'provider' => 'aliyun', 'zone' => 'example.test',
                    'zone_name' => 'example.test', 'hostname' => 'usdo1.example.test', 'scope' => str_repeat('a', 64),
                    'ttl' => 600, 'updated_by' => $this->admin->id, 'created_at' => $this->clock, 'updated_at' => $this->clock]);
                DB::table('v2_machine_failover_dns_slot')->insert(['set_id' => $set, 'member_id' => $input['member_id'],
                    'type' => 'A', 'line' => 'default', 'marker' => 'test-existing-a', 'created_at' => $this->clock, 'updated_at' => $this->clock]);
                $dns = DB::table('v2_machine_failover_dns_set')->get()->toArray();
                $slots = DB::table('v2_machine_failover_dns_slot')->get()->toArray();
                $failed = $registry->retrySourceMonitoring($sourceRequest, $this->admin->id);
                self::assertSame($drift ? 2 : 1, $failed['revision']);
                self::assertSame('pending', $failed['members'][0]['source_monitoring']);
                self::assertSame($drift ? 'config_changed' : 'source_cloud_read_failed', $failed['members'][0]['source_monitoring_error']);
                self::assertFalse(MachineOwnedInstance::query()->where('policy_id', $policy->id)->exists());
                $fails = $drift = false;
                $sourceRequest['expected_revision'] = $failed['revision'];
                $saved = $registry->retrySourceMonitoring($sourceRequest, $this->admin->id);
                self::assertEquals($dns, DB::table('v2_machine_failover_dns_set')->get()->toArray());
                self::assertEquals($slots, DB::table('v2_machine_failover_dns_slot')->get()->toArray());
            } elseif ($flow === 'enable') {
                $saved = $registry->save($settings + ['id' => $service['id'], 'expected_revision' => 1,
                    'members' => [array_replace($member, ['enabled' => true])]], $this->admin->id, true);
            } else {
                $draft = $policy->only(['name', 'machine_id', 'account_id', 'region', 'size', 'image', 'failure_threshold',
                    'stale_after_seconds', 'cooldown_seconds', 'daily_limit', 'dns_credential_id', 'dns_hostname', 'isolation_confirmed']);
                if ($flow === 'edit-stale') {
                    $policy->update(['revision' => 2]);
                    $before = $registry->retrySourceMonitoring($sourceRequest, $this->admin->id);
                    self::assertSame('member_policy_changed', $before['members'][0]['source_monitoring_error']);
                    self::assertFalse(MachineOwnedInstance::query()->where('policy_id', $policy->id)->exists());
                    Http::assertNothingSent();
                }
                if ($flow === 'edit-future') {
                    DB::table('v2_machine_failover_member')->where('id', $input['member_id'])->update(['policy_revision' => 3]);
                    $draft += ['id' => $policy->id, 'expected_revision' => 1];
                    try {
                        $registry->addSourceMember(['service_id' => $service['id'], 'expected_revision' => 1, 'policy' => $draft], $this->admin->id, true);
                        self::fail('A newer member revision must not be overwritten.');
                    } catch (CloudException $error) {
                        self::assertSame('member_policy_changed', $error->getMessage());
                    }
                    self::assertSame(1, $policy->fresh()->revision);
                    self::assertSame(3, (int) DB::table('v2_machine_failover_member')->where('id', $input['member_id'])->value('policy_revision'));
                    self::assertFalse(MachineOwnedInstance::query()->where('policy_id', $policy->id)->exists());
                    self::assertFalse(MachineProvisionTask::query()->where('machine_id', $machineId)->exists());
                    Bus::assertNothingDispatched();
                    return;
                }
                if (in_array($flow, ['edit', 'edit-stale'], true)) $draft += ['id' => $policy->id, 'expected_revision' => $policy->revision];
                $saved = $registry->addSourceMember(['service_id' => $service['id'], 'expected_revision' => 1, 'policy' => $draft], $this->admin->id, true);
                $policy = $policy->newQuery()->where('machine_id', $machineId)->sole();
            }
            $revision = $saved['revision'];
            self::assertSame($flow === 'retry' ? 2 : 3, $revision);
            self::assertCount(1, $saved['members']);
            $row = $saved['members'][0];
            self::assertSame('registered', $row['source_monitoring']);
            self::assertTrue($row['policy_current']);
            self::assertSame($policy->fresh()->revision, $row['policy_revision']);
            self::assertSame($machineId, $row['machine_id']);
            if ($flow !== 'add') self::assertSame($input['member_id'], $row['id']);
            else $input['member_id'] = $row['id'];
            self::assertSame($saved, $registry->retrySourceMonitoring(array_replace($sourceRequest,
                ['expected_revision' => $revision, 'member_id' => $row['id']]), $this->admin->id));
        }
        $trust = HandoverEvidenceFixture::publicKeys();
        $stop = $trust[MachineFailoverHandoverEvidence::STOP];
        $closure = $trust[MachineFailoverHandoverEvidence::CLOSE];
        $handoverPolicy = array_replace($input, ['service_revision' => $revision,
            'stop_issuer' => array_key_first($stop), 'stop_public_key' => reset($stop),
            'closure_issuer' => array_key_first($closure), 'closure_public_key' => reset($closure), 'old_writer' => 'manual']);
        $scope = $control->execute($handoverPolicy, 'scope',
            ['expires_at' => $this->clock + 300, 'evidence_sha256' => str_repeat('e', 64)])['scope'];
        self::assertSame($service['id'], $scope['service_id']);
        self::assertSame($revision, $scope['service_revision']);
        self::assertSame(0, MachineFailoverHandoverGrant::query()->count());
        self::assertSame(0, MachineFailoverExecution::query()->where('service_id', $service['id'])->count());
        self::assertSame(0, DB::table('v2_machine_dns_log')->count());
        $instance = MachineOwnedInstance::query()->where('policy_id', $policy->id)->sole();
        $task = MachineProvisionTask::query()->findOrFail($instance->task_id);
        self::assertSame($private ? 0 : $release->id, $instance->release_id);
        self::assertNull($task->dispatched_at);
        self::assertSame($ip, app(MachineNativeDnsAdmission::class)->sourcePin($policy->fresh(), $instance)['addresses']['A']);
        $observer = app(MachineFailoverObserver::class);
        self::assertSame(['policies_checked' => 1, 'errors' => 0, 'executed' => false], $observer->collectOperator());
        self::assertSame('healthy', $observer->summary($policy->fresh(), $this->clock)['probe']['state']);
        self::assertSame(1, MachineFailoverObservation::query()->count());
        $this->tick(); $sample(false); $observer->collectOperator();
        self::assertFalse($observer->summary($policy->fresh(), $this->clock)['threshold_reached']);
        $this->tick(); $sample(false); $observer->collectOperator();
        self::assertTrue($observer->summary($policy->fresh(), $this->clock)['threshold_reached']);
        $this->tick(); $sample(false, ['observation_session' => str_repeat('e', 32)]); $observer->collectOperator();
        self::assertFalse($observer->summary($policy->fresh(), $this->clock)['threshold_reached']);
        $this->tick(); $sample(false, ['binary_sha256' => str_repeat('f', 64)]); $observer->collectOperator();
        self::assertSame('source_unverified', $observer->summary($policy->fresh(), $this->clock)['reason']);
        self::assertFalse(config('machine_failover.observe_enabled'));
        self::assertFalse(config('machine_failover.operator_enabled'));
        Http::assertSentCount($flow === 'enable' ? 1 : 2);
        foreach (Http::recorded() as [$request]) self::assertSame('GET', $request->method());
        Bus::assertNothingDispatched();
    }
}
