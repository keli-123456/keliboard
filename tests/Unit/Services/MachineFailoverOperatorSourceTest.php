<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\MachineCloudResource;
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
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\HandoverEvidenceFixture;

final class MachineFailoverOperatorSourceTest extends MachineFailoverShadowTest
{
    public static function sourceKinds(): array
    {
        return ['17 distributed' => [17, false], '17 private' => [17, true],
            '41 distributed' => [41, false], '41 private' => [41, true]];
    }

    #[DataProvider('sourceKinds')]
    public function test_operator_adopts_and_observes_only_a_verified_existing_source_without_enabling_writes(int $machineId, bool $private): void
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
            'dns_credential_revision' => null, 'dns_hostname' => '', 'dns_scope' => null, 'isolation_confirmed' => false])->save();
        $service = app(MachineFailoverServiceRegistry::class)->save(['name' => 'Generic standby fixture', 'max_parallel' => 1,
            'attempt_limit' => 2, 'members' => [['policy_id' => $policy->id, 'policy_revision' => 1, 'name' => 'Source',
                'priority' => 1, 'enabled' => true]]], $this->admin->id);
        $input = ['service_id' => $service['id'], 'service_revision' => 1, 'member_id' => $service['members'][0]['id'],
            'machine_id' => $machine->id, 'release_id' => $release->id, 'admin_id' => $this->admin->id];
        $control = app(MachineFailoverOperatorControl::class);
        $wrongScope = array_replace($input, ['machine_id' => $this->machines[0]->id]);
        try { $control->execute($wrongScope, 'source-review', []); self::fail('The selected source must match the service member.'); }
        catch (CloudException $error) { self::assertSame('operator_scope_changed', $error->getMessage()); }
        try { $control->execute($input, 'issue', []); self::fail('Admission scope cannot issue a writer grant.'); }
        catch (CloudException $error) { self::assertSame('invalid_operator_control_request', $error->getMessage()); }
        if ($private) {
            try { $control->execute($input, 'source-review', []); self::fail('Private artifact must require an explicit pin.'); }
            catch (CloudException $error) { self::assertSame('source_release_unverified', $error->getMessage()); }
            $input['source_binary_sha256'] = $binary;
        }
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['https://api.linode.com/v4/linode/instances/8181*' => Http::response(['id' => 8181, 'label' => $resource->label,
            'status' => 'running', 'created' => $resource->provider_created_at, 'region' => $resource->region, 'type' => $resource->size,
            'ipv4' => [$ip]])]);
        $checked = $control->execute($input, 'source-review', []);
        self::assertFalse(MachineOwnedInstance::query()->where('policy_id', $policy->id)->exists());
        $result = $control->execute($input, 'source-admit', ['scope_sha256' => $checked['scope_sha256']]);
        self::assertTrue($result['admitted']);
        self::assertFalse($result['dispatched']);
        self::assertSame($machineId, $result['machine_id']);
        self::assertSame(2, $result['service_revision']);
        $trust = HandoverEvidenceFixture::publicKeys();
        $stop = $trust[MachineFailoverHandoverEvidence::STOP];
        $closure = $trust[MachineFailoverHandoverEvidence::CLOSE];
        $handoverPolicy = array_replace($input, ['service_revision' => $result['service_revision'],
            'stop_issuer' => array_key_first($stop), 'stop_public_key' => reset($stop),
            'closure_issuer' => array_key_first($closure), 'closure_public_key' => reset($closure), 'old_writer' => 'manual']);
        $scope = $control->execute($handoverPolicy, 'scope',
            ['expires_at' => $this->clock + 300, 'evidence_sha256' => str_repeat('e', 64)])['scope'];
        self::assertSame($service['id'], $scope['service_id']);
        self::assertSame($result['service_revision'], $scope['service_revision']);
        self::assertSame(0, MachineFailoverHandoverGrant::query()->count()); // Preparing scope does not grant write access.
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
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) self::assertSame('GET', $request->method());
        Bus::assertNothingDispatched();
    }
}
