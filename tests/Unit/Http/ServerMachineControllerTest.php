<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Controllers\V2\Server\MachineController;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Models\ServerTlsCertificate;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Services\ServerService;
use App\Support\Setting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidatorFactory;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class ServerMachineControllerTest extends TestCase
{
    use InteractsWithInMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpInMemoryDatabase();
        app()->instance('db.schema', $this->database->getConnection()->getSchemaBuilder());
        $this->bindJsonResponseFactory();
        $this->bindValidatorFactory();
        $this->createTables();
        $this->resetServerServiceSchemaCache();
    }

    public function test_nodes_response_includes_subscription_proxy_config_for_enabled_machine(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 'answer/land',
            'server_pull_interval' => 60,
            'server_push_interval' => 60,
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
            'subscription_proxy_https_port' => 443,
            'subscription_proxy_http_port' => 80,
            'subscription_proxy_cert_file' => '/etc/v2node/subproxy/fullchain.pem',
            'subscription_proxy_key_file' => '/etc/v2node/subproxy/key.pem',
            'subscription_proxy_challenge_dir' => '/etc/v2node/subproxy/challenges',
            'subscription_proxy_allow_http_fallback' => false,
            'subscription_proxy_max_response_bytes' => 10485760,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_https_port' => 8443,
            'subproxy_http_port' => 8080,
            'subproxy_cert_domain' => '203.0.113.10',
        ])->save();
        $machine = $machine->fresh();
        $server = $this->createServer(['machine_id' => $machine->id]);
        $this->assertTrue((bool) admin_setting('subscription_proxy_enable', false));
        $this->assertTrue((bool) ServerMachine::find($machine->id)?->getAttribute('subproxy_enabled'));

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token']
        ));
        $payload = $response->getData(true);

        $this->assertSame($server->id, $payload['nodes'][0]['id']);
        $proxy = $payload['agent']['subscription_proxy'];
        $this->assertTrue($proxy['enabled']);
        $this->assertSame('panel-a', $proxy['site_id']);
        $this->assertSame('https://panel.example.test', $proxy['upstream_base_url']);
        $this->assertSame('sub/panel-a', $proxy['subscribe_path']);
        $this->assertSame('0.0.0.0:8443', $proxy['https_listen']);
        $this->assertSame('0.0.0.0:8080', $proxy['http_listen']);
        $this->assertSame('203.0.113.10', $proxy['certificate_domain']);
        $this->assertSame('/etc/v2node/subproxy/challenges', $proxy['challenge_dir']);
        $this->assertSame('/etc/v2node/subproxy/fullchain.pem', $proxy['cert_file']);
        $this->assertSame('/etc/v2node/subproxy/key.pem', $proxy['key_file']);
    }

    public function test_nodes_response_includes_website_proxy_profile_without_subscription_profile(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => false,
            'website_proxy_enable' => false,
            'website_proxy_path_prefix' => '/shop',
            'subscription_proxy_https_port' => 443,
            'subscription_proxy_http_port' => 80,
            'subscription_proxy_cert_file' => '/etc/v2node/subproxy/fullchain.pem',
            'subscription_proxy_key_file' => '/etc/v2node/subproxy/key.pem',
            'website_proxy_max_request_body_bytes' => 67108864,
            'website_proxy_max_response_bytes' => 134217728,
            'subscription_proxy_challenge_dir' => '/etc/v2node/subproxy/challenges',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => false,
            'webproxy_enabled' => true,
            'webproxy_path_prefix' => '/checkout',
            'subproxy_cert_domain' => '203.0.113.10',
        ])->save();
        $machine = $machine->fresh();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token']
        ));
        $payload = $response->getData(true);
        $proxy = $payload['agent']['subscription_proxy'];

        $this->assertTrue($proxy['enabled']);
        $this->assertSame([], $proxy['profiles']);
        $this->assertArrayNotHasKey('site_id', $proxy);
        $this->assertSame('0.0.0.0:443', $proxy['https_listen']);
        $this->assertSame('203.0.113.10', $proxy['certificate_domain']);
        $this->assertSame('/etc/v2node/subproxy/fullchain.pem', $proxy['cert_file']);
        $this->assertSame('/etc/v2node/subproxy/key.pem', $proxy['key_file']);
        $this->assertSame(67108864, $proxy['website_max_request_body_bytes']);
        $this->assertSame(134217728, $proxy['website_max_response_bytes']);
        $this->assertSame([
            [
                'site_id' => 'panel.example.test',
                'upstream_base_url' => 'https://panel.example.test',
                'path_prefix' => '/',
            ],
        ], $proxy['website_profiles']);
    }

    public function test_nodes_response_automatically_targets_active_site_primary_domain(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => false,
            'website_proxy_enable' => true,
        ]);

        $site = Site::create([
            'code' => 'branch-a',
            'name' => 'Branch A',
            'status' => Site::STATUS_ACTIVE,
            'is_default' => false,
        ]);
        $fallbackDomain = SiteDomain::create([
            'site_id' => $site->id,
            'domain' => 'fallback.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => false,
        ]);
        SiteDomain::create([
            'site_id' => $site->id,
            'domain' => 'branch-a.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => true,
        ]);
        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'webproxy_enabled' => true,
            'webproxy_site_domain_id' => $fallbackDomain->id,
            'webproxy_bindings' => [
                ['site_domain_id' => $fallbackDomain->id, 'https_port' => 9443],
            ],
        ])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token']
        ));
        $proxy = $response->getData(true)['agent']['subscription_proxy'];

        $this->assertSame('panel.example.test', $proxy['website_profiles'][0]['site_id']);
        $this->assertSame([], $proxy['profiles']);
        $this->assertSame([
            [
                'https_listen' => '0.0.0.0:8443',
                'website_profiles' => [[
                    'site_id' => 'branch-a',
                    'upstream_base_url' => 'https://branch-a.example.test',
                    'path_prefix' => '/',
                ]],
            ],
        ], $proxy['website_listeners']);
    }

    public function test_nodes_response_includes_all_active_sites_and_one_domain_per_site(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => true,
            'website_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $siteA = Site::create([
            'code' => 'branch-a',
            'name' => 'Branch A',
            'status' => Site::STATUS_ACTIVE,
            'is_default' => false,
        ]);
        SiteDomain::create([
            'site_id' => $siteA->id,
            'domain' => 'branch-a.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => true,
        ]);
        SiteDomain::create([
            'site_id' => $siteA->id,
            'domain' => 'branch-a-alt.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => false,
        ]);
        $siteB = Site::create([
            'code' => 'branch-b',
            'name' => 'Branch B',
            'status' => Site::STATUS_ACTIVE,
            'is_default' => false,
        ]);
        SiteDomain::create([
            'site_id' => $siteB->id,
            'domain' => 'branch-b-disabled.example.test',
            'status' => SiteDomain::STATUS_DISABLED,
            'is_primary' => true,
        ]);
        SiteDomain::create([
            'site_id' => $siteB->id,
            'domain' => 'branch-b.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => false,
        ]);
        $inactiveSite = Site::create([
            'code' => 'branch-off',
            'name' => 'Branch Off',
            'status' => Site::STATUS_DISABLED,
            'is_default' => false,
        ]);
        SiteDomain::create([
            'site_id' => $inactiveSite->id,
            'domain' => 'branch-off.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => true,
        ]);
        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'webproxy_enabled' => true,
            'subproxy_https_port' => 443,
            'webproxy_bindings' => [],
        ])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token']
        ));
        $proxy = $response->getData(true)['agent']['subscription_proxy'];

        $this->assertSame('panel-a', $proxy['profiles'][0]['site_id']);
        $this->assertSame('panel-a', $proxy['website_profiles'][0]['site_id']);
        $this->assertSame([
            [
                'https_listen' => '0.0.0.0:8443',
                'website_profiles' => [[
                    'site_id' => 'branch-a',
                    'upstream_base_url' => 'https://branch-a.example.test',
                    'path_prefix' => '/',
                ]],
            ],
            [
                'https_listen' => '0.0.0.0:8444',
                'website_profiles' => [[
                    'site_id' => 'branch-b',
                    'upstream_base_url' => 'https://branch-b.example.test',
                    'path_prefix' => '/',
                ]],
            ],
        ], $proxy['website_listeners']);
    }

    public function test_nodes_response_skips_sites_without_active_domain_but_keeps_main_website(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => false,
            'website_proxy_enable' => true,
        ]);

        $site = Site::create([
            'code' => 'branch-a',
            'name' => 'Branch A',
            'status' => Site::STATUS_ACTIVE,
            'is_default' => false,
        ]);
        SiteDomain::create([
            'site_id' => $site->id,
            'domain' => 'branch-a.example.test',
            'status' => SiteDomain::STATUS_DISABLED,
            'is_primary' => true,
        ]);
        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill(['webproxy_enabled' => true])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token']
        ));
        $proxy = $response->getData(true)['agent']['subscription_proxy'];

        $this->assertTrue($proxy['enabled']);
        $this->assertSame('panel.example.test', $proxy['website_profiles'][0]['site_id']);
        $this->assertSame([], $proxy['website_listeners']);
    }
    public function test_nodes_response_reuses_subscription_proxy_certificate_for_website_proxy(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 'answer/land',
            'subscription_proxy_enable' => true,
            'website_proxy_enable' => true,
            'website_proxy_path_prefix' => '/',
            'subscription_proxy_site_id' => 'panel-a',
            'subscription_proxy_https_port' => 443,
            'subscription_proxy_http_port' => 80,
            'subscription_proxy_cert_file' => '/etc/v2node/subproxy/fullchain.pem',
            'subscription_proxy_key_file' => '/etc/v2node/subproxy/key.pem',
            'subscription_proxy_challenge_dir' => '/etc/v2node/subproxy/challenges',
        ]);

        $site = Site::create([
            'code' => 'branch-a',
            'name' => 'Branch A',
            'status' => Site::STATUS_ACTIVE,
            'is_default' => false,
        ]);
        SiteDomain::create([
            'site_id' => $site->id,
            'domain' => 'branch-a.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => true,
        ]);
        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'webproxy_enabled' => true,
            'subproxy_https_port' => 8443,
            'subproxy_http_port' => 8080,
            'subproxy_cert_domain' => '203.0.113.10',
        ])->save();
        $machine = $machine->fresh();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token']
        ));
        $payload = $response->getData(true);
        $proxy = $payload['agent']['subscription_proxy'];

        $this->assertTrue($proxy['enabled']);
        $this->assertSame('panel-a', $proxy['profiles'][0]['site_id']);
        $this->assertSame('panel-a', $proxy['website_profiles'][0]['site_id']);
        $this->assertSame('/', $proxy['website_profiles'][0]['path_prefix']);
        $this->assertSame('0.0.0.0:8443', $proxy['https_listen']);
        $this->assertSame('/etc/v2node/subproxy/fullchain.pem', $proxy['cert_file']);
        $this->assertSame('/etc/v2node/subproxy/key.pem', $proxy['key_file']);
        $this->assertSame('0.0.0.0:8444', $proxy['website_listeners'][0]['https_listen']);
    }

    public function test_nodes_response_disables_subscription_proxy_when_machine_is_not_bound(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => true,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => false,
        ])->save();
        $machine = $machine->fresh();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token']
        ));
        $payload = $response->getData(true);

        $this->assertSame(['enabled' => false], $payload['agent']['subscription_proxy']);
    }

    public function test_nodes_response_for_inactive_machine_returns_empty_shutdown_config(): void
    {
        $this->bindSettings([
            'server_pull_interval' => 60,
            'server_push_interval' => 60,
            'subscription_proxy_enable' => true,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-offline',
            'token' => 'machine-token',
            'is_active' => false,
        ]);
        $this->createServer(['machine_id' => $machine->id]);

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token']
        ));
        $payload = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $payload['nodes']);
        $this->assertSame(['enabled' => false], $payload['agent']['subscription_proxy']);
        $this->assertFalse($payload['machine']['is_active']);
    }

    public function test_nodes_response_uses_current_request_ip_for_legacy_auto_certificate_domain(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 's',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
            'subscription_proxy_https_port' => 443,
            'subscription_proxy_http_port' => 80,
            'subscription_proxy_cert_file' => '/etc/v2node/subproxy/fullchain.pem',
            'subscription_proxy_key_file' => '/etc/v2node/subproxy/key.pem',
            'subscription_proxy_challenge_dir' => '/etc/v2node/subproxy/challenges',
            'subscription_proxy_allow_http_fallback' => false,
            'subscription_proxy_max_response_bytes' => 10485760,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_domain' => '172.104.189.93',
            'subproxy_cert_state' => [
                'provider' => 'zerossl',
                'certificate_id' => 'cert-old',
                'domain' => '172.104.189.93',
                'status' => 'draft',
            ],
        ])->save();
        $machine = $machine->fresh();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token'],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);

        $proxy = $payload['agent']['subscription_proxy'];
        $this->assertTrue($proxy['enabled']);
        $this->assertSame('198.51.100.20', $proxy['certificate_domain']);
    }

    public function test_nodes_response_prefers_existing_auto_ipv4_when_request_ip_is_ipv6(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 's',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_state' => [
                'provider' => 'zerossl',
                'certificate_id' => 'cert-1',
                'domain' => '2.56.116.39',
                'domain_source' => 'auto',
                'status' => 'pending_validation',
            ],
        ])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token'],
            [],
            [],
            ['REMOTE_ADDR' => '2607:f358:1a:e::d4d9:5831']
        ));
        $payload = $response->getData(true);

        $proxy = $payload['agent']['subscription_proxy'];
        $this->assertTrue($proxy['enabled']);
        $this->assertSame('2.56.116.39', $proxy['certificate_domain']);
    }

    public function test_nodes_response_prefers_last_reported_public_ipv4_when_request_ip_is_ipv6(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 's',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'load_status' => [
                'ip' => [
                    'public_ipv4' => '2.56.116.39',
                ],
            ],
        ])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token'],
            [],
            [],
            ['REMOTE_ADDR' => '2607:f358:1a:e::d4d9:5831']
        ));
        $payload = $response->getData(true);

        $proxy = $payload['agent']['subscription_proxy'];
        $this->assertTrue($proxy['enabled']);
        $this->assertSame('2.56.116.39', $proxy['certificate_domain']);
    }

    public function test_nodes_response_keeps_active_auto_certificate_domain_across_multiple_public_ips(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 's',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_state' => [
                'provider' => 'zerossl',
                'certificate_id' => 'cert-1',
                'domain' => '139.28.232.249',
                'domain_source' => 'auto',
                'status' => 'pending_validation',
            ],
            'load_status' => [
                'ip' => [
                    'public_ipv4' => '2.56.116.39',
                ],
            ],
        ])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token'],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);

        $proxy = $payload['agent']['subscription_proxy'];
        $this->assertTrue($proxy['enabled']);
        $this->assertSame('139.28.232.249', $proxy['certificate_domain']);
    }

    public function test_nodes_response_prefers_reported_public_ipv4_over_transient_request_ipv4(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 's',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'load_status' => [
                'ip' => [
                    'public_ipv4' => '2.56.116.39',
                ],
            ],
        ])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token'],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);

        $proxy = $payload['agent']['subscription_proxy'];
        $this->assertTrue($proxy['enabled']);
        $this->assertSame('2.56.116.39', $proxy['certificate_domain']);
    }

    public function test_status_persists_machine_ip_and_network_metrics(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'cpu' => 12.5,
                    'mem' => ['total' => 1024, 'used' => 512],
                    'swap' => ['total' => 2048, 'used' => 256],
                    'disk' => ['total' => 4096, 'used' => 1024],
                    'net' => [
                        'rx_bytes' => 1000,
                        'tx_bytes' => 2000,
                        'rx_rate' => 12.3,
                        'tx_rate' => 45.6,
                    ],
                    'ip' => [
                        'public_ipv4' => '172.104.189.93',
                        'local' => ['172.104.189.93'],
                    ],
                    'system' => [
                        'hostname' => 'edge-a',
                        'os' => 'linux',
                        'arch' => 'amd64',
                    ],
                    'version' => 'v0.3.8',
                    'uptime' => 12345,
                    'mieru_port_forward' => [
                        'enabled' => true,
                        'expected_rules' => [['spec' => 'udp dpt:11112 redirect']],
                    ],
                    'metrics' => [
                        'user_delta' => [
                            'kelinode_user_delta_native_apply_success_total' => 3,
                        ],
                        'keli_core_rs' => [
                            'keli_core_user_delta_apply_total' => 3,
                        ],
                        'native_core_gray_health' => [
                            'mode' => 'native_delta',
                            'metrics_available' => true,
                        ],
                    ],
                    'node_failures' => [
                        [
                            'api_host' => 'https://panel.example.test',
                            'node_id' => 51,
                            'machine_id' => $machine->id,
                            'node_type' => 'v2node',
                            'error' => 'user_delta request failed: 403 Forbidden',
                        ],
                    ],
                ],
            ],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['data']);

        $fresh = ServerMachine::find($machine->id);
        $status = $fresh?->load_status ?? [];
        $this->assertSame('172.104.189.93', $status['ip']['public_ipv4'] ?? null);
        $this->assertSame('198.51.100.20', $status['ip']['panel_seen'] ?? null);
        $this->assertSame(12.3, $status['net']['rx_rate'] ?? null);
        $this->assertSame('edge-a', $status['system']['hostname'] ?? null);
        $this->assertSame('native_delta', $status['metrics']['native_core_gray_health']['mode'] ?? null);
        $this->assertSame(3, $status['metrics']['keli_core_rs']['keli_core_user_delta_apply_total'] ?? null);
        $this->assertSame(true, $status['mieru_port_forward']['enabled'] ?? null);
        $this->assertSame(51, $status['node_failures'][0]['node_id'] ?? null);
        $this->assertSame('user_delta request failed: 403 Forbidden', $status['node_failures'][0]['error'] ?? null);

        $history = ServerMachineLoadHistory::query()->where('machine_id', $machine->id)->first();
        $this->assertSame('172.104.189.93', $history?->load_status['ip']['public_ipv4'] ?? null);
        $this->assertSame(45.6, $history?->load_status['net']['tx_rate'] ?? null);
        $this->assertSame('native_delta', $history?->load_status['metrics']['native_core_gray_health']['mode'] ?? null);
        $this->assertSame(true, $history?->load_status['mieru_port_forward']['enabled'] ?? null);
        $this->assertSame(51, $history?->load_status['node_failures'][0]['node_id'] ?? null);
    }

    public function test_status_derives_entry_observations_from_authenticated_reports_without_trusting_client_deltas(): void
    {
        $now = now()->timestamp;
        $runtime = ['core_mode' => 'embedded', 'observation' => ['schema' => 1, 'session' => str_repeat('a', 32),
            'pid' => 10, 'started_at' => $now - 1000, 'uptime_seconds' => 1000]];
        $machine = ServerMachine::create(['name' => 'synthetic-entry', 'token' => 'machine-token', 'is_active' => false,
            'load_status' => ['updated_at' => $now - 60, 'runtime' => $runtime,
                'metrics' => ['keli_core_rs' => ['keli_core_tcp_auth_failure_total' => 4]]]]);
        $response = (new MachineController())->status(Request::create('/api/v2/server/machine/status', 'POST', [
            'machine_id' => $machine->id, 'token' => 'machine-token', 'status' => [
                'runtime' => $runtime, 'entry_security' => ['schema' => 1, 'private' => 'private-node-secret',
                    'counters' => ['tcp_auth_failure_total' => 9, 'user_id' => 999]],
                'entry_protection_state' => ['deltas' => ['tcp_auth_failure_total' => 999]],
            ],
        ]));
        $this->assertTrue($response->getData(true)['data']);
        $status = $machine->fresh()->load_status;
        $this->assertSame(5, $status['entry_protection_state']['deltas']['tcp_auth_failure_total']);
        $this->assertSame(60, $status['entry_protection_state']['interval_seconds']);
        $this->assertStringNotContainsString('private-node-secret', json_encode($status['entry_security']));
        $this->assertArrayNotHasKey('user_id', $status['entry_security']['counters']);
    }

    public function test_authenticated_full_status_distributes_probe_settings_and_stores_only_allowlisted_results(): void
    {
        $this->bindSettings(['subscription_proxy_enable' => false, 'server_entry_probe_enable' => true,
            'server_entry_probe_targets' => ['223.5.5.5', '119.29.29.29'], 'server_entry_probe_interval' => 120]);
        $machine = ServerMachine::create(['name' => 'synthetic-probe', 'token' => 'machine-token', 'is_active' => true]);
        $controller = new MachineController();
        $send = fn (array $status, string $token = 'machine-token') => $controller->status(Request::create('/api/v2/server/machine/status', 'POST', [
            'machine_id' => $machine->id, 'token' => $token, 'status' => $status,
        ]));
        $denied = $send([], 'wrong-token');
        $this->assertSame(401, $denied->getStatusCode());
        $this->assertArrayNotHasKey('entry_probe', $denied->getData(true));
        $config = $send([])->getData(true)['entry_probe'];
        $this->assertTrue($config['enabled']); $this->assertCount(2, $config['targets']);
        $this->assertSame(120, $config['interval_seconds']); $this->assertSame(2, $config['timeout_seconds']);
        $this->assertNull($machine->fresh()->load_status['entry_probe']);
        $report = ['schema' => 1, 'revision' => $config['revision'], 'checked_at' => time(), 'state' => 'ready',
            'targets' => [['id' => $config['targets'][0]['id'], 'status' => 'reachable', 'raw_output' => 'private-test-output']],
            'blocked_by_policy' => true];
        $this->assertTrue($send(['entry_probe' => $report])->getData(true)['data']);
        $stored = $machine->fresh()->load_status;
        $this->assertArrayNotHasKey('blocked_by_policy', $stored['entry_probe']);
        $this->assertArrayNotHasKey('raw_output', $stored['entry_probe']['targets'][0]);
        $snapshot = app(\App\Services\ServerMachine\MachineEntryProbe::class)->snapshot($stored, time());
        $this->assertFalse($snapshot['blocked_by_policy']);
        $machine->forceFill(['is_active' => false])->save();
        $disabled = $send([])->getData(true)['entry_probe'];
        $this->assertFalse($disabled['enabled']); $this->assertNotSame($config['revision'], $disabled['revision']);
    }

    public function test_status_persists_hy2_tls_certificate_fingerprint(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $server = $this->createServer([
            'type' => Server::TYPE_HYSTERIA,
            'machine_id' => $machine->id,
            'protocol_settings' => [
                'version' => 2,
                'tls' => [
                    'server_name' => 'hy-sni.example.com',
                    'allow_insecure' => true,
                ],
            ],
        ]);
        $hex = str_repeat('d', 64);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'tls_certificates' => [
                        [
                            'node_id' => $server->id,
                            'machine_id' => $machine->id,
                            'tag' => 'hysteria2:node-' . $server->id,
                            'protocol' => 'hysteria2',
                            'sni' => 'HY-SNI.EXAMPLE.COM',
                            'status' => 'valid',
                            'sha256_hex' => strtoupper($hex),
                        ],
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['data']);
        $record = ServerTlsCertificate::query()->first();
        $this->assertSame($server->id, $record?->server_id);
        $this->assertSame($machine->id, $record?->machine_id);
        $this->assertSame('hysteria2', $record?->protocol);
        $this->assertSame('hy-sni.example.com', $record?->sni);
        $this->assertSame('valid', $record?->status);
        $this->assertSame($hex, $record?->sha256_hex);
        $this->assertSame(base64_encode(hex2bin($hex)), $record?->sha256_base64);
        $this->assertSame($server->id, ServerMachine::find($machine->id)?->load_status['tls_certificates'][0]['node_id'] ?? null);
    }

    public function test_status_preserves_authenticated_trusttunnel_certificate_request_binding(): void
    {
        $this->bindSettings(['subscription_proxy_enable' => false]);
        (require database_path('migrations/2026_10_31_000001_add_request_id_to_server_tls_certificate.php'))->up();
        $machine = ServerMachine::create(['name' => 'synthetic-edge', 'token' => 'synthetic-machine-token', 'is_active' => true]);
        $server = $this->createServer(['type' => 'trusttunnel', 'runtime' => 'v2node', 'machine_id' => $machine->id,
            'protocol_settings' => \App\Support\TrustTunnelCertificate::normalize([
                'tls' => 1, 'network' => 'tcp', 'tls_settings' => ['cert_mode' => 'self', 'alpn' => ['h2']],
            ])]);
        $requestId = \App\Support\TrustTunnelCertificate::requestId($server);
        $row = ['node_id' => $server->id, 'machine_id' => $machine->id, 'protocol' => 'trusttunnel',
            'sni' => 'trusttunnel.kelinode.invalid', 'request_id' => $requestId, 'status' => 'valid', 'sha256_hex' => str_repeat('a', 64)];
        $send = fn (array $report) => (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status', 'POST',
            ['machine_id' => $machine->id, 'token' => 'synthetic-machine-token', 'status' => ['tls_certificates' => [$report]]]
        ));
        $this->assertTrue($send($row)->getData(true)['data']);
        $record = ServerTlsCertificate::query()->firstOrFail();
        $this->assertSame($requestId, $record->request_id);
        $this->assertSame($row['sha256_hex'], $record->sha256_hex);
        $this->assertSame($requestId, ServerMachine::find($machine->id)->load_status['tls_certificates'][0]['request_id']);
        $send(array_replace($row, ['request_id' => str_repeat('b', 32), 'sha256_hex' => str_repeat('c', 64)]));
        $this->assertSame($row['sha256_hex'], $record->fresh()->sha256_hex);
    }

    public function test_status_for_reactivated_machine_requests_reload_when_runtime_has_no_nodes(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-reactivated',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $this->createServer(['machine_id' => $machine->id]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'runtime' => [
                        'mode' => 'machine_binding',
                        'nodes' => 0,
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['data']);
        $this->assertTrue($payload['reload']);
    }

    public function test_status_requests_reload_when_runtime_still_has_unbound_node(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-unbound',
            'token' => 'machine-token',
            'is_active' => true,
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'runtime' => [
                        'nodes' => 1,
                        'node_statuses' => [
                            ['node_id' => 51, 'status' => 'configured'],
                        ],
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['data']);
        $this->assertTrue($payload['reload']);
    }

    public function test_status_for_inactive_machine_is_accepted_without_upgrade_dispatch(): void
    {
        $machine = ServerMachine::create([
            'name' => 'edge-offline',
            'token' => 'machine-token',
            'is_active' => false,
            'upgrade_state' => [
                'id' => 'upgrade-node',
                'status' => 'queued',
                'target_version' => 'v0.1.31',
                'requested_at' => now()->timestamp,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'runtime' => [
                        'nodes' => 0,
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['data']);
        $this->assertFalse($payload['reload']);
        $this->assertNull($payload['upgrade']);
        $this->assertSame('queued', ServerMachine::find($machine->id)?->upgrade_state['status'] ?? null);
    }

    public function test_status_response_requests_reload_when_subscription_proxy_cert_config_changes(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 's',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
            'subscription_proxy_https_port' => 443,
            'subscription_proxy_http_port' => 80,
            'subscription_proxy_cert_file' => '/etc/v2node/subproxy/fullchain.pem',
            'subscription_proxy_key_file' => '/etc/v2node/subproxy/key.pem',
            'subscription_proxy_challenge_dir' => '/etc/v2node/subproxy/challenges',
            'subscription_proxy_allow_http_fallback' => true,
            'subscription_proxy_max_response_bytes' => 10485760,
            'zerossl_access_key' => 'test-key',
            'subscription_proxy_renew_days' => 20,
        ]);

        Http::fake(function ($request) {
            $url = $request->url();
            if ($request->method() === 'POST' && str_contains($url, '/certificates?')) {
                return Http::response([
                    'id' => 'cert-1',
                    'status' => 'draft',
                    'expires' => '2026-07-01',
                    'validation' => [
                        'other_methods' => [
                            '198.51.100.20' => [
                                'file_validation_url_http' => 'http://198.51.100.20/.well-known/pki-validation/token.txt',
                                'file_validation_content' => ['line-a', 'line-b'],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response([
                'id' => 'cert-1',
                'status' => 'draft',
                'expires' => '2026-07-01',
            ]);
        });

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
        ])->save();

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'agent' => [
                        'subscription_proxy' => [
                            'certificate_domain' => '198.51.100.20',
                            'csr_pem' => '-----BEGIN CERTIFICATE REQUEST-----test-----END CERTIFICATE REQUEST-----',
                            'need_certificate' => true,
                            'validation_ready' => false,
                        ],
                    ],
                ],
            ],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['data']);
        $this->assertTrue($payload['reload']);
        $state = ServerMachine::find($machine->id)?->subproxy_cert_state;
        $this->assertSame('cert-1', $state['certificate_id'] ?? null);
        $this->assertSame('/.well-known/pki-validation/token.txt', $state['validation_path'] ?? null);
    }

    public function test_status_response_requests_reload_when_subscription_proxy_is_enabled_but_agent_has_no_proxy_status(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => true,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
        ])->save();
        $server = $this->createServer(['machine_id' => $machine->id]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'cpu' => 12.5,
                    'mem' => ['total' => 1024, 'used' => 512],
                    'swap' => ['total' => 0, 'used' => 0],
                    'disk' => ['total' => 4096, 'used' => 1024],
                    'runtime' => [
                        'node_statuses' => [
                            ['node_id' => $server->id],
                        ],
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['reload']);
    }

    public function test_status_drift_detection_preserves_first_certificate_provider_failure(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
            'subscription_proxy_certificate_provider' => 'auto',
            'zerossl_access_key' => 'test-key',
        ]);
        \Illuminate\Support\Facades\Log::swap(new \Psr\Log\NullLogger());
        Http::fake(fn () => Http::response(['success' => false], 503));
        Http::preventStrayRequests();
        $machine = ServerMachine::create(['name' => 'edge-a', 'token' => 'machine-token', 'is_active' => true]);
        $machine->forceFill(['subproxy_enabled' => true])->save();

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => ['agent' => ['subscription_proxy' => [
                    'enabled' => true,
                    'certificate_domain' => '198.51.100.20',
                    'csr_pem' => '-----BEGIN CERTIFICATE REQUEST-----test-----END CERTIFICATE REQUEST-----',
                ]]],
            ],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));

        $this->assertTrue($response->getData(true)['data']);
        $state = $machine->fresh()->subproxy_cert_state;
        $this->assertSame('zerossl', $state['provider']);
        $this->assertSame('error', $state['status']);
        $this->assertTrue($state['provider_failure']);
        $this->assertNotEmpty($state['retry_at']);
        Http::assertSentCount(1);
    }

    public function test_pending_replacement_challenge_does_not_cause_endless_drift_reload(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);
        $machine = ServerMachine::create(['name' => 'edge-a', 'token' => 'machine-token', 'is_active' => true]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_state' => [
                'provider' => 'zerossl', 'status' => 'issued', 'certificate_id' => 'old-issued',
                'domain' => '198.51.100.20', 'certificate_pem' => 'old-leaf', 'ca_bundle_pem' => 'old-chain',
                'pending_certificate' => [
                    'provider' => 'letsencrypt', 'status' => 'draft', 'certificate_id' => 'new-order',
                    'domain' => '198.51.100.20', 'validation_path' => '/.well-known/acme-challenge/token',
                    'validation_content' => 'challenge-value',
                ],
            ],
        ])->save();
        $request = Request::create('https://panel.example.test/api/v2/server/machine/status', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.20']);
        $controller = new MachineController();
        $build = new \ReflectionMethod($controller, 'buildSubscriptionProxyConfig');
        $desired = $build->invoke($controller, $request, $machine);
        $reported = [
            'enabled' => true, 'certificate_domain' => '198.51.100.20',
            'profiles' => count($desired['profiles']), 'website_profiles' => 0, 'website_listeners' => 0,
            'certificate_id' => 'new-order', 'validation_ready' => true,
        ];
        $drift = new \ReflectionMethod($controller, 'shouldRequestReloadForSubscriptionProxyDrift');
        $this->assertTrue($drift->invoke($controller, $request, $machine, ['agent' => ['subscription_proxy' => $reported]]));
        $this->assertFalse($drift->invoke($controller, $request, $machine, ['agent' => ['subscription_proxy' => $reported]]));
        $reported['certificate_id'] = 'old-issued';
        $this->assertTrue($drift->invoke($controller, $request, $machine, ['agent' => ['subscription_proxy' => $reported]]));
    }

    public function test_status_response_requests_one_reload_when_subscription_proxy_desired_config_changes(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
            'subscription_proxy_https_port' => 443,
            'subscription_proxy_http_port' => 80,
            'subscription_proxy_cert_file' => '/etc/v2node/subproxy/fullchain.pem',
            'subscription_proxy_key_file' => '/etc/v2node/subproxy/key.pem',
            'subscription_proxy_challenge_dir' => '/etc/v2node/subproxy/challenges',
            'subscription_proxy_allow_http_fallback' => false,
            'subscription_proxy_max_response_bytes' => 10485760,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
        ])->save();

        $requestPayload = [
            'machine_id' => $machine->id,
            'token' => 'machine-token',
            'status' => [
                'runtime' => [
                    'nodes' => 0,
                ],
                'agent' => [
                    'subscription_proxy' => [
                        'enabled' => true,
                        'profiles' => 1,
                        'website_profiles' => 0,
                        'certificate_domain' => '198.51.100.20',
                    ],
                ],
            ],
        ];
        $server = ['REMOTE_ADDR' => '198.51.100.20'];

        $first = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            $requestPayload,
            [],
            [],
            $server
        ));
        $firstPayload = $first->getData(true);
        $state = ServerMachine::find($machine->id)?->subproxy_cert_state;

        $this->assertTrue($firstPayload['reload']);
        $this->assertNotEmpty($state['config_signature'] ?? null);

        $second = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            $requestPayload,
            [],
            [],
            $server
        ));
        $secondPayload = $second->getData(true);
        $nextState = ServerMachine::find($machine->id)?->subproxy_cert_state;

        $this->assertFalse($secondPayload['reload']);
        $this->assertSame($state['config_signature'], $nextState['config_signature'] ?? null);
    }

    public function test_status_multi_site_website_proxy_stops_reloading_after_report_matches(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => false,
            'website_proxy_enable' => true,
        ]);

        $siteA = Site::create([
            'code' => 'branch-a',
            'name' => 'Branch A',
            'status' => Site::STATUS_ACTIVE,
            'is_default' => false,
        ]);
        $domainA = SiteDomain::create([
            'site_id' => $siteA->id,
            'domain' => 'branch-a.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => true,
        ]);
        $siteB = Site::create([
            'code' => 'branch-b',
            'name' => 'Branch B',
            'status' => Site::STATUS_ACTIVE,
            'is_default' => false,
        ]);
        SiteDomain::create([
            'site_id' => $siteB->id,
            'domain' => 'branch-b.example.test',
            'status' => SiteDomain::STATUS_ACTIVE,
            'is_primary' => true,
        ]);
        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill(['webproxy_enabled' => true])->save();

        $requestPayload = [
            'machine_id' => $machine->id,
            'token' => 'machine-token',
            'status' => [
                'runtime' => ['nodes' => 0],
                'agent' => [
                    'subscription_proxy' => [
                        'enabled' => true,
                        'running' => true,
                        'profiles' => 0,
                        'website_profiles' => 3,
                        'website_listeners' => 2,
                        'website_listens' => ['0.0.0.0:8443', '0.0.0.0:8444'],
                        'certificate_domain' => '198.51.100.20',
                    ],
                ],
            ],
        ];
        $server = ['REMOTE_ADDR' => '198.51.100.20'];

        $first = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            $requestPayload,
            [],
            [],
            $server
        ));
        $second = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            $requestPayload,
            [],
            [],
            $server
        ));

        $this->assertTrue($first->getData(true)['reload']);
        $this->assertFalse($second->getData(true)['reload']);

        $domainA->forceFill(['domain' => 'branch-a-new.example.test'])->save();
        $changed = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            $requestPayload,
            [],
            [],
            $server
        ));

        $this->assertTrue($changed->getData(true)['reload']);
    }
    public function test_status_response_requests_reload_when_website_proxy_profile_is_missing(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => false,
            'website_proxy_enable' => true,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'webproxy_enabled' => true,
        ])->save();

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'agent' => [
                        'subscription_proxy' => [
                            'enabled' => true,
                            'profiles' => 0,
                            'website_profiles' => 0,
                            'certificate_domain' => '198.51.100.20',
                        ],
                    ],
                ],
            ],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['reload']);
    }

    public function test_status_response_requests_reload_until_agent_writes_current_validation_file(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_state' => [
                'provider' => 'zerossl',
                'certificate_id' => 'cert-1',
                'domain' => '198.51.100.20',
                'status' => 'draft',
                'validation_path' => '/.well-known/pki-validation/token.txt',
                'validation_content' => ['line-a', 'line-b'],
            ],
        ])->save();

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'agent' => [
                        'subscription_proxy' => [
                            'enabled' => true,
                            'certificate_domain' => '198.51.100.20',
                            'certificate_id' => '',
                            'validation_ready' => false,
                        ],
                    ],
                ],
            ],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['reload']);
    }

    public function test_status_response_requests_reload_until_agent_writes_issued_certificate(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_state' => [
                'provider' => 'zerossl',
                'certificate_id' => 'cert-1',
                'domain' => '198.51.100.20',
                'status' => 'issued',
                'certificate_pem' => "-----BEGIN CERTIFICATE-----\nleaf\n-----END CERTIFICATE-----",
                'ca_bundle_pem' => "-----BEGIN CERTIFICATE-----\nca\n-----END CERTIFICATE-----",
            ],
        ])->save();

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'agent' => [
                        'subscription_proxy' => [
                            'enabled' => true,
                            'running' => true,
                            'mode' => 'http_fallback',
                            'certificate_domain' => '198.51.100.20',
                            'certificate_id' => 'cert-1',
                            'cert_not_after' => '',
                            'need_certificate' => false,
                        ],
                    ],
                ],
            ],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['reload']);
    }

    public function test_status_response_requests_reload_when_agent_reports_stale_certificate_domain(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
            'zerossl_access_key' => 'test-key',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_state' => [
                'provider' => 'zerossl',
                'certificate_id' => 'cert-1',
                'domain' => '2.56.116.39',
                'domain_source' => 'auto',
                'status' => 'pending_validation',
                'validation_path' => '/.well-known/pki-validation/token.txt',
                'validation_content' => ['line-a', 'line-b'],
            ],
        ])->save();

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'agent' => [
                        'subscription_proxy' => [
                            'enabled' => true,
                            'certificate_domain' => '2607:f358:1a:e::d4d9:5831',
                            'certificate_id' => 'cert-1',
                            'validation_ready' => true,
                            'csr_pem' => '-----BEGIN CERTIFICATE REQUEST-----test-----END CERTIFICATE REQUEST-----',
                        ],
                    ],
                ],
            ],
            [],
            [],
            ['REMOTE_ADDR' => '2607:f358:1a:e::d4d9:5831']
        ));
        $payload = $response->getData(true);

        $this->assertTrue($payload['reload']);
    }

    public function test_nodes_response_includes_zero_ssl_diagnostic_state(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 's',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_state' => [
                'provider' => 'zerossl',
                'certificate_id' => 'cert-1',
                'domain' => '198.51.100.20',
                'domain_source' => 'auto',
                'status' => 'pending_validation',
                'validation_path' => '/.well-known/pki-validation/token.txt',
                'validation_content' => ['line-a', 'line-b'],
                'validation_requested_at' => '2026-06-11T10:00:00+00:00',
                'last_error' => 'waiting for ZeroSSL validation',
                'updated_at' => '2026-06-11T10:01:00+00:00',
            ],
        ])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token'],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);
        $zeroSsl = $payload['agent']['subscription_proxy']['zerossl'];

        $this->assertSame('pending_validation', $zeroSsl['status']);
        $this->assertSame('cert-1', $zeroSsl['certificate_id']);
        $this->assertSame('198.51.100.20', $zeroSsl['domain']);
        $this->assertSame('auto', $zeroSsl['domain_source']);
        $this->assertSame('waiting for ZeroSSL validation', $zeroSsl['last_error']);
        $this->assertSame('2026-06-11T10:00:00+00:00', $zeroSsl['validation_requested_at']);
        $this->assertSame('2026-06-11T10:01:00+00:00', $zeroSsl['updated_at']);
    }

    public function test_nodes_response_does_not_send_issued_zero_ssl_certificate_without_ca_chain(): void
    {
        $this->bindSettings([
            'app_url' => 'https://panel.example.test',
            'subscribe_path' => 's',
            'subscription_proxy_enable' => true,
            'subscription_proxy_site_id' => 'panel-a',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-a',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $machine->forceFill([
            'subproxy_enabled' => true,
            'subproxy_cert_state' => [
                'provider' => 'zerossl',
                'certificate_id' => 'cert-1',
                'domain' => '198.51.100.20',
                'domain_source' => 'auto',
                'status' => 'issued',
                'certificate_pem' => "-----BEGIN CERTIFICATE-----\nleaf\n-----END CERTIFICATE-----",
                'ca_bundle_pem' => '',
                'updated_at' => '2026-06-11T10:01:00+00:00',
            ],
        ])->save();

        $response = (new MachineController())->nodes(Request::create(
            'https://panel.example.test/api/v2/server/machine/nodes',
            'POST',
            ['machine_id' => $machine->id, 'token' => 'machine-token'],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.20']
        ));
        $payload = $response->getData(true);
        $zeroSsl = $payload['agent']['subscription_proxy']['zerossl'];

        $this->assertSame('issued', $zeroSsl['status']);
        $this->assertSame('cert-1', $zeroSsl['certificate_id']);
        $this->assertArrayNotHasKey('certificate_pem', $zeroSsl);
        $this->assertArrayNotHasKey('ca_bundle_pem', $zeroSsl);
    }

    public function test_status_dispatches_component_upgrade_command(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-upgrade',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-core-1',
                'status' => 'queued',
                'component' => 'core',
                'target_version' => 'v0.1.1',
                'requested_at' => now()->timestamp,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.4',
                    'core' => [
                        'version' => 'v0.1.0',
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);
        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertSame('upgrade-core-1', $payload['upgrade']['id']);
        $this->assertSame('core', $payload['upgrade']['component']);
        $this->assertSame('v0.1.1', $payload['upgrade']['target_version']);
        $this->assertSame('dispatched', $state['status']);
        $this->assertSame('core', $state['component']);
        $this->assertSame(1, $state['dispatch_attempts']);
        $this->assertGreaterThan(0, (int) $state['last_dispatched_at']);
    }

    public function test_status_redispatches_upgrade_until_agent_acknowledges_command(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $firstDispatchedAt = now()->timestamp - 30;
        $machine = ServerMachine::create([
            'name' => 'edge-upgrade-retry',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-node-retry',
                'status' => 'dispatched',
                'component' => 'kelinode-rs',
                'target_version' => 'v0.1.344',
                'requested_at' => now()->timestamp - 60,
                'dispatched_at' => $firstDispatchedAt,
                'dispatch_attempts' => 1,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.343',
                    'runtime' => ['agent' => 'kelinode-rs'],
                    'upgrade' => [
                        'id' => 'previous-upgrade',
                        'status' => 'succeeded',
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);
        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertSame('upgrade-node-retry', $payload['upgrade']['id']);
        $this->assertSame('kelinode-rs', $payload['upgrade']['component']);
        $this->assertSame('v0.1.344', $payload['upgrade']['target_version']);
        $this->assertSame('dispatched', $state['status']);
        $this->assertSame($firstDispatchedAt, $state['dispatched_at']);
        $this->assertSame(2, $state['dispatch_attempts']);
        $this->assertGreaterThan($firstDispatchedAt, (int) $state['last_dispatched_at']);
    }

    public function test_status_does_not_immediately_redispatch_unacknowledged_upgrade(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $lastDispatchedAt = now()->timestamp - 5;
        $machine = ServerMachine::create([
            'name' => 'edge-upgrade-dispatch-cooldown',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-node-cooldown',
                'status' => 'dispatched',
                'component' => 'kelinode-rs',
                'target_version' => 'v0.1.344',
                'requested_at' => now()->timestamp - 60,
                'dispatched_at' => now()->timestamp - 30,
                'last_dispatched_at' => $lastDispatchedAt,
                'dispatch_attempts' => 1,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.343',
                    'runtime' => ['agent' => 'kelinode-rs'],
                ],
            ]
        ));
        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertNull($response->getData(true)['upgrade']);
        $this->assertSame('dispatched', $state['status']);
        $this->assertSame(1, $state['dispatch_attempts']);
        $this->assertSame($lastDispatchedAt, $state['last_dispatched_at']);
    }

    public function test_status_stops_redispatch_after_agent_acknowledges_command(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-upgrade-running',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-node-running',
                'status' => 'dispatched',
                'component' => 'kelinode-rs',
                'target_version' => 'v0.1.344',
                'requested_at' => now()->timestamp - 60,
                'dispatch_attempts' => 1,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.343',
                    'runtime' => ['agent' => 'kelinode-rs'],
                    'upgrade' => [
                        'id' => 'upgrade-node-running',
                        'status' => 'running',
                        'phase' => 'downloading_manifest',
                    ],
                ],
            ]
        ));
        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertNull($response->getData(true)['upgrade']);
        $this->assertSame('running', $state['status']);
        $this->assertSame('downloading_manifest', $state['phase']);
        $this->assertSame(1, $state['dispatch_attempts']);
    }

    public function test_status_dispatches_panel_release_source_with_upgrade_command(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
            'server_machine_distribution_source' => 'panel',
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-panel-upgrade',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-core-1',
                'status' => 'queued',
                'component' => 'core',
                'target_version' => 'v0.1.1',
                'requested_at' => now()->timestamp,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.4',
                    'core' => [
                        'version' => 'v0.1.0',
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);

        $this->assertSame('panel', $payload['upgrade']['release_source']);
        $this->assertSame('https://panel.example.test/api/v2/server/machine/releases', $payload['upgrade']['release_base_url']);
        $this->assertSame([
            'machine_id' => (string) $machine->id,
            'machine_token' => 'machine-token',
        ], $payload['upgrade']['release_auth']);
    }

    public function test_status_marks_core_upgrade_succeeded_from_core_version(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-upgrade',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-core-1',
                'status' => 'running',
                'component' => 'core',
                'target_version' => 'v0.1.1',
                'expected_binary_sha256' => str_repeat('a', 64),
                'requested_at' => now()->timestamp,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.4',
                    'runtime' => ['binary_sha256' => str_repeat('a', 64)],
                    'core' => [
                        'versions' => [
                            'keli-core-rs' => 'v0.1.1',
                        ],
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);
        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertNull($payload['upgrade']);
        $this->assertSame('succeeded', $state['status']);
        $this->assertSame('core', $state['component']);
        $this->assertSame('v0.1.1', $state['current_version']);
        $this->assertSame('v0.1.1', ServerMachine::find($machine->id)?->load_status['core']['versions']['keli-core-rs'] ?? null);
    }

    public function test_status_marks_node_upgrade_succeeded_when_current_version_is_newer(): void
    {
        $this->bindSettings([
            'subscription_proxy_enable' => false,
        ]);

        $machine = ServerMachine::create([
            'name' => 'edge-upgrade',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-node-1',
                'status' => 'running',
                'component' => 'kelinode-rs',
                'target_version' => 'v0.1.330',
                'expected_binary_sha256' => str_repeat('a', 64),
                'requested_at' => now()->timestamp,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.331',
                    'runtime' => [
                        'binary_sha256' => str_repeat('a', 64),
                        'agent' => 'kelinode-rs',
                    ],
                ],
            ]
        ));
        $payload = $response->getData(true);
        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertNull($payload['upgrade']);
        $this->assertSame('succeeded', $state['status']);
        $this->assertSame('v0.1.331', $state['current_version']);
    }

    public function test_status_does_not_mark_upgrade_succeeded_when_runtime_hash_differs(): void
    {
        $this->bindSettings(['subscription_proxy_enable' => false]);

        $machine = ServerMachine::create([
            'name' => 'edge-upgrade',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-node-hash-mismatch',
                'status' => 'running',
                'component' => 'node',
                'target_version' => 'v0.1.343',
                'expected_binary_sha256' => str_repeat('a', 64),
                'requested_at' => now()->timestamp,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.343',
                    'runtime' => ['binary_sha256' => str_repeat('b', 64)],
                    'upgrade' => [
                        'id' => 'upgrade-node-hash-mismatch',
                        'status' => 'succeeded',
                        'phase' => 'completed',
                        'expected_binary_sha256' => str_repeat('a', 64),
                    ],
                ],
            ]
        ));

        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertNull($response->getData(true)['upgrade']);
        $this->assertSame('failed', $state['status']);
        $this->assertSame('runtime_binary_sha256_mismatch', $state['error']);
    }

    public function test_status_marks_upgrade_succeeded_when_runtime_hash_matches_target(): void
    {
        $this->bindSettings(['subscription_proxy_enable' => false]);

        $hash = str_repeat('a', 64);
        $machine = ServerMachine::create([
            'name' => 'edge-upgrade',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-node-hash-match',
                'status' => 'running',
                'component' => 'node',
                'target_version' => 'v0.1.343',
                'expected_binary_sha256' => $hash,
                'requested_at' => now()->timestamp,
            ],
        ]);

        $response = (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.343',
                    'runtime' => ['binary_sha256' => $hash],
                    'upgrade' => [
                        'id' => 'upgrade-node-hash-match',
                        'status' => 'succeeded',
                        'phase' => 'completed',
                        'expected_binary_sha256' => $hash,
                    ],
                ],
            ]
        ));

        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertNull($response->getData(true)['upgrade']);
        $this->assertSame('succeeded', $state['status']);
        $this->assertSame($hash, $state['expected_binary_sha256']);
        $this->assertSame($hash, $state['running_binary_sha256']);
        $this->assertGreaterThan(0, (int) ($state['finished_at'] ?? 0));
    }

    public function test_status_recovers_timed_out_upgrade_when_runtime_identity_arrives_late(): void
    {
        $this->bindSettings(['subscription_proxy_enable' => false]);

        $hash = str_repeat('a', 64);
        $machine = ServerMachine::create([
            'name' => 'edge-upgrade',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-node-late-identity',
                'status' => 'failed',
                'component' => 'kelinode-rs',
                'target_version' => 'v0.1.344',
                'expected_binary_sha256' => $hash,
                'requested_at' => now()->subMinutes(30)->timestamp,
                'finished_at' => now()->subMinutes(10)->timestamp,
                'error' => 'upgrade_identity_unavailable',
            ],
        ]);

        (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.344',
                    'runtime' => [
                        'binary_sha256' => $hash,
                        'agent' => 'kelinode-rs',
                    ],
                ],
            ]
        ));

        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertSame('succeeded', $state['status']);
        $this->assertSame('v0.1.344', $state['current_version']);
        $this->assertSame($hash, $state['running_binary_sha256']);
        $this->assertArrayNotHasKey('error', $state);
    }

    public function test_status_copies_only_bounded_upgrade_report_fields(): void
    {
        $this->bindSettings(['subscription_proxy_enable' => false]);

        $machine = ServerMachine::create([
            'name' => 'edge-upgrade',
            'token' => 'machine-token',
            'is_active' => true,
            'upgrade_state' => [
                'id' => 'upgrade-node-report',
                'status' => 'running',
                'component' => 'node',
                'target_version' => 'v0.1.343',
                'expected_binary_sha256' => str_repeat('a', 64),
                'requested_at' => now()->timestamp,
            ],
        ]);

        (new MachineController())->status(Request::create(
            'https://panel.example.test/api/v2/server/machine/status',
            'POST',
            [
                'machine_id' => $machine->id,
                'token' => 'machine-token',
                'status' => [
                    'version' => 'v0.1.342',
                    'runtime' => ['binary_sha256' => str_repeat('a', 64)],
                    'upgrade' => [
                        'id' => 'upgrade-node-report',
                        'status' => 'failed',
                        'phase' => 'rollback_failed',
                        'expected_archive_sha256' => str_repeat('b', 64),
                        'expected_binary_sha256' => str_repeat('a', 64),
                        'previous_binary_sha256' => str_repeat('c', 64),
                        'installed_binary_sha256' => str_repeat('d', 64),
                        'running_binary_sha256' => str_repeat('e', 64),
                        'previous_pid' => 100,
                        'running_pid' => 200,
                        'rollback_performed' => true,
                        'rollback_succeeded' => false,
                        'rollback_error' => 'rollback_restart_failed',
                        'unknown_secret' => 'must-not-persist',
                    ],
                ],
            ]
        ));

        $state = ServerMachine::find($machine->id)?->upgrade_state ?? [];

        $this->assertSame('failed', $state['status']);
        $this->assertSame('rollback_failed', $state['phase']);
        $this->assertSame(str_repeat('b', 64), $state['expected_archive_sha256']);
        $this->assertSame(100, $state['previous_pid']);
        $this->assertFalse($state['rollback_succeeded']);
        $this->assertArrayNotHasKey('unknown_secret', $state);
    }
    private function telemetryInput(ServerMachine $machine): array
    {
        return [
            'machine_id' => $machine->id, 'token' => $machine->token,
            'session' => 'test-session', 'sequence' => 1,
            'status' => ['cpu' => 25, 'mem' => ['total' => 1000, 'used' => 400],
                'swap' => ['total' => 0, 'used' => 0], 'uptime' => 100,
                'net' => ['rx_bytes' => 1000, 'tx_bytes' => 500, 'rx_rate' => 100, 'tx_rate' => 50]],
            'peaks' => ['cpu' => 95, 'rx_rate' => 900, 'tx_rate' => 500],
        ];
    }

    public function test_monitoring_failure_does_not_break_control_heartbeat(): void
    {
        $this->bindSettings(['subscription_proxy_enable' => false]);
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->once();
        app()->instance(\App\Services\ServerMachine\MachineTelemetryService::class, new class extends \App\Services\ServerMachine\MachineTelemetryService {
            public function recordHistory(ServerMachine $machine, array $status): void
            {
                throw new \RuntimeException('cache unavailable');
            }
        });
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'secret', 'is_active' => true]);
        $response = (new MachineController())->status(Request::create('/', 'POST', $this->telemetryInput($machine)));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['data']);
        $this->assertNotNull($machine->fresh()->last_seen_at);
        $this->assertEquals(25, $machine->fresh()->load_status['cpu']);
    }

    public function test_fast_telemetry_authenticates_and_never_updates_control_or_history(): void
    {
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'secret', 'is_active' => true]);
        $input = $this->telemetryInput($machine);
        $controller = new MachineController();
        $bad = array_replace($input, ['token' => 'wrong']);
        $this->assertSame(401, $controller->telemetry(Request::create('/', 'POST', $bad))->getStatusCode());
        $response = $controller->telemetry(Request::create('/', 'POST', $input));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getData(true)['telemetry_version']);
        $this->assertNull($machine->fresh()->last_seen_at);
        $this->assertNull($machine->fresh()->load_status);
        $this->assertSame(0, ServerMachineLoadHistory::count());
        $snapshot = app(\App\Services\ServerMachine\MachineTelemetryService::class)->snapshot($machine);
        $this->assertSame('fast', $snapshot['telemetry']['mode']);
        $this->assertSame(25, $snapshot['load_status']['cpu']);
        $this->assertArrayNotHasKey('token', $snapshot);
    }

    public function test_fast_telemetry_rejects_control_fields_and_large_payloads(): void
    {
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'secret', 'is_active' => true]);
        $input = $this->telemetryInput($machine);
        $input['status']['upgrade'] = ['status' => 'succeeded'];
        $this->assertSame(422, (new MachineController())->telemetry(Request::create('/', 'POST', $input))->getStatusCode());
        $request = Request::create('/', 'POST', [], [], [], [], str_repeat('x', 8193));
        $this->assertSame(413, (new MachineController())->telemetry($request)->getStatusCode());
    }

    private function probeReport(int $at, array $states = ['reachable'], int $failures = 0): array
    {
        $config = app(\App\Services\ServerMachine\MachineEntryProbe::class)->configuration();
        return ['schema' => 1, 'revision' => $config['revision'], 'checked_at' => $at, 'state' => 'ready',
            'consecutive_failures' => $failures, 'targets' => array_map(fn ($target, $status) => ['id' => $target['id'], 'status' => $status],
                array_slice($config['targets'], 0, count($states)), $states)];
    }

    public function test_fast_probe_results_are_projected_without_control_history_or_private_fields(): void
    {
        $this->bindSettings(['server_entry_probe_enable' => true, 'server_entry_probe_targets' => ['223.5.5.5', '119.29.29.29'], 'server_entry_probe_interval' => 5]);
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'private-synthetic', 'is_active' => true]);
        $input = $this->telemetryInput($machine); $input['entry_probe'] = $this->probeReport(now()->timestamp);
        $input['entry_probe']['raw_output'] = 'PRIVATE-TEST'; $input['entry_probe']['targets'][0]['ip'] = '127.0.0.1';
        $controller = new MachineController();
        $this->assertSame(401, $controller->telemetry(Request::create('/', 'POST', array_replace($input, ['token' => 'wrong'])))->getStatusCode());
        $response = $controller->telemetry(Request::create('/', 'POST', $input));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('entry_probe', $response->getData(true));
        $machine->refresh(); $this->assertNull($machine->last_seen_at); $this->assertNull($machine->load_status);
        $this->assertSame(0, ServerMachineLoadHistory::count());
        $data = app(\App\Services\ServerMachine\MachineTelemetryService::class)->snapshot($machine);
        $this->assertSame('reachable', $data['entry_probe']['status']);
        $this->assertSame('unknown', $data['entry_probe']['results'][1]['status']);
        $this->assertStringNotContainsString('PRIVATE-TEST', json_encode($data));
        $this->assertArrayNotHasKey('ip', $data['load_status']['entry_probe']['targets'][0]);
        $public = (new \App\Http\Controllers\V2\Admin\Server\MachineController())->telemetry(Request::create('/', 'GET', ['ids' => [$machine->id]]))->getData(true)['data'][0];
        $this->assertSame('reachable', $public['entry_probe']['status']); $this->assertArrayNotHasKey('token', $public);
        $machine->is_active = false;
        $this->assertSame('disabled', app(\App\Services\ServerMachine\MachineTelemetryService::class)->snapshot($machine)['entry_probe']['status']);
        $input['entry_probe']['consecutive_failures'] = -1;
        $this->assertSame(422, $controller->telemetry(Request::create('/', 'POST', $input))->getStatusCode());
    }

    public function test_machine_list_excludes_old_unidentified_reports_from_active_instance_count(): void
    {
        $this->bindSettings(['server_machine_distribution_source' => 'panel', 'server_push_interval' => 60]);
        $machine = ServerMachine::create(['name' => 'shared', 'token' => 'synthetic', 'is_active' => true]);
        $nodeId = \Illuminate\Support\Facades\DB::table('v2_server')->insertGetId([
            'name' => 'test-node', 'type' => 'trojan', 'host' => 'node.example.test', 'port' => '443',
            'server_port' => 443, 'rate' => 1, 'machine_id' => $machine->id,
        ]);
        $registry = app(\App\Services\Node\NodeInstanceRegistry::class);
        $inventory = app(\App\Services\ServerMachine\MachineAddressInventory::class);
        $guard = app(\App\Services\ServerMachine\MachineIdentityGuard::class);
        $now = time();
        $base = 'machine:' . $machine->id;
        $a = str_repeat('a', 32);
        $b = str_repeat('b', 32);
        $legacy = ['key' => $base, 'installation_id' => null, 'machine_id' => $machine->id, 'reported_ip' => '192.0.2.20', 'last_seen_at' => $now - 3600];
        $rows = [$base => $legacy];
        foreach ([$a => '192.0.2.10', $b => '192.0.2.11'] as $id => $ip) {
            $guard->observeInstallation($machine->id, $id);
            $inventory->record($machine, $id, ['panel_seen' => $ip], $now, [
                'version' => 'v0.1.385', 'valid_until' => $now + 100,
            ]);
            $rows[$base . ':' . $id] = ['key' => $base . ':' . $id, 'installation_id' => $id, 'machine_id' => $machine->id,
                'reported_ip' => $ip, 'last_seen_at' => $now];
        }
        \Illuminate\Support\Facades\Cache::put($registry->key($nodeId), $rows, 3600);
        $admin = new \App\Http\Controllers\V2\Admin\Server\MachineController();
        $fetch = fn () => $admin->fetch(Request::create('/'))->getData(true)['data'][0];
        $item = $fetch();
        $this->assertSame(2, $item['reporting_instances']);
        $this->assertEqualsCanonicalizing([$a, $b], array_column($item['address_sources'], 'installation_id'));
        $this->assertSame(['v0.1.385', 'v0.1.385'], array_column($item['address_sources'], 'upgrade_version'));
        $this->assertCount(3, $registry->snapshot($nodeId));

        $c = str_repeat('c', 32);
        $d = str_repeat('d', 32);
        $inventory->record($machine, $c, ['panel_seen' => '192.0.2.12'], $now - 3600);
        $inventory->record($machine, $d, ['panel_seen' => '192.0.2.13'], $now - 3601);
        $withOffline = $fetch();
        $this->assertSame(2, $withOffline['reporting_instances']);
        $this->assertEqualsCanonicalizing([$a, $b], array_column($withOffline['address_sources'], 'installation_id'));
        $this->assertNotContains('192.0.2.12', $withOffline['search_addresses']);
        $this->assertArrayHasKey($c, $inventory->snapshots([$machine])[$machine->id]);

        $expired = \Illuminate\Support\Carbon::withTestNow(now()->addSeconds(150), $fetch);
        $this->assertSame(0, $expired['reporting_instances']);
        $this->assertSame([], $expired['address_sources']);
        $this->assertNull($expired['address_group']);

        $rows[$base]['last_seen_at'] = $now;
        \Illuminate\Support\Facades\Cache::put($registry->key($nodeId), $rows, 3600);
        $item = $fetch();
        $this->assertSame(3, $item['reporting_instances']);
        $this->assertEqualsCanonicalizing([$a, $b, null], array_column($item['address_sources'], 'installation_id'));
        $inventory->record($machine, $c, ['panel_seen' => '192.0.2.12'], $now, net: [
            'rx_rate' => 50, 'tx_rate' => 100, 'rx_bytes' => 2000, 'tx_bytes' => 4000,
        ]);
        $returned = $fetch();
        $this->assertSame(4, $returned['reporting_instances']);
        $this->assertEqualsCanonicalizing([$a, $b, $c, null], array_column($returned['address_sources'], 'installation_id'));
        $this->assertArrayNotHasKey('runtime', collect($returned['address_sources'])->firstWhere('installation_id', $c));
        $this->assertSame(4000, $returned['address_rates'][$c]['tx_bytes']);
        $this->assertSame(2000, $returned['address_rates'][$c]['rx_bytes']);
    }

    public function test_manual_upgrade_of_a_shared_machine_only_dispatches_to_the_selected_reporter(): void
    {
        $this->bindSettings(['server_machine_distribution_source' => 'panel']);
        foreach (['2026_06_12_000002_create_v2_server_machine_release_table.php', '2026_07_14_000001_add_binary_sha256_to_server_machine_release.php'] as $file) {
            (require database_path('migrations/' . $file))->up();
        }
        \Illuminate\Support\Facades\Storage::fake('local');
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $disk->put('manifest', '{}');
        $disk->put('archive', 'release');
        $hash = str_repeat('b', 64);
        $release = \App\Models\ServerMachineRelease::create(['component' => 'kelinode-rs', 'version' => 'v0.1.386',
            'platform' => 'linux-x86_64', 'manifest_path' => 'manifest', 'archive_path' => 'archive',
            'sha256' => str_repeat('a', 64), 'binary_sha256' => $hash, 'status' => 'active']);
        $machine = ServerMachine::create(['name' => 'shared', 'token' => 'synthetic', 'is_active' => true]);
        $server = new MachineController();
        $admin = new \App\Http\Controllers\V2\Admin\Server\MachineController();
        $a = str_repeat('a', 32);
        $b = str_repeat('b', 32);
        $aIp = '192.0.2.10';
        $bIp = '2001:db8::20';
        $report = fn (?string $id, string $ip, array $status = []) => $server->status(Request::create(
            'https://panel.example.test/', 'POST', [
                'machine_id' => $machine->id, 'token' => 'synthetic', 'status' => $status + ['version' => 'v0.1.385'],
            ], [], [], ['REMOTE_ADDR' => $ip] + ($id === null ? [] : ['HTTP_X_KELI_INSTANCE_ID' => $id])
        ))->getData(true);
        $report($a, $aIp);
        $report($b, $bIp);
        $this->assertTrue($report($a, $aIp)['identity_conflict']);
        $payload = ['id' => $machine->id, 'component' => 'kelinode-rs', 'target_version' => 'v0.1.386'];
        $enqueue = fn (array $target) => $admin->upgradeInstance(Request::create('/', 'POST', $payload + $target))->getData(true);
        $this->assertNotSame('success', $admin->upgrade(Request::create('/', 'POST', $payload))->getData(true)['status']);
        $this->assertNotSame('success', $enqueue(['installation_id' => $a, 'observed_ip' => $bIp])['status']);
        $this->assertSame('success', $enqueue(['installation_id' => $b, 'observed_ip' => $bIp])['status']);
        $queued = $machine->fresh()->upgrade_state;
        $stored = json_decode($machine->fresh()->getRawOriginal('upgrade_state'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('status', $stored);
        $this->assertArrayNotHasKey('target_version', $stored);
        $this->assertSame($queued, $stored['instance_upgrade']);
        $spoof = ['version' => 'v0.1.386', 'runtime' => ['binary_sha256' => $hash],
            'upgrade' => ['id' => $queued['id'], 'status' => 'succeeded', 'component' => 'core']];
        $this->assertNull($report($a, $aIp, $spoof)['upgrade']);
        $this->assertNull($report(null, $bIp, $spoof)['upgrade']);
        $this->assertNull($report($b, $aIp, $spoof)['upgrade']);
        $this->assertSame($queued, $machine->fresh()->upgrade_state);
        $this->assertNotSame('success', $enqueue(['installation_id' => $a, 'observed_ip' => $aIp])['status']);
        $claim = $report($b, '2001:0db8::20');
        $this->assertFalse($claim['reload']);
        $this->assertSame($queued['id'], $claim['upgrade']['id']);
        $this->assertSame($hash, $claim['upgrade']['expected_binary_sha256']);
        $this->assertSame('panel', $claim['upgrade']['release_source']);
        $this->assertNull($report($a, $aIp, $spoof)['upgrade']);
        $this->assertSame('dispatched', $machine->fresh()->upgrade_state['status']);
        $spoof['upgrade']['expected_binary_sha256'] = str_repeat('c', 64);
        $report($b, $bIp, $spoof);
        $this->assertSame('succeeded', $machine->fresh()->upgrade_state['status']);
        $this->assertSame('kelinode-rs', $machine->fresh()->upgrade_state['component']);
        $this->assertSame($hash, $machine->fresh()->upgrade_state['expected_binary_sha256']);

        $report($a, $aIp);
        $this->assertSame('success', $enqueue(['installation_id' => $a, 'observed_ip' => $aIp])['status']);
        $release->forceFill(['binary_sha256' => str_repeat('d', 64)])->save();
        $this->assertNull($report($a, $aIp)['upgrade']);
        $this->assertSame('instance_release_changed', $machine->fresh()->upgrade_state['error']);
    }

    public function test_shared_status_and_telemetry_contribute_only_the_reporting_installations_actual_probe(): void
    {
        $this->bindSettings(['server_entry_probe_enable' => true, 'server_entry_probe_targets' => ['223.5.5.5'], 'server_entry_probe_interval' => 5]);
        config(['app.key' => 'local-risk-test']);
        (require base_path('database/migrations/2026_11_03_000001_create_machine_risk_events.php'))->up();
        (require base_path('database/migrations/2026_11_03_000003_create_machine_risk_investigations.php'))->up();
        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app()));
        \Illuminate\Support\Facades\Bus::fake();
        $policy = app(\App\Services\ServerMachine\MachineRiskSettings::class);
        $policy->save(array_replace($policy::DEFAULTS, ['enabled' => true]), $policy->snapshot()['revision'], 1, true);
        $machine = ServerMachine::create(['name' => 'shared', 'token' => 'synthetic', 'is_active' => true]);
        $controller = new MachineController(); $at = time() - 15;
        $first = str_repeat('a', 32); $second = str_repeat('b', 32);
        $sequence = 0;
        $post = function ($route, $id, $probe) use ($machine, $controller, &$sequence) {
            $input = $this->telemetryInput($machine);
            $input['sequence'] = ++$sequence;
            if ($route === 'telemetry') $input['entry_probe'] = $probe;
            else $input['status']['entry_probe'] = $probe;
            return $controller->$route(Request::create('/', 'POST', $input, [], [], $id ? ['HTTP_X_KELI_INSTANCE_ID' => $id] : []))->getData(true);
        };
        $good = $this->probeReport($at); $bad = $this->probeReport($at + 4, ['unreachable'], 2);
        $post('status', $first, $good);
        $this->assertTrue($post('status', $second, $good)['identity_conflict']);
        $post('telemetry', $second, $bad);
        $post('status', $second, $bad); // Same round via the slower report path.
        $post('status', null, $this->probeReport($at + 7, ['unreachable'], 2));
        $post('telemetry', $first, $bad);
        $post('telemetry', $second, null);
        \Illuminate\Support\Facades\Bus::assertNothingDispatched();
        $post('status', $second, $this->probeReport($at + 10, ['unreachable'], 2));
        $post('status', $first, $this->probeReport($at + 11));
        \Illuminate\Support\Facades\Bus::assertDispatchedTimes(\App\Jobs\RecordMachineRiskEventJob::class, 1);
        $post('telemetry', $second, $this->probeReport($at + 12));
        $jobs = \Illuminate\Support\Facades\Bus::dispatched(\App\Jobs\RecordMachineRiskEventJob::class);
        $this->assertCount(2, $jobs);
        $this->assertSame($jobs->first()->episode['episode_key'], $jobs->last()->episode['episode_key']);
        $this->assertSame($at + 12, $jobs->last()->recoveredAt);
    }

    public function test_shared_machine_reports_keep_probe_resources_and_rates_isolated_without_unlocking_controls(): void
    {
        $this->bindSettings(['server_entry_probe_enable' => true, 'server_entry_probe_targets' => ['223.5.5.5'], 'server_entry_probe_interval' => 5]);
        $machine = ServerMachine::create(['name' => 'shared', 'token' => 'synthetic', 'is_active' => true]);
        $controller = new MachineController();
        $at = now()->timestamp;
        $a = str_repeat('a', 32); $b = str_repeat('b', 32);
        $headers = fn ($id) => ['HTTP_X_KELI_INSTANCE_ID' => $id];
        $status = fn ($id, $cpu) => $controller->status(Request::create('/', 'POST', [
            'machine_id' => $machine->id, 'token' => $machine->token, 'status' => ['cpu' => $cpu,
                'system' => $id === $a ? ['cpu_cores' => 4] : [],
                'mem' => ['total' => $id === $a ? 8192 : 4096, 'used' => $id === $a ? 0 : 2048],
                'disk' => ['total' => $id === $a ? 65536 : 32768, 'used' => 1024],
                'net' => ['rx_rate' => $cpu * 100, 'tx_rate' => 0, 'rx_bytes' => $cpu * 10000, 'tx_bytes' => 0, 'not_a_rate' => 'discard'],
                'version' => 'v0.1.384', 'ip' => ['public_ipv4' => $id === $a ? '1.1.1.1' : '8.8.8.8']],
        ], [], [], $headers($id)))->getData(true);
        $this->assertTrue($status($a, 12)['data']);
        $before = $machine->fresh()->load_status;
        $shared = $status($b, 30);
        $this->assertTrue($shared['identity_conflict']);
        $this->assertFalse($shared['reload']); $this->assertNull($shared['upgrade']);
        $this->assertTrue($shared['entry_probe']['enabled']);
        $admin = new \App\Http\Controllers\V2\Admin\Server\MachineController();
        $list = collect($admin->fetch(Request::create('/'))->getData(true)['data'])->firstWhere('id', $machine->id);
        $this->assertSame(4, $before['system']['cpu_cores']);
        $instances = array_column($list['address_sources'], 'runtime', 'installation_id');
        $this->assertSame(4, $instances[$a]['cpu_cores']);
        $this->assertNull($instances[$b]['cpu_cores']);
        $this->assertSame(0, $instances[$a]['memory_used']);
        $this->assertSame(8192, $instances[$a]['memory_total']);
        $this->assertSame(4096, $instances[$b]['memory_total']);
        $this->assertSame(1024, $instances[$b]['disk_used']);
        $this->assertSame(32768, $instances[$b]['disk_total']);
        $this->assertEquals(1200, $list['address_rates'][$a]['rx']);
        $this->assertArrayNotHasKey('address_billing', $list);
        foreach ($list['address_sources'] as $source) $this->assertArrayNotHasKey('billing', $source);
        $this->assertEquals(3000, $list['address_rates'][$b]['rx']);
        $this->assertSame(120000, $list['address_rates'][$a]['rx_bytes']);
        $this->assertSame(300000, $list['address_rates'][$b]['rx_bytes']);
        $this->assertSame(0, $list['address_rates'][$b]['tx_bytes']);
        $this->assertArrayNotHasKey('not_a_rate', $list['address_rates'][$b]);
        $input = $this->telemetryInput($machine);
        foreach ([$a => ['reachable', 0], $b => ['unreachable', 2]] as $id => [$state, $failures]) {
            $input['entry_probe'] = $this->probeReport($at, [$state], $failures);
            $input['status']['net']['rx_rate'] = $id === $a ? 1234 : 5678;
            $input['status']['net']['rx_bytes'] = $id === $a ? 140000 : 310000;
            $response = $controller->telemetry(Request::create('/', 'POST', $input, [], [], $headers($id)));
            $this->assertTrue($response->getData(true)['identity_conflict']);
        }
        unset($input['entry_probe']);
        $input['sequence'] = 2;
        $input['status']['net']['tx_rate'] = 0;
        $this->assertSame(200, $controller->telemetry(Request::create('/', 'POST', $input, [], [], $headers($b)))->getStatusCode());
        $input['sequence'] = 1;
        $input['status']['net']['rx_rate'] = 9999;
        $input['status']['net']['rx_bytes'] = 999999;
        $this->assertSame(200, $controller->telemetry(Request::create('/', 'POST', $input, [], [], $headers($b)))->getStatusCode());
        $this->assertSame($before, $machine->fresh()->load_status);
        $inventory = app(\App\Services\ServerMachine\MachineAddressInventory::class);
        $records = $inventory->snapshots([$machine])[$machine->id];
        $this->assertEquals(30, $records[$b]['runtime']['cpu']);
        $this->assertSame('v0.1.384', $records[$b]['runtime']['version']);
        $updates = $admin->telemetry(Request::create('/', 'GET', ['ids' => [$machine->id]]))->getData(true)['data'][0];
        $this->assertSame('reachable', $updates['address_probes'][$a]['status']);
        $this->assertSame('suspected_blocked', $updates['address_probes'][$b]['status']);
        $this->assertArrayNotHasKey('addresses', $updates['address_probes'][$b]);
        $this->assertSame('unknown', $inventory->probes($records, $at + 41)[$a]['status']);
        $this->assertEquals(1234, $updates['address_rates'][$a]['rx']);
        $this->assertEquals(5678, $updates['address_rates'][$b]['rx']);
        $this->assertSame(140000, $updates['address_rates'][$a]['rx_bytes']);
        $this->assertSame(310000, $updates['address_rates'][$b]['rx_bytes']);
        $this->assertSame(500, $updates['address_rates'][$b]['tx_bytes']);
        $this->assertEquals(0, $updates['address_rates'][$b]['tx']);
        $this->assertArrayNotHasKey('session', $updates['address_rates'][$b]);
        $last = $updates['address_rates'][$b];
        $delayedAt = $last['fresh_until'] + 1;
        $inventory->record($machine, $b, null, $delayedAt, [], null, null, ['session' => $input['session'], 'sequence' => 3]);
        $records = $inventory->snapshots([$machine])[$machine->id];
        $this->assertEquals($last, $inventory->rates($records, $delayedAt)[$b]);
        $this->assertSame([], $inventory->rates($records, $last['valid_until'] + 1));
        $inventory->record($machine, $b, null, $last['valid_until'] + 2, [], null, ['rx_rate' => 888, 'tx_rate' => 777], ['session' => $input['session'], 'sequence' => 4]);
        $records = $inventory->snapshots([$machine])[$machine->id];
        $recovered = $inventory->rates($records, $last['valid_until'] + 2);
        $this->assertEquals(888, $recovered[$b]['rx']);
        $this->assertArrayNotHasKey('rx_bytes', $recovered[$b]);
        $this->assertGreaterThan($last['valid_until'] + 2, $recovered[$b]['fresh_until']);
        $this->assertArrayNotHasKey($a, $recovered);
    }

    public function test_repeated_or_older_probe_measurements_do_not_renew_probe_freshness(): void
    {
        $this->bindSettings(['server_entry_probe_enable' => true, 'server_entry_probe_targets' => ['223.5.5.5'], 'server_entry_probe_interval' => 5]);
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'synthetic', 'is_active' => true]);
        $service = app(\App\Services\ServerMachine\MachineTelemetryService::class);
        try {
            \Carbon\Carbon::setTestNow('2026-11-03 12:00:00'); $first = now()->timestamp;
            $input = $this->telemetryInput($machine); $input['entry_probe'] = $this->probeReport($first);
            $service->receive($machine, $input);
            \Carbon\Carbon::setTestNow('2026-11-03 12:00:45'); $input['sequence']++;
            $service->receive($machine, $input);
            $snapshot = $service->snapshot($machine);
            $this->assertSame('fresh', $snapshot['telemetry']['state']);
            $this->assertSame('unknown', $snapshot['entry_probe']['status']);
            $this->assertSame($first, $snapshot['load_status']['entry_probe_updated_at']);
            $input['sequence']++; $input['entry_probe'] = $this->probeReport(now()->timestamp, ['unreachable'], 1);
            $service->receive($machine, $input); $this->assertSame('unknown', $service->snapshot($machine)['entry_probe']['status']);
            \Carbon\Carbon::setTestNow('2026-11-03 12:00:50'); $input['sequence']++;
            $input['entry_probe'] = $this->probeReport(now()->timestamp, ['unreachable'], 2); $service->receive($machine, $input);
            $this->assertSame('suspected_blocked', $service->snapshot($machine)['entry_probe']['status']);
            $input['sequence']++; $input['entry_probe'] = $this->probeReport($first); $service->receive($machine, $input);
            $this->assertSame('suspected_blocked', $service->snapshot($machine)['entry_probe']['status']);
            $input['sequence']++; $input['entry_probe'] = $this->probeReport(now()->timestamp); $service->receive($machine, $input);
            $this->assertSame('reachable', $service->snapshot($machine)['entry_probe']['status']);
        } finally { \Carbon\Carbon::setTestNow(); }
    }

    public function test_fast_probe_and_full_status_are_merged_by_measurement_age_independently_of_resource_age(): void
    {
        $this->bindSettings(['server_entry_probe_enable' => true, 'server_entry_probe_targets' => ['223.5.5.5'], 'server_entry_probe_interval' => 5]);
        $service = app(\App\Services\ServerMachine\MachineTelemetryService::class);
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'synthetic', 'is_active' => true]);
        $now = now()->timestamp;
        $machine->load_status = ['updated_at' => $now - 500, 'entry_probe' => $this->probeReport($now)];
        $input = $this->telemetryInput($machine); $service->receive($machine, $input);
        $this->assertSame('unknown', $service->snapshot($machine)['entry_probe']['status']);
        $input['sequence']++; $input['entry_probe'] = $this->probeReport($now); $service->receive($machine, $input);
        $machine->load_status = ['updated_at' => $now + 1, 'entry_probe' => $this->probeReport($now - 20, ['unreachable'], 2)];
        $this->assertSame('reachable', $service->snapshot($machine)['entry_probe']['status']);
        $machine->load_status = ['updated_at' => $now + 1, 'entry_probe' => $this->probeReport($now + 1, ['unreachable'], 2)];
        $this->assertSame('suspected_blocked', $service->snapshot($machine)['entry_probe']['status']);
        $input['sequence']++; $input['session'] = 'new-session'; $input['entry_probe'] = ['schema' => 1,
            'revision' => $input['entry_probe']['revision'], 'checked_at' => 0, 'state' => 'pending', 'targets' => []];
        $machine->load_status = []; $service->receive($machine, $input);
        $this->assertSame('unknown', $service->snapshot($machine)['entry_probe']['status']);
        $machine->token = 'rotated'; $this->assertSame('legacy', $service->snapshot($machine)['telemetry']['mode']);
    }

    public function test_fast_telemetry_accepts_missing_network_without_losing_cpu(): void
    {
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'secret', 'is_active' => true]);
        $input = $this->telemetryInput($machine);
        $input['status']['net'] = null;
        $response = (new MachineController())->telemetry(Request::create('/', 'POST', $input));
        $this->assertSame(200, $response->getStatusCode());
        $snapshot = app(\App\Services\ServerMachine\MachineTelemetryService::class)->snapshot($machine);
        $this->assertSame(25, $snapshot['load_status']['cpu']);
        $this->assertNull($snapshot['load_status']['net']);
    }

    public function test_fast_telemetry_replay_does_not_refresh_freshness_and_rotation_invalidates_cache(): void
    {
        $service = app(\App\Services\ServerMachine\MachineTelemetryService::class);
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'secret', 'is_active' => true]);
        try {
            \Carbon\Carbon::setTestNow('2026-09-26 12:00:00');
            $input = $this->telemetryInput($machine);
            $service->receive($machine, $input);
            \Carbon\Carbon::setTestNow('2026-09-26 12:00:20');
            $service->receive($machine, $input);
            $snapshot = $service->snapshot($machine);
            $this->assertSame(20, $snapshot['telemetry']['age_seconds']);
            $this->assertSame('delayed', $snapshot['telemetry']['state']);
            \Carbon\Carbon::setTestNow('2026-09-26 12:01:05');
            $this->assertSame('stale', $service->snapshot($machine)['telemetry']['state']);
            $machine->token = 'rotated';
            $this->assertSame('legacy', $service->snapshot($machine)['telemetry']['mode']);
        } finally { \Carbon\Carbon::setTestNow(); }
    }

    public function test_telemetry_history_is_minute_bounded_and_preserves_peaks(): void
    {
        $service = app(\App\Services\ServerMachine\MachineTelemetryService::class);
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'secret', 'is_active' => true]);
        $input = $this->telemetryInput($machine);
        $status = $input['status'] + ['disk' => ['total' => 5000, 'used' => 2000]];
        try {
            \Carbon\Carbon::setTestNow('2026-09-26 12:00:00');
            $service->receive($machine, $input);
            $service->recordHistory($machine, $status);
            $summary = ServerMachineLoadHistory::first()->load_status['telemetry_summary'];
            $this->assertSame(95, $summary['cpu_peak']);
            $this->assertEquals(25, $summary['cpu_average']);
            $this->assertSame(900, $summary['rx_peak']);
            \Carbon\Carbon::setTestNow('2026-09-26 12:00:05');
            $input['sequence'] = 2;
            $input['status']['cpu'] = 10;
            $service->receive($machine, $input);
            $service->recordHistory($machine, $status);
            $this->assertSame(1, ServerMachineLoadHistory::count());
            \Carbon\Carbon::setTestNow('2026-09-26 12:01:00');
            $service->recordHistory($machine, $status);
            $this->assertSame(2, ServerMachineLoadHistory::count());
            $summary = ServerMachineLoadHistory::orderByDesc('id')->first()->load_status['telemetry_summary'];
            $this->assertSame(1, $summary['count']);
            $this->assertEquals(10, $summary['cpu_average']);
        } finally { \Carbon\Carbon::setTestNow(); }
    }

    public function test_telemetry_admin_response_is_selected_and_credential_free(): void
    {
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'secret', 'is_active' => true]);
        ServerMachine::create(['name' => 'other', 'token' => 'other-secret', 'is_active' => true]);
        $machine->load_status = ['version' => 'private-version', 'updated_at' => now()->timestamp - 30, 'cpu' => 1];
        $machine->save();
        app(\App\Services\ServerMachine\MachineTelemetryService::class)->receive($machine, $this->telemetryInput($machine));
        $controller = new \App\Http\Controllers\V2\Admin\Server\MachineController();
        $response = $controller->telemetry(Request::create('/', 'GET', ['ids' => [$machine->id]]));
        $items = $response->getData(true)['data'];
        $this->assertCount(1, $items);
        $this->assertSame(25, $items[0]['load_status']['cpu']);
        $this->assertArrayNotHasKey('token', $items[0]);
        $this->assertArrayNotHasKey('version', $items[0]['load_status']);
        $this->assertSame('never', $items[0]['online_status']);
    }

    public function test_insight_is_scoped_credential_free_and_does_not_write_or_request_node_actions(): void
    {
        $machine = ServerMachine::create(['name' => 'edge', 'token' => 'do-not-expose', 'is_active' => true]);
        $node = $this->createServer(['machine_id' => $machine->id]);
        $this->createServer(['machine_id' => 999, 'name' => 'other-machine']);
        $machine->load_status = ['updated_at' => now()->timestamp, 'ip' => ['public_ipv4' => '192.0.2.1'], 'metrics' => ['keli_core_rs' => ['keli_core_process_rss_bytes' => 500]]];
        $machine->save();
        $before = $machine->fresh()->getAttributes();
        $realtime = $this->createMock(\App\Services\NodeRealtime\NodeRealtimeStatusService::class);
        $realtime->expects($this->once())->method('receiptsForServers')->with([$node->id])->willReturn([
            $node->id => ['config' => ['status' => 'applied', 'event_id' => 'event-1', 'updated_at' => date(DATE_ATOM), 'message' => 'private runtime text']],
        ]);
        app()->instance(\App\Services\NodeRealtime\NodeRealtimeStatusService::class, $realtime);
        $response = (new \App\Http\Controllers\V2\Admin\Server\MachineController())->insight(Request::create('/', 'GET', ['id' => $machine->id]));
        $data = $response->getData(true)['data'];
        $this->assertSame($machine->id, $data['machine_id']);
        $this->assertCount(1, $data['nodes']);
        $this->assertSame($node->id, $data['nodes'][0]['id']);
        $this->assertSame('applied', $data['nodes'][0]['config']['status']);
        $this->assertNull($data['nodes'][0]['users']);
        $this->assertNull($data['ip']['tracking_since']);
        $this->assertSame(500, $data['process']['rss_bytes']);
        $this->assertStringNotContainsString('do-not-expose', $response->getContent());
        $this->assertStringNotContainsString('private runtime text', $response->getContent());
        $this->assertStringNotContainsString('other-machine', $response->getContent());
        $this->assertSame($before, $machine->fresh()->getAttributes());
        $this->assertSame(0, ServerMachineLoadHistory::count());
    }

    public function test_rollout_expected_hashes_cannot_be_replaced_by_a_node_report(): void
    {
        $this->bindSettings([]);
        $machine = ServerMachine::create(['name' => 'probe', 'token' => 'secret', 'is_active' => true, 'upgrade_state' => [
            'id' => 'upgrade-1', 'rollout_id' => 'rollout-1', 'status' => 'dispatched', 'component' => 'kelinode-rs',
            'target_version' => 'v0.1.372', 'requested_at' => now()->timestamp,
            'expected_archive_sha256' => str_repeat('b', 64), 'expected_binary_sha256' => str_repeat('b', 64),
        ]]);
        (new MachineController())->status(Request::create('/', 'POST', ['machine_id' => $machine->id, 'token' => 'secret', 'status' => [
            'version' => 'v0.1.371', 'runtime' => ['binary_sha256' => str_repeat('a', 64)],
            'upgrade' => ['id' => 'upgrade-1', 'status' => 'running', 'expected_binary_sha256' => str_repeat('a', 64), 'expected_archive_sha256' => str_repeat('a', 64)],
        ]]));
        $state = $machine->fresh()->upgrade_state;
        $this->assertSame(str_repeat('b', 64), $state['expected_archive_sha256']);
        $this->assertSame(str_repeat('b', 64), $state['expected_binary_sha256']);
    }

    public function test_status_records_ip_changes_without_modifying_bound_node_hosts(): void
    {
        $this->bindSettings([]);
        $machine = ServerMachine::create(['name' => 'edge', 'token' => 'secret', 'is_active' => false]);
        $node = $this->createServer(['machine_id' => $machine->id, 'host' => 'cdn.example.test']);
        $controller = new MachineController();
        foreach (['192.0.2.1', '192.0.2.2', '192.0.2.2'] as $address) {
            $response = $controller->status(Request::create('/', 'POST', ['machine_id' => $machine->id, 'token' => 'secret', 'status' => ['ip' => ['public_ipv4' => $address]]]));
            $this->assertSame(200, $response->getStatusCode());
        }
        $history = $machine->fresh()->load_status['ip_observation'];
        $this->assertCount(1, $history['changes']);
        $this->assertSame('192.0.2.1', $history['changes'][0]['from']);
        $this->assertSame('192.0.2.2', $history['changes'][0]['to']);
        $this->assertSame('cdn.example.test', $node->fresh()->host);
        $machine->is_active = true;
        $machine->save();
        $response = $controller->status(Request::create('/', 'POST', ['machine_id' => $machine->id, 'token' => 'secret', 'status' => ['ip' => ['public_ipv4' => '192.0.2.2']]]));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('ip_observation', ServerMachineLoadHistory::first()->load_status);
        $this->assertCount(1, $machine->fresh()->load_status['ip_observation']['changes']);
    }

    private function createTables(): void
    {
        Schema::create('v2_server_machine', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('token');
            $table->boolean('is_active')->default(true);
            $table->boolean('subproxy_enabled')->default(false);
            $table->boolean('webproxy_enabled')->default(false);
            $table->string('webproxy_path_prefix')->nullable();
            $table->unsignedBigInteger('webproxy_site_domain_id')->nullable();
            $table->json('webproxy_bindings')->nullable();
            $table->unsignedSmallInteger('subproxy_https_port')->nullable();
            $table->unsignedSmallInteger('subproxy_http_port')->nullable();
            $table->string('subproxy_cert_domain')->nullable();
            $table->json('subproxy_cert_state')->nullable();
            $table->integer('sort')->default(0);
            $table->unsignedInteger('last_seen_at')->nullable();
            $table->json('load_status')->nullable();
            $table->json('upgrade_state')->nullable();
            $table->timestamps();
        });

        Schema::create('v2_site', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('status')->default(Site::STATUS_ACTIVE);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('v2_site_domain', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->index();
            $table->string('domain')->unique();
            $table->string('status')->default(SiteDomain::STATUS_PENDING);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });
        Schema::create('v2_server_machine_load_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('machine_id')->index();
            $table->float('cpu')->nullable();
            $table->unsignedBigInteger('mem_total')->default(0);
            $table->unsignedBigInteger('mem_used')->default(0);
            $table->unsignedBigInteger('swap_total')->default(0);
            $table->unsignedBigInteger('swap_used')->default(0);
            $table->unsignedBigInteger('disk_total')->default(0);
            $table->unsignedBigInteger('disk_used')->default(0);
            $table->json('load_status')->nullable();
            $table->timestamps();
        });

        Schema::create('v2_server', function (Blueprint $table): void {
            $table->id();
            $table->string('type');
            $table->string('runtime')->default(Server::RUNTIME_GENERIC);
            $table->string('code')->nullable();
            $table->unsignedInteger('parent_id')->nullable();
            $table->unsignedBigInteger('machine_id')->nullable();
            $table->json('group_ids')->nullable();
            $table->json('route_ids')->nullable();
            $table->string('name');
            $table->decimal('rate', 8, 2)->default(1);
            $table->json('tags')->nullable();
            $table->string('host');
            $table->string('port');
            $table->integer('server_port');
            $table->json('protocol_settings')->nullable();
            $table->boolean('show')->default(true);
            $table->boolean('enabled')->default(true);
            $table->integer('sort')->nullable();
            $table->timestamps();
        });

        Schema::create('v2_server_tls_certificate', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('server_id');
            $table->unsignedBigInteger('machine_id');
            $table->string('protocol', 32);
            $table->string('sni', 255)->default('');
            $table->string('status', 32)->default('valid');
            $table->string('sha256_hex', 64)->nullable();
            $table->string('sha256_base64', 128)->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();
        });
    }

    private function createServer(array $overrides = []): Server
    {
        return Server::create(array_merge([
            'type' => Server::TYPE_VLESS,
            'runtime' => Server::RUNTIME_V2NODE,
            'code' => null,
            'machine_id' => null,
            'group_ids' => [],
            'route_ids' => [],
            'name' => 'node',
            'rate' => 1,
            'tags' => [],
            'host' => '127.0.0.1',
            'port' => '443',
            'server_port' => 443,
            'protocol_settings' => [],
            'show' => true,
            'enabled' => true,
            'sort' => 0,
        ], $overrides));
    }

    private function bindSettings(array $values): void
    {
        app()->instance(Setting::class, new class($values) extends Setting {
            private array $values;

            public function __construct(array $values)
            {
                $this->values = array_change_key_case($values, CASE_LOWER);
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->values[strtolower($key)] ?? $default;
            }
        });
    }

    private function bindValidatorFactory(): void
    {
        app()->instance('validator', new ValidatorFactory(new Translator(new ArrayLoader(), 'en'), app()));
    }

    private function resetServerServiceSchemaCache(): void
    {
        $property = new \ReflectionProperty(ServerService::class, 'hasServerEnabledColumn');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }
}
