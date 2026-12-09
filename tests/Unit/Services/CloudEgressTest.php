<?php

namespace Tests\Unit\Services;

use App\Models\MachineCloudAccount as Account;
use App\Services\ServerMachine\Cloud\{CloudEgressSettings as Settings, CloudEgressTransport as Transport, CloudException, CloudRequestFailure, LinodeProvisionClient};
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{DB, Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class CloudEgressTest extends TestCase
{
    use InteractsWithInMemoryDatabase;

    private Settings $settings;
    private array $options = [];
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInMemoryDatabase();
        app()->instance('encrypter', new Encrypter(str_repeat('p', 32), 'AES-256-CBC'));
        (require database_path('migrations/2026_12_09_120000_create_machine_cloud_egress.php'))->up();
        Http::swap(new Factory());
        Http::preventStrayRequests();
        $this->settings = app(Settings::class);
    }

    private function config(array $with = []): array
    {
        return $this->settings->draft($with + ['enabled'=>true, 'scheme'=>'socks5', 'port'=>1080, 'host'=>'8.8.8.8',
            'username'=>'observer', 'password'=>'test-only', 'fallback'=>true, 'revision'=>1]);
    }

    private function fake(array $statuses): void
    {
        Http::fake(function ($request, $options) use (&$statuses) {
            $this->options[] = [$request, $options];
            return Http::response(['ip'=>'1.1.1.1'], array_shift($statuses) ?? 599);
        });
    }

    public static function routes(): array
    {
        return [
            [false,'socks5',false,[200],[''],'direct',true],
            [true,'socks5',true,[200],['socks5h://8.8.8.8:1080'],'proxy',true],
            [true,'https',true,[407,200],['https://8.8.8.8:1080',''],'direct_fallback',true],
            [true,'http',false,[407],['http://8.8.8.8:1080'],'proxy',false],
            [true,'http',true,[429],['http://8.8.8.8:1080'],'proxy',false],
            [true,'http',true,[503],['http://8.8.8.8:1080'],'proxy',false],
        ];
    }

    #[DataProvider('routes')]
    public function test_probe_reports_actual_route_without_cloud_credentials($enabled, $scheme, $fallback, $statuses, $routes, $mode, $ok): void
    {
        $this->fake($statuses);
        $answer = app(Transport::class)->probe($this->config(compact('enabled','scheme','fallback')));
        self::assertSame(['mode'=>$mode, 'ip'=>$ok ? '1.1.1.1' : null, 'ok'=>$ok], $answer);
        self::assertCount(count($routes), $this->options);
        foreach ($this->options as $i => [$request, $options]) {
            self::assertSame($routes[$i], $options['proxy']);
            self::assertSame('https://api64.ipify.org?format=json', $request->url());
            self::assertFalse($request->hasHeader('Authorization'));
            self::assertFalse($request->hasHeader('Proxy-Authorization'));
            self::assertFalse($options['allow_redirects']);
            self::assertSame($routes[$i] !== '' ? 'test-only' : null, $options['curl'][CURLOPT_PROXYPASSWORD] ?? null);
        }
        self::assertFalse($this->settings->read()['enabled']);
    }

    public function test_settings_are_encrypted_shared_revision_checked_and_bound_to_proxy(): void
    {
        $view = $this->settings->save($this->config(), 1);
        self::assertTrue($view['has_password']);
        self::assertArrayNotHasKey('password', $view);
        self::assertStringNotContainsString('test-only', DB::table(Settings::TABLE)->value('settings'));
        self::assertSame('test-only', app(Settings::class)->draft($view)['password']);
        try { $this->settings->draft(array_replace($view, ['host'=>'1.1.1.1'])); self::fail(); }
        catch (CloudException $e) { self::assertSame('egress_password_required', $e->getMessage()); }
        self::assertSame('', $this->settings->draft(array_replace($view, ['clear_password'=>true]))['password']);
        $this->expectExceptionMessage('config_changed');
        $this->config();
    }

    public static function providers(): array
    {
        return [['linode','api.linode.com'], ['digitalocean','api.digitalocean.com'], ['vultr','api.vultr.com']];
    }

    #[DataProvider('providers')]
    public function test_uncertain_writes_are_not_replayed_and_reads_use_original_identity($provider, $host): void
    {
        $this->settings->save($this->config(), 1);
        $account = new Account(['provider'=>$provider, 'credentials'=>['api_token'=>'original-only']]);
        $this->fake([407, 407, 200]);
        $transport = app(Transport::class);
        foreach (['POST','DELETE'] as $method) {
            try { $transport->account($account, $method, 'https://'.$host.'/test'); self::fail(); }
            catch (CloudException $e) { self::assertSame('egress_connection_failed', $e->getMessage()); }
        }
        $transport->account($account, 'GET', 'https://'.$host.'/test/123');
        self::assertCount(3, $this->options);
        foreach ($this->options as [$request, $options]) {
            self::assertSame('socks5h://8.8.8.8:1080', $options['proxy']);
            self::assertTrue($request->hasHeader('Authorization', 'Bearer original-only'));
            if ($request->method() !== 'GET') self::assertSame(2, $options['_curl_retries']);
        }
    }

    public function test_proxy_cannot_be_a_private_address_or_inject_another_destination(): void
    {
        foreach (['localhost','127.0.0.1','169.254.169.254','10.0.0.1','::1','::ffff:127.0.0.1','fc00::1',
            '2130706433','8.8.8.8@localhost','https://example.com/a','user:pass@host.example'] as $host)
            self::assertFalse(Settings::validHost($host), $host);
        self::assertTrue(Settings::validHost('proxy.example.com'));
        $this->expectExceptionMessage('invalid_provider_origin');
        app(Transport::class)->account(new Account(['provider'=>'linode']), 'GET', 'https://api.linode.com.evil.example/v4');
    }

    private function failTransport(int $errno): void
    {
        Http::fake(function ($request, $options) use ($errno) {
            $this->options[] = [$request, $options];
            if (count($this->options) === 1)
                throw new \GuzzleHttp\Exception\ConnectException('simulated', $request->toPsrRequest(), null, ['errno'=>$errno]);
            return Http::response(['ip'=>'1.1.1.1']);
        });
    }

    public function test_read_timeout_can_fall_back_without_forwarding_proxy_credentials(): void
    {
        $this->failTransport(28);
        $answer = app(Transport::class)->probe($this->config());
        self::assertSame(['mode'=>'direct_fallback','ip'=>'1.1.1.1','ok'=>true], $answer);
        self::assertCount(2, $this->options);
        self::assertSame('', $this->options[1][1]['proxy']);
        self::assertArrayNotHasKey(CURLOPT_PROXYPASSWORD, $this->options[1][1]['curl'] ?? []);
    }

    public function test_certificate_failure_does_not_trigger_fallback(): void
    {
        $this->failTransport(60);
        self::assertSame(['mode'=>'proxy','ip'=>null,'ok'=>false], app(Transport::class)->probe($this->config()));
        self::assertCount(1, $this->options);
    }

    public function test_lost_create_reply_is_not_proof_for_credential_rotation(): void
    {
        $this->settings->save($this->config(), 1);
        config(['machine_provision.allow_live'=>true]);
        $this->failTransport(28);
        $account = new Account(['provider'=>'linode', 'credentials'=>['api_token'=>'synthetic']]);
        try {
            app(LinodeProvisionClient::class)->create($account, ['metadata'=>['user_data'=>base64_encode('fixture')]], time());
            self::fail('Timeout should not accept a create or authorize another attempt');
        } catch (CloudRequestFailure $e) {
            self::assertSame('unknown', $e->decision['outcome']);
            self::assertFalse($e->decision['rotation_candidate']);
        }
        self::assertCount(1, $this->options);
        self::assertSame('POST', $this->options[0][0]->method());
    }

    public function test_admin_endpoints_validate_and_do_not_return_passwords_or_call_a_provider(): void
    {
        $this->bindJsonResponseFactory();
        $controller = app(\App\Http\Controllers\V2\Admin\Server\MachineCloudEgressController::class);
        $request = \Illuminate\Http\Request::create('/unused', 'POST', $this->config());
        $request->setUserResolver(fn () => (object)['id'=>1,'is_admin'=>true]);
        $response = $controller->save($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('test-only', $response->getContent());
        self::assertSame(2, $response->getData(true)['data']['revision']);
        self::assertTrue($controller->show($request)->getData(true)['data']['has_password']);
        self::assertSame(409, $controller->save($request)->getStatusCode());
        $request->setUserResolver(fn () => (object)['id'=>2,'is_admin'=>false]);
        foreach (['save','show','probe'] as $action) {
            try { $controller->$action($request, app(Transport::class)); self::fail('Administrator required'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { self::assertSame(403, $e->getStatusCode()); }
        }
        Http::assertNothingSent();
    }
}
