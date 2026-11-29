<?php

namespace Tests\Unit\Services;

use App\Console\Commands\AdvanceMachineCloud;
use App\Http\Controllers\V2\Admin\Server\MachineCloudController;
use App\Http\Routes\V2\AdminRoute;
use App\Jobs\CheckMachineCloudJob;
use App\Jobs\MachineCloudPowerJob;
use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Models\MachineCloudTask as Task;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineProvisionTask as ProvisionTask;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Node\NodeInstanceRegistry;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\LinodeClient;
use App\Services\ServerMachine\Cloud\LinodeProvisionClient;
use App\Services\ServerMachine\Cloud\MachineCandidateCleanupClient;
use App\Services\ServerMachine\Cloud\MachineCloudHealth;
use App\Services\ServerMachine\Cloud\MachineCloudService;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

class MachineCloudTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private MachineCloudService $service;
    private MachineCloudHealth $health;
    private MachineAddressInventory $inventory;
    private Account $account;
    private Resource $resource;
    private User $admin;
    private ServerMachine $machine;
    private string $instance = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpInMemoryDatabase(); $this->bindJsonResponseFactory();
        app()->instance('encrypter', new Encrypter(str_repeat('c', 32), 'AES-256-CBC'));
        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app())); Bus::fake();
        (require base_path('database/migrations/2026_11_05_170000_create_machine_cloud_tables.php'))->up();
        (require base_path('database/migrations/2026_11_06_010000_add_machine_cloud_providers.php'))->up();
        Schema::create('v2_user', function (Blueprint $table) { $table->id(); $table->boolean('is_admin'); $table->boolean('banned')->default(false); $table->timestamps(); });
        Schema::create('v2_server_machine', function (Blueprint $table) { $table->id(); $table->string('name'); $table->string('token'); $table->boolean('is_active'); $table->timestamps(); });
        Schema::create('v2_server', function (Blueprint $table) { $table->id(); $table->integer('machine_id')->nullable(); $table->boolean('enabled'); });
        $this->admin = User::query()->create(['is_admin' => true]);
        $this->machine = ServerMachine::query()->create(['name' => 'Synthetic machine', 'token' => 'synthetic-machine-token', 'is_active' => true]);
        $this->inventory = new MachineAddressInventory();
        $this->health = new MachineCloudHealth($this->inventory, new NodeInstanceRegistry());
        $this->service = new MachineCloudService(new LinodeClient(), $this->health);
        $this->account = $this->service->saveAccount(['name' => 'Synthetic Linode', 'api_token' => 'synthetic-cloud-token']);
        $this->fake(); $this->service->refreshAccount($this->account->id, 1);
        $this->resource = Resource::query()->firstOrFail();
        $this->report(); $this->fake();
    }

    private function remote(string $status = 'running'): array
    {
        return ['id' => 123, 'label' => 'Synthetic VM', 'status' => $status, 'created' => '2026-01-01T00:00:00',
            'region' => 'jp-osa', 'type' => 'g6-standard-1', 'ipv4' => ['8.8.8.8', '192.168.0.1'], 'ipv6' => '2606:4700:4700::1111/128'];
    }
    private function fake(string $status = 'running'): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use ($status) {
            if ($request->method() !== 'GET') throw new \LogicException('Unexpected provider write');
            if (str_contains($request->url(), '/instances/123')) return Http::response($this->remote($status));
            if (str_contains($request->url(), '/instances/456')) return Http::response(array_replace($this->remote($status), ['id' => 456]));
            return Http::response(['data' => [$this->remote($status)], 'pages' => 1]);
        });
    }
    private function report(?string $instance = null, ?int $at = null): void
    {
        $this->inventory->record($this->machine, $instance ?? $this->instance, ['public_ipv4' => '8.8.8.8'], $at ?? time());
    }
    private function nodeReport(array $fields, int $nodeId = 9): void
    {
        DB::table('v2_server')->updateOrInsert(['id' => $nodeId], ['machine_id' => $this->machine->id, 'enabled' => true]);
        Cache::put('node_instances:' . $nodeId, [array_replace(['machine_id' => $this->machine->id,
            'installation_id' => $this->instance, 'last_seen_at' => time()], $fields)], 300);
    }
    public static function nodeReportTypes(): array
    {
        return ['resource status' => ['last_status_at'], 'online report' => ['last_online_at'], 'traffic report' => ['last_traffic_at']];
    }
    private function bind(): void
    {
        $this->service->binding($this->resource->id, $this->resource->fresh()->revision, $this->machine->id, $this->instance);
        $this->resource->refresh();
    }
    private function historicalTask(string $status = 'queued', ?int $dispatchedAt = null): Task
    {
        $task = Task::query()->create(['resource_id' => $this->resource->id, 'admin_id' => $this->admin->id,
            'request_key' => str_repeat('b', 64), 'resource_revision' => $this->resource->revision, 'account_revision' => 1,
            'external_id' => '123', 'resource_label' => 'Synthetic VM', 'action' => 'reboot', 'status' => $status,
            'dispatched_at' => $dispatchedAt, 'deadline_at' => time() + 900, 'next_check_at' => 0]);
        $this->resource->fill(['last_task_id' => $task->id, 'active_task_id' => $status === 'queued' ? $task->id : null])->save();
        return $task;
    }
    private function assertCode(string $code, callable $work): void
    {
        try { $work(); $this->fail('Expected ' . $code); }
        catch (CloudException $error) { $this->assertSame($code, $error->getMessage()); }
    }
    public function test_accounts_are_encrypted_and_all_overviews_hide_credentials(): void
    {
        $this->assertStringNotContainsString('synthetic-cloud-token', DB::table('v2_machine_cloud_account')->value('credentials'));
        $this->assertSame('synthetic-cloud-token', $this->account->fresh()->credentials['api_token']);
        $this->assertStringNotContainsString('credentials', json_encode($this->service->overview()));
        $this->assertFalse($this->resource->auto_boot); $this->assertTrue($this->resource->manual_hold);
    }

    public function test_machine_list_cloud_summaries_are_local_read_only_and_scoped_to_full_installation(): void
    {
        $this->bind();
        $other = $this->resource->replicate();
        $other->fill(['external_id' => '456', 'label' => 'Second VM', 'installation_id' => str_repeat('b', 32),
            'status' => 'offline', 'observed_at' => time() - 400])->save();
        $this->fake();
        $summary = $this->service->listSummaries([$this->machine]);
        $rows = $summary[$this->machine->id];
        $this->assertCount(2, $rows);
        $byInstance = array_column($rows, null, 'installation_id');
        $this->assertSame('running', $byInstance[$this->instance]['status']);
        $this->assertSame('offline', $byInstance[str_repeat('b', 32)]['status']);
        $this->assertSame('jp-osa', $rows[0]['region']);
        $this->assertFalse($rows[0]['auto_boot']);
        $this->assertArrayNotHasKey('machine_authority', $rows[0]);
        $this->assertArrayNotHasKey('account_id', $rows[0]);
        $this->assertStringNotContainsString('synthetic-cloud-token', json_encode($summary));
        $this->assertSame([], $this->service->listSummaries([]));
        Http::assertNothingSent(); Bus::assertNothingDispatched();
    }

    public function test_list_summary_never_attaches_an_old_binding_to_a_new_machine_authority(): void
    {
        $this->bind();
        $this->machine->token = 'new-machine-identity'; $this->machine->save();
        $this->fake();
        $this->assertSame([], $this->service->listSummaries([$this->machine]));
        $this->resource->installation_id = null; $this->resource->save();
        $this->assertSame([], $this->service->listSummaries([$this->machine]));
        Http::assertNothingSent();
    }

    public function test_list_summary_exposes_only_its_own_latest_task_without_private_request_or_admin_fields(): void
    {
        $this->bind(); $task = $this->historicalTask(); $this->fake();
        $row = $this->service->listSummaries([$this->machine])[$this->machine->id][0];
        $this->assertSame($task->id, $row['task']['id']);
        $this->assertSame('queued', $row['task']['status']);
        $this->assertArrayNotHasKey('request_key', $row['task']);
        $this->assertArrayNotHasKey('admin_id', $row['task']);
        $task->resource_id = 999; $task->save();
        $this->assertNull($this->service->listSummaries([$this->machine])[$this->machine->id][0]['task']);
        Http::assertNothingSent();
    }

    public function test_list_summary_is_empty_before_cloud_migration(): void
    {
        Schema::drop('v2_machine_cloud_task');
        $this->fake();
        $this->assertSame([], $this->service->listSummaries([$this->machine])); Http::assertNothingSent();
    }
    public function test_blank_account_edit_keeps_token_but_disarms_policy(): void
    {
        $this->bind(); $this->resource->fill(['auto_boot' => true, 'armed' => true])->save();
        $this->service->saveAccount(['id' => $this->account->id, 'expected_revision' => $this->account->revision, 'name' => 'Renamed', 'api_token' => '']);
        $this->assertSame('synthetic-cloud-token', $this->account->fresh()->credentials['api_token']);
        $this->assertFalse($this->resource->fresh()->auto_boot);
        $this->assertCode('config_changed', fn () => $this->service->saveAccount(['id' => $this->account->id, 'expected_revision' => 1, 'name' => 'Old']));
    }
    public function test_inventory_uses_only_official_https_and_normalizes_public_ips(): void
    {
        $this->service->refreshAccount($this->account->id, 1);
        $this->assertSame(['8.8.8.8', '2606:4700:4700::1111'], $this->resource->fresh()->public_ips);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://api.linode.com/v4/linode/instances') && $r->method() === 'GET');
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }
    public function test_inventory_rejects_resource_identity_reuse(): void
    {
        $this->resource->provider_created_at = '2025-01-01T00:00:00Z'; $this->resource->save();
        $this->assertCode('identity_changed', fn () => $this->service->refreshAccount($this->account->id, 1));
        $this->assertSame('identity_changed', $this->account->fresh()->last_error);
    }
    public function test_same_resource_cannot_be_imported_from_another_account(): void
    {
        $other = $this->service->saveAccount(['name' => 'Other', 'api_token' => 'other-synthetic']);
        $this->assertCode('resource_in_use', fn () => $this->service->refreshAccount($other->id, 1));
        $this->assertSame(1, Resource::query()->count());
    }
    public function test_alias_account_import_cannot_persist_during_cleanup_guard_or_delete(): void
    {
        $alias = $this->service->saveAccount(['name' => 'Alias', 'api_token' => 'synthetic-alias-token']);
        $this->resource->delete();
        $id = '10000000-0000-4000-8000-000000000001'; $marker = 'keli-create-' . str_repeat('a', 24);
        $plan = ['provider' => 'linode', 'account_id' => $this->account->id, 'region' => 'jp-osa',
            'size' => 'g6-standard-1', 'image' => 'linode/debian12', 'authorized_keys' => []];
        $request = (new LinodeProvisionClient())->buildRequest($plan, $id, $marker, "#cloud-config\nruncmd:\n  - [true]\n");
        $at = time() - 60; $created = gmdate('Y-m-d\TH:i:s\Z', $at);
        $task = new ProvisionTask(['id' => $id, 'account_id' => $this->account->id, 'account_revision' => 1,
            'external_id' => '123', 'provider_created_at' => $created, 'dispatched_at' => $at, 'marker' => $marker,
            'public_ips' => ['8.8.8.8', '2606:4700:4700::1111'], 'payload' => ['plan' => $plan, 'request' => $request]]);
        $row = array_replace($this->remote(), ['label' => $request['label'], 'tags' => [$marker], 'image' => $plan['image'], 'created' => $created]);
        $deletes = 0;
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use ($row, &$deletes) {
            $this->assertSame(0, DB::transactionLevel());
            if ($request->method() === 'DELETE') {
                $this->assertSame('https://api.linode.com/v4/linode/instances/123', $request->url());
                $deletes++; return Http::response('{}');
            }
            $this->assertSame('GET', $request->method());
            return Http::response(str_contains($request->url(), '/instances/123') ? $row : ['data' => [$row], 'pages' => 1]);
        });
        app(MachineCandidateCleanupClient::class)->delete($task, function () use ($alias) {
            try { $this->service->refreshAccount($alias->id, 1); $this->fail('Alias import bypassed cleanup identity lock'); }
            catch (LockTimeoutException) { $this->assertSame(0, DB::transactionLevel()); }
            $this->assertSame(0, Resource::query()->count());
        });
        $this->assertSame(1, $deletes); $this->assertSame(0, Resource::query()->count());
        $this->service->refreshAccount($alias->id, 1);
        $this->assertSame($alias->id, Resource::query()->sole()->account_id);
        $this->assertNull(Resource::query()->sole()->machine_id);
        $this->assertCode('candidate_cleanup_scope_changed', fn () => app(MachineCandidateCleanupClient::class)->delete($task, function () use ($task) {
            if (Resource::query()->where('provider', 'linode')->where('external_id', $task->external_id)->exists())
                throw new CloudException('candidate_cleanup_scope_changed');
        }));
        $this->assertSame(1, $deletes);
    }

    public function test_binding_waits_for_shared_identity_lock_before_http_or_local_changes(): void
    {
        $lock = Cache::lock(MachineCandidateCleanupClient::lockKey('linode', $this->resource->external_id), 120);
        $this->assertTrue($lock->get());
        try {
            try { $this->bind(); $this->fail('Binding bypassed cleanup identity lock'); }
            catch (LockTimeoutException) {
                $this->assertNull($this->resource->fresh()->machine_id);
                $this->assertSame(0, DB::transactionLevel()); Http::assertNothingSent();
            }
        } finally { $lock->release(); }
        $this->bind();
        $this->assertSame($this->machine->id, $this->resource->machine_id);
    }

    public function test_inventory_keeps_all_identity_locks_through_page_persistence_without_http_in_sql(): void
    {
        $this->account->fill(['last_sync_at' => 0])->save();
        $keys = array_map(fn ($id) => MachineCandidateCleanupClient::lockKey('linode', $id), ['123', '456']);
        $writes = 0;
        DB::connection()->beforeExecuting(function ($query) use ($keys, &$writes) {
            if (!str_starts_with($query, 'insert into "v2_machine_cloud_resource"')
                && !str_starts_with($query, 'update "v2_machine_cloud_resource"')
                && !str_starts_with($query, 'update "v2_machine_cloud_account"')) return;
            $writes++; $this->assertSame(1, DB::transactionLevel());
            foreach ($keys as $key) {
                $contender = Cache::lock($key, 120); $acquired = $contender->get();
                if ($acquired) $contender->release();
                $this->assertFalse($acquired);
            }
        });
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function () {
            $this->assertSame(0, DB::transactionLevel());
            return Http::response(['data' => [array_replace($this->remote(), ['id' => 456]),
                array_replace($this->remote(), ['label' => 'Updated inventory label'])], 'pages' => 1]);
        });
        $this->service->refreshAccount($this->account->id, 1);
        $this->assertSame(3, $writes); $this->assertSame(2, Resource::query()->count());
        foreach ($keys as $key) {
            $contender = Cache::lock($key, 120);
            try { $this->assertTrue($contender->get()); } finally { $contender->release(); }
        }
    }

    public function test_inventory_rollback_preserves_page_atomicity_and_releases_identity_locks(): void
    {
        $this->resource->fill(['provider_created_at' => '2025-01-01T00:00:00Z'])->save();
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['data' => [array_replace($this->remote(), ['id' => 456]), $this->remote()], 'pages' => 1]));
        $this->assertCode('identity_changed', fn () => $this->service->refreshAccount($this->account->id, 1));
        $this->assertFalse(Resource::query()->where('external_id', '456')->exists());
        $this->assertSame(0, DB::transactionLevel());
        foreach (['123', '456'] as $id) {
            $contender = Cache::lock(MachineCandidateCleanupClient::lockKey('linode', $id), 120);
            try { $this->assertTrue($contender->get()); } finally { $contender->release(); }
        }
    }

    private function cleanupImportIntent(string $provider = 'linode', string $externalId = '123'): array
    {
        (require base_path('database/migrations/2026_11_05_220000_create_machine_provision_tasks.php'))->up();
        (require base_path('database/migrations/2026_11_07_180000_create_machine_failover_native_journal.php'))->up();
        $this->resource->delete();
        $account = $provider === 'linode' ? $this->account : $this->service->saveAccount([
            'name' => 'Other provider', 'provider' => $provider, 'api_token' => 'synthetic-other-provider']);
        $task = ProvisionTask::query()->create(['id' => '10000000-0000-4000-8000-000000000001',
            'request_key' => str_repeat('a', 64), 'admin_id' => $this->admin->id, 'account_id' => $account->id,
            'account_revision' => 1, 'machine_id' => $this->machine->id, 'machine_authority' => str_repeat('b', 64),
            'plan_hash' => str_repeat('c', 64), 'slot' => 'cleanup:test', 'installation_id' => str_repeat('d', 32),
            'callback_hash' => str_repeat('e', 64), 'marker' => 'keli-create-' . str_repeat('f', 24),
            'payload' => ['plan' => ['provider' => $provider]], 'status' => 'waiting_ipv4_probe',
            'external_id' => $externalId, 'provider_created_at' => '2026-01-01T00:00:00Z', 'dispatched_at' => time() - 60,
            'deadline_at' => time() + 600, 'public_ips' => ['8.8.8.8']]);
        $attempt = Attempt::query()->create(['id' => '20000000-0000-4000-8000-000000000001', 'execution_member_id' => 1,
            'ordinal' => 1, 'request_id' => str_repeat('a', 32), 'task_id' => $task->id, 'account_id' => $account->id,
            'account_revision' => 1, 'reserved_cents' => 0, 'status' => 'dispatched',
            'payload' => ['candidate_retry' => ['state' => 'observing', 'failures' => 0]]]);
        return [$task, $attempt];
    }

    public static function reservedCleanupImports(): array
    {
        return [
            'pending' => ['waiting_ipv4_probe', 'dispatched', 'confirming', true],
            'review' => ['needs_review', 'retained', 'confirming', true],
            'cancelled' => ['cancelled', 'cancelled', 'confirming', true],
            'accepted' => ['accepted', 'completed', 'confirming', true],
            'historical cleaned' => ['failed', 'cleaned', 'confirmed', true],
            'cleaned without dispatch field' => ['failed', 'cleaned', 'confirmed', false],
        ];
    }

    #[DataProvider('reservedCleanupImports')]
    public function test_cleanup_intent_written_during_inventory_blocks_stale_alias_import(
        string $taskStatus, string $attemptStatus, string $journalState, bool $dispatched): void
    {
        [$task, $attempt] = $this->cleanupImportIntent();
        $alias = $this->service->saveAccount(['name' => 'Alias inventory', 'api_token' => 'synthetic-alias']);
        $checks = 0; $key = MachineCandidateCleanupClient::lockKey('linode', '123');
        DB::connection()->beforeExecuting(function ($query) use ($key, &$checks) {
            if (!str_contains($query, 'from "v2_machine_provision_task"') || !str_contains($query, '"external_id" = ?')) return;
            $checks++; $this->assertSame(0, DB::transactionLevel());
            $contender = Cache::lock($key, 120); $acquired = $contender->get();
            if ($acquired) $contender->release();
            $this->assertFalse($acquired);
        });
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use ($task, $attempt, $taskStatus, $attemptStatus, $journalState, $dispatched) {
            $this->assertSame('GET', $request->method()); $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(0, Resource::query()->count());
            $task->fill(['status' => $taskStatus])->save();
            $attempt->fill(['status' => $attemptStatus, 'payload' => ['candidate_retry' => ['state' => $journalState]
                + ($dispatched ? ['delete_dispatched_at' => time()] : [])]])->save();
            return Http::response(['data' => [array_replace($this->remote(), ['id' => 456]), $this->remote()], 'pages' => 1]);
        });
        $this->assertCode('candidate_cleanup_reserved', fn () => $this->service->refreshAccount($alias->id, 1));
        $this->assertSame(2, $checks); $this->assertSame(0, Resource::query()->count());
        $this->assertSame('candidate_cleanup_reserved', $alias->fresh()->last_error);
        $this->assertSame($attemptStatus, $attempt->fresh()->status); $this->assertSame($taskStatus, $task->fresh()->status);
        $this->assertNull($alias->fresh()->last_sync_at); Http::assertSentCount(1);
        $contender = Cache::lock($key, 120);
        try { $this->assertTrue($contender->get()); } finally { $contender->release(); }
    }

    public static function nonReservedCleanupImports(): array
    {
        return [['observing'], ['failed_without_intent'], ['no_attempt'], ['other_provider'], ['other_external_id']];
    }

    #[DataProvider('nonReservedCleanupImports')]
    public function test_import_is_not_blocked_by_task_status_or_unrelated_cleanup_identity(string $case): void
    {
        [$task, $attempt] = $this->cleanupImportIntent($case === 'other_provider' ? 'digitalocean' : 'linode',
            $case === 'other_external_id' ? '999' : '123');
        if ($case === 'failed_without_intent') $task->fill(['status' => 'failed'])->save();
        if ($case === 'no_attempt') $attempt->delete();
        if (in_array($case, ['other_provider', 'other_external_id'], true)) $attempt->fill([
            'payload' => ['candidate_retry' => ['state' => 'confirming', 'delete_dispatched_at' => time()]]])->save();
        $this->service->refreshAccount($this->account->id, 1);
        $this->assertSame('123', Resource::query()->sole()->external_id); Http::assertSentCount(1);
    }

    public function test_import_remains_compatible_before_provision_or_native_journal_migrations(): void
    {
        $this->assertFalse(Schema::hasTable('v2_machine_provision_task'));
        $this->service->refreshAccount($this->account->id, 1);
        (require base_path('database/migrations/2026_11_05_220000_create_machine_provision_tasks.php'))->up();
        $this->assertFalse(Schema::hasTable('v2_machine_failover_attempt'));
        $this->service->refreshAccount($this->account->id, 1);
        $this->assertSame(1, Resource::query()->count()); Http::assertSentCount(2);
    }

    public function test_binding_requires_full_fresh_instance_and_matching_explicit_public_ip(): void
    {
        $this->assertCode('invalid_binding', fn () => $this->service->binding($this->resource->id, 1, $this->machine->id, 'aaaaaaaa'));
        $this->assertCode('source_unavailable', fn () => $this->service->binding($this->resource->id, 1, $this->machine->id, str_repeat('e', 32)));
        $this->report(null, time() - 181);
        $this->assertCode('source_unavailable', fn () => $this->bind());
        $this->report(); $this->bind();
        $this->assertSame($this->instance, $this->resource->installation_id);
        $this->assertStringNotContainsString('machine_authority', $this->resource->toJson());
    }
    public function test_an_instance_cannot_bind_two_cloud_resources(): void
    {
        $this->bind();
        $other = Resource::query()->create(['account_id' => $this->account->id, 'external_id' => '456',
            'provider_created_at' => $this->resource->provider_created_at, 'label' => 'Second VM', 'status' => 'running', 'region' => 'jp-osa', 'size' => 'g6-standard-1', 'public_ips' => [], 'observed_at' => time()]);
        $other->refresh();
        $this->assertCode('instance_in_use', fn () => $this->service->binding($other->id, $other->revision, $this->machine->id, $this->instance));
    }
    public function test_unfinished_legacy_power_record_keeps_binding_and_account_changes_locked(): void
    {
        $this->historicalTask();
        $this->assertCode('task_active', fn () => $this->service->binding($this->resource->id, $this->resource->revision, null, null));
        $this->assertCode('task_active', fn () => $this->service->saveAccount(['id' => $this->account->id, 'expected_revision' => 1, 'name' => 'Busy']));
    }

    public function test_archived_power_messages_and_legacy_command_are_inert(): void
    {
        $task = $this->historicalTask();
        $watched = $this->resource->replicate()->fill(['external_id' => '456', 'last_task_id' => null,
            'active_task_id' => null, 'auto_boot' => true, 'armed' => true, 'next_check_at' => 0]);
        $watched->save();
        $before = [$task->fresh()->getAttributes(), $watched->fresh()->getAttributes()];
        (new MachineCloudPowerJob($task->id))->handle();
        (new CheckMachineCloudJob($watched->id, $watched->revision))->handle();

        $command = new AdvanceMachineCloud();
        $command->setLaravel(app());
        $output = new BufferedOutput();
        $this->assertSame(0, $command->run(new ArrayInput([]), $output));
        $this->assertSame(['tasks' => 0, 'checks' => 0], json_decode($output->fetch(), true));
        $this->assertSame($before, [$task->fresh()->getAttributes(), $watched->fresh()->getAttributes()]);
        $this->assertSame('queued', $this->service->overview()['tasks']->firstWhere('id', $task->id)->status);
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_retired_power_api_refuses_old_clients_without_writes(): void
    {
        config(['app.key' => 'synthetic-app-key', 'app.secure_path' => 'admin']);
        $router = new Router(new Dispatcher(app()), app());
        (new AdminRoute())->map($router);
        $routes = collect($router->getRoutes()->getRoutes());
        $controller = new MachineCloudController();
        foreach (['policy', 'power', 'cancel'] as $action) {
            $route = $routes->first(fn ($route) => str_ends_with($route->uri(), '/server/machine/cloud/' . $action));
            $this->assertNotNull($route);
            $this->assertContains('admin', $route->gatherMiddleware());
            $request = Request::create('/' . $route->uri(), 'POST');
            $request->setUserResolver(fn () => $this->admin);
            $response = $controller->{$route->getActionMethod()}($request);
            $this->assertSame(410, $response->getStatusCode());
            $this->assertSame('machine_power_retired', $response->getData(true)['message']);
        }
        $this->assertTrue($routes->contains(fn ($route) => str_ends_with($route->uri(), '/server/machine/cloud/provision/cancel')));
        $this->assertSame(0, Task::query()->count());
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }


    #[DataProvider('nodeReportTypes')]
    public function test_fresh_node_report_types_are_all_valid_recovery_evidence(string $field): void
    {
        $this->bind(); $this->nodeReport([$field => time(), 'online_users' => 0]);
        $this->assertSame(['agent' => 'fresh', 'nodes' => 'fresh', 'ready' => true], $this->health->snapshot($this->resource));
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_generic_node_poll_or_heartbeat_alone_does_not_prove_recovery(): void
    {
        $this->bind(); $this->nodeReport(['last_config_at' => time(), 'last_heartbeat_at' => time()]);
        $this->assertSame(['agent' => 'fresh', 'nodes' => 'waiting', 'ready' => false], $this->health->snapshot($this->resource));
    }

    #[DataProvider('nodeReportTypes')]
    public function test_node_evidence_must_respect_the_existing_node_freshness_window(string $field): void
    {
        $this->bind();
        $this->nodeReport([$field => time() - min(180, \App\Services\UserOnlineService::nodeDataExpirySeconds()) - 1]);
        $this->assertFalse($this->health->snapshot($this->resource)['ready']);
    }

    #[DataProvider('nodeReportTypes')]
    public function test_new_poll_does_not_make_pre_dispatch_node_evidence_fresh_again(string $field): void
    {
        $this->bind(); $after = time() - 10;
        foreach ([$after - 1, $after] as $at) {
            $this->nodeReport([$field => $at]);
            $this->assertFalse($this->health->snapshot($this->resource, $after)['ready']);
        }
        $this->nodeReport([$field => $after + 1]);
        $this->assertTrue($this->health->snapshot($this->resource, $after)['ready']);
    }

    public function test_future_or_malformed_field_does_not_hide_another_valid_report(): void
    {
        $this->bind(); $this->nodeReport(['last_status_at' => time() + 3600, 'last_online_at' => 'invalid', 'last_traffic_at' => time()]);
        $this->assertTrue($this->health->snapshot($this->resource)['ready']);
    }

    public function test_future_malformed_or_missing_reports_do_not_prove_recovery(): void
    {
        $this->bind();
        foreach ([time() + 3600, 'invalid', 0, -1, null] as $at) {
            $this->nodeReport(['last_status_at' => $at, 'last_online_at' => $at, 'last_traffic_at' => $at]);
            $this->assertFalse($this->health->snapshot($this->resource)['ready']);
        }
    }

    public function test_online_or_traffic_evidence_never_crosses_machine_or_installation_identity(): void
    {
        $this->bind();
        foreach ([['machine_id' => $this->machine->id + 1], ['installation_id' => null],
            ['installation_id' => substr($this->instance, 0, 8)], ['installation_id' => str_repeat('d', 32)]] as $identity) {
            $this->nodeReport($identity + ['last_online_at' => time(), 'last_traffic_at' => time()]);
            $this->assertFalse($this->health->snapshot($this->resource)['ready']);
        }
    }

    public function test_every_enabled_bound_node_needs_its_own_report(): void
    {
        $this->bind(); $this->nodeReport(['last_online_at' => time()], 9); $this->nodeReport([], 10);
        $this->assertFalse($this->health->snapshot($this->resource)['ready']);
        $this->nodeReport(['last_traffic_at' => time()], 10);
        $this->assertTrue($this->health->snapshot($this->resource)['ready']);
        $this->nodeReport([], 10); DB::table('v2_server')->where('id', 10)->update(['enabled' => false]);
        $this->assertTrue($this->health->snapshot($this->resource)['ready']);
    }

    public function test_replica_bound_nodes_cannot_borrow_another_machines_report(): void
    {
        $this->bind();
        Schema::create('v2_server_machine_binding', function (Blueprint $table) { $table->integer('machine_id'); $table->integer('server_id'); });
        $this->nodeReport(['last_online_at' => time()], 10);
        DB::table('v2_server')->where('id', 10)->update(['machine_id' => $this->machine->id + 1]);
        DB::table('v2_server_machine_binding')->insert(['machine_id' => $this->machine->id, 'server_id' => 10]);
        $this->assertTrue($this->health->snapshot($this->resource)['ready']);
        Cache::put('node_instances:10', [['machine_id' => $this->machine->id + 1, 'installation_id' => $this->instance,
            'last_seen_at' => time(), 'last_online_at' => time()]], 300);
        $this->assertFalse($this->health->snapshot($this->resource)['ready']);
    }

    public function test_node_business_reports_cannot_replace_missing_or_pre_dispatch_agent_evidence(): void
    {
        $this->bind(); $this->nodeReport(['last_traffic_at' => time()]); $after = time() - 10;
        $this->report(null, $after); $this->assertFalse($this->health->snapshot($this->resource, $after)['ready']);
        $this->report(null, time() - 181); $this->assertFalse($this->health->snapshot($this->resource)['ready']);
        $this->report(); $this->assertTrue($this->health->snapshot($this->resource)['ready']);
    }
    public function test_observed_peer_does_not_prove_agent_identity_or_recovery(): void
    {
        $this->bind(); $this->inventory->record($this->machine, $this->instance, ['panel_seen' => '8.8.8.8'], time());
        $this->assertSame('address_mismatch', $this->health->snapshot($this->resource)['agent']);
    }
    public function test_reports_from_dispatch_second_are_not_new_recovery_evidence(): void
    {
        $this->bind(); $this->assertFalse($this->health->snapshot($this->resource, time())['ready']);
        $this->assertTrue($this->health->snapshot($this->resource, time() - 1)['ready']);
    }
    public function test_recovery_verification_only_releases_dns_after_live_matching_reports(): void
    {
        $this->bind(); $this->resource->dns_hold = true; $this->resource->save();
        $this->assertCode('reports_pending', fn () => $this->service->verifyRecovery($this->resource->id, $this->resource->revision));
        $this->assertTrue($this->resource->fresh()->dns_hold);
        $this->historicalTask('failed', time() - 60);
        $this->report(null, time() - 181);
        $this->assertCode('reports_pending', fn () => $this->service->verifyRecovery($this->resource->id, $this->resource->revision));
        $this->report(); $this->service->verifyRecovery($this->resource->id, $this->resource->revision);
        $this->assertFalse($this->resource->fresh()->dns_hold); Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }
    public function test_delete_removes_local_account_only_and_refuses_bound_account(): void
    {
        $this->bind(); $this->assertCode('account_in_use', fn () => $this->service->deleteAccount($this->account->id, 1));
        $this->service->binding($this->resource->id, $this->resource->revision, null, null); $this->fake();
        $this->service->deleteAccount($this->account->id, 1); $this->assertSame(0, Resource::query()->count()); Http::assertNothingSent();
    }
    public function test_provider_errors_never_expose_response_bodies_or_follow_redirects(): void
    {
        foreach ([302 => 'provider_rejected', 403 => 'provider_forbidden', 429 => 'provider_rate_limited', 503 => 'provider_unavailable'] as $status => $code) {
            Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
            Http::fake(['*' => Http::response(['secret' => 'private-body'], $status, ['Location' => 'http://127.0.0.1'])]);
            $this->assertCode($code, fn () => (new LinodeClient())->instance($this->account, '123'));
        }
    }
    public function test_invalid_resource_path_is_rejected_before_provider_lookup(): void
    {
        $this->assertCode('invalid_resource', fn () => (new LinodeClient())->instance($this->account, '../other'));
        Http::assertNothingSent();
    }


    public function test_non_admin_cannot_read_accounts_or_resources(): void
    {
        $request = Request::create('/cloud', 'GET'); $request->setUserResolver(fn () => new User(['is_admin' => false]));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        (new MachineCloudController())->fetch($request, $this->service);
    }
}
