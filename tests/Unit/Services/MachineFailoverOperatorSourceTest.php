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
use App\Services\Node\NodeInstanceRegistry;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineAcceptanceEvidence;
use App\Services\ServerMachine\Cloud\MachineCloudHealth;
use App\Services\ServerMachine\Cloud\MachineFailoverAcceptedReports;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit;
use App\Services\ServerMachine\Cloud\MachineFailoverReportConflict;
use App\Services\ServerMachine\Cloud\MachineTemplateRebind;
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
            '41 new member' => [41, false, 'add'],
            'legacy standalone template' => [41, false, 'legacy'],
            'legacy standalone template missing pinned machine' => [41, true, 'legacy'],
            'two independent installations on the same panel machine' => [41, false, 'add', true],
            'rebind after stop with a reporting sibling' => [17, false, 'rebind', true],
            'managed child rebind' => [17, false, 'managed-child', true],
            'managed anchor rebind' => [17, false, 'managed-anchor', true],
            'template_rebind_anchor' => [17, false, 'managed-template-anchor', true],
            'template_rebind_child' => [17, false, 'managed-template-child', true],
            'template_rebind_upgrade_before_dns' => [17, false, 'managed-template-upgrade-child', true],
            'template_rebind_pair' => [17, false, 'managed-template-pair-anchor', true],
            'pending template admits only its own installation' => [17, false, 'add', true, true]];
    }

    #[DataProvider('sourceKinds')]
    public function test_operator_adopts_and_observes_only_a_verified_existing_source_without_enabling_writes(int $machineId, bool $private, string $flow = 'cli', bool $shared = false, bool $pending = false): void
    {
        $legacy = $flow === 'legacy';
        if ($legacy) $flow = $private ? 'cli' : 'add';
        $managed = str_starts_with($flow,'managed-') ? $flow : null;
        $rebind = $flow === 'rebind' || $managed;
        if ($rebind) $flow = 'add';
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
        $sample = function (bool $reachable, array $change = [], ?MachineCloudResource $source = null) use ($machine, $resource, $runtime) {
            $source ??= $resource;
            $ip = $source->public_ips[0];
            $config = app(MachineEntryProbe::class)->configuration();
            $probe = ['schema' => 1, 'revision' => $config['revision'], 'state' => 'ready', 'checked_at' => $this->clock,
                'targets' => array_map(fn ($t, $i) => ['id' => $t['id'], 'status' => $reachable && $i === 0 ? 'reachable' : 'unreachable',
                    'source_ip' => $ip], $config['targets'], array_keys($config['targets']))];
            $reporter = $machine->id === $source->machine_id ? $machine : ServerMachine::query()->findOrFail($source->machine_id);
            app(MachineAddressInventory::class)->record($reporter, $source->installation_id, ['public_ipv4' => $ip]
                + (isset($source->public_ips[1]) ? ['public_ipv6'=>$source->public_ips[1]] : []),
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
        if ($legacy) {
            $this->exerciseLegacySwitch($service['id'],$instance,$task,$resource);
            return;
        }
        if ($shared) {
            $migration = require base_path('database/migrations/2026_12_03_230000_scope_failover_members_to_independent_policies.php');
            $migration->up();
            $add = ['service_id' => $service['id'], 'expected_revision' => $revision,
                'policy' => array_replace($draft, ['name' => 'B'])];
            try {
                $registry->addSourceMember($add, $this->admin->id, true);
                self::fail('B must not adopt A when there is no independent instance.');
            } catch (CloudException $error) { self::assertSame('source_no_unclaimed_instance', $error->getMessage()); }
            if ($pending) {
                (require base_path('database/migrations/2026_12_03_230001_add_failover_pending_member_templates.php'))->up();
                if (!\Illuminate\Support\Facades\Schema::hasTable('v2_machine_cloud_group'))
                    (require base_path('database/migrations/2026_11_06_020000_create_machine_cloud_groups.php'))->up();
                if (!\Illuminate\Support\Facades\Schema::hasColumn('v2_machine_failover_policy', 'credential_group_id'))
                    (require base_path('database/migrations/2026_11_07_120000_add_provider_groups_to_machine_failover.php'))->up();
                $pool = app(\App\Services\ServerMachine\Cloud\MachineCloudGroupService::class)->save(['name' => 'Fixture group']);
                $this->account->update(['group_id' => $pool->id]);
                $catalog = $this->createStub(\App\Services\ServerMachine\Cloud\MachineCloudCatalog::class);
                $catalog->method('validate')->willReturn(['checked_at' => $this->clock]);
                app()->instance(\App\Services\ServerMachine\Cloud\MachineCloudCatalog::class, $catalog);
                unset($add['policy']['account_id']);
                $add['policy'] += ['provider' => 'linode', 'credential_group_id' => $pool->id, 'catalog_fingerprint' => str_repeat('f', 64)];
                $template = $registry->addSourceMember($add + ['mode' => 'template'], $this->admin->id, true);
                self::assertSame($revision, $template['revision']);
                self::assertCount(1, $registry->snapshot($service['id'], $revision)['members']);
                $add += ['pending_id' => $template['pending_members'][0]['id'], 'pending_revision' => 1];
                $add['policy']['existing_source_proof'] = $proof;
                try { $registry->addSourceMember($add, $this->admin->id, true); self::fail('Cannot promote using A.'); }
                catch (CloudException $error) { self::assertSame('source_no_unclaimed_instance', $error->getMessage()); }
            }
            $second = $resource->replicate()->fill(['external_id' => '8282', 'installation_id' => str_repeat('e', 32),
                'public_ips' => ['9.9.9.9'], 'label' => 'fixture-second']);
            $second->save();
            $sample(true, [], $second);
            Http::fake(['https://api.linode.com/v4/linode/instances/8282*' => Http::response(['id' => 8282, 'label' => $second->label,
                'status' => 'running', 'created' => $second->provider_created_at, 'region' => $second->region,
                'type' => $second->size, 'ipv4' => $second->public_ips])]);
            if ($pending) {
                $add['policy']['existing_source_proof'] = app(MachineFailoverExistingSource::class)->inspect($machineId, service: $service['id'])['proof'];
                $wrong = $add; $wrong['policy']['name'] = 'another template';
                try { $registry->addSourceMember($wrong, $this->admin->id, true); self::fail('Promotion must match the saved template.'); }
                catch (CloudException $error) { self::assertSame('config_changed', $error->getMessage()); }
                $both = $registry->addSourceMember($add, $this->admin->id, true);
                self::assertNull($both['pending_members']); self::assertCount(2, $both['members']);
                self::assertSame(['registered', 'registered'], array_column($both['members'], 'source_monitoring'), $both['members'][1]['source_monitoring_error'] ?? '');
                self::assertSame($second->installation_id, MachineOwnedInstance::query()->where('active_policy_id', $both['members'][1]['policy_id'])->sole()->installation_id);
                self::assertSame($resource->installation_id, $instance->fresh()->installation_id);
                Bus::assertNothingDispatched();
                return;
            }
            $other = $registry->save(['name' => 'Separate service'], $this->admin->id);
            try {
                $registry->addSourceMember(array_replace($add, ['service_id' => $other['id'], 'expected_revision' => $other['revision']]), $this->admin->id, true);
                self::fail('A different service cannot share this panel machine.');
            } catch (CloudException $error) { self::assertSame('machine_in_use', $error->getMessage()); }
            $both = $registry->addSourceMember($add, $this->admin->id, true);
            self::assertSame(['registered', 'registered'], array_column($both['members'], 'source_monitoring'), $both['members'][1]['source_monitoring_error'] ?? '');
            self::assertSame([$machineId, $machineId], array_column($both['members'], 'machine_id'));
            $b = $policy->newQuery()->findOrFail($both['members'][1]['policy_id']);
            self::assertNotSame($policy->id, $b->id);
            self::assertNotSame($policy->fresh()->slot, $b->slot);
            self::assertSame($second->installation_id, MachineOwnedInstance::query()->where('active_policy_id', $b->id)->sole()->installation_id);
            for ($i = 0; $i < 2; $i++) {
                $this->tick(); $sample(false); $sample(true, [], $second); $observer->collectOperator();
            }
            self::assertTrue($observer->summary($policy->fresh(), $this->clock)['threshold_reached']);
            self::assertSame('healthy', $observer->summary($b, $this->clock)['probe']['state']);
            self::assertFalse($observer->summary($b, $this->clock)['threshold_reached']);
            (require base_path('database/migrations/2026_11_18_010000_add_machine_failover_handover_receipts.php'))->up();
            $edit = $b->only(array_keys($draft)) + ['id' => $b->id, 'expected_revision' => $b->revision,
                'member_template' => ['service_id' => $service['id'], 'revision' => $both['revision'], 'member_id' => $both['members'][1]['id']]];
            $edit['size'] = 'g6-standard-2';
            $policies = app(\App\Services\ServerMachine\Cloud\MachineFailoverPolicyService::class);
            $wrong = $edit; $wrong['member_template']['member_id'] = $both['members'][0]['id'];
            try { $policies->save($wrong, $this->admin->id); self::fail('A sibling cannot authorize this edit.'); }
            catch (CloudException $error) { self::assertSame('config_changed', $error->getMessage()); }
            $bSource = MachineOwnedInstance::query()->where('active_policy_id', $b->id)->sole();
            $bTask = MachineProvisionTask::query()->findOrFail($bSource->task_id);
            $bTask->update(['status' => 'waiting_initialization']);
            try { $policies->save($edit, $this->admin->id); self::fail('An in-flight task must retain its selected size.'); }
            catch (CloudException $error) { self::assertSame('run_active', $error->getMessage()); }
            $bTask->update(['status' => 'accepted']);
            $auto = 'v2_machine_failover_service_auto';
            if (!\Illuminate\Support\Facades\Schema::hasTable($auto))
                (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
            DB::table($auto)->insert(['service_id' => $service['id'], 'enabled' => true, 'generation' => 1,
                'service_revision' => $both['revision'], 'admin_id' => $this->admin->id, 'changed_at' => $this->clock]);
            try { $policies->save($edit, $this->admin->id); self::fail('Editing must never turn off automation implicitly.'); }
            catch (CloudException $error) { self::assertSame('disable_auto_for_template', $error->getMessage()); }
            self::assertTrue((bool) DB::table($auto)->where('service_id', $service['id'])->value('enabled'));
            self::assertSame($b->revision, $b->fresh()->revision);
            DB::table($auto)->where('service_id', $service['id'])->update(['enabled' => false]);
            $new = $policies->save($edit, $this->admin->id);
            self::assertSame('g6-standard-2', $new['size']);
            self::assertSame('g6-standard-4', $second->fresh()->size);
            self::assertSame('g6-standard-4', $policy->fresh()->size);
            self::assertSame($new['revision'], MachineOwnedInstance::query()->where('active_policy_id', $b->id)->sole()->policy_revision);
            $snap = $registry->snapshot($service['id'], $both['revision'] + 1);
            self::assertSame(['g6-standard-4', 'g6-standard-2'], array_column(array_column($snap['members'], 'policy'), 'size'));
            try { $policies->save($edit, $this->admin->id); self::fail('Old template revisions cannot be replayed.'); }
            catch (CloudException $error) { self::assertSame('config_changed', $error->getMessage()); }
            if ($rebind) {
                $target = ServerMachine::query()->create(['name' => 'Verified target', 'token' => 'target-token', 'is_active' => true]);
                $fresh = $resource->replicate()->fill(['external_id' => '8383', 'machine_id' => $target->id,
                    'machine_authority' => hash('sha256', $target->token), 'installation_id' => str_repeat('f', 32),
                    'public_ips' => ['8.26.56.28'], 'label' => 'fixture-rebind']);
                if ($managed) $fresh->public_ips = ['8.26.56.28','2606:4700::1112'];
                $fresh->save();
                $sample(true, [], $fresh);
                Http::fake(['https://api.linode.com/v4/linode/instances/8383*' => Http::response(['id' => 8383,
                    'label' => $fresh->label, 'created' => $fresh->provider_created_at, 'status' => 'running',
                    'region' => $fresh->region, 'type' => $fresh->size, 'ipv4' => $fresh->public_ips])]);
                $checked = app(MachineFailoverExistingSource::class)->inspect($target->id, service: $service['id']);
                $change = ['mode' => 'rebind', 'service_id' => $service['id'], 'expected_revision' => $both['revision'] + 1,
                    'generation' => 1, 'member_id' => $both['members'][1]['id'], 'policy_id' => $b->id, 'policy_revision' => $new['revision'],
                    'machine_id' => $target->id, 'existing_source_proof' => $checked['proof']];
                $reject = function (string $why, array $override = []) use ($registry, $change) {
                    try { $registry->addSourceMember($override + $change, $this->admin->id, true); self::fail('Unsafe rebind'); }
                    catch (CloudException $error) { self::assertSame($why, $error->getMessage()); }
                };
                $state = DB::table($auto)->where('service_id', $service['id']);
                $state->update(['enabled' => true]);
                $reject('rebind_auto_enabled');
                $state->update(['enabled' => false]);
                $reject('config_changed', ['generation' => 0]);
                $reject('member_policy_changed', ['member_id' => $both['members'][0]['id']]);
                (require base_path('database/migrations/2026_12_10_120000_add_failover_member_credential_wait.php'))->up();
                $link = DB::table('v2_machine_failover_member')->where('id', $change['member_id']);
                $link->update(['credential_wait_task_id' => $bTask->id]);
                $reject('task_active');
                $action = ['machine_id'=>$machineId,'confirmed'=>true]+array_diff_key($change,array_flip(['mode','existing_source_proof']));
                $end = ['mode'=>'end_wait','wait_id'=>$bTask->id]+$action;
                try { $registry->addSourceMember($end,$this->admin->id,true); self::fail('Cannot cancel an accepted task'); }
                catch (CloudException $e) { self::assertSame('original_intent_only',$e->getMessage()); }
                $refused = $bTask->replicate()->fill(['id'=>(string)\Illuminate\Support\Str::uuid(),'request_key'=>hash('sha256','park'),
                    'installation_id'=>str_repeat('7',32),'marker'=>'failed-check','status'=>'failed','reason'=>'provider_rejected',
                    'external_id'=>null,'provider_created_at'=>null,'public_ips'=>null,'payload'=>['pending_source'=>[
                        'service'=>$service['id'],'member'=>$change['member_id'],'policy'=>$b->id,'source'=>$bSource->id,
                        'operation'=>\App\Services\ServerMachine\Cloud\MachineFailoverChildReplacement::MODE]],
                    'evidence'=>['credential_failure_operation'=>'preflight','credential_failure'=>['provider'=>'linode',
                        'http_status'=>422,'kind'=>'request_rejected','outcome'=>'rejected']]]);
                $refused->save();
                $link->update(['credential_wait_task_id'=>$refused->id]);
                $end['wait_id'] = $refused->id;
                $state->update(['enabled'=>true]);
                try { $registry->addSourceMember($end,$this->admin->id,true); self::fail('Automation must be off'); }
                catch (CloudException $e) { self::assertSame('rebind_auto_enabled',$e->getMessage()); }
                $state->update(['enabled'=>false]);
                $refused->update(['dispatched_at'=>time()]);
                try { $registry->addSourceMember($end,$this->admin->id,true); self::fail('Ambiguous dispatch must remain parked'); }
                catch (CloudException $e) { self::assertSame('original_intent_only',$e->getMessage()); }
                self::assertSame($refused->id,$link->value('credential_wait_task_id'));
                $refused->update(['dispatched_at'=>null]);
                $registry->addSourceMember($end,$this->admin->id,true);
                self::assertNull($link->value('credential_wait_task_id'));
                self::assertSame($this->admin->id,$refused->fresh()->evidence['wait_ended']['admin_id']);
                self::assertSame('failed',$refused->fresh()->status);
                $link->update(['credential_wait_task_id' => null]);
                (require base_path('database/migrations/2026_12_07_000001_create_failover_operator_requests.php'))->up();
                $tickets = DB::table('v2_failover_operator_request');
                $tickets->insert(['request_key' => str_repeat('c', 64), 'admin_id' => $this->admin->id,
                    'service_id' => $service['id'], 'active_service_id' => $service['id'], 'confirmation_hash' => str_repeat('d', 64),
                    'status' => 'queued', 'created_at' => time(), 'expires_at' => time() + 60]);
                $reject('task_active');
                $tickets->update(['status' => 'checking', 'started_at' => time(), 'expires_at' => time() - 1]);
                $reject('task_active');
                $tickets->update(['started_at' => time() - 3600]);
                $native = '90000000-0000-4000-8000-000000000001';
                DB::table('v2_machine_failover_execution')->insert(['id' => $native, 'service_id' => $service['id'],
                    'service_revision' => $change['expected_revision'], 'admin_id' => $this->admin->id,
                    'request_key' => 'rebind-fixture', 'context_hash' => 'fixture', 'intent_hash' => 'fixture',
                    'payload' => '{}', 'status' => 'needs_review', 'deadline_at' => $this->clock,
                    'created_at' => $this->clock, 'updated_at' => $this->clock]);
                $reject('handover_execution_pending');
                DB::table('v2_machine_failover_execution')->where('id', $native)->update(['status' => 'stopped']);
                (require base_path('database/migrations/2026_11_09_180000_create_machine_failover_dns_sets.php'))->up();
                $set = DB::table('v2_machine_failover_dns_set')->insertGetId(['service_id' => $service['id'],
                    'credential_id' => 1, 'credential_revision' => 1, 'provider' => 'aliyun', 'zone' => 'example.test',
                    'zone_name' => 'example.test', 'hostname' => 'test.example.test', 'scope' => str_repeat('a', 64),
                    'ttl' => 600, 'updated_by' => $this->admin->id, 'created_at' => $this->clock, 'updated_at' => $this->clock]);
                DB::table('v2_machine_failover_dns_slot')->insert(['set_id' => $set, 'member_id' => $change['member_id'],
                    'type' => 'A', 'line' => 'default', 'marker' => 'fixture', 'created_at' => $this->clock, 'updated_at' => $this->clock]);
                $reject('rebind_dns_bound');
                $overview = $registry->overview();
                self::assertTrue($overview['member_rebind_available']);
                $display = collect($overview['services'])->firstWhere('id', $service['id']);
                self::assertSame('rebind_dns_bound', $display['members'][1]['rebind_blocker']);
                self::assertArrayNotHasKey('rebind_blocker', $display['members'][0]);
                DB::table('v2_machine_failover_dns_slot')->where('set_id', $set)->delete();
                DB::table('v2_machine_failover_dns_set')->where('id', $set)->delete();
                if ($managed) {
                    $this->exerciseManagedBinding($managed,$registry,$action,$change,$instance,$bSource->fresh(),$fresh);
                    return;
                }
                $bTask->update(['status' => 'waiting_initialization']);
                $reject('task_active');
                $bTask->update(['status' => 'accepted']);
                $reject('source_identity_changed', ['existing_source_proof' => str_repeat('0', 64)]);
                $release->update(['status' => 'inactive']);
                $reject('source_release_unverified');
                self::assertSame('active', $bSource->fresh()->status);
                self::assertSame($snap, $registry->snapshot($service['id'], $change['expected_revision']));
                $release->update(['status' => 'active']);
                $act = fn ($mode,$generation) => $registry->addSourceMember(['mode'=>$mode,'generation'=>$generation]+$action,$this->admin->id,true);
                $unbound = $act('unbind',1);
                self::assertSame('unbound',$unbound['members'][1]['binding_state']);
                self::assertNull($bSource->fresh()->active_policy_id);
                self::assertSame('active',$instance->fresh()->status);
                $reject('config_changed');
                $act('restore_binding',2);
                self::assertSame($b->id,$bSource->fresh()->active_policy_id);
                $act('unbind',3);
                $change['generation'] = 4;
                $result = $registry->addSourceMember($change, $this->admin->id, true);
                self::assertSame([$machineId, $target->id], array_column($result['members'], 'machine_id'));
                self::assertSame(['registered', 'registered'], array_column($result['members'], 'source_monitoring'));
                self::assertSame($change['member_id'], $result['members'][1]['id']);
                $rebound = $b->newQuery()->findOrFail($result['members'][1]['policy_id']);
                self::assertNotSame($b->id, $rebound->id);
                self::assertSame('g6-standard-2', $rebound->size);
                self::assertSame($b->failure_threshold, $rebound->failure_threshold);
                self::assertSame('detached', $bSource->fresh()->status);
                self::assertNull($bSource->fresh()->active_policy_id);
                self::assertFalse($b->newQuery()->selectable()->whereKey($b->id)->exists());
                self::assertFalse(app(\App\Services\ServerMachine\Cloud\MachineInstanceOwnership::class)->canUse($b->fresh()));
                self::assertNotContains($b->id, array_column($registry->overview()['policies'], 'id'));
                self::assertSame($new['revision'], $b->fresh()->revision);
                self::assertSame($machineId, $second->fresh()->machine_id);
                self::assertSame($fresh->installation_id, MachineOwnedInstance::query()->where('active_policy_id', $rebound->id)->sole()->installation_id);
                self::assertFalse(MachineFailoverObservation::query()->where('policy_id', $rebound->id)->exists());
                $reject('config_changed');
                $this->tick(); $sample(true); $sample(false, [], $second); $sample(true, [], $fresh);
                $observer->collectOperator();
                foreach ([$policy->fresh(), $rebound] as $current)
                    self::assertSame('healthy', $observer->summary($current, $this->clock)['probe']['state']);
                self::assertSame(0, DB::table('v2_machine_dns_log')->count());
                self::assertFalse(MachineProvisionTask::query()->where('machine_id', $target->id)->whereNotNull('dispatched_at')->exists());
                Bus::assertNothingDispatched();
                return;
            }
            // Same panel machine, distinct installations: only 123 upgrades. 1231 keeps reporting the previous build.
            $upgrade = $release->replicate();
            $upgrade->fill(['version'=>'v0.1.396','binary_sha256'=>str_repeat('f',64),'sha256'=>str_repeat('e',64)])->save();
            $changed = $upgrade->only(['version','binary_sha256']) + ['observation_session'=>str_repeat('9',32)];
            $this->tick();
            \App\Services\ServerMachine\Cloud\MachineFailoverAgentRelease::observeUpgrade(
                $machine, $resource->installation_id, ['public_ipv4'=>$ip], $changed);
            $sample(true, $changed);
            $sample(true, [], $second);
            $observer->collectOperator();
            foreach ([[$policy->fresh(), $resource], [$b->fresh(), $second]] as [$current, $expected]) {
                $summary = $observer->summary($current, $this->clock);
                self::assertSame('healthy', $summary['probe']['state'], $summary['probe']['reason']);
                self::assertSame($expected->installation_id, $summary['probe']['installation_id']);
                self::assertFalse($summary['threshold_reached']);
                $latest = MachineFailoverObservation::where('policy_id',$current->id)->latest('id')->firstOrFail();
                self::assertSame($expected->installation_id, $latest->installation_id);
                self::assertSame('healthy', $latest->state);
                self::assertSame(0, $latest->consecutive_failures);
            }
            self::assertSame($upgrade->id, $instance->fresh()->release_id);
            self::assertSame($release->id, MachineOwnedInstance::where('active_policy_id',$b->id)->sole()->release_id);
            MachineOwnedInstance::query()->where('active_policy_id', $b->id)->update(['active_policy_id' => null]);
            self::assertSame('source_unverified', $observer->summary($b, $this->clock)['probe']['reason']);
            try { $migration->down(); self::fail('Rollback must retain both members.'); }
            catch (\RuntimeException $error) { self::assertStringContainsString('multiple failover members', $error->getMessage()); }
            Bus::assertNothingDispatched();
            return;
        }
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

    private function exerciseLegacySwitch(int $sid,MachineOwnedInstance $prior,MachineProvisionTask $source,MachineCloudResource $resource): void
    {
        foreach (['2026_12_03_230000_scope_failover_members_to_independent_policies',
            '2026_12_03_230001_add_failover_pending_member_templates','2026_11_09_180000_create_machine_failover_dns_sets',
            '2026_12_03_000001_create_machine_failover_service_auto','2026_12_01_000000_create_machine_failover_managed_records',
            '2026_12_03_000004_create_global_cloud_instance_cleanup','2026_12_04_000001_add_failover_member_auto_enrollment',
            '2026_12_10_120000_add_failover_member_credential_wait','2026_12_04_180000_add_failover_member_ipv6'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        (new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class,'guardableColumns'))->setValue(null,[]);
        $admin=$this->admin->id;
        $registry=app(MachineFailoverServiceRegistry::class);
        $service=\App\Models\MachineFailoverService::findOrFail($sid);
        $service->update(['name'=>'linsg11']);
        $old=\App\Models\MachineFailoverPolicy::findOrFail($prior->policy_id);
        \Illuminate\Support\Facades\Schema::table('v2_server_machine',fn($t)=>$t->integer('last_seen_at')->nullable());
        $target=new ServerMachine(['name'=>'linsg1','token'=>'empty-test','is_active'=>true]);
        $target->id=22;
        $target->save();
        $reports=new class {
            public const SERVICE=2;
            public int $pin=41;
            public string $identity='';
            public function targetsMachine(int $id): bool { return $id===$this->pin; }
            public function installation(ServerMachine $m): string { return $this->identity; }
            public function eligible(ServerMachine $m): bool {
                return DB::table('v2_machine_failover_member')->where('service_id',self::SERVICE)->where('machine_id',$m->id)->exists();
            }
        };
        app()->instance(\App\Services\ServerMachine\MachineFailoverSourceReports::class,$reports);
        $pool=app(\App\Services\ServerMachine\Cloud\MachineCloudGroupService::class)->save(['name'=>'New pool']);
        $this->account->update(['group_id'=>$pool->id]);
        $catalog=$this->createStub(\App\Services\ServerMachine\Cloud\MachineCloudCatalog::class);
        $catalog->method('read')->willReturn(['fingerprint'=>str_repeat('f',64)]);
        $catalog->method('validate')->willReturnCallback(function ($values) {
            if ($values['catalog_fingerprint']!==str_repeat('f',64)) throw new CloudException('catalog_expired');
            return ['checked_at'=>time()];
        });
        app()->instance(\App\Services\ServerMachine\Cloud\MachineCloudCatalog::class,$catalog);
        $template=['credential_group_id'=>$pool->id,'provider'=>'linode','size'=>'g6-standard-6',
            'region'=>'jp-osa','image'=>'linode/debian12','catalog_fingerprint'=>str_repeat('f',64)];
        $member=$registry->present($service)['members'][0];
        self::assertTrue($member['switch_template_available']);
        self::assertTrue($member['legacy_template_required']);
        $input=['mode'=>'switch_template','service_id'=>$sid,'expected_revision'=>$service->revision,'generation'=>0,
            'policy_id'=>$old->id,'policy_revision'=>$old->revision,'member_id'=>$member['id'],'machine_id'=>22,'confirmed'=>true];
        $save=fn(array $patch=[])=>$registry->addSourceMember($patch+$input+['template'=>$template],$admin,true);
        $reject=function (string $why,array $patch=[]) use ($save,$prior) {
            try { $save($patch); self::fail('Unsafe switch'); }
            catch (CloudException $e) { self::assertSame($why,$e->getMessage()); }
            self::assertSame('active',$prior->fresh()->status);
        };
        $reports->pin=22;
        $reject('machine_in_use');
        $reports->pin=41;
        $reject('source_ownership_unverified');
        $reports->identity=$prior->installation_id;
        if (!$prior->release_id) {
            (require base_path('database/migrations/2026_11_04_000001_create_server_machine_bindings.php'))->up();
            DB::table('v2_server_machine')->where('id',41)->delete();
            config(['machine_failover_source.token_sha256'=>$old->machine_authority,
                'machine_failover_source.installation_id'=>$prior->installation_id]);
            $resource->refresh()->forceFill(['manual_hold'=>true,'dns_hold'=>false,'cleanup_state'=>'checking',
                'cleanup_meta'=>['missing_at'=>time()-7200,'missing_revision'=>$this->account->revision]])->save();
            $reject('source_ownership_unverified');
            $resource->forceFill(['cleanup_state'=>'missing'])->save();
            config(['machine_failover_source.installation_id'=>str_repeat('f',32)]);
            $reject('source_ownership_unverified');
            config(['machine_failover_source.installation_id'=>$prior->installation_id]);
        }
        try { $registry->addSourceMember($input,$admin,true); self::fail('Legacy source requires a fresh template'); }
        catch (CloudException $e) { self::assertSame('initial_source_scope_changed',$e->getMessage()); }
        $reject('config_changed',['generation'=>1]);
        $target->forceFill(['last_seen_at'=>time()])->save();
        $reject('target_not_empty');
        $target->forceFill(['last_seen_at'=>null])->save();
        foreach ([1,2] as $i) {
            $stale=$resource->replicate()->forceFill(['external_id'=>'858'.$i,'installation_id'=>str_repeat((string)$i,32),
                'machine_id'=>22,'machine_authority'=>hash('sha256',$target->token),'manual_hold'=>true,'dns_hold'=>false,
                'public_ips'=>['8.26.56.3'.$i],'cleanup_state'=>$i===1?'missing':'checking',
                'cleanup_meta'=>['missing_at'=>time()-3700,'missing_revision'=>$this->account->revision]]);
            $stale->save();
        }
        $reject('target_resource_unconfirmed');
        $stale->forceFill(['cleanup_state'=>'missing'])->save();
        $reject('catalog_expired',['template'=>['catalog_fingerprint'=>str_repeat('a',64)]+$template]);
        self::assertSame(2,MachineCloudResource::where('machine_id',22)->count());
        $tasks=MachineProvisionTask::count();
        $saved=$save();
        self::assertSame($member['id'],$saved['members'][0]['id']);
        self::assertSame('first_pending',$saved['members'][0]['binding_state']);
        self::assertSame(22,$saved['members'][0]['machine_id']);
        self::assertSame('detached',$prior->fresh()->status);
        self::assertSame(41,$resource->fresh()->machine_id);
        if ($prior->release_id) self::assertFalse($reports->eligible(ServerMachine::findOrFail(41)));
        else self::assertNull(ServerMachine::find(41));
        self::assertTrue($reports->targetsMachine(41));
        self::assertSame(2,MachineCloudResource::where('cleanup_state','archived')->count());
        self::assertSame($tasks,MachineProvisionTask::count());
        self::assertSame(0,DB::table('v2_machine_failover_service_auto')->where('service_id',$sid)->count());
        Bus::assertNothingDispatched();
        try { $save(); self::fail('Stale save'); }
        catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }

        config(['machine_failover.operator_enabled'=>true,'queue.connections.redis_failover_operator'=>['driver'=>'redis','retry_after'=>9999]]);
        \Illuminate\Support\Facades\Cache::put(\App\Services\ServerMachine\Cloud\MachineFailoverQueue::OPERATOR_HEARTBEAT,str_repeat('b',32),60);
        $auto=app(\App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto::class);
        $entry=$service->refresh()->pending_members[0];
        self::assertTrue($entry['rebind']['standalone_first']);
        ServerMachineRelease::where('version','v0.1.388')->sole()->update(['is_default'=>true]);
        $provision=$this->createMock(\App\Services\ServerMachine\Cloud\MachineProvisionService::class);
        $provision->expects(self::once())->method('queuePendingSource')->willReturnCallback(
            function ($plan,$pin) use ($pool,$entry,$template) {
                self::assertSame($entry['id'],$pin['id']);
                self::assertSame(22,$plan['machine_id']);
                self::assertSame($pool->id,$plan['credential_pool']['group_id']);
                foreach (['provider','size','image','region'] as $field) self::assertSame($template[$field],$plan[$field]);
                throw new CloudException('test_queue_reached');
            });
        app()->instance(\App\Services\ServerMachine\Cloud\MachineProvisionService::class,$provision);
        $scan=new \ReflectionMethod($auto,'scan');
        $disabled=(object)['service_id'=>$sid,'generation'=>0,'admin_id'=>$admin,'service_revision'=>$service->revision,
            'context_hash'=>$entry['rebind']['context'],'enabled'=>false,'binding_id'=>null];
        self::assertSame('config_changed',$scan->invoke($auto,$disabled));
        $bad=$entry;
        $bad['policy']['size']='g6-standard-8';
        $service->update(['pending_members'=>[$bad]]);
        try { $auto->configure($sid,$service->revision,0,true,$admin); self::fail('Tampered initial plan'); }
        catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
        $service->update(['pending_members'=>[$entry]]);
        $peer = null;
        if (!$prior->release_id) {
            $sg2 = ['mode'=>'template','service_id'=>$sid,'expected_revision'=>$service->revision,
                'policy'=>['machine_id'=>22,'name'=>'sg2','size'=>'g6-standard-4','region'=>'ap-south',
                    'isolation_confirmed'=>false,'failure_threshold'=>2,'daily_limit'=>1,'cooldown_seconds'=>300,
                    'stale_after_seconds'=>300]+$template];
            $add = fn (array $patch=[]) => $registry->addSourceMember($patch+$sg2,$admin,true);
            $set = \App\Models\MachineFailoverDnsSet::create(['service_id'=>$sid,'revision'=>1,'credential_id'=>99,'credential_revision'=>1,
                'provider'=>'aliyun','zone'=>'example.test','zone_name'=>'example.test','hostname'=>'sg.example.test',
                'ttl'=>1,'scope'=>str_repeat('a',64),'updated_by'=>$admin]);
            DB::table('v2_machine_failover_dns_slot')->insert(['set_id'=>$set->id,'member_id'=>$entry['rebind']['member'],
                'type'=>'A','line'=>'default','marker'=>'keli-set-'.str_repeat('a',48),'created_at'=>time(),'updated_at'=>time()]);
            $service->update(['pending_members'=>[$bad]]);
            try { $add(); self::fail('Changed reservation'); }
            catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
            $service->update(['pending_members'=>[$entry+['first_task_id'=>'busy']]]);
            try { $add(); self::fail('Cannot edit during first build'); }
            catch (CloudException $e) { self::assertSame('task_active',$e->getMessage()); }
            $service->update(['pending_members'=>[$entry]]);
            $view = $add();
            self::assertSame($service->revision,$view['revision']);
            self::assertTrue($view['members'][0]['first_template_editable']);
            self::assertCount(1,$view['pending_members']);
            $peer = $view['pending_members'][0];
            self::assertSame('sg2',$peer['policy']['name']);
            self::assertSame([$peer],$add()['pending_members']);
            $edit = ['pending_id'=>$peer['id'],'pending_revision'=>$peer['revision']];
            $updated = $add($edit + ['policy'=>['size'=>'g6-standard-2']+$sg2['policy']]);
            self::assertSame('g6-standard-2',$updated['pending_members'][0]['policy']['size']);
            try { $add($edit); self::fail('Stale peer edit'); }
            catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
            $discarded = $add(['mode'=>'discard','pending_revision'=>2]+$edit);
            self::assertEmpty($discarded['pending_members']);
            self::assertSame([$entry],$service->refresh()->pending_members);
            $add();
            try { $auto->configure($sid,$service->revision,0,true,$admin); self::fail('New DNS scope cannot inherit old approval'); }
            catch (CloudException $e) { self::assertContains($e->getMessage(),['config_changed','handover_not_authorized','binding_incomplete']); }
            self::assertSame($entry,$service->refresh()->pending_members[0]);
            $peer = $add()['pending_members'][0];
            self::assertSame([$entry,$peer],$service->refresh()->pending_members);
            self::assertSame($tasks,MachineProvisionTask::count());
            self::assertSame(0,DB::table('v2_machine_failover_service_auto')->where('service_id',$sid)->count());
            // Saving the first DNS set advances the service revision, not the machine template.
            DB::table('v2_machine_dns_credential')->insert(['id'=>99,'name'=>'synthetic','provider'=>'aliyun','credentials'=>'unused',
                'revision'=>1,'created_at'=>time(),'updated_at'=>time()]);
            $service->increment('revision');
            $switch = fn () => DB::table('v2_machine_failover_service_auto')->where('service_id',$sid);
            $switch()->insert(['service_id'=>$sid,'enabled'=>false,'generation'=>0,'admin_id'=>$admin,
                'service_revision'=>$service->revision,'changed_at'=>time()]);
            $disabledState = (array) $switch()->sole();
            $enable = fn (?string $token=null) => $auto->configure($sid,$service->revision,0,true,$admin,$token);
            $review = $enable()['first_review'];
            self::assertSame('inventory',$review['dns_mode']);
            self::assertSame(['sg.example.test',1,22],[$review['hostname'],$review['ttl'],$review['machine_id']]);
            self::assertSame([$entry['policy']['name'],'sg2'],array_column($review['templates'],'name'));
            self::assertSame([$entry,$peer],$service->refresh()->pending_members);
            self::assertSame($disabledState,(array)$switch()->sole());
            $rejectChange = function (string $reason, string $token) use ($enable) {
                try { $enable($token); self::fail('Changed first-build review accepted'); }
                catch (CloudException $e) { self::assertSame($reason,$e->getMessage()); }
            };
            $token = $review['confirmation'];
            // A second save of this DNS set should refresh the preview, not inherit
            // the old token or require another machine rebind.
            $set->update(['ttl'=>60,'revision'=>2]);
            $service->increment('revision');
            $second = $enable()['first_review'];
            self::assertSame(60,$second['ttl']);
            $rejectChange('first_review_expired',$token);
            $service->increment('revision');
            $rejectChange('config_changed',$second['confirmation']);
            $service->decrement('revision',2);
            $set->update(['ttl'=>1,'revision'=>1]);
            $rejectChange('first_review_expired',$second['confirmation']);
            $rejectChange('first_review_expired','1000000000.'.str_repeat('a',64));
            $credentials = DB::table('v2_machine_dns_credential')->where('id',99);
            $credentials->update(['revision'=>2]);
            $rejectChange('dns_credential_changed',$token);
            $credentials->update(['revision'=>1]);
            $switch()->update(['scan_ticket'=>str_repeat('b',32)]);
            $rejectChange('task_active',$token);
            $switch()->update(['scan_ticket'=>null]);
            $changed = $peer;
            $changed['policy']['size'] = 'g6-standard-2';
            $service->update(['pending_members'=>[$entry,$changed]]);
            $rejectChange('first_review_expired',$token);
            $service->update(['pending_members'=>[$entry,$peer]]);
            $set->update(['ttl'=>60]);
            $rejectChange('first_review_expired',$token);
            $set->update(['ttl'=>1]);
            $service->update(['attempt_limit'=>$service->attempt_limit+1]);
            $rejectChange('config_changed',$token);
            $service->update(['attempt_limit'=>$service->attempt_limit-1]);
            self::assertSame($disabledState,(array)$switch()->sole());
            self::assertSame([$entry,$peer],$service->refresh()->pending_members);
            // Editing a staged machine after a DNS save is still a draft, not
            // permission for the old preview or for a DNS publication.
            $save(['mode'=>'edit_rebind_template','policy_id'=>$entry['rebind']['policy'],
                'policy_revision'=>$entry['revision'],'expected_revision'=>$service->revision]);
            $service->refresh();
            $rejectChange('first_review_expired',$token);
            $fresh = $enable()['first_review'];
            $set->update(['ttl'=>60,'revision'=>2]);
            $service->increment('revision');
            $rejectChange('first_review_expired',$fresh['confirmation']);
            $preview = $enable()['first_review'];
            self::assertSame(60,$preview['ttl']);
            self::assertSame($disabledState,(array)$switch()->sole());
            $token = $preview['confirmation'];
            self::assertTrue($enable($token)['enabled']);
            $rejectChange('config_changed',$token);
            [$entry,$after] = $service->refresh()->pending_members;
            self::assertSame($peer,$after);
            self::assertNull($entry['dns']);
            self::assertNull($entry['rebind']['binding']);
            self::assertSame(0,DB::table('v2_machine_failover_handover_grant')->where('service_id',$sid)->count());
            self::assertSame($tasks,MachineProvisionTask::count());
            Bus::assertNothingDispatched();
        }
        if (!$peer) {
            $review = $auto->configure($sid,$service->revision,0,true,$admin)['first_review'];
            self::assertSame('none',$review['dns_mode']);
            self::assertSame([22],array_column($review['templates'],'machine_id'));
            self::assertSame($tasks,MachineProvisionTask::count());
            self::assertTrue($auto->configure($sid,$service->revision,0,true,$admin,$review['confirmation'])['enabled']);
        }
        $automation=DB::table('v2_machine_failover_service_auto')->where('service_id',$sid)->sole();
        $reports->pin=22;
        self::assertSame('machine_in_use',$scan->invoke($auto,$automation));
        $reports->pin=41;
        $target->forceFill(['last_seen_at'=>time()])->save();
        self::assertSame('target_not_empty',$scan->invoke($auto,$automation));
        $target->forceFill(['last_seen_at'=>null])->save();
        self::assertSame('test_queue_reached',$scan->invoke($auto,$automation));
        app()->forgetInstance(\App\Services\ServerMachine\Cloud\MachineProvisionService::class);
        [, $next]=MachineTemplateRebind::resolve($service,$entry,$automation);
        self::assertSame($pool->id,$next->credential_group_id);
        self::assertNull($next->account_id);
        self::assertSame($old->failure_threshold,$next->failure_threshold);
        self::assertSame($template['size'],$next->size);
        self::assertNull($automation->binding_id);
        $payload=$source->payload;
        $payload['plan']['credential_pool']=['group_id'=>$pool->id,'provider'=>'linode','account_revision'=>$this->account->revision,
            'fingerprint'=>app(\App\Services\ServerMachine\Cloud\MachineFailoverCredentials::class)->pool($pool->id,'linode')['fingerprint']];
        $source->payload=$payload;
        $task=$this->acceptTemplateSource($source,$entry,$automation,$next,$target);
        self::assertSame($tasks+1,MachineProvisionTask::count());
        self::assertSame($task->id,MachineOwnedInstance::where('active_policy_id',$next->id)->sole()->task_id);
        if ($peer) {
            self::assertSame([$peer],$service->refresh()->pending_members);
            $nextQueue=$this->createMock(\App\Services\ServerMachine\Cloud\MachineProvisionService::class);
            $nextQueue->expects(self::once())->method('queuePendingSource')->willReturnCallback(
                function ($plan,$pin) use ($peer,$pool) {
                    self::assertSame($peer['id'],$pin['id']);
                    self::assertSame(22,$plan['machine_id']);
                    self::assertSame($pool->id,$plan['credential_pool']['group_id']);
                    self::assertSame('ap-south',$plan['region']);
                    self::assertSame('g6-standard-4',$plan['size']);
                    throw new CloudException('test_peer_reached');
                });
            app()->instance(\App\Services\ServerMachine\Cloud\MachineProvisionService::class,$nextQueue);
            self::assertSame('test_peer_reached',app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class)->advance($automation));
            // linsg11: the old member keeps its role after rebinding to #22.
            // Once sg2 reports, both installations require the shared-machine reader.
            $sg2 = new \App\Models\MachineFailoverPolicy($peer['policy'] + [
                'slot'=>\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::slot($peer),
                'machine_authority'=>$next->machine_authority,
            ]);
            $other = $this->acceptTemplateSource($source,$peer,$automation,$sg2,$target,true);
            self::assertEmpty($service->refresh()->pending_members);
            self::assertNull(DB::table('v2_machine_failover_member')->where('policy_id',$next->id)->sole()->auto_joined_at);
            $this->verifySharedTemplateReports($target,$task,$next->id);
            self::assertSame('accepted',$other->fresh()->status);
            self::assertSame($tasks+2,MachineProvisionTask::count());
        } else self::assertEmpty($service->refresh()->pending_members);
        self::assertSame(0,MachineFailoverHandoverGrant::count());
        self::assertSame(0,DB::table('v2_machine_dns_log')->count());
    }

    private function exerciseManagedBinding(string $scenario,MachineFailoverServiceRegistry $registry,array $action,array $change,
        MachineOwnedInstance $anchor,MachineOwnedInstance $peer,MachineCloudResource $fresh): void
    {
        foreach (['2026_11_09_200000_create_machine_dns_set_runtime','2026_11_10_010000_create_machine_native_address_proofs',
            '2026_12_01_000000_create_machine_failover_managed_records','2026_12_04_000001_add_failover_member_auto_enrollment',
            '2026_12_04_120000_create_failover_member_a_publications','2026_12_04_180000_add_failover_member_ipv6',
            '2026_12_04_233000_track_inherited_member_a','2026_12_05_010000_track_managed_dns_ttl'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $sid=$change['service_id']; $rev=$change['expected_revision']; $admin=$this->admin->id;
        $first = DB::table('v2_machine_failover_member')->where('policy_id',$anchor->policy_id)->first();
        $child = $action['member_id'];
        DB::table('v2_machine_failover_member')->where('id',$child)->update(['auto_joined_at'=>time()-120]);
        $host='demo.example.test';
        DB::table('v2_machine_dns_credential')->insert(['id'=>99,'name'=>'synthetic','provider'=>'aliyun','credentials'=>'unused',
            'revision'=>1,'created_at'=>time(),'updated_at'=>time()]);
        $set=\App\Models\MachineFailoverDnsSet::create(['service_id'=>$sid,'revision'=>2,'credential_id'=>99,'credential_revision'=>1,
            'provider'=>'aliyun','zone'=>'example.test','zone_name'=>'example.test','hostname'=>$host,'ttl'=>1,'scope'=>str_repeat('a',64),'updated_by'=>$admin]);
        $mark = fn($n)=>'keli-set-'.str_repeat((string)$n,48);
        $pin=['id'=>'500','set_id'=>$set->id,'set_revision'=>1,'member_id'=>$first->id,'hostname'=>$host,'credential_id'=>99,
            'credential_revision'=>1,'ttl'=>600,'remark_hash'=>hash('sha256','original'),'slot_marker'=>$mark(1)];
        $scope=\App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::scope($pin);
        $authority=['admin_id'=>$admin,'service_revision'=>$rev,'member_id'=>$first->id,'record_id'=>'500','hostname'=>$host];
        config(['machine_failover.member_a_sets'=>[$sid=>$scope],'machine_failover.manual_record_enrollment_scopes'=>[$sid=>$authority],
            'machine_failover.operator_enabled'=>true,'queue.connections.redis_failover_operator'=>['driver'=>'redis','retry_after'=>9999]]);
        $rows = [];
        foreach ([[$first->id,'A',$anchor->ip],[$first->id,'AAAA','2606:4700::1110'],[$child,'A',$peer->ip],[$child,'AAAA','2606:4700::1111']] as $n=>[$mid,$family,$ip]) {
            $id=(string)(500+$n);
            DB::table('v2_machine_failover_dns_slot')->insert(['set_id'=>$set->id,'member_id'=>$mid,'type'=>$family,'line'=>'default',
                'marker'=>$mark($n+1),'created_at'=>time(),'updated_at'=>time()]);
            $rows[]=['id'=>$id,'hostname'=>$host,'type'=>$family,'line'=>'default','ttl'=>1,'marker'=>$n===0?'original':'',
                'content'=>$ip,'proxied'=>false,'locked'=>false];
            if ($family==='AAAA') DB::table('v2_failover_member_aaaa')->insert(['set_id'=>$set->id,'member_id'=>$mid,'record_id'=>$id,
                'address'=>$ip,'state'=>'verified','publication_ttl'=>1]);
        }
        DB::table('v2_failover_member_a')->insert(['service_id'=>$sid,'member_id'=>$child,'scope_hash'=>MachineFailoverHandoverEvidence::hash($scope),
            'record_id'=>'502','desired_ip'=>$peer->ip,'published_ip'=>$peer->ip,'task_id'=>$peer->task_id,'verified_at'=>time(),'publication_ttl'=>1]);
        DB::table('v2_failover_ipv6_sync')->insert(['set_id'=>$set->id,'scope_hash'=>\App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::scope($set),
            'enabled'=>true,'admin_id'=>$admin,'generation'=>1]);
        $binding=\App\Models\MachineFailoverManagedRecord::create(['id'=>(string)\Illuminate\Support\Str::uuid(),'service_id'=>$sid,
            'active_service_id'=>$sid,'service_revision'=>$rev,'admin_id'=>$admin,'enrolled_at'=>time(),'context_hash'=>str_repeat('a',64),
            'proof_hash'=>str_repeat('c',64),'payload'=>['pin'=>$pin,'publication_ttl'=>1,
                'stop_receipt'=>['manual_attestation_sha256'=>str_repeat('c',64)],'authority_sha256'=>MachineFailoverHandoverEvidence::hash($authority)]]);
        $template = str_contains($scenario,'-template-');
        $pair = str_contains($scenario,'-pair-');
        $offset = str_ends_with($scenario,'-anchor') ? 0 : 2;
        if ($template) {
            (require base_path('database/migrations/2026_12_03_230001_add_failover_pending_member_templates.php'))->up();
            if (!\Illuminate\Support\Facades\Schema::hasTable('v2_machine_cloud_group'))
                (require base_path('database/migrations/2026_11_06_020000_create_machine_cloud_groups.php'))->up();
            if (!\Illuminate\Support\Facades\Schema::hasColumn('v2_machine_failover_policy','credential_group_id'))
                (require base_path('database/migrations/2026_11_07_120000_add_provider_groups_to_machine_failover.php'))->up();
            $pool = app(\App\Services\ServerMachine\Cloud\MachineCloudGroupService::class)->save(['name'=>'Fixture group']);
            $this->account->update(['group_id'=>$pool->id]);
            $origin = $offset ? $peer : $anchor;
            $policy = \App\Models\MachineFailoverPolicy::findOrFail($origin->policy_id);
            $policy->fill(['credential_group_id'=>$pool->id,'provider'=>'linode','image'=>'linode/debian12'])->save();
            if ($pair) {
                $second=\App\Models\MachineFailoverPolicy::findOrFail($peer->policy_id);
                $second->fill(['credential_group_id'=>$pool->id,'provider'=>'linode','image'=>'linode/debian12'])->save();
            }
            $source = \App\Models\MachineProvisionTask::findOrFail($origin->task_id);
            $payload = $source->payload;
            $payload['plan']['credential_pool'] = ['group_id'=>$pool->id,'provider'=>'linode','account_revision'=>$this->account->revision,
                'fingerprint'=>app(\App\Services\ServerMachine\Cloud\MachineFailoverCredentials::class)->pool($pool->id,'linode')['fingerprint']];
            $source->update(['payload'=>$payload]);
            if ($pair) {
                $peerTask=MachineProvisionTask::findOrFail($peer->task_id);
                $peerPayload=$peerTask->payload;
                $peerPayload['plan']['credential_pool']=$payload['plan']['credential_pool'];
                $peerTask->update(['payload'=>$peerPayload]);
            }
        }
        $snapshot=$registry->snapshot($sid,$rev);
        $binding->update(['context_hash'=>$registry->fingerprint($snapshot)]);
        $before = $rows;
        $writes = [];
        $client=$this->createMock(\App\Services\ServerMachine\Dns\DnsProviderClient::class);
        $client->method('inspectRecordSet')->willReturnCallback(function () use (&$rows) { return $rows; });
        $client->method('syncReboundAddress')->willReturnCallback(function ($c,$s,$a,$publisher) use (&$rows,&$writes) {
            $publisher->consume($c,$s,$a);
            self::assertSame('update',$a['kind']);
            $id=$a['before']['id']; $writes[]=$id;
            $rows[(int)$id-500]['content']=$a['after']['content'];
            if (count($writes)===1) throw new CloudException('dns_outcome_unknown');
            return $id;
        });
        app()->instance(\App\Services\ServerMachine\Dns\DnsProviderClient::class,$client);
        if (!$offset) {
            $fields=['member_id'=>$first->id,'policy_id'=>$first->policy_id,'policy_revision'=>$first->policy_revision];
            $change=$fields+$change; $action=$fields+$action;
        }
        $apply = fn($input)=>$registry->addSourceMember($input,$admin,true);
        if ($template) {
            $present=$registry->present(\App\Models\MachineFailoverService::findOrFail($sid),managedDns:true);
            self::assertTrue($present['members'][$offset/2]['switch_template_available']);
        }
        $apply(['mode'=>'unbind']+$action);
        $auto = app(\App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto::class);
        try { $auto->configure($sid,$rev,2,true,$admin); self::fail('Unbound source cannot resume'); }
        catch (CloudException $e) { self::assertSame('binding_incomplete',$e->getMessage()); }
        if ($template) {
            $count=$source->newQuery()->count();
            $bind=['mode'=>'rebind_template','generation'=>2]+$action;
            try { $apply(['machine_id'=>$fresh->machine_id]+$bind); self::fail('Occupied machine'); }
            catch (CloudException $e) { self::assertContains($e->getMessage(),['target_not_empty','target_resource_unconfirmed']); }
            self::assertSame('unbound',$origin->fresh()->status);
            $machine=ServerMachine::create(['name'=>'Empty #21','token'=>'empty-test','is_active'=>true]);
            if ($offset) {
                if (!\Illuminate\Support\Facades\Schema::hasColumn('v2_machine_cloud_resource','cleanup_state'))
                    (require base_path('database/migrations/2026_12_03_000004_create_global_cloud_instance_cleanup.php'))->up();
                $stale=$fresh->replicate()->forceFill(['external_id'=>'8585','installation_id'=>str_repeat('6',32),
                    'machine_id'=>$machine->id,'machine_authority'=>hash('sha256',$machine->token),
                    'manual_hold'=>true,'dns_hold'=>false,'public_ips'=>['8.26.56.30'],'cleanup_state'=>'checking',
                    'cleanup_meta'=>['missing_at'=>time()-3700,'missing_revision'=>$this->account->revision]]);
                $stale->save();
                try { $apply(['machine_id'=>$machine->id]+$bind); self::fail('Single absence is insufficient'); }
                catch (CloudException $e) { self::assertSame('target_resource_unconfirmed',$e->getMessage()); }
                self::assertSame($machine->id,$stale->fresh()->machine_id);
                $stale->forceFill(['cleanup_state'=>'missing'])->save();
            }
            $catalog=$this->createStub(\App\Services\ServerMachine\Cloud\MachineCloudCatalog::class);
            $catalog->method('validate')->willReturnCallback(function ($values) {
                if ($values['catalog_fingerprint'] !== str_repeat('f',64)) throw new CloudException('catalog_expired');
                return ['checked_at'=>time()];
            });
            app()->instance(\App\Services\ServerMachine\Cloud\MachineCloudCatalog::class,$catalog);
            $choice=['provider'=>'linode','credential_group_id'=>$pool->id,'image'=>'linode/debian12',
                'region'=>'jp-osa','size'=>'g6-standard-6','catalog_fingerprint'=>str_repeat('f',64)];
            if (!$offset) {
                if (!\Illuminate\Support\Facades\Schema::hasColumn('v2_machine_failover_policy','create_ipv6'))
                    (require base_path('database/migrations/2026_12_04_180000_add_failover_member_ipv6.php'))->up();
                // This fixture migrates an already running application; Eloquent cached the old columns.
                (new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'))->setValue(null, []);
                $other=app(\App\Services\ServerMachine\Cloud\MachineCloudGroupService::class)->save(['name'=>'DO pool']);
                $this->account->newQuery()->create(['name'=>'DO fixture','provider'=>'digitalocean','revision'=>1,
                    'group_id'=>$other->id,'group_revision'=>1,'credentials'=>['api_token'=>'fixture']]);
                $bind['template']=['provider'=>'digitalocean','credential_group_id'=>$other->id,'image'=>'debian-12-x64',
                    'region'=>'sgp1','size'=>'s-1vcpu-1gb','create_ipv6'=>false,'catalog_fingerprint'=>str_repeat('f',64)];
            }
            $result=$apply(['machine_id'=>$machine->id]+$bind);
            if ($offset) {
                self::assertSame('archived',$stale->refresh()->cleanup_state);
                self::assertNull($stale->machine_id);
                self::assertSame($machine->id,$stale->cleanup_meta['former_machine']);
            }
            $new=$result['members'][$offset/2];
            self::assertSame($action['member_id'],$new['id']);
            self::assertSame('first_pending',$new['binding_state']);
            self::assertTrue($new['first_template_editable']);
            self::assertSame($machine->id,$new['machine_id']);
            self::assertCount(2,$result['members']);
            self::assertEmpty($result['pending_members']);
            $staged=\App\Models\MachineFailoverService::findOrFail($sid)->pending_members[0];
            self::assertSame($offset ? $policy->size : $bind['template']['size'],$staged['policy']['size']);
            if (!$offset) {
                self::assertSame('digitalocean',$staged['policy']['provider']);
                self::assertSame($other->id,$staged['policy']['credential_group_id']);
                self::assertFalse($staged['policy']['create_ipv6']);
            }
            $edit=['mode'=>'edit_rebind_template','machine_id'=>$machine->id,'expected_revision'=>$rev+1,
                'policy_id'=>$new['policy_id'],'policy_revision'=>$new['policy_revision'],'template'=>$choice]+$bind;
            foreach ([
                ['catalog_expired', ['catalog_fingerprint'=>str_repeat('a',64)]],
                ['invalid_policy', ['machine_id'=>17]],
                ['invalid_policy', ['failure_threshold'=>5]],
            ] as [$error, $invalid]) {
                try { $apply(['template'=>$invalid+$choice]+$edit); self::fail('Invalid template patch'); }
                catch (CloudException $e) { self::assertSame($error,$e->getMessage()); }
            }
            self::assertSame($staged,\App\Models\MachineFailoverService::findOrFail($sid)->pending_members[0]);
            $waiting=\App\Models\MachineFailoverService::findOrFail($sid);
            $waiting->pending_members=[['retry_after_task'=>$source->id]+$staged];
            $waiting->save();
            self::assertFalse($registry->present($waiting)['members'][$offset/2]['first_template_editable']);
            if ($pair) self::assertArrayNotHasKey('switch_template_available',$registry->present($waiting)['members'][1]);
            try { $apply($edit); self::fail('Cannot change a retry template'); }
            catch (CloudException $e) { self::assertSame('task_active',$e->getMessage()); }
            $waiting->pending_members=[$staged];
            $waiting->save();
            $result=$apply($edit);
            $rev++;
            self::assertSame($rev+1,$result['revision']);
            $updated=$result['members'][$offset/2];
            self::assertSame($new['policy_id'],$updated['policy_id']);
            self::assertSame($new['policy_revision']+1,$updated['policy_revision']);
            self::assertSame($new['machine_id'],$updated['machine_id']);
            $revised=\App\Models\MachineFailoverService::findOrFail($sid)->pending_members[0];
            self::assertSame($staged['id'],$revised['id']);
            self::assertSame($staged['dns'],$revised['dns']);
            self::assertNotSame($staged['rebind']['seal'],$revised['rebind']['seal']);
            try { $apply($edit); self::fail('Stale template edit'); }
            catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
            if ($pair) {
                self::assertTrue($result['members'][1]['switch_template_available']);
                $move=['mode'=>'switch_template','member_id'=>$child,'machine_id'=>$machine->id,'generation'=>2,
                    'expected_revision'=>$rev+1,'policy_id'=>$second->id,'policy_revision'=>$second->revision]+$action;
                $otherChoice=['region'=>'sg-sin-2','size'=>'g6-standard-4']+$choice;
                try { $apply($move+['template'=>['catalog_fingerprint'=>str_repeat('a',64)]+$otherChoice]); self::fail('Expired'); }
                catch (CloudException $e) { self::assertSame('catalog_expired',$e->getMessage()); }
                self::assertSame('active',$peer->fresh()->status);
                $pairResult=$apply($move+['template'=>$otherChoice]);
                $rev++;
                self::assertSame([$machine->id,$machine->id],array_column($pairResult['members'],'machine_id'));
                self::assertSame(['first_pending','first_pending'],array_column($pairResult['members'],'binding_state'));
                $pairService=\App\Models\MachineFailoverService::findOrFail($sid);
                [$left,$right]=$pairService->pending_members;
                self::assertSame($revised['id'],$left['id']);
                self::assertSame($revised['policy'],$left['policy']);
                self::assertSame($revised['dns'],$left['dns']);
                self::assertSame('g6-standard-4',$right['policy']['size']);
                self::assertSame(['502','503'],array_column($right['dns']['records'],'id'));
                $tampered=$right;
                $tampered['dns']['records']['A']['id']='500';
                try { MachineTemplateRebind::review($pairService,$tampered,$admin,$binding->id); self::fail('Swapped A record'); }
                catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
                self::assertSame('detached',$peer->fresh()->status);
                try { $apply($move); self::fail('Repeated switch'); }
                catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
                $extra = $registry->addSourceMember(['mode'=>'template','service_id'=>$sid,'expected_revision'=>$rev+1,
                    'policy'=>['machine_id'=>$machine->id,'name'=>'sg2','isolation_confirmed'=>false,
                        'failure_threshold'=>2,'daily_limit'=>1,'cooldown_seconds'=>300,'stale_after_seconds'=>300]+$choice],$admin,true);
                self::assertCount(1,$extra['pending_members']);
                $sg2 = $extra['pending_members'][0];
                self::assertSame([true,true],array_column($extra['members'],'first_template_editable'));
                $editRight=['mode'=>'edit_rebind_template','expected_revision'=>$rev+1,'policy_revision'=>$right['revision'],
                    'policy_id'=>$right['rebind']['policy'],'template'=>['size'=>'g6-standard-2']+$otherChoice]+$move;
                $apply($editRight);
                $rev++;
                [$left2,$right2]=$pairService->refresh()->pending_members;
                self::assertSame([$sg2],$registry->present($pairService)['pending_members']);
                self::assertSame($left['policy'],$left2['policy']);
                self::assertSame('g6-standard-2',$right2['policy']['size']);
            }
            self::assertSame($count,$source->newQuery()->count());
            self::assertSame($before,$rows);
            self::assertSame([],$writes);
            Bus::assertNothingDispatched();
            \Illuminate\Support\Facades\Cache::put(\App\Services\ServerMachine\Cloud\MachineFailoverQueue::OPERATOR_HEARTBEAT,str_repeat('b',32),60);
            $review = $auto->configure($sid,$rev+1,2,true,$admin)['first_review'];
            self::assertSame('managed',$review['dns_mode']);
            self::assertCount($pair ? 3 : 1,$review['templates']);
            self::assertSame([],$writes);
            self::assertFalse((bool)DB::table('v2_machine_failover_service_auto')->where('service_id',$sid)->value('enabled'));
            self::assertTrue($auto->configure($sid,$rev+1,2,true,$admin,$review['confirmation'])['enabled']);
            $automation=DB::table('v2_machine_failover_service_auto')->where('service_id',$sid)->first();
            $service=\App\Models\MachineFailoverService::findOrFail($sid);
            $entry=$service->pending_members[0];
            $changed=$entry;
            $changed['rebind']['member']=$offset ? $first->id : $child;
            try { MachineTemplateRebind::resolve($service,$changed,$automation); self::fail('Cannot swap siblings'); }
            catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
            [$member,$next]=MachineTemplateRebind::resolve($service,$entry,$automation);
            self::assertSame($new['id'],$member->id);
            self::assertSame($choice['size'],$next->size);
            self::assertSame($choice['region'],$next->region);
            self::assertSame('linode',$next->provider);
            self::assertSame($pool->id,$next->credential_group_id);
            self::assertNull($next->create_ipv6);
            self::assertSame($choice['catalog_fingerprint'],$next->catalog_fingerprint);
            self::assertSame($policy->failure_threshold,$next->failure_threshold);
            try { $apply(['generation'=>$automation->generation,'expected_revision'=>$rev+1,'policy_revision'=>$next->revision]+$edit); self::fail('Enabled service'); }
            catch (CloudException $e) { self::assertSame('rebind_auto_enabled',$e->getMessage()); }
            $task=$this->acceptTemplateSource($source,$entry,$automation,$next,$machine);
            self::assertSame([],$writes);
            self::assertCount($pair ? 2 : 0,$service->refresh()->pending_members ?? []);
            $owner=MachineTemplateRebind::pendingDns($sid);
            self::assertSame($task->id,$owner->task_id);
            if ($pair) {
                self::assertFalse($registry->present($service)['members'][1]['first_template_editable']);
                try { MachineTemplateRebind::resolve($service,$service->pending_members[0],$automation); self::fail('DNS still pending'); }
                catch (CloudException $e) { self::assertSame('binding_incomplete',$e->getMessage()); }
            }
            self::assertSame('first_dns',$registry->present($service)['members'][$offset/2]['binding_state']);
            $state=DB::table('v2_machine_failover_service_auto')->where('service_id',$sid);
            $auto->configure($sid,$rev+1,$automation->generation,false,$admin);
            if ($scenario === 'managed-template-upgrade-child') {
                $held = $owner->verification['binding_dns'];
                $freshRelease = ServerMachineRelease::findOrFail($owner->release_id)->replicate();
                $freshRelease->fill(['version'=>'v0.1.396','binary_sha256'=>str_repeat('f',64),'sha256'=>str_repeat('e',64)])->save();
                $ips = ['public_ipv4'=>$task->public_ips[0], 'public_ipv6'=>$task->public_ips[1]];
                $runtime = $freshRelease->only(['version','binary_sha256']) + ['observation_session'=>str_repeat('7',32)];
                \App\Services\ServerMachine\Cloud\MachineFailoverAgentRelease::observeUpgrade($machine,$task->installation_id,$ips,$runtime);
                app(MachineAddressInventory::class)->record($machine,$task->installation_id,$ips,time(),$runtime);
                self::assertSame($freshRelease->id,$owner->refresh()->release_id);
                self::assertSame($held,$owner->verification['binding_dns']);
                self::assertNull($owner->active_policy_id);
                self::assertSame('dns_pending',$owner->status);
                self::assertFalse((bool)$state->value('enabled'));
                self::assertSame([],$writes);
            }
            try { MachineTemplateRebind::publish($owner,$automation); self::fail('Disabled service'); }
            catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
            $resumed=$auto->configure($sid,$rev+1,$automation->generation+1,true,$admin);
            if ($pair) $resumed=$auto->configure($sid,$rev+1,$automation->generation+1,true,$admin,$resumed['first_review']['confirmation']);
            self::assertTrue($resumed['enabled']);
            try { MachineTemplateRebind::publish($owner,$automation); self::fail('Expired switch generation'); }
            catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
            $automation=$state->first();
            $rows[$offset+1]['marker']='foreign';
            try { MachineTemplateRebind::publish($owner,$automation); self::fail('Foreign AAAA'); }
            catch (CloudException $e) { self::assertSame('ipv6_ownership_unconfirmed',$e->getMessage()); }
            if (!$pair) {
                $observer = $this->createMock(MachineFailoverObserver::class);
                $other = $offset ? $anchor : $peer;
                $observer->expects(self::once())->method('latestRegistered')->with($other->policy_id)->willReturn([]);
                app()->instance(MachineFailoverObserver::class,$observer);
                $scan = new \ReflectionMethod($auto,'scan');
                self::assertSame('ipv6_ownership_unconfirmed',$scan->invoke($auto,$automation));
                self::assertSame($count+1,MachineProvisionTask::count());
                app()->forgetInstance(MachineFailoverObserver::class);
            }
            self::assertSame([],$writes);
            $rows=$before;
            try { MachineTemplateRebind::publish($owner,$automation); self::fail('Lost reply'); }
            catch (CloudException $e) { self::assertSame('dns_outcome_unknown',$e->getMessage()); }
            $lost=$rows; $rows=$before;
            try { MachineTemplateRebind::publish($owner->fresh(),$automation); self::fail('Ambiguous result'); }
            catch (CloudException $e) { self::assertSame('dns_outcome_unknown',$e->getMessage()); }
            self::assertSame([(string)(500+$offset)],$writes);
            $rows=$lost;
            $scan=new \ReflectionMethod($auto,'scan');
            self::assertNull($scan->invoke($auto,$automation));
            self::assertSame([(string)(500+$offset),(string)(501+$offset)],$writes);
            $before[$offset]['content']=$task->public_ips[0]; $before[$offset+1]['content']=$task->public_ips[1];
            self::assertSame($before,$rows);
            self::assertNull(MachineTemplateRebind::pendingDns($sid));
            self::assertSame('active',$owner->fresh()->status);
            if ($scenario === 'managed-template-upgrade-child') {
                self::assertSame('v0.1.396',$owner->refresh()->version);
                self::assertSame('v0.1.388',$owner->verification['admitted_release']['version']);
                self::assertSame('v0.1.388',$anchor->fresh()->version);
            }
            self::assertSame($pair ? 'detached' : 'active',($offset ? $anchor : $peer)->fresh()->status);
            self::assertSame('detached',$origin->fresh()->status);
            $managed=app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class)->find($sid);
            self::assertSame($managed->id,$state->value('binding_id'));
            self::assertNotSame($binding->id,$managed->id);
            if ($scenario === 'managed-template-anchor') {
                $admission = app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class);
                $eligible = new \ReflectionMethod($admission,'managedFirstSource');
                $step = new \App\Models\MachineFailoverExecutionMember();
                $step->member_id = $member->id;
                $receipts = [$managed->payload['pin']['set_id'] => ['id'=>'verified-run']];
                $active = $owner->fresh();
                self::assertTrue($eligible->invoke($admission,$active,$step,$receipts));
                self::assertFalse($eligible->invoke($admission,$active,$step,[]));
                $verification = $active->verification;
                unset($verification['binding_dns']['verified_at']);
                $active->verification = $verification;
                self::assertFalse($eligible->invoke($admission,$active,$step,$receipts));
            }
            app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class)->assertCurrent(
                $managed,$registry->snapshot($sid,$rev+1),$admin,$first->id,initiating:true);
            self::assertTrue((bool)$state->value('enabled'));
            self::assertSame($count+1,$source->newQuery()->count());
            if ($pair) {
                $automation=$state->first();
                $otherEntry=MachineTemplateRebind::entry($service->refresh());
                self::assertSame($managed->id,$otherEntry['dns']['binding']);
                self::assertSame($task->public_ips[0],$otherEntry['dns']['anchor_ip']);
                [$otherMember,$otherPolicy]=MachineTemplateRebind::resolve($service,$otherEntry,$automation);
                self::assertSame($child,$otherMember->id);
                self::assertSame('g6-standard-2',$otherPolicy->size);
                // The first member has just been accepted on this group's only token.
                self::assertGreaterThan(time()-120, $task->created_at);
                $choice = app(\App\Services\ServerMachine\Cloud\MachineFailoverCredentials::class)
                    ->selection(new \App\Models\MachineFailoverPolicy($otherEntry['policy'] + ['slot'=>$otherPolicy->slot]), describeCredentialWait:true);
                self::assertSame($task->account_id, $choice['account_id']);
                $otherTask=$this->acceptTemplateSource($peerTask,$otherEntry,$automation,$otherPolicy,$machine,true);
                self::assertSame($before,$rows);
                self::assertSame([$sg2],$service->refresh()->pending_members);
                $pin=['service'=>$sid,'service_revision'=>$service->revision,'generation'=>$automation->generation,
                    'admin'=>$admin,'id'=>$sg2['id'],'revision'=>$sg2['revision'],
                    'template'=>hash('sha256',\App\Services\ServerMachine\Cloud\MachineIntentJson::encode($sg2['policy']))];
                try {
                    app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class)->assertTask($otherTask,$pin);
                    self::fail('A pending peer must wait for the DNS receipt');
                } catch (CloudException $e) { self::assertSame('binding_incomplete',$e->getMessage()); }
                self::assertNull($scan->invoke($auto,$automation));
                self::assertSame(['500','501','502','503'],$writes);
                $before[2]['content']=$otherTask->public_ips[0];$before[3]['content']=$otherTask->public_ips[1];
                self::assertSame($before,$rows);
                self::assertNull(MachineTemplateRebind::pendingDns($sid));
                self::assertSame([$sg2],$service->refresh()->pending_members);
                self::assertSame('active',$owner->fresh()->status);
                $this->verifySharedTemplateReports($machine,$otherTask,$otherPolicy->id);
            }
            return;
        }
        $result=$apply(['generation'=>2]+$change);
        $new=$result['members'][$offset/2];
        self::assertSame('dns_pending',$new['binding_state']);
        try { $auto->configure($sid,$rev+1,2,true,$admin); self::fail('Unconfirmed DNS cannot resume'); }
        catch (CloudException $e) { self::assertSame('binding_incomplete',$e->getMessage()); }
        self::assertSame($before,$rows);
        self::assertSame([],$writes);
        $sync=['mode'=>'sync_binding_dns','generation'=>2,'expected_revision'=>$rev+1,'machine_id'=>$fresh->machine_id,
            'policy_id'=>$new['policy_id'],'policy_revision'=>$new['policy_revision'],'confirmation'=>$new['binding_dns']['confirmation']]+$action;
        try { $apply(['confirmation'=>str_repeat('f',64)]+$sync); self::fail('Stale confirmation'); }
        catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
        $rows[2-$offset]['content']='8.8.4.4';
        try { $apply($sync); self::fail('Another member changed before sync'); }
        catch (CloudException $e) { self::assertContains($e->getMessage(),['dns_ownership_changed','managed_dns_identity_changed']); }
        $rows=$before;
        $rows[$offset+1]['marker']='foreign';
        try { $apply($sync); self::fail('A foreign AAAA must block both writes'); }
        catch (CloudException $e) { self::assertSame('ipv6_ownership_unconfirmed',$e->getMessage()); }
        self::assertSame([],$writes);
        $rows=$before;
        try { $apply($sync); self::fail('Lost reply must stop the write sequence'); }
        catch (CloudException $e) { self::assertSame('dns_outcome_unknown',$e->getMessage()); }
        self::assertCount(1,$writes);
        $lost=$rows; $rows=$before;
        try { $apply($sync); self::fail('No replay before readback'); }
        catch (CloudException $e) { self::assertSame('dns_outcome_unknown',$e->getMessage()); }
        self::assertCount(1,$writes);
        $rows=$lost;
        $done=$apply($sync);
        self::assertSame([(string)(500+$offset),(string)(501+$offset)],$writes);
        $before[$offset]['content']=$fresh->public_ips[0]; $before[$offset+1]['content']=$fresh->public_ips[1];
        self::assertSame($before,$rows);
        self::assertSame('registered',$done['members'][$offset/2]['source_monitoring']);
        $managed=app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class);
        $managed->assertCurrent($managed->find($sid),$registry->snapshot($sid,$rev+1),$admin,$first->id,initiating:true);
        try { $apply($sync); self::fail('Replayed publication must not write'); }
        catch (CloudException $e) { self::assertSame('config_changed',$e->getMessage()); }
        self::assertCount(2,$writes);
        self::assertSame('active',($offset ? $anchor : $peer)->fresh()->status);
        self::assertSame('detached',($offset ? $peer : $anchor)->fresh()->status);
        self::assertFalse((bool)DB::table('v2_machine_failover_service_auto')->where('service_id',$sid)->value('enabled'));
        Bus::assertNothingDispatched();
    }

    private function verifySharedTemplateReports(ServerMachine $machine, MachineProvisionTask $task, int $policy): void
    {
        $peer = MachineOwnedInstance::where('status','active')->where('policy_id','!=',$policy)
            ->whereIn('policy_id', DB::table('v2_machine_failover_member')->where('machine_id',$machine->id)->select('policy_id'))->sole();
        $ids = [$peer->installation_id, $task->installation_id];
        $redis = new class extends \Illuminate\Redis\Connections\Connection {
            public array $map = [];
            public function createSubscription($channels, \Closure $callback, $method = 'subscribe') {}
            public function command($method, array $p = []) {
                return match ($method) {
                    'get' => $this->map[$p[0]] ?? false,
                    'setex' => $this->map[$p[0]] = $p[2],
                };
            }
        };
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
        $row = fn ($id, $ip) => ['installation_id'=>$id,'at'=>time(),'ips'=>[['ip'=>$ip,'observed'=>false]],
            'runtime'=>['binary_sha256'=>str_repeat('b',64),'version'=>'v0.1.388']];
        $original = $row($ids[0],$peer->ip);
        $candidate = $row($ids[1],$task->public_ips[0]);
        if ($task->status === 'waiting_agent') $candidate = $this->boundNodeReport($candidate,$task->public_ips[0]);
        $rows = [];
        $publish = function ($report) use (&$rows,$redis,$machine) {
            $id=$report['installation_id'];
            $rows=MachineFailoverReportConflict::mergeReports($redis,$machine,$rows,fn()=>[$id=>$report],$id);
        };
        $read = function () use (&$rows,$redis,$machine) {
            return MachineFailoverReportConflict::workerReports($redis,$machine,fn()=>$rows);
        };
        $pin = $task->payload['pending_source'];
        $publish($row($ids[1],$peer->ip));
        $publish(['runtime'=>['binary_sha256'=>str_repeat('c',64),'version'=>'v0.1.388']]+$candidate);
        $publish(['runtime'=>['binary_sha256'=>str_repeat('b',64),'version'=>'v0.1.387']]+$candidate);
        if ($task->status === 'accepted') $publish(['at'=>$task->finished_at-1]+$candidate);
        self::assertSame([], $rows);
        $publish($candidate);
        $publish($original);
        self::assertSame([$ids[0]=>$original], MachineFailoverAcceptedReports::forMonitoring($peer->policy_id,$read));
        if ($task->status === 'waiting_agent') {
            self::assertSame([$ids[1]=>$candidate], MachineFailoverOperatorPermit::pending($pin,$read));
            self::assertSame([], MachineFailoverOperatorPermit::pending(['id'=>'other']+$pin,$read));
            $auto = DB::table('v2_machine_failover_service_auto')->where('service_id',$pin['service']);
            DB::beginTransaction();
            try {
                $this->verifyBoundNodeHealth($machine,$task,$peer,$policy,$read);
                $auto->update(['enabled'=>false,'generation'=>$pin['generation']+1]);
                self::assertSame([], MachineFailoverOperatorPermit::pending($pin,$read));
                $auto->update(['enabled'=>true,'generation'=>$pin['generation']+2]);
                $fresh = app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class)->reportPin($task);
                self::assertSame([], MachineFailoverOperatorPermit::pending($pin,$read));
                self::assertSame([$ids[1]=>$candidate], MachineFailoverOperatorPermit::pending($fresh,$read));
                $task->newQuery()->whereKey($task->id)->update(['deadline_at'=>time()-1]);
                self::assertSame([], MachineFailoverOperatorPermit::pending($fresh,$read));
            } finally { DB::rollBack(); }
        } else {
            $current = MachineOwnedInstance::where('task_id',$task->id)->sole();
            self::assertSame([], MachineFailoverOperatorPermit::pending($pin,$read));
            self::assertSame($current->status === 'active' ? [$ids[1]=>$candidate] : [],
                MachineFailoverAcceptedReports::forMonitoring($policy,$read));
            self::assertSame([$ids[1]=>$candidate], MachineFailoverAcceptedReports::forDnsObservation($policy,$read));
            $verification = $tampered = $current->verification;
            $tampered['binding_dns']['rebind']['seal'] = str_repeat('0',64);
            $current->update(['verification'=>$tampered]);
            self::assertSame([], MachineFailoverAcceptedReports::forDnsObservation($policy,$read));
            if (isset($verification['binding_dns']) && $current->status === 'active') {
                $current->update(['verification'=>[]]);
                self::assertSame([],MachineFailoverAcceptedReports::forMonitoring($policy,$read));
            }
            $current->update(['verification'=>$verification]);
            if (!isset($verification['binding_dns'])) {
                $this->verifyStandaloneSampling($task,$current,$peer,$read,$publish,$original,$candidate);
            }
        }
        self::assertSame($candidate,$rows[$ids[1]]);
        self::assertSame([], $read());
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, [...$ids, str_repeat('f',32)]);
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
        self::assertSame([], MachineFailoverAcceptedReports::forMonitoring($peer->policy_id,$read));
        self::assertSame([], MachineFailoverOperatorPermit::pending($pin,$read));
        self::assertSame([], MachineFailoverAcceptedReports::forDnsObservation($policy,$read));
    }

    private function verifyStandaloneSampling(MachineProvisionTask $task, MachineOwnedInstance $current, MachineOwnedInstance $peer,
        callable $read, callable $publish, array $original, array &$candidate): void
    {
        $monitor = fn () => MachineFailoverAcceptedReports::forMonitoring($current->policy_id,$read);
        $payload = $task->payload;
        $evidence = $task->evidence;
        $pin = $payload['pending_source'];
        $bad = fn ($fields) => ['payload'=>['pending_source'=>$fields+$pin]+$payload];
        foreach ([$bad(['service'=>$pin['service']+1]),$bad(['template'=>str_repeat('0',64)]),
            $bad(['operation'=>'rotation']),['bootstrap_state'=>'failed'],['bootstrap_at'=>$task->finished_at+1],
            ['public_ips'=>[$peer->ip]],['public_ips'=>[$current->ip,$peer->ip]],
            ['evidence'=>['first_report_times'=>array_slice($evidence['first_report_times'],1)]+$evidence],
            ['evidence'=>['first_resource_id'=>$peer->resource_id]+$evidence],
            ['evidence'=>['ipv4_probe'=>'unreachable']+$evidence]] as $change) {
            DB::beginTransaction();
            try {
                $task->fresh()->update($change);
                self::assertSame([], $monitor());
                self::assertSame([$peer->installation_id=>$original],MachineFailoverAcceptedReports::forMonitoring($peer->policy_id,$read));
            } finally { DB::rollBack(); }
        }
        $prior = MachineOwnedInstance::where('status','detached')->sole();
        $verification = $prior->verification;
        $verification['rebind']['member_id']++;
        DB::beginTransaction();
        try {
            $prior->update(['verification'=>$verification]);
            self::assertSame([], $monitor());
        } finally { DB::rollBack(); }
        self::assertSame([$current->installation_id=>$candidate],$monitor());

        $probe = app(MachineEntryProbe::class);
        $config = $probe->configuration();
        $now = time()+1;
        foreach ([$original,$candidate] as $packet) {
            $packet['at'] = $packet['entry_probe_updated_at'] = $now;
            $packet['runtime']['observation_session'] = str_repeat('c',32);
            $packet['entry_probe'] = ['schema'=>1,'state'=>'ready','revision'=>$config['revision'],'checked_at'=>$now,
                'targets'=>array_map(fn ($t)=>['id'=>$t['id'],'status'=>'reachable','source_ip'=>$packet['ips'][0]['ip']],$config['targets'])];
            $publish($packet);
            if ($packet['installation_id']===$current->installation_id) $candidate=$packet;
        }
        $inventory = $this->createStub(MachineAddressInventory::class);
        $inventory->method('snapshots')->willReturnCallback(fn () => [$task->machine_id=>$read()]);
        $observer = new MachineFailoverObserver($inventory,$probe);
        $collector = new \App\Services\ServerMachine\Cloud\MachineFailoverSourceCollector($observer,app(MachineFailoverServiceRegistry::class));
        \Illuminate\Support\Carbon::withTestNow(now()->setTimestamp($now), function () use ($collector,$observer,$current,$peer) {
            $summary=$collector->tick();
            self::assertSame([],$summary['errors']);
            foreach ([$current,$peer] as $instance) {
                $latest=$observer->latestRegistered($instance->policy_id);
                self::assertSame('healthy',$latest['state'] ?? null);
                self::assertSame($instance->installation_id,MachineFailoverObservation::where('policy_id',$instance->policy_id)->sole()->installation_id);
                self::assertSame(0,$latest['consecutive_failures']);
            }
            self::assertSame(0,$collector->tick()['checked']);
        });
        self::assertNull(MachineFailoverAcceptedReports::reading());
    }

    private function boundNodeReport(array $row, string $ip): array
    {
        $row['runtime'] += ['configured_nodes'=>[['id'=>56,'protocol'=>'hysteria2','port'=>8443]],
            'observation_session'=>str_repeat('c',32)];
        foreach ([10,5,0] as $age) {
            $row['runtime']['observation_uptime'] = 30-$age;
            $row['report_streak'] = MachineAddressInventory::reportStreak($row['report_streak'] ?? [],
                ['public_ipv4'=>$ip],$row['runtime'],$row['at']-$age);
        }
        $config = app(MachineEntryProbe::class)->configuration();
        $row['entry_probe_updated_at'] = $row['at'];
        $row['entry_probe'] = ['schema'=>1,'revision'=>$config['revision'],'checked_at'=>$row['at'],'state'=>'ready',
            'targets'=>array_map(fn ($t)=>['id'=>$t['id'],'source_ip'=>$ip,'status'=>'reachable'],$config['targets'])];
        return $row;
    }

    private function verifyBoundNodeHealth(ServerMachine $machine, MachineProvisionTask $task, MachineOwnedInstance $peer, int $policy, callable $read): void
    {
        \Illuminate\Support\Facades\Schema::table('v2_server', function ($table) {
            $table->string('type')->nullable();
            $table->integer('server_port')->nullable();
        });
        DB::table('v2_server')->insert(['id'=>56,'machine_id'=>$machine->id,'enabled'=>true,'type'=>'hysteria','server_port'=>8443]);
        $inventory = $this->getMockBuilder(MachineAddressInventory::class)->onlyMethods(['snapshots'])->getMock();
        $inventory->method('snapshots')->willReturnCallback(fn () => [$machine->id=>$read()]);
        $registry = $this->createMock(NodeInstanceRegistry::class);
        $report = fn ($id) => ['installation_id'=>$id,'machine_id'=>$machine->id,'last_status_at'=>time()];
        $original = $report($peer->installation_id);
        $registry->expects(self::exactly(2))->method('snapshot')->with(56)
            ->willReturn([$original], [$original, $report($task->installation_id)]);
        $health = new MachineCloudHealth($inventory,$registry);
        $resource = new MachineCloudResource(['machine_id'=>$machine->id,'installation_id'=>$task->installation_id,
            'machine_authority'=>$task->machine_authority,'public_ips'=>$task->public_ips]);
        $check = fn () => MachineFailoverOperatorPermit::pending($task->payload['pending_source'],
            fn () => $health->snapshot($resource,$task->dispatched_at));
        self::assertSame(['agent'=>'fresh','nodes'=>'waiting','ready'=>false], $check());
        $instance = new MachineOwnedInstance(['task_id'=>$task->id,'installation_id'=>$task->installation_id,
            'ip'=>$task->public_ips[0],'binary_sha256'=>str_repeat('b',64),'version'=>'v0.1.388']);
        $evidence = MachineFailoverOperatorPermit::pending($task->payload['pending_source'],
            fn () => (new MachineAcceptanceEvidence($inventory,$health))->capture($instance,\App\Models\MachineFailoverPolicy::findOrFail($policy)));
        self::assertSame([56],array_column($evidence['nodes'],'id'));
        self::assertSame($instance->ip,$evidence['ip']);
        self::assertCount(3,$evidence['first_report_times']);
        self::assertSame($evidence['first_report_times'][2],$evidence['first_ipv4_checked_at']);
    }

    private function acceptTemplateSource(MachineProvisionTask $source,array $entry,object $automation,
        \App\Models\MachineFailoverPolicy $next,ServerMachine $machine,bool $second=false): MachineProvisionTask
    {
        $pin=['service'=>$automation->service_id,'service_revision'=>$automation->service_revision,'generation'=>$automation->generation,
            'admin'=>$automation->admin_id,'id'=>$entry['id'],'revision'=>$entry['revision'],
            'template'=>hash('sha256',\App\Services\ServerMachine\Cloud\MachineIntentJson::encode($entry['policy']))];
        $plan=$next->only(['provider','region','size','image','machine_id','slot','create_ipv6'])+
            ['authorized_keys'=>[],'source_ref'=>[],'account_id'=>$source->account_id,'credential_pool'=>$source->payload['plan']['credential_pool']];
        $request=['label'=>'first-fixture','type'=>$next->size,'region'=>$next->region,'image'=>$next->image];
        $marker=$second ? 'second-fixture' : 'first-fixture';
        $task=$source->replicate()->fill(['id'=>(string)\Illuminate\Support\Str::uuid(),'request_key'=>hash('sha256',$marker),
            'payload'=>['pending_source'=>$pin,'plan'=>$plan,'request'=>$request],'marker'=>$marker,'status'=>'queued',
            'installation_id'=>str_repeat($second ? '8' : '5',32),'machine_id'=>$machine->id,'machine_authority'=>$next->machine_authority,'slot'=>$next->slot,
            'created_at'=>time()-41,'deadline_at'=>time()+1800,'evidence'=>[],'dispatched_at'=>null,'finished_at'=>null,
            'external_id'=>null,'provider_created_at'=>null,'public_ips'=>null]);
        $task->save();
        $pending=app(\App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::class);
        DB::transaction(fn()=>$pending->assertTask($task,$pin,true,true));
        try { DB::transaction(fn()=>$pending->assertTask($task,$pin,true,true)); self::fail('Duplicate task binding'); }
        catch (CloudException $e) { self::assertSame('initial_source_scope_changed',$e->getMessage()); }
        $task->update(['status'=>'awaiting_acceptance','bootstrap_state'=>'succeeded','bootstrap_at'=>time()-35,'dispatched_at'=>time()-40,
            'external_id'=>$second ? '8686' : '8484','provider_created_at'=>'2026-12-10T01:02:03Z',
            'public_ips'=>$second ? ['8.26.56.31','2606:4700::1114'] : ['8.26.56.29','2606:4700::1113']]);
        $console=new \ReflectionProperty(app(),'isRunningInConsole');
        $wasConsole=$console->getValue(app());
        try {
            $console->setValue(app(),false);
            self::assertTrue($pending->assertCallback($task));
        } finally { $console->setValue(app(),$wasConsole); }
        if ($second && isset($entry['rebind'])) {
            $task->update(['status'=>'waiting_agent']);
            $this->verifySharedTemplateReports($machine,$task,$next->id);
            $task->update(['status'=>'awaiting_acceptance']);
        }
        app(MachineAddressInventory::class)->record($machine,$task->installation_id,[
            'public_ipv4'=>$task->public_ips[0],'public_ipv6'=>$task->public_ips[1]],time(),[
            'binary_sha256'=>str_repeat('b',64),'version'=>'v0.1.388','observation_session'=>str_repeat('c',32)]);
        $provider=$this->createStub(\App\Services\ServerMachine\Cloud\ProvisionClient::class);
        $provider->method('reconcile')->willReturn(['status'=>'running']+$task->only(['external_id','provider_created_at','public_ips']));
        app()->instance(\App\Services\ServerMachine\Cloud\LinodeProvisionClient::class,$provider);
        $evidence=$this->createStub(\App\Services\ServerMachine\Cloud\MachineAcceptanceEvidence::class);
        $reports=[time()-12,time()-7];
        $evidence->method('capture')->willReturnCallback(function () use (&$reports) {
            return ['first_report_times'=>$reports,'first_ipv4_checked_at'=>time()-1,'mode'=>'agent_only'];
        });
        app()->instance(\App\Services\ServerMachine\Cloud\MachineAcceptanceEvidence::class,$evidence);
        $auto=app(\App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto::class);
        $scan=new \ReflectionMethod($auto,'scan');
        if (isset($entry['rebind'])) {
            self::assertSame('candidate_not_ready',$scan->invoke($auto,$automation));
            self::assertNull(MachineTemplateRebind::pendingDns($automation->service_id));
        }
        $reports[]=time()-2;
        self::assertNull(isset($entry['rebind']) ? $scan->invoke($auto,$automation) : $pending->advance($automation));
        self::assertSame('accepted',$task->refresh()->status);
        if ($second && isset($entry['rebind'])) $this->verifySharedTemplateReports($machine,$task,$next->id);
        return $task;
    }
}
