<?php

namespace Tests\Unit\Services;

use App\Console\Commands\ImportSubscriptionRiskPolicy;
use App\Http\Controllers\V1\Client\ClientController;
use App\Http\Controllers\V2\Admin\SubscriptionControlController;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\InterceptResponseException;
use App\Services\RiskCenter\SubscriptionPolicy;
use App\Services\RiskCenter\Rules\SubscriptionBehaviorBaseline;
use App\Services\RiskCenter\Rules\SubscriptionControlEventStore;
use App\Services\RiskCenter\Rules\SubscriptionRiskResponsePolicy;
use App\Services\RiskCenter\Rules\SubscriptionRuleRotation;
use App\Services\RiskCenter\Rules\SubscriptionRuleHealth;
use App\Services\RiskCenter\Rules\SubscriptionRiskAnalyzer;
use App\Services\UserOnlineService;
use Illuminate\Support\Carbon;
use App\Services\ServerMachine\MachineRiskCredentialActions;
use App\Services\SubscriptionControlHighRiskUserService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Plugin\SubscriptionControl\Plugin;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class BuiltinSubscriptionPolicyTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    use \Tests\Support\WithBurstRedis;
    private const SOURCE = 'plugins:enabled:list';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInMemoryDatabase();
        $this->bindJsonResponseFactory();
        Schema::create('v2_plugins', function (Blueprint $t) {
            $t->id(); $t->string('code'); $t->boolean('is_enabled'); $t->text('config');
        });
        (require database_path('migrations/2026_12_10_230000_create_subscription_risk_policy.php'))->up();
    }

    private function runImport(?string $digest = null, string $source = 'enabled-cache'): array
    {
        $cmd = new ImportSubscriptionRiskPolicy();
        $cmd->setLaravel(app());
        $tester = new CommandTester($cmd);
        $args = ['--source' => $source];
        if ($digest !== null) $args['--confirm'] = $digest;
        return [$tester->execute($args), trim($tester->getDisplay())];
    }

    public function test_bundled_schema_only_changes_reviewed_ua_defaults_and_baseline_copy(): void
    {
        $legacy = json_decode(file_get_contents(base_path('plugins-core/SubscriptionControl/config.json')), true, 512, JSON_THROW_ON_ERROR);
        $fields = $legacy['config'];
        $keep = ['Censys', 'Shodan', 'zgrab', 'zmap', 'masscan', 'nuclei', 'sqlmap', 'Nikto'];
        $moved = array_diff(explode("\n", $fields['ua_blacklist']['default']), $keep);
        self::assertCount(24, $moved);
        $fields['ua_blacklist']['default'] = implode("\n", $keep);
        $fields['ua_block_only_keywords']['default'] .= "\n" . implode("\n", $moved);
        $builtin = SubscriptionPolicy::fields();
        self::assertStringContainsString('仅观察', $builtin['enable_behavior_baseline_observation']['description']);
        self::assertStringContainsString('60～74', $builtin['behavior_baseline_score_threshold']['description']);
        foreach (['enable_behavior_baseline_observation', 'behavior_baseline_score_threshold'] as $field) {
            foreach (['label', 'description'] as $key) $fields[$field][$key] = $builtin[$field][$key];
        }
        self::assertSame($fields, $builtin);
    }

    private function stage(array $config): string
    {
        Cache::put(self::SOURCE, [['code' => 'subscription_control', 'config' => json_encode($config)]]);
        [$rc, $preview] = $this->runImport();
        self::assertSame(0, $rc);
        return json_decode($preview, true, 512, JSON_THROW_ON_ERROR)['digest'];
    }

    public function test_cache_only_import_requires_matching_review_and_preserves_receipts_and_ai_gate(): void
    {
        foreach (['v2_subscription_control_event', 'v2_machine_risk_credential_action'] as $name) {
            Schema::create($name, fn (Blueprint $t) => $t->string('proof'));
            DB::table($name)->insert(['proof' => 'old-receipt']);
        }
        self::assertSame(1, $this->runImport()[0]);
        $old = $this->stage(['enable_rate_limit' => false, 'rate_limit_requests' => 10]);
        $digest = $this->stage(['enable_rate_limit' => false, 'rate_limit_requests' => 11]);
        self::assertSame(1, $this->runImport($old)[0]);
        self::assertSame(0, DB::table('v2_subscription_risk_policy')->count());
        self::assertSame(0, $this->runImport($digest)[0]);
        self::assertSame(0, $this->runImport($digest)[0]);
        self::assertSame(1, DB::table('v2_subscription_risk_policy')->count());
        Cache::forget(self::SOURCE);
        Schema::drop('v2_plugins');
        config(['risk_center.builtin_subscription' => true]);
        self::assertFalse(SubscriptionPolicy::aiEnabled());
        self::assertFalse(SubscriptionPolicy::decode(SubscriptionPolicy::row()->config)['enable_rate_limit']);
        foreach (['v2_subscription_control_event', 'v2_machine_risk_credential_action'] as $name) {
            self::assertSame(['old-receipt'], DB::table($name)->pluck('proof')->all());
        }
    }

    public function test_missing_builtin_policy_never_uses_legacy_cache_or_defaults(): void
    {
        $this->stage(['enable_rate_limit' => true]);
        config(['risk_center.builtin_subscription' => true]);
        $this->expectExceptionMessage('subscription_risk_policy_not_imported');
        SubscriptionPolicy::engine();
    }

    public function test_database_source_preserves_disabled_policy_even_if_cache_still_enables_it(): void
    {
        $this->stage(['enable_rate_limit' => true]);
        DB::table('v2_plugins')->insert(['code' => 'subscription_control', 'is_enabled' => false, 'config' => '{"enable_rate_limit":false}']);
        [, $json] = $this->runImport(null, 'database');
        $preview = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($preview['sources_agree']);
        self::assertSame(0, $this->runImport($preview['digest'], 'database')[0]);
        config(['risk_center.builtin_subscription' => true]);
        self::assertNull(SubscriptionPolicy::engine());
        self::assertFalse(SubscriptionPolicy::aiEnabled());
    }

    public function test_builtin_http_counts_once_with_legacy_adapter_present_then_throttles_without_rotating(): void
    {
        $digest = $this->stage(['enable_rate_limit' => true, 'rate_limit_requests' => 2, 'rate_limit_window' => 300,
            'enable_ip_intelligence' => false, 'enable_auto_trusted_node_ips' => false, 'enable_auto_trusted_machine_ips' => false,
            'enable_auto_trusted_node_dns' => false, 'enable_email_notice' => false, 'enable_telegram_notice' => false]);
        self::assertSame(0, $this->runImport($digest)[0]);
        config(['risk_center.builtin_subscription' => true]);
        $plugin = new Plugin('subscription_control');
        $plugin->boot();
        self::assertFalse(HookManager::hasHook('client.subscribe.access'));
        self::assertFalse(HookManager::hasHook('user.subscribe.response'));
        // A previously registered callback must also become inert; skipping new registration alone is insufficient.
        config(['risk_center.builtin_subscription' => false]);
        $plugin->setConfig(['enable_rate_limit' => true, 'rate_limit_requests' => 2, 'rate_limit_window' => 300]);
        $plugin->boot();
        config(['risk_center.builtin_subscription' => true]);
        self::assertTrue(HookManager::hasHook('client.subscribe.access'));
        $this->createUserTable();
        $user = User::create(['email' => 'unit@example.test', 'uuid' => 'unchanged', 'token' => 'synthetic', 'transfer_enable' => 100]);
        Cache::put('subscription_control:rate_limit:' . $user->id, [time()], 300);
        $request = Request::create('/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'Unit']);
        $request->setUserResolver(fn () => $user);
        $controller = new class extends ClientController {
            public function doSubscribe(Request $request, $user, $servers = null) { return response('ok'); }
        };
        self::assertSame(200, $controller->subscribe($request)->getStatusCode());
        self::assertCount(2, Cache::get('subscription_control:rate_limit:' . $user->id));
        try {
            $controller->subscribe($request);
            self::fail('Expected HTTP 429 on exhaustion of the existing window');
        } catch (InterceptResponseException $e) {
            self::assertSame(429, $e->getResponse()->getStatusCode());
        }
        self::assertSame('unchanged', $user->refresh()->uuid);
        self::assertSame('synthetic', $user->token);
    }

    public function test_account_limit_still_returns_429_when_block_audit_writes_fail(): void
    {
        $this->runImport($this->stage(['enable_rate_limit' => true, 'rate_limit_requests' => 30, 'rate_limit_window' => 300,
            'enable_ip_intelligence' => false, 'enable_auto_trusted_node_ips' => false, 'enable_auto_trusted_machine_ips' => false,
            'enable_auto_trusted_node_dns' => false, 'enable_email_notice' => false, 'enable_telegram_notice' => false]));
        config(['risk_center.builtin_subscription' => true]);
        $this->createUserTable();
        $user = User::create(['uuid' => 'unchanged', 'token' => 'synthetic', 'transfer_enable' => 100]);
        $request = Request::create('/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'Unit']);
        $request->setUserResolver(fn () => $user);
        $client = new class extends ClientController {
            public function doSubscribe(Request $request, $user, $servers = null) { return response('ok'); }
        };
        $cache = new class(Cache::getFacadeRoot()) {
            public string $fault = '';
            public int $failures = 0;
            public function __construct(private object $inner) {}
            public function __call(string $method, array $args) {
                if ($this->fault !== '' && is_string($args[0] ?? null) && str_starts_with($args[0], $this->fault)) {
                    $this->failures++;
                    throw new \RuntimeException('synthetic audit write failure');
                }
                return $this->inner->{$method}(...$args);
            }
        };
        Cache::swap($cache);
        for ($i = 1; $i <= 30; $i++) self::assertSame(200, $client->subscribe($request)->getStatusCode());
        foreach (['subscription_control:blocked_count:', 'subscription_control:last_event:'] as $fault) {
            $cache->fault = $fault;
            try {
                $client->subscribe($request);
                self::fail('An audit failure must not admit an over-quota subscription');
            } catch (InterceptResponseException $e) {
                self::assertSame(429, $e->getResponse()->getStatusCode());
                self::assertTrue($e->getResponse()->headers->hasCacheControlDirective('no-store'));
            }
        }
        self::assertSame(2, $cache->failures);
        self::assertCount(30, Cache::get('subscription_control:rate_limit:' . $user->id));
        self::assertContains('audit', SubscriptionRuleHealth::recent());
        self::assertSame(['unchanged', 'synthetic', false], [$user->refresh()->uuid, $user->token, (bool) $user->banned]);
    }

    public static function deniedSourceFaults(): array
    {
        return [
            'request telemetry' => ['subscription_control:telemetry:pulls:', 'add', 1],
            'block audit counter' => ['subscription_control:blocked_count:', 'increment', 1],
            'recent event write' => ['subscription_control:recent_events', 'put', 1],
            'notification cooldown' => ['subscription_control:notify_cooldown:', 'add', 1],
            'email dispatch' => ['', 'dispatch', 0],
            'database audit insert' => ['', 'insert', 0],
            'later UA sampling not required for a denial' => ['subscription_control:risk:ua:', 'put', 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deniedSourceFaults')]
    public function test_existing_source_ban_holds_when_reporting_fails(string $prefix, string $method, int $hits): void
    {
        $this->runImport($this->stage(['enable_source_ip_denylist' => true, 'source_ip_deny_cidrs' => '198.51.100.0/28',
            'enable_multi_ua_detection' => true, 'enable_email_notice' => $method === 'dispatch', 'enable_telegram_notice' => false,
            'enable_ip_intelligence' => false, 'enable_auto_trusted_node_ips' => false, 'enable_auto_trusted_machine_ips' => false,
            'enable_auto_trusted_node_dns' => false]));
        config(['risk_center.builtin_subscription' => true]);
        $this->createUserTable();
        $user = User::create(['email' => 'example@example.test', 'uuid' => 'unchanged', 'token' => 'synthetic', 'transfer_enable' => 100]);
        $before = SubscriptionPolicy::row()->config;
        $request = Request::create('/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.5', 'HTTP_USER_AGENT' => 'sing-box/1.0']);
        $request->setUserResolver(fn () => $user);
        $cache = new class(Cache::getFacadeRoot(), $prefix, $method) {
            public int $hits = 0;
            public function __construct(private object $inner, private string $prefix, private string $faultMethod) {}
            public function __call(string $method, array $args) {
                if ($method === $this->faultMethod && str_starts_with((string) $args[0], $this->prefix)) {
                    $this->hits++;
                    throw new \RuntimeException('synthetic reporting failure');
                }
                return $this->inner->{$method}(...$args);
            }
        };
        Cache::swap($cache);
        $inserts = 0;
        if ($method === 'insert') {
            (require database_path('migrations/2026_05_30_000001_create_subscription_control_event_table.php'))->up();
            DB::connection()->beforeExecuting(static function ($sql) use (&$inserts) {
                if (str_starts_with($sql, 'insert into "v2_subscription_control_event"')) {
                    $inserts++;
                    throw new \RuntimeException('synthetic audit insert failure');
                }
            });
        }
        if ($method === 'dispatch') {
            $context = $this->createStub(\App\Services\NotificationSiteContextService::class);
            $context->method('forUser')->willReturn(['app_name' => 'test', 'app_url' => 'https://example.test']);
            app()->instance(\App\Services\NotificationSiteContextService::class, $context);
            $bus = $this->createMock(\Illuminate\Contracts\Bus\Dispatcher::class);
            $bus->expects($this->once())->method('dispatch')->with($this->isInstanceOf(\App\Jobs\SendEmailJob::class))
                ->willThrowException(new \RuntimeException('synthetic mail queue failure'));
            app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $bus);
        }
        $client = new class extends ClientController {
            public function doSubscribe(Request $request, $user, $servers = null) { return response('unexpected subscription'); }
        };
        try {
            $client->subscribe($request);
            self::fail('An existing source ban must deny the request even if reporting fails');
        } catch (InterceptResponseException $e) {
            $response = $e->getResponse();
            self::assertSame(403, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertStringContainsString('订阅来源 IP 命中黑名单', $response->getContent());
        }
        self::assertSame($hits, $cache->hits);
        if ($method === 'insert') {
            self::assertSame(1, $inserts);
            self::assertSame(0, DB::table('v2_subscription_control_event')->count());
        }
        self::assertSame($before, SubscriptionPolicy::row()->config);
        self::assertSame(['unchanged', 'synthetic', false], [$user->refresh()->uuid, $user->token, (bool) $user->banned]);
    }

    public function test_native_admin_write_requires_current_revision_and_retains_unedited_rules(): void
    {
        $this->runImport($this->stage(['enable_rate_limit' => false, 'rate_limit_requests' => 10]));
        config(['risk_center.builtin_subscription' => true]);
        Schema::drop('v2_plugins');
        $controller = new SubscriptionControlController();
        $rev = $controller->policy()->getData(true)['data']['revision'];
        $save = fn ($value) => $controller->savePolicy(Request::create('/', 'POST', ['revision' => $rev, 'rules' => ['rate_limit_requests' => $value]]));
        self::assertSame(422, $save('invalid')->getStatusCode());
        self::assertSame(200, $save(11)->getStatusCode());
        self::assertSame(409, $save(12)->getStatusCode());
        self::assertSame(['enable_rate_limit' => false, 'rate_limit_requests' => 11], SubscriptionPolicy::decode(SubscriptionPolicy::row()->config));
    }

    public function test_action_patch_is_scoped_and_changes_the_actual_http_outcome(): void
    {
        $before = ['enable_ua_reset_token' => true, 'ua_reset_keywords' => 'synthetic-probe', 'ua_reset_exclude_keywords' => '',
            'multi_ua_action' => 'reset_token_uuid', 'enable_auto_trusted_node_ips' => false,
            'enable_ip_intelligence' => false, 'enable_email_notice' => false, 'enable_telegram_notice' => false];
        $this->runImport($this->stage($before));
        config(['risk_center.builtin_subscription' => true]);
        $admin = new SubscriptionControlController();
        $patch = fn($data) => $admin->savePolicy(Request::create('/', 'POST', [
            'revision' => $admin->policy()->getData(true)['data']['revision'], 'rules' => $data,
        ]))->getStatusCode();
        $this->createUserTable();
        $user = User::create(['uuid' => 'unchanged', 'token' => 'synthetic', 'transfer_enable' => 100]);
        $request = Request::create('/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'Synthetic-Probe']);
        $request->setUserResolver(fn () => $user);
        $client = new class extends ClientController {
            public function doSubscribe(Request $request, $user, $servers = null) { return response('ok'); }
        };
        $pull = function () use ($client, $request) {
            try { return $client->subscribe($request)->getStatusCode(); }
            catch (InterceptResponseException $e) { return $e->getResponse()->getStatusCode(); }
        };
        self::assertSame(200, $pull());
        foreach (['reset_all', 'block_and_ban_ip', ['block']] as $invalid) {
            self::assertSame(422, $patch(['response_legacy_ua' => $invalid]));
        }
        self::assertSame(422, $patch(['response_rate' => 'observe']));
        self::assertSame($before, SubscriptionPolicy::decode(SubscriptionPolicy::row()->config));
        foreach (['block' => 403, 'throttle' => 429, 'observe' => 200] as $action => $http) {
            self::assertSame(200, $patch(['response_legacy_ua' => $action]));
            self::assertSame($http, $pull());
            self::assertSame($before + ['response_legacy_ua' => $action], SubscriptionPolicy::decode(SubscriptionPolicy::row()->config));
            self::assertSame(['unchanged', 'synthetic'], [$user->refresh()->uuid, $user->token]);
        }
    }

    private function installRotationFixture(array $rules): User
    {
        DB::connection()->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager());
        $actions = array_intersect_key($rules, SubscriptionRiskResponsePolicy::fields());
        $this->runImport($this->stage(array_diff_key($rules, $actions) + ['enable_email_notice' => false, 'enable_telegram_notice' => false,
            'enable_ip_intelligence' => false, 'enable_auto_trusted_node_ips' => false, 'enable_auto_trusted_machine_ips' => false,
            'enable_auto_trusted_node_dns' => false]));
        config(['risk_center.builtin_subscription' => true]);
        if ($actions) SubscriptionPolicy::change(fn ($old) => array_replace($old, $actions));
        (require database_path('migrations/2026_12_11_130000_create_subscription_rule_rotation_receipts.php'))->up();
        (require database_path('migrations/2025_12_30_000001_create_user_sync_tables.php'))->up();
        $this->createUserTable();
        return User::create(['uuid' => 'original-uuid', 'token' => 'original-link', 'transfer_enable' => 100]);
    }

    private function pullAs(User $user, string $address = '127.0.0.1', string $ua = 'Synthetic-Probe'): int
    {
        $r = Request::create('/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => $address, 'HTTP_USER_AGENT' => $ua]);
        $r->setUserResolver(fn () => $user);
        $client = new class extends ClientController {
            public function doSubscribe(Request $request, $user, $servers = null) { return response('ok'); }
        };
        try { return $client->subscribe($r)->getStatusCode(); }
        catch (InterceptResponseException $e) { return $e->getResponse()->getStatusCode(); }
    }

    public function test_burst_response_evidence_and_rotation_receipt(): void
    {
        $this->withBurstRedis(function ($redis) {
            $user = $this->installRotationFixture([]);
            $admin = new SubscriptionControlController();
            $view = $admin->policy()->getData(true)['data'];
            self::assertFalse($view['fields']['enable_multi_ua_burst']['default']);
            self::assertSame(200, $admin->savePolicy(Request::create('/', 'POST', ['revision' => $view['revision'],
                'rules' => ['enable_multi_ua_burst' => true]]))->getStatusCode());
            $controller = new class extends ClientController {
                public function doSubscribe(Request $request, $user, $servers = null) { return response('subscription'); }
            };
            $pull = function ($ua) use ($controller, $user) {
                $r = Request::create('/subscribe', 'GET', ['token' => $user->token], [], [], ['HTTP_USER_AGENT' => $ua]);
                $r->setUserResolver(fn () => $user);
                $res = $controller->subscribe($r);
                return new \Illuminate\Foundation\Http\Events\RequestHandled($r, $res);
            };
            $a = $pull('ClashforWindows/0.19.23');
            $retry = $pull('ClashforWindows/0.20');
            $b = $pull('Shadowrocket/2');
            $c = $pull('v2rayNG/1');
            $d = $pull('Surge/5');
            $base = 'ua-test:risk:ua-burst:{'.\App\Services\RiskCenter\Rules\SubscriptionUaBurst::scope($user).'}:';
            self::assertSame(4, $redis->zCard($base.'classes'));
            self::assertSame(1, $redis->zCard($base.'intervals'));
            self::assertSame([200,200,200,429,429], array_map(fn ($e) => $e->response->getStatusCode(), [$a,$retry,$b,$c,$d]));
            $finish = \App\Services\RiskCenter\SubscriptionProtection::finishBurst(...);
            $finish($c);
            $finish($d);
            $finish(new \Illuminate\Foundation\Http\Events\RequestHandled($b->request, response('denied', 403)));
            self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
            self::assertSame($a->response, $a->request->attributes->get('risk.burst.rendered'));
            self::assertSame('subscription', $a->response->getContent());
            $finish($a);
            self::assertNotFalse($redis->hGet($base.'state', 'ok'));
            self::assertGreaterThanOrEqual((int) $redis->zRange($base.'intervals', 0, 0)[0], (int) $redis->hGet($base.'state', 'ok'));
            $finish($a);
            $finish($retry);
            self::assertSame(['reset_token_uuid'], DB::table(SubscriptionRuleRotation::TABLE)->pluck('action')->all());
            self::assertNotSame($user->token, $user->fresh()->token);
            self::assertNotSame($user->uuid, $user->fresh()->uuid);
        });
    }

    public function test_burst_client_class_ignores_versions_and_retry_but_not_known_platforms(): void
    {
        $client = \App\Services\RiskCenter\Rules\SubscriptionUaBurst::client(...);
        self::assertSame($client('ClashforWindows/0.19.23'), $client('ClashForWindows/0.20 retry'));
        self::assertSame('mihomo:linux', $client('Clash.Meta/1.2 (Linux)'));
        self::assertSame('mihomo:android', $client('mihomo/2 (Linux; Android)'));
        self::assertSame('edge:windows', $client('Mozilla/5.0 (Windows NT 10.0) Chrome/121 Safari/537 Edg/121'));
        self::assertSame('sparkle:?', $client('Sparkle/1.2.3'));
        self::assertNull($client('invented-agent/123'));
        self::assertNull($client('ClashFake/1.0'));
    }

    public function test_burst_denied_requests_never_rotate_and_invalid_subscriptions_cannot_join(): void
    {
        $this->withBurstRedis(function ($redis) {
            $user = $this->installRotationFixture(['enable_source_ip_denylist' => true, 'source_ip_deny_cidrs' => '192.0.2.19/32']);
            $access = fn ($method, $token, $ua) => Request::create('/subscribe', $method, ['token'=>$token], [], [],
                ['REMOTE_ADDR'=>'192.0.2.19','HTTP_USER_AGENT'=>$ua]);
            $r = $access('GET', $user->token, 'Surge/1');
            self::assertFalse(SubscriptionPolicy::engine()->enterBurst($r, $user));
            SubscriptionPolicy::change(fn ($old) => $old + ['enable_multi_ua_burst' => true]);
            foreach ([[$access('HEAD',$user->token,'Surge/1'),$user],[$access('GET','wrong','Surge/1'),$user],
                [$r,(clone $user)->forceFill(['banned'=>true])],[$r,null]] as [$req,$who]) {
                self::assertFalse(SubscriptionPolicy::engine()->enterBurst($req, $who));
                self::assertFalse($req->attributes->has('risk.burst.finish'));
            }
            self::assertSame(0,$redis->dbSize());
            foreach (['Surge/1','Shadowrocket/2','v2rayNG/1','Happ/1'] as $ua) {
                $r = $access('GET',$user->token,$ua);
                $r->setUserResolver(fn () => $user);
                try { (new ClientController())->subscribe($r); self::fail('Existing IP rule must still deny'); }
                catch (InterceptResponseException $e) { $res = $e->getResponse(); }
                self::assertSame(403,$res->getStatusCode());
                \App\Services\RiskCenter\SubscriptionProtection::finishBurst(new \Illuminate\Foundation\Http\Events\RequestHandled($r,$res));
            }
            $events = array_filter(Cache::get('subscription_control:recent_events'),fn ($e) => $e['code']==='multi_ua_burst');
            self::assertSame(['observe','observe'], array_column($events,'action'));
            self::assertSame([4,3], array_column($events,'hit_count'));
            self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
            self::assertSame([$user->token,$user->uuid], [$user->fresh()->token,$user->fresh()->uuid]);
        });
    }

    private function baselineResponse(User $user, int $score, array $signals = []): int
    {
        $engine = SubscriptionPolicy::engine();
        $decisions = [['code' => 'behavior_baseline_observation', 'action' => 'observe', 'reason' => 'fixture',
            'meta' => ['risk_score' => $score, 'signals' => $signals]]];
        try {
            (new \ReflectionMethod($engine, 'applyRiskDecisions'))->invoke($engine, [], $user, $decisions, '127.0.0.1', 'unit', []);
            return 200;
        } catch (InterceptResponseException $e) {
            if ($e->getResponse()->getStatusCode() === 429) self::assertSame('60', $e->getResponse()->headers->get('Retry-After'));
            return $e->getResponse()->getStatusCode();
        }
    }

    public static function baselinePulls(): array
    {
        return [
            'new IP only' => ['new', 'home', [], false, null, 200],
            'new IP and burst' => ['new', 'home', [], true, 50, 429],
            'new region and IP' => ['new', 'away', [], false, null, 200],
            'burst and mismatch' => ['old', 'home', ['away'], true, 60, 429],
            'new region and mismatch' => ['old', 'away', ['home'], false, null, 200],
            'new region, IP and mismatch' => ['new', 'away', ['home'], false, null, 200],
            'new region, IP and burst' => ['new', 'away', [], true, 70, 429],
            'new risky UA, IP and mismatch' => ['new', 'home', ['away'], false, 70, 429, 'script'],
            'new risky UA and region' => ['new', 'away', ['home'], false, 80, 403, 'script'],
            'unknown UA and region' => ['new', 'away', ['home'], false, 55, 429, 'unknown'],
            'three independent dimensions' => ['new', 'away', ['home'], true, 105, 403, 'script'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('baselinePulls')]
    public function test_mature_baseline_scores_and_real_receipts(string $ip, string $region, array $online,
        bool $burst, ?int $score, int $status, string $client = 'mobile'): void
    {
        $rules = ['enable_behavior_baseline_observation' => true, 'response_behavior_baseline' => 'reset_token_uuid'];
        $user = $this->installRotationFixture($rules);
        $baseline = new SubscriptionBehaviorBaseline($rules);
        for ($i=0; $i<8; $i++) {
            self::assertNull($baseline->observe($user->id, $user->token, 'old', 'mobile', 'home'));
        }
        if ($burst) {
            $key = 'subscription_control:behavior_baseline:'.$user->id.':'.hash('sha256', $user->token);
            Cache::put($key, array_replace(Cache::get($key), ['last_seen_at'=>time()-1, 'average_interval_seconds'=>300]), 600);
        }
        $hit = $baseline->observe($user->id, $user->token, $ip, $client, $region, $online);
        self::assertSame($score, $hit['risk_score'] ?? null);
        self::assertSame($status, $hit === null ? 200 : $this->baselineResponse($user, $hit['risk_score'], $hit['signals']));
        if ($hit !== null) {
            self::assertSame($status === 429 ? 'throttle' : 'reset_token_uuid', Cache::get('subscription_control:recent_events')[0]['action']);
        }
        self::assertSame($status === 403 ? 1 : 0, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    public function test_only_successfully_delivered_subscriptions_train_once_and_a_late_response_cannot_rewind_learning(): void
    {
        $user = $this->installRotationFixture(['enable_behavior_baseline_observation' => true]);
        $key = 'subscription_control:behavior_baseline:'.$user->id.':'.hash('sha256', $user->token);
        $client = new class extends ClientController {
            public int $status = 200;
            public string $body = 'fixture';
            public function doSubscribe(Request $request, $user, $servers = null) { return response($this->body, $this->status); }
        };
        $pull = function (string $ua = 'Sparkle/1', ?string $token = null) use ($client, $user) {
            $r = Request::create('/subscribe', 'GET', ['token'=>$token ?? $user->token], [], [], ['HTTP_USER_AGENT'=>$ua]);
            $r->setUserResolver(fn () => $user);
            return new \Illuminate\Foundation\Http\Events\RequestHandled($r, $client->subscribe($r));
        };
        $finish = \App\Services\RiskCenter\SubscriptionProtection::finishBaseline(...);
        foreach ([403, 429, 500] as $status) {
            $client->status = $status;
            $finish($pull());
        }
        $client->status = 200;
        $client->body = '';
        $finish($pull());
        $client->body = 'fixture';
        $finish($pull('Sparkle/1', 'wrong'));
        $replaced = $pull();
        $finish(new \Illuminate\Foundation\Http\Events\RequestHandled($replaced->request, response('unrelated', 200)));
        $late = $pull('Surge/1');
        $ok = $pull();
        self::assertFalse(Cache::has($key));
        $finish($ok);
        $finish($ok);
        $finish($late);
        self::assertSame(1, Cache::get($key)['observations']);
        self::assertSame(['sparkle'=>1], Cache::get($key)['ua_counts']);
        $finish($pull());
        self::assertSame(2, Cache::get($key)['observations']);
    }

    public function test_later_observe_only_ua_rule_and_rate_limit_never_train_the_baseline(): void
    {
        $user = $this->installRotationFixture(['enable_behavior_baseline_observation'=>true, 'enable_ua_reset_token'=>true,
            'ua_reset_keywords'=>'Sparkle', 'response_legacy_ua'=>'observe', 'enable_rate_limit'=>true,
            'rate_limit_requests'=>1, 'rate_limit_window'=>300]);
        $client = new class extends ClientController {
            public function doSubscribe(Request $request, $user, $servers = null) { return response('fixture'); }
        };
        foreach (['Sparkle/1'=>200, 'Surge/1'=>429] as $ua=>$expected) {
            $r = Request::create('/subscribe', 'GET', ['token'=>$user->token], [], [], ['HTTP_USER_AGENT'=>$ua]);
            $r->setUserResolver(fn () => $user);
            try { $res = $client->subscribe($r); }
            catch (InterceptResponseException $e) { $res = $e->getResponse(); }
            self::assertSame($expected, $res->getStatusCode());
            \App\Services\RiskCenter\SubscriptionProtection::finishBaseline(new \Illuminate\Foundation\Http\Events\RequestHandled($r, $res));
            self::assertFalse(Cache::has('subscription_control:behavior_baseline:'.$user->id.':'.hash('sha256', $user->token)));
        }
    }

    public function test_isolated_redis_skips_contended_or_stale_learning_and_preserves_a_clean_baseline(): void
    {
        $this->withBurstRedis(function () {
            Cache::setDefaultDriver('redis');
            $key = 'subscription_control:behavior_baseline:17:'.hash('sha256','sample');
            $rule = new SubscriptionBehaviorBaseline(['behavior_baseline_min_observations'=>3]);
            $pending = [];
            $defer = static function (\Closure $learn) use (&$pending) { $pending[] = $learn; };
            foreach (['busy','late','current'] as $name) {
                $rule->observe(17, 'sample', $name, 'mobile', 'home', deferLearning: $defer);
            }
            self::assertCount(3, $pending);
            Cache::lock($key.':learn', 5)->get($pending[0]);
            self::assertFalse(Cache::has($key));
            $pending[2]();
            $pending[1]();
            self::assertSame(['current'=>1], Cache::get($key)['ip_counts']);
            for ($i=0; $i<2; $i++) {
                $rule->observe(17, 'sample', 'current', 'mobile', 'home', deferLearning: $defer);
                $pending[3+$i]();
            }
            $snapshot = Cache::get($key);
            self::assertSame(3, $snapshot['observations']);
            $event = $rule->observe(17, 'sample', 'new', 'script', 'away', ['home'], riskyClient:true, deferLearning:$defer);
            self::assertSame(80, $event['risk_score']);
            self::assertSame(2, $event['ip_count']);
            self::assertContains('away', $event['regions']);
            self::assertContains('script', $event['ua_categories']);
            self::assertNull($rule->observe(17, 'sample', 'new', 'script', 'away', ['home'], riskyClient:true, deferLearning:$defer));
            self::assertCount(5, $pending);
            self::assertSame($snapshot, Cache::get($key));
        });
    }

    public function test_redis_medium_evidence_is_scoped_expires_and_respects_custom_cooldown(): void
    {
        $this->withBurstRedis(function ($redis) {
            Cache::setDefaultDriver('redis');
            $rule = new SubscriptionBehaviorBaseline(['behavior_baseline_event_cooldown_seconds'=>3600]);
            $key = 'subscription_control:baseline_medium:7:'.hash('sha256', 'link');
            self::assertNotNull($rule->throttleReason(7, 'link', 65));
            self::assertGreaterThan(86390, $redis->ttl('ua-test:'.$key));
            Cache::put($key, time()-1900, 600);
            self::assertNotNull($rule->throttleReason(7, 'link', 70));
            Cache::put($key, time()-3601, 600);
            self::assertNotNull($rule->throttleReason(8, 'link', 65));
            self::assertNotNull($rule->throttleReason(7, 'new-link', 65));
            self::assertNull($rule->throttleReason(7, 'link', 65));
            foreach ([time()-86400, time()+100, 'bad', false] as $untrusted) {
                Cache::put($key, $untrusted, 60);
                self::assertNotNull($rule->throttleReason(7, 'link', 65));
            }
        });
    }

    public function test_low_scores_throttle_without_priming_or_using_the_medium_repeat_window(): void
    {
        $user = $this->installRotationFixture(['response_behavior_baseline' => 'reset_token_uuid']);
        $key = 'subscription_control:baseline_medium:'.$user->id.':'.hash('sha256', $user->token);
        foreach ([45, 50, 55, 59] as $score) {
            self::assertSame(429, $this->baselineResponse($user, $score));
            self::assertSame('throttle', Cache::get('subscription_control:recent_events')[0]['action']);
        }
        self::assertFalse(Cache::has($key));
        Cache::put($key, time()-1801, 600);
        self::assertSame(429, $this->baselineResponse($user, 59));
        self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
        self::assertSame(['original-link', 'original-uuid'], [$user->refresh()->token, $user->uuid]);
    }

    public function test_first_refresh_mismatch_throttles_and_a_later_wave_uses_configured_rotation(): void
    {
        $user = $this->installRotationFixture(['response_behavior_baseline' => 'reset_token_uuid']);
        $signals = ['behavior_online_region_mismatch', 'behavior_pull_burst', 'behavior_combined_deviation'];
        $key = 'subscription_control:baseline_medium:'.$user->id.':'.hash('sha256', $user->token);
        self::assertSame(429, $this->baselineResponse($user, 60, $signals));
        self::assertSame('throttle', Cache::get('subscription_control:recent_events')[0]['action']);
        $first = Cache::get($key);
        self::assertIsInt($first);
        Cache::put($key, $first-100, 600);
        self::assertSame(429, $this->baselineResponse($user, 65, ['behavior_new_region', 'behavior_online_region_mismatch', 'behavior_combined_deviation']));
        self::assertSame($first-100, Cache::get($key));
        self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
        self::assertSame('original-link', $user->fresh()->token);
        Cache::put($key, (string) (time()-1801), 600);
        self::assertSame(403, $this->baselineResponse($user, 74));
        self::assertSame(403, $this->baselineResponse($user, 60, $signals));
        self::assertSame(['reset_token_uuid'], DB::table(SubscriptionRuleRotation::TABLE)->pluck('action')->all());
        self::assertNotSame('original-uuid', $user->fresh()->uuid);
        self::assertSame(429, $this->baselineResponse($user->fresh(), 65));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rotations')]
    public function test_high_baseline_score_uses_only_selected_credentials(string $action, bool $link, bool $uuid): void
    {
        $user = $this->installRotationFixture(['response_behavior_baseline' => $action]);
        self::assertSame(403, $this->baselineResponse($user, 75));
        self::assertSame(403, $this->baselineResponse($user, 95));
        $current = $user->fresh();
        self::assertSame($link, $current->token !== $user->token);
        self::assertSame($uuid, $current->uuid !== $user->uuid);
        self::assertSame([$action], DB::table(SubscriptionRuleRotation::TABLE)->pluck('action')->all());
    }

    public function test_observe_only_never_throttles_rotates_or_primes_a_medium_hit(): void
    {
        $user = $this->installRotationFixture(['response_behavior_baseline' => 'observe']);
        foreach ([45, 65, 75, 120] as $score) {
            self::assertSame(200, $this->baselineResponse($user, $score));
            self::assertSame('observe', Cache::get('subscription_control:recent_events')[0]['action']);
        }
        self::assertFalse(Cache::has('subscription_control:baseline_medium:'.$user->id.':'.hash('sha256', $user->token)));
        self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    public function test_cross_rule_cooldown_does_not_suppress_a_verified_ban_or_record_a_second_rotation(): void
    {
        $u = $this->installRotationFixture(['enable_ua_reset_token'=>true, 'ua_reset_keywords'=>'old-client',
            'response_legacy_ua'=>'reset_token_uuid', 'enable_ua_blacklist'=>true, 'ua_blacklist'=>'synthetic-probe',
            'enable_source_ip_denylist'=>true, 'source_ip_deny_cidrs'=>'',
            'response_malicious_ua'=>['response'=>'block_and_ban_ip','credentials'=>'reset_token_uuid']]);
        self::assertSame(403, $this->pullAs($u, '127.0.0.1', 'old-client'));
        $current = $u->fresh();
        self::assertSame(403, $this->pullAs($current, '8.8.8.8'));
        self::assertSame(['ua_reset'], DB::table(SubscriptionRuleRotation::TABLE)->pluck('rule_code')->all());
        self::assertSame('block', Cache::get('subscription_control:recent_events')[0]['action']);
        self::assertSame('8.8.8.8', SubscriptionPolicy::decode(SubscriptionPolicy::row()->config)['source_ip_deny_cidrs']);
        self::assertSame([$current->token,$current->uuid], [$u->refresh()->token,$u->uuid]);
        DB::table(SubscriptionRuleRotation::TABLE)->update(['applied_at'=>time()-1800]);
        self::assertSame(403, $this->pullAs($current, '1.1.1.1'));
        self::assertSame(2, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    public static function rotations(): array
    {
        return [['reset_subscription', true, false], ['reset_uuid', false, true], ['reset_token_uuid', true, true]];
    }

    public function test_legacy_ua_exclusion_is_not_a_subscription_whitelist(): void
    {
        $ua = 'ClashforWindows/0.19.23';
        $user = $this->installRotationFixture([
            'enable_ua_reset_token' => true, 'ua_reset_keywords' => 'ClashForWindows', 'ua_reset_exclude_keywords' => $ua,
            'enable_behavior_baseline_observation' => true, 'behavior_baseline_score_threshold' => 1,
            'behavior_baseline_min_observations' => 3, 'response_behavior_baseline' => 'reset_token_uuid',
            'response_legacy_ua' => 'reset_token_uuid', 'enable_source_ip_denylist' => true, 'source_ip_deny_cidrs' => '192.0.2.19/32',
            'enable_rate_limit' => true, 'rate_limit_requests' => 4, 'rate_limit_window' => 300,
        ]);
        for ($i = 0; $i < 3; $i++) self::assertSame(200, $this->pullAs($user, '127.0.0.1', 'Sparkle/1'));
        self::assertSame(200, $this->pullAs($user, '127.0.0.1', $ua));
        self::assertSame(429, $this->pullAs($user, '127.0.0.1', $ua));
        self::assertSame(403, $this->pullAs($user, '192.0.2.19', $ua));
        self::assertSame(['original-link', 'original-uuid'], [$user->refresh()->token, $user->uuid]);
        self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rotations')]
    public function test_explicit_rule_hit_rotates_only_selected_credentials_without_leak_confirmation(string $action, bool $link, bool $uuid): void
    {
        $account = $this->installRotationFixture(['enable_ua_reset_token' => true, 'ua_reset_keywords' => 'synthetic-probe']);
        $admin = new SubscriptionControlController();
        $rev = $admin->policy()->getData(true)['data']['revision'];
        self::assertSame(200, $admin->savePolicy(Request::create('/', 'POST', ['revision' => $rev,
            'rules' => ['response_legacy_ua' => $action]]))->getStatusCode());
        self::assertSame(403, $this->pullAs($account));
        $current = $account->fresh();
        self::assertSame($link, $current->token !== $account->token);
        self::assertSame($uuid, $current->uuid !== $account->uuid);
        self::assertSame(403, $this->pullAs($account)); // Earlier authenticated request being replayed.
        self::assertSame(403, $this->pullAs($current));
        self::assertSame([$current->token,$current->uuid], [$account->refresh()->token,$account->uuid]);
        self::assertSame([$action], DB::table(SubscriptionRuleRotation::TABLE)->pluck('action')->all());
        self::assertSame($uuid ? 1 : 0, DB::table('user_sync_events')->where('old_uuid', 'original-uuid')->count());
    }

    public function test_all_account_rules_expose_distinct_rotations_but_reserved_rules_never_do(): void
    {
        $fields = SubscriptionRiskResponsePolicy::fields();
        $rules = explode(' ', 'source_batch multi_ua multi_region region_online ip_limit legacy_ua online_ip leak_guard malicious_ua browser_ua client_ua_whitelist behavior_baseline one_time');
        self::assertEqualsCanonicalizing(array_map(fn ($id) => 'response_'.$id, $rules), array_keys($fields));
        foreach ($fields as $f) self::assertSame([], array_diff(SubscriptionRiskResponsePolicy::ROTATIONS, $f['options']));
        foreach (['rate_limit','source_ip_denylist','node'] as $code) {
            self::assertNull(SubscriptionRiskResponsePolicy::rotation($code, ['response_'.$code => 'reset_uuid']));
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rotations')]
    public function test_malicious_ua_bans_and_rotates_selected_credentials_only_once(string $action, bool $link, bool $uuid): void
    {
        $user = $this->installRotationFixture(['enable_ua_blacklist' => true, 'ua_blacklist' => 'synthetic-probe',
            'enable_source_ip_denylist' => true, 'source_ip_deny_cidrs' => '192.0.2.19/32']);
        $admin = new SubscriptionControlController();
        $revision = $admin->policy()->getData(true)['data']['revision'];
        $combined = ['response' => 'block_and_ban_ip', 'credentials' => $action];
        foreach (['response_rate','response_source_ip','response_node','response_browser_ua'] as $wrong) {
            self::assertSame(422, $admin->savePolicy(Request::create('/', 'POST', ['revision' => $revision,
                'rules' => [$wrong => $combined]]))->getStatusCode());
        }
        self::assertSame(200, $admin->savePolicy(Request::create('/', 'POST', ['revision' => $revision,
            'rules' => ['response_malicious_ua' => $combined]]))->getStatusCode());
        self::assertSame(403, $this->pullAs($user, '8.8.8.8'));
        $fresh = $user->fresh();
        self::assertSame($link, $user->token !== $fresh->token);
        self::assertSame($uuid, $user->uuid !== $fresh->uuid);
        self::assertSame(403, $this->pullAs($fresh, '8.8.8.8'));
        $other = User::create(['uuid'=>'second-uuid','token'=>'second-link','transfer_enable'=>100]);
        self::assertSame(403, $this->pullAs($other, '8.8.8.8'));
        self::assertSame(['second-uuid','second-link'], [$other->refresh()->uuid,$other->token]);
        self::assertSame(403, $this->pullAs($fresh, '1.1.1.1'));
        self::assertSame([$action], DB::table(SubscriptionRuleRotation::TABLE)->pluck('action')->all());
        self::assertSame([$fresh->token,$fresh->uuid], [$user->refresh()->token,$user->uuid]);
        self::assertSame("192.0.2.19/32\n8.8.8.8\n1.1.1.1", SubscriptionPolicy::decode(SubscriptionPolicy::row()->config)['source_ip_deny_cidrs']);
    }

    public function test_combined_ua_receipt_failure_also_rolls_back_the_source_ban(): void
    {
        $user = $this->installRotationFixture(['enable_ua_blacklist' => true, 'ua_blacklist' => 'synthetic-probe',
            'response_malicious_ua' => ['credentials' => 'reset_token_uuid','response' => 'block_and_ban_ip']]);
        $before = SubscriptionPolicy::row()->config;
        DB::statement("CREATE TRIGGER reject_receipt BEFORE INSERT ON v2_subscription_rule_rotation BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertSame(503, $this->pullAs($user, '8.8.8.8'));
        self::assertSame($before, SubscriptionPolicy::row()->config);
        self::assertSame(['original-link','original-uuid'], [$user->refresh()->token, $user->uuid]);
    }

    public function test_independent_source_bans_merge_but_stale_rules_never_rotate(): void
    {
        $user = $this->installRotationFixture(['enable_ua_blacklist' => true, 'ua_blacklist' => 'synthetic-probe',
            'enable_source_ip_denylist' => true, 'source_ip_deny_cidrs' => '9.9.9.9',
            'response_malicious_ua' => ['credentials' => 'reset_subscription','response' => 'block_and_ban_ip']]);
        $snapshot = SubscriptionPolicy::engineValues(SubscriptionPolicy::row()->config);
        $rotator = new SubscriptionRuleRotation();
        $hit = fn ($account, $ip) => $rotator->apply($account, 'ua_blacklist', 'reset_subscription', $snapshot, null, $ip);
        self::assertTrue($hit($user, '8.8.8.8'));
        $other = User::create(['uuid'=>'second-uuid','token'=>'second-link','transfer_enable'=>100]);
        self::assertFalse($hit($other, '8.8.8.8'));
        self::assertTrue($hit($other, '1.1.1.1'));
        SubscriptionPolicy::change(fn ($old) => array_replace($old, ['enable_ua_blacklist' => false]));
        self::assertFalse($hit($other->fresh(), '1.0.0.1'));
        self::assertSame("9.9.9.9\n8.8.8.8\n1.1.1.1", SubscriptionPolicy::decode(SubscriptionPolicy::row()->config)['source_ip_deny_cidrs']);
        self::assertSame(2, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    public function test_combined_ua_does_not_ban_private_source(): void
    {
        $user = $this->installRotationFixture(['enable_ua_blacklist' => true, 'ua_blacklist' => 'synthetic-probe',
            'response_malicious_ua' => ['credentials' => 'reset_uuid','response' => 'block_and_ban_ip']]);
        $before = SubscriptionPolicy::row()->config;
        self::assertSame(403, $this->pullAs($user));
        self::assertSame($before, SubscriptionPolicy::row()->config);
        self::assertSame(['reset_uuid'], DB::table(SubscriptionRuleRotation::TABLE)->pluck('action')->all());
    }

    public function test_throttle_with_reset_remains_429_on_receipt_replay(): void
    {
        $user = $this->installRotationFixture(['enable_ua_reset_token' => true, 'ua_reset_keywords' => 'synthetic-probe',
            'response_legacy_ua' => ['response' => 'throttle', 'credentials' => 'reset_subscription']]);
        self::assertSame(429, $this->pullAs($user));
        self::assertSame(429, $this->pullAs($user->fresh()));
        self::assertSame(['reset_subscription'], DB::table(SubscriptionRuleRotation::TABLE)->pluck('action')->all());
    }

    public function test_denied_source_cannot_trigger_ua_rotation_and_failed_receipt_rolls_back_both_secrets(): void
    {
        $user = $this->installRotationFixture(['enable_ua_blacklist' => true, 'ua_blacklist' => 'synthetic-probe',
            'response_malicious_ua' => 'reset_token_uuid', 'enable_source_ip_denylist' => true, 'source_ip_deny_cidrs' => '198.51.100.5']);
        self::assertSame(403, $this->pullAs($user, '198.51.100.5'));
        self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
        DB::statement("CREATE TRIGGER reject_receipt BEFORE INSERT ON v2_subscription_rule_rotation BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertSame(503, $this->pullAs($user));
        self::assertSame(['original-link','original-uuid'], [$user->refresh()->token, $user->uuid]);
        self::assertSame(0, DB::table('user_sync_events')->where('old_uuid', 'original-uuid')->count());
    }

    private function reportIps(User $user, int $count, int $fresh = 0): void
    {
        $ips = array_map(fn ($n) => "192.0.2.$n", range(1, $count));
        Cache::put(UserOnlineService::cacheKey($user->id), [
            'first' => ['lastupdateAt' => now()->timestamp, 'aliveips' => array_slice($ips, 0, $fresh ?: $count)],
            'second' => ['lastupdateAt' => now()->timestamp - 60, 'aliveips' => $ips],
            'dup' => ['lastupdateAt' => now()->timestamp, 'aliveips' => ['192.0.2.1_7', '::ffff:192.0.2.1', 'invalid']],
            'stale' => ['lastupdateAt' => now()->timestamp - 9999, 'aliveips' => ['192.0.2.80']],
            'future' => ['lastupdateAt' => now()->timestamp + 120, 'aliveips' => ['192.0.2.81']],
        ], 300);
    }

    private function installDecisionAudit(): void
    {
        (require database_path('migrations/2026_05_30_000001_create_subscription_control_event_table.php'))->up();
        (require database_path('migrations/2026_12_20_020000_add_subscription_decision_audit.php'))->up();
    }

    public function test_one_decision_keeps_related_hits_but_rotates_and_links_only_once(): void
    {
        $user = $this->installRotationFixture(['response_multi_ua' => 'reset_uuid', 'response_multi_region' => 'reset_subscription']);
        $this->installDecisionAudit();
        $engine = SubscriptionPolicy::engine();
        $hits = [
            ['code' => 'multi_ua_pull', 'action' => 'observe'],
            ['code' => 'multi_region_pull', 'action' => 'observe'],
            ['code' => 'multi_region_pull', 'action' => 'observe'],
        ];
        try {
            (new \ReflectionMethod($engine, 'applyRiskDecisions'))->invoke($engine, [], $user, $hits, '127.0.0.1', 'unit', []);
            self::fail('Primary rule must still deny');
        } catch (InterceptResponseException $e) {
            self::assertSame(403, $e->getResponse()->getStatusCode());
        }
        $receipt = DB::table(SubscriptionRuleRotation::TABLE)->sole();
        self::assertSame('reset_uuid', $receipt->action);
        self::assertSame('original-link', $user->refresh()->token);
        self::assertNotSame('original-uuid', $user->uuid);
        self::assertNull($receipt->pending_audit);
        self::assertNull($receipt->audit_due_at);
        $events = (new SubscriptionControlEventStore())->recent();
        self::assertCount(1, $events);
        self::assertSame($receipt->event_id, $events[0]['id']);
        self::assertSame(['primary' => 'multi_ua_pull', 'related' => ['multi_region_pull'], 'receipt' => 'linked'],
            $events[0]['decision_details']);
    }

    public function test_audit_failure_recovers_from_receipt_without_repeating_rotation_or_notifications(): void
    {
        $user = $this->installRotationFixture(['enable_ua_reset_token' => true, 'ua_reset_keywords' => 'synthetic-probe',
            'response_legacy_ua' => 'reset_token_uuid']);
        $this->installDecisionAudit();
        DB::statement("CREATE TRIGGER reject_event BEFORE INSERT ON v2_subscription_control_event BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertSame(403, $this->pullAs($user, '192.0.2.33', 'Synthetic-Probe/confidential'));
        $receipt = DB::table(SubscriptionRuleRotation::TABLE)->sole();
        $credentials = [$user->refresh()->token, $user->uuid];
        foreach (['192.0.2.33', 'confidential', 'original-uuid', 'original-link', ...$credentials] as $private) {
            self::assertStringNotContainsString($private, $receipt->pending_audit);
        }
        $store = new SubscriptionControlEventStore();
        self::assertSame([], $store->recent());
        DB::statement('DROP TRIGGER reject_event');
        $store->repairPending(3);
        self::assertSame([], $store->recent());
        DB::table(SubscriptionRuleRotation::TABLE)->update(['audit_due_at' => time()-1]);
        $store->repairPending(3);
        // Simulate the primary event surviving a crash just before acknowledgement.
        DB::table(SubscriptionRuleRotation::TABLE)->update(['audit_due_at' => time()-1, 'pending_audit' => $receipt->pending_audit]);
        $store->repairPending(3);
        $events = $store->recent();
        self::assertCount(1, $events);
        self::assertSame($receipt->event_id, $events[0]['id']);
        self::assertSame('recovered', $events[0]['decision_details']['receipt']);
        self::assertSame($receipt->applied_at, $events[0]['created_at']);
        self::assertSame('reset_token_uuid', $events[0]['action']);
        self::assertNull(DB::table(SubscriptionRuleRotation::TABLE)->sole()->pending_audit);
        self::assertSame($credentials, [$user->refresh()->token, $user->uuid]);
        self::assertSame(1, DB::table('user_sync_events')->where('old_uuid', 'original-uuid')->count());
        self::assertSame(1, Cache::get('subscription_control:blocked_count:' . date('Y-m-d')));
    }

    public function test_overflow_scan_visits_every_account_twice_without_reusing_old_counts(): void
    {
        $service = new UserOnlineService();
        $page = new \ReflectionMethod($service, 'onlineScanPage');
        $start = now()->startOfMinute();
        $counts = array_fill(1, 2001, 16);
        $counts[1] = 100;
        $visited = [];
        try {
            for ($i = 0; $i < 6; $i += 2) {
                Carbon::setTestNow($start->copy()->addMinutes($i));
                $first = $page->invoke($service, $counts, 15, 1000);
                self::assertCount(1000, $first);
                self::assertSame(array_keys($first), array_keys($page->invoke($service, $counts, 15, 1000)));
                Carbon::setTestNow($start->copy()->addMinutes($i + 1));
                $next = $page->invoke($service, array_fill(1, 2001, 17), 15, 1000);
                self::assertSame(array_keys($first), array_keys($next));
                self::assertSame([17], array_values(array_unique($next)));
                $visited += $next;
            }
            self::assertCount(2001, $visited);
            Carbon::setTestNow($start->copy()->addMinutes(6));
            $first = $page->invoke($service, [101 => 21, 102 => 16, 103 => 17], 15, 2);
            self::assertSame([101,102], array_keys($first));
            Carbon::setTestNow($start->copy()->addMinutes(7));
            $changed = $page->invoke($service, [104 => 25, 102 => 17, 103 => 18], 15, 2);
            self::assertSame([102 => 17, 103 => 18], $changed);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_repair_skips_expired_receipts_and_isolates_failed_writes_without_losing_points(): void
    {
        $user = $this->installRotationFixture([]);
        $this->installDecisionAudit();
        $store = new SubscriptionControlEventStore();
        $points = ['client' => 35, 'network' => 30, 'timing' => 0, 'combined' => 15];
        foreach (['bad', 'expired', 'ready'] as $name) {
            DB::table(SubscriptionRuleRotation::TABLE)->insert([
                'event_id' => $name, 'user_id' => $user->id, 'action' => 'reset_uuid',
                'rule_code' => 'behavior_baseline_observation', 'audit_due_at' => time()-1,
                'applied_at' => time() - ($name === 'expired' ? 4 * 86400 : 180), 'expires_at' => time()+300,
                'pending_audit' => json_encode(['risk_score' => 80, 'decision_details' => ['points' => $points]]),
            ]);
        }
        DB::statement("CREATE TRIGGER reject_one BEFORE INSERT ON v2_subscription_control_event WHEN NEW.event_id='bad' BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $store->repairPending(3);
        $events = $store->recent();
        self::assertSame(['ready'], array_column($events, 'id'));
        self::assertSame($points, $events[0]['decision_details']['points']);
        self::assertSame(80, $events[0]['risk_score']);
        $pending = DB::table(SubscriptionRuleRotation::TABLE)->whereNotNull('pending_audit')->sole();
        self::assertSame('bad', $pending->event_id);
        self::assertGreaterThan(time(), $pending->audit_due_at);
        self::assertSame(['original-link', 'original-uuid'], [$user->refresh()->token, $user->uuid]);
    }

    public function test_client_kind_does_not_change_live_scoring_and_details_survive_database_roundtrip(): void
    {
        $this->installRotationFixture([]);
        $this->installDecisionAudit();
        $analyzer = new SubscriptionRiskAnalyzer(['enable_behavior_baseline_observation' => true,
            'enable_ip_intelligence' => false, 'client_ua_whitelist' => 'mihomo',
            'ip_region_overrides' => ['192.0.2.1' => 'home', '192.0.2.2' => 'away']]);
        $store = new SubscriptionControlEventStore();
        foreach (['Surfboard/1' => ['recognized',35], 'UnrecognizedApp/1' => ['unknown',10], 'curl/8.5' => ['risky',35]] as $ua => [$kind,$points]) {
            for ($i = 0; $i < 8; ++$i) $analyzer->inspectSubscriptionPull(5, $kind, '192.0.2.1', 'mihomo/1');
            $hit = $analyzer->inspectSubscriptionPull(5, $kind, '192.0.2.2', $ua, ['online_ips' => ['192.0.2.1']])[0];
            $store->append(['id' => $kind, 'code' => $hit['code']] + $hit['meta']);
            $event = $store->recent(1)[0];
            self::assertSame($kind, $event['decision_details']['client_kind']);
            self::assertSame(['client' => $points, 'network' => 30, 'timing' => 0, 'combined' => 15], $event['decision_details']['points']);
            self::assertSame($points + 45, $event['risk_score']);
        }
        $store->append(['id' => 'legacy', 'risk_score' => 60]);
        self::assertNull($store->recent(1)[0]['decision_details']);
    }

    public function test_only_consecutive_fresh_scans_confirm_marginal_online_excess(): void
    {
        $user = $this->installRotationFixture(['enable_online_ip_threshold' => true, 'online_ip_threshold' => 15,
            'response_online_ip' => 'reset_token_uuid']);
        $this->installDecisionAudit();
        $engine = SubscriptionPolicy::engine();
        $hit = new \ReflectionMethod($engine, 'handleOnlineIpThreshold');
        $scan = fn () => $hit->invoke($engine, $user, 20, 15, ['source' => 'scheduled_scan'], false);
        $start = now()->startOfMinute();
        try {
            Carbon::setTestNow($start);
            $this->reportIps($user, 15);
            self::assertSame(15, app(UserOnlineService::class)->onlineRiskEvidence($user->id, 15)['count']);
            $scan();
            $this->reportIps($user, 16);
            self::assertSame(200, $this->pullAs($user));
            self::assertSame(200, $this->pullAs($user));
            Carbon::setTestNow($start->copy()->addMinute());
            $this->reportIps($user, 20);
            $scan();
            $scan();
            Carbon::setTestNow($start->copy()->addMinutes(2));
            $this->reportIps($user, 20, 15);
            $scan(); // One additional old IP cannot establish a second round.
            Carbon::setTestNow($start->copy()->addMinutes(3));
            $this->reportIps($user, 16);
            $scan(); // A partial scan must not start a new pair.
            self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
            Carbon::setTestNow($start->copy()->addMinutes(5));
            $this->reportIps($user, 16);
            $scan(); // Missed a scan.
            self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
            Carbon::setTestNow($start->copy()->addMinutes(6));
            $this->reportIps($user, 17);
            $scan();
            self::assertSame(1, DB::table(SubscriptionRuleRotation::TABLE)->count());
            self::assertNotSame('original-uuid', $user->refresh()->uuid);
            $event = (new SubscriptionControlEventStore())->recent()[0];
            self::assertSame(15, $event['threshold']);
            self::assertSame(17, $event['online_ip_count']);
            $online = $event['decision_details']['online'];
            self::assertSame('scan', $online['source']);
            self::assertSame([16,17], array_column($online['rounds'], 'count'));
            self::assertSame([$start->timestamp+300, $start->timestamp+360], array_column($online['rounds'], 'at'));
            self::assertSame(array_column($online['rounds'], 'at'), array_column($online['rounds'], 'confirmed_at'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_unknown_is_one_weak_signal_and_scripts_and_explicit_client_rules_still_apply(): void
    {
        $rules = ['enable_leak_guard' => true, 'enable_ip_intelligence' => false, 'leak_guard_score_threshold' => 1,
            'enable_client_ua_whitelist' => true, 'client_ua_whitelist' => 'mihomo'];
        $analyzer = new SubscriptionRiskAnalyzer($rules);
        $unknown = $analyzer->inspectSubscriptionPull(1, 'sample', '127.0.0.1', 'UnrecognizedApp/1');
        self::assertSame(['client_ua_not_allowed', 'subscription_leak_guard'], array_column($unknown, 'code'));
        self::assertSame(10, $unknown[1]['meta']['risk_score']);
        self::assertSame(['unknown_ua'], $unknown[1]['meta']['signals']);
        self::assertSame(['unknown_ua' => 10], $unknown[1]['meta']['decision_details']['points']);
        self::assertSame('observe', $unknown[1]['action']);
        $script = $analyzer->inspectSubscriptionPull(2, 'sample', '127.0.0.1', 'curl/8.5');
        self::assertSame('block', $script[0]['action']);
        self::assertSame(80, $script[1]['meta']['risk_score']);
        self::assertSame(['risky_ua' => 45, 'non_whitelisted_ua' => 35], $script[1]['meta']['decision_details']['points']);
        self::assertSame(['risky_ua', 'non_whitelisted_ua'], $script[1]['meta']['signals']);
        foreach (['v2rayng','surfboard','v2box','happ','foxray','husi','exclave'] as $name) {
            self::assertSame($name, $analyzer->classifyUserAgent(strtoupper($name) . '/1.0')['category']);
        }
        self::assertSame('unknown', $analyzer->classifyUserAgent('Unhappy/1')['category']);
    }

    public function test_unknown_new_ua_cannot_train_baseline_or_trigger_direct_reset_on_network_change(): void
    {
        $rules = ['enable_behavior_baseline_observation' => true, 'response_behavior_baseline' => 'reset_token_uuid',
            'enable_ip_intelligence' => false, 'ip_region_overrides' => ['192.0.2.1' => 'home', '192.0.2.2' => 'away']];
        $analyzer = new SubscriptionRiskAnalyzer($rules);
        for ($i = 0; $i < 8; ++$i) {
            self::assertSame([], $analyzer->inspectSubscriptionPull(5, 'link', '192.0.2.1', 'mihomo/1'));
        }
        $key = 'subscription_control:behavior_baseline:5:' . hash('sha256','link');
        $before = Cache::get($key);
        self::assertSame([], $analyzer->inspectSubscriptionPull(5, 'link', '192.0.2.1', 'UnrecognizedApp/1'));
        $hit = $analyzer->inspectSubscriptionPull(5, 'link', '192.0.2.2', 'UnrecognizedApp/1')[0];
        self::assertSame(55, $hit['meta']['risk_score']);
        self::assertContains('behavior_new_ua', $hit['meta']['signals']);
        self::assertNotContains('behavior_new_risky_ua', $hit['meta']['signals']);
        self::assertSame($before, Cache::get($key));
    }

    public function test_missing_online_evidence_is_not_a_strict_leak_signal_and_does_not_skip_other_rules(): void
    {
        $analyzer = new SubscriptionRiskAnalyzer([
            'enable_leak_guard' => true, 'enable_leak_guard_strict_mode' => true, 'leak_guard_score_threshold' => 1,
            'enable_ip_intelligence' => false, 'enable_behavior_baseline_observation' => true,
            'enable_source_batch_detection' => true, 'source_batch_user_threshold' => 2,
        ]);
        $missing = ['online_ips' => null];
        self::assertSame([], $analyzer->inspectSubscriptionPull(1, 'link', '192.0.2.1', 'mihomo', $missing));
        self::assertNull(Cache::get('subscription_control:behavior_baseline:1:' . hash('sha256', 'link')));
        $hits = $analyzer->inspectSubscriptionPull(2, 'link', '192.0.2.1', 'mihomo', $missing);
        self::assertSame(['source_batch_pull'], array_column($hits, 'code'));
        $hits = $analyzer->inspectSubscriptionPull(3, 'link', '192.0.2.2', 'mihomo', ['online_ips' => []]);
        self::assertContains('no_online_region_evidence', $hits[0]['meta']['signals']);
    }

    public function test_unavailable_rate_counter_is_not_a_risk_hit_or_a_free_admission(): void
    {
        $user = $this->installRotationFixture(['enable_rate_limit' => true, 'rate_limit_requests' => 30, 'rate_limit_window' => 300]);
        Cache::put('subscription_control:rate_limit:' . $user->id, 'invalid', 300);
        self::assertSame(503, $this->pullAs($user));
        self::assertContains('rate_limit', SubscriptionRuleHealth::recent());
        self::assertNull(Cache::get('subscription_control:last_event:' . $user->id));
        self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    public function test_rule_failure_does_not_skip_other_checks_or_learn_a_partial_baseline(): void
    {
        $user = $this->installRotationFixture(['enable_rate_limit' => true, 'rate_limit_requests' => 1,
            'rate_limit_window' => 300, 'enable_multi_region_pull_detection' => true,
            'enable_behavior_baseline_observation' => true]);
        $ip = '192.0.2.90';
        Cache::put('subscription_control:ip_region:' . hash('sha256', $ip), 'home', 120);
        $scope = $user->id . ':' . hash('sha256', $user->token);
        Cache::put("subscription_control:risk:region:$scope:window", ['values' => 'malformed'], 120);
        self::assertSame(200, $this->pullAs($user, $ip));
        self::assertSame(429, $this->pullAs($user, $ip));
        self::assertNull(Cache::get('subscription_control:behavior_baseline:' . $scope));
        $view = (new SubscriptionControlController())->policy()->getData(true)['data'];
        self::assertContains('multi_region', $view['recent_errors']);
        self::assertFalse($view['rules']['enable_multi_ua_burst']);
        self::assertSame(0, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    public function test_legacy_ua_explicit_version_and_range_validate_before_save_and_exclude_first(): void
    {
        $user = $this->installRotationFixture(['enable_ua_reset_token' => true, 'response_legacy_ua' => 'reset_uuid']);
        $admin = new SubscriptionControlController();
        $revision = $admin->policy()->getData(true)['data']['revision'];
        $save = fn ($value) => $admin->savePolicy(Request::create('/', 'POST', ['revision' => $revision,
            'rules' => ['ua_reset_keywords' => $value, 'ua_reset_exclude_keywords' => '=ClashforWindows/0.19.23']]));
        self::assertSame(422, $save('ClashforWindows/0.19.30..0.19.2')->getStatusCode());
        self::assertSame(200, $save("ClashforWindows/0.19.2..0.19.25\n=Another/1.2.3")->getStatusCode());
        foreach (['ClashForWindows/0.19.23', 'ClashForWindows/0.19.26', 'Another/1.2.30', 'NotAnother/1.2.3'] as $ua) {
            self::assertSame(200, $this->pullAs($user, ua: $ua));
        }
        self::assertTrue(\App\Services\RiskCenter\Rules\SubscriptionLegacyUa::matches('Another/1.2.3', '=another/1.2.3'));
        self::assertFalse(\App\Services\RiskCenter\Rules\SubscriptionLegacyUa::matches('Another/1.2.3-beta', '=another/1.2.3'));
        self::assertSame(403, $this->pullAs($user, ua: 'ClashForWindows/0.19.25 (Windows)'));
        self::assertNotSame('original-uuid', $user->refresh()->uuid);
    }

    public function test_online_scan_and_subscription_request_share_one_receipt(): void
    {
        $user = $this->installRotationFixture(['enable_online_ip_threshold' => true, 'response_online_ip' => 'reset_uuid']);
        $this->installDecisionAudit();
        $this->reportIps($user, 21);
        $engine = SubscriptionPolicy::engine();
        $hit = new \ReflectionMethod($engine, 'handleOnlineIpThreshold');
        $hit->invoke($engine, $user, 21, 15, ['source' => 'scheduled_scan'], false);
        $event = (new SubscriptionControlEventStore())->recent()[0];
        self::assertSame([21], array_column($event['decision_details']['online']['rounds'], 'count'));
        self::assertSame(DB::table(SubscriptionRuleRotation::TABLE)->sole()->event_id, $event['id']);
        try {
            $hit->invoke($engine, $user->fresh(), 21, 15, ['source' => 'subscribe_request'], true);
            self::fail('Request must be denied');
        } catch (InterceptResponseException $e) { self::assertSame(403, $e->getResponse()->getStatusCode()); }
        self::assertSame(1, DB::table(SubscriptionRuleRotation::TABLE)->count());
        self::assertSame('original-link', $user->refresh()->token);
        self::assertNotSame('original-uuid', $user->uuid);
        DB::table(SubscriptionRuleRotation::TABLE)->update(['expires_at' => time()-1]);
        $hit->invoke($engine, $user, 21, 15, ['source' => 'scheduled_scan'], false);
        self::assertSame(2, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    public function test_legacy_first_scan_timestamp_never_invents_ip_evidence_or_replays_on_schema_rollback(): void
    {
        $user = $this->installRotationFixture(['enable_online_ip_threshold' => true, 'online_ip_threshold' => 15,
            'response_online_ip' => 'reset_uuid']);
        $this->installDecisionAudit();
        $engine = SubscriptionPolicy::engine();
        $now = now()->timestamp;
        $epoch = hash('sha256', "{$user->token}:{$user->uuid}:15:reset_uuid");
        Cache::put("subscription_control:online_round:{$user->id}:{$epoch}:" . (intdiv($now, 60) - 1), $now-60, 125);
        $this->reportIps($user, 16);
        (new \ReflectionMethod($engine, 'handleOnlineIpThreshold'))->invoke($engine, $user, 16, 15,
            ['source' => 'scheduled_scan'], false);
        $store = new SubscriptionControlEventStore();
        $event = $store->recent()[0];
        self::assertSame(['at' => $now-60], $event['decision_details']['online']['rounds'][0]);
        self::assertSame(16, $event['decision_details']['online']['rounds'][1]['count']);
        $migration = require database_path('migrations/2026_12_20_020000_add_subscription_decision_audit.php');
        $migration->down();
        self::assertSame($event['id'], $store->recent()[0]['id']);
        self::assertNull($store->recent()[0]['decision_details']);
        $migration->up();
        $store->repairPending(3);
        self::assertNull(DB::table(SubscriptionRuleRotation::TABLE)->sole()->event_id);
        self::assertCount(1, $store->recent());
    }

    public function test_explicit_uuid_only_link_quota_never_rotates_subscription_on_replay(): void
    {
        $user = $this->installRotationFixture(['enable_one_time' => true, 'one_time_max_uses' => 1,
            'response_one_time' => 'reset_uuid']);
        self::assertSame(200, $this->pullAs($user));
        self::assertSame(403, $this->pullAs($user));
        self::assertSame(403, $this->pullAs($user->fresh()));
        self::assertSame('original-link', $user->refresh()->token);
        self::assertNotSame('original-uuid', $user->uuid);
        self::assertSame(1, DB::table(SubscriptionRuleRotation::TABLE)->count());
    }

    public function test_confirmed_30_per_300_rolls_per_account_without_waking_shadow_ai(): void
    {
        // Full-shaped cache fixture. Never copy production IP lists into test data.
        $before = array_replace(array_map(fn ($field) => $field['default'] ?? null, SubscriptionPolicy::fields()), [
            'enable_rate_limit' => false, 'rate_limit_requests' => 10, 'rate_limit_window' => 86400,
            'enable_client_ua_whitelist' => false, 'enable_ip_limit' => false, 'enable_leak_guard' => false,
            'enable_leak_guard_strict_mode' => false, 'enable_node_source_ip_managed_routes' => true,
            'client_ua_unknown_action' => 'observe', 'multi_region_online_action' => 'observe',
            'multi_region_pull_action' => 'observe', 'multi_ua_action' => 'observe', 'ip_limit_action' => 'throttle',
            'leak_guard_action' => 'throttle', 'leak_guard_escalate_action' => 'throttle', 'source_batch_action' => 'throttle',
            'node_source_ip_provider_policy' => "example-a=allow\nexample-b=block", 'source_ip_deny_cidrs' => "192.0.2.1\n198.51.100.0/28",
            'enable_one_time' => false, // Isolate account refresh from the separate lifetime link-use quota.
            'enable_ip_intelligence' => false, 'enable_auto_trusted_node_ips' => false, 'enable_auto_trusted_machine_ips' => false,
            'enable_auto_trusted_node_dns' => false, 'enable_email_notice' => false, 'enable_telegram_notice' => false]);
        $digest = $this->stage($before);
        $originalCache = Cache::get(self::SOURCE);
        self::assertSame(0, $this->runImport($digest)[0]);
        $legacy = new Plugin('subscription_control');
        $legacy->setConfig(['enable_rate_limit' => true, 'rate_limit_requests' => 1, 'rate_limit_window' => 300]);
        $legacy->boot();
        config(['risk_center.builtin_subscription' => true]);
        $this->createUserTable();
        foreach (['v2_subscription_ai_action', 'v2_subscription_ai_policy'] as $name) {
            Schema::create($name, function (Blueprint $t) { $t->id(); $t->text('config')->nullable(); });
        }
        DB::table('v2_subscription_ai_policy')->insert(['id' => 1, 'config' => '{"ai_auto_enabled":true,"ai_auto_mode":"shadow"}']);
        $admin = new SubscriptionControlController();
        $rules = ['enable_rate_limit' => true, 'rate_limit_requests' => 30, 'rate_limit_window' => 300];
        $rev = $admin->policy()->getData(true)['data']['revision'];
        self::assertSame(200, $admin->savePolicy(Request::create('/', 'POST', ['revision' => $rev, 'rules' => $rules]))->getStatusCode());
        self::assertSame(array_replace($before, $rules), SubscriptionPolicy::decode(SubscriptionPolicy::row()->config));
        self::assertSame(array_replace($before, $rules) + ['enable_multi_ua_burst' => false], $admin->policy()->getData(true)['data']['rules']);
        self::assertSame($originalCache, Cache::get(self::SOURCE));
        $effective = app(\App\Services\SubscriptionAiAutomationService::class)->settings();
        self::assertFalse($effective['ai_auto_enabled']);
        self::assertSame('shadow', $effective['ai_auto_mode']);

        $client = new class extends ClientController {
            public function doSubscribe(Request $request, $user, $servers = null) { return response('ok'); }
        };
        $pull = function (User $account) use ($client): int {
            $request = Request::create('/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'Unit']);
            $request->setUserResolver(fn () => $account);
            try { return $client->subscribe($request)->getStatusCode(); }
            catch (InterceptResponseException $e) { return $e->getResponse()->getStatusCode(); }
        };
        $first = User::create(['uuid' => 'first', 'token' => 'synthetic-first', 'transfer_enable' => 100]);
        $other = User::create(['uuid' => 'other', 'token' => 'synthetic-other', 'transfer_enable' => 100]);
        $key = 'subscription_control:rate_limit:' . $first->id;
        for ($i = 1; $i <= 30; $i++) self::assertSame(200, $pull($first), "Request #$i");
        self::assertSame(429, $pull($first));
        self::assertCount(30, Cache::get($key));
        self::assertSame(200, $pull($other));
        // Age just one synthetic timestamp; a rolling window must free one slot, not the whole quota.
        $timestamps = Cache::get($key);
        $timestamps[0] = time() - 301;
        Cache::put($key, $timestamps, 300);
        self::assertSame(200, $pull($first));
        self::assertSame(429, $pull($first));
        self::assertSame(['first', 'synthetic-first', false], [$first->refresh()->uuid, $first->token, (bool) $first->banned]);
        self::assertSame(0, DB::table('v2_subscription_ai_action')->count());
        self::assertSame('{"ai_auto_enabled":true,"ai_auto_mode":"shadow"}', DB::table('v2_subscription_ai_policy')->value('config'));

        // Model a reconciled legacy source and a fresh Web process, retaining all request counters.
        $target = $admin->policy()->getData(true)['data']['rules'];
        $rollbackCache = $originalCache;
        $rollbackCache[0]['config'] = json_encode($target, JSON_THROW_ON_ERROR);
        Cache::put(self::SOURCE, $rollbackCache);
        app()->instance('hook.filters', []);
        config(['risk_center.builtin_subscription' => false]);
        (new \App\Services\Plugin\PluginManager())->initializeEnabledPlugins();
        self::assertTrue(HookManager::hasHook('client.subscribe.access'));
        self::assertSame(429, $pull($first));
        self::assertCount(30, Cache::get($key));
        self::assertSame(200, $pull($other));
        self::assertCount(2, Cache::get('subscription_control:rate_limit:' . $other->id));
        self::assertFalse(SubscriptionPolicy::aiEnabled());
        self::assertSame(['first', 'synthetic-first', false], [$first->refresh()->uuid, $first->token, (bool) $first->banned]);
    }

    public function test_review_profile_uses_actual_receipts_and_sealed_rounds_without_exposing_sources(): void
    {
        $user = $this->installRotationFixture(['event_retention_days' => 14]);
        $service = new SubscriptionControlHighRiskUserService();
        $missing = $service->accountProfile($user->id)['windows'][0];
        self::assertNull($missing['events']);
        self::assertNull($missing['node_resets']);
        self::assertNull($missing['observation_rounds']);
        self::assertSame(0, $missing['subscription_resets']);
        self::assertNull($service->accountProfile(9999));
        (require database_path('migrations/2026_05_30_000001_create_subscription_control_event_table.php'))->up();
        (require database_path('migrations/2026_11_20_000001_create_machine_risk_credential_actions.php'))->up();
        (require database_path('migrations/2026_12_12_180000_create_ipv4_observation_rounds.php'))->up();
        (require database_path('migrations/2026_12_12_230000_add_ipv4_observation_evidence.php'))->up();
        $now = now()->timestamp;
        foreach ([60, 120, 86460, 31 * 86400, -600, 60] as $i => $age) {
            $uid = $i === 5 ? 9999 : $user->id;
            DB::table('v2_subscription_control_event')->insert(['event_id' => "ev$i", 'code' => 'behavior_baseline',
                'reason' => 'fixture', 'action' => 'reset_uuid', 'user_id' => $uid, 'ua_category' => 'client',
                'client_ip' => '192.0.2.1', 'region' => $i === 2 ? 'GB' : 'US',
                'created_at' => $now - $age, 'updated_at' => $now - $age]);
            if ($i !== 1) DB::table(SubscriptionRuleRotation::TABLE)->insert(['user_id' => $uid,
                'rule_code' => 'behavior_baseline', 'action' => 'reset_uuid', 'applied_at' => $now - $age,
                'expires_at' => $now + 10]);
            DB::table('v2_machine_risk_credential_action')->insert(['event_id' => $i + 1, 'user_id' => $uid,
                'site_id' => $i === 1 ? 99 : (int) $user->site_id, 'policy_revision' => 2, 'leak_review_id' => 3,
                'action' => 'reset_both', 'pre_epoch' => "before$i", 'post_epoch' => 'after', 'rotated_at' => $now - $age]);
            $id = DB::table('v2_risk_observer_round')->insertGetId(['observer_id' => 1, 'ip' => "192.0.2.$i",
                'seed' => 'seed', 'instance_id' => 1, 'installation_id' => 'private', 'opened_at' => $now - $age - 600,
                'ready_at' => $now - $age - 300, 'fault_at' => $now - $age, 'sealed_at' => $now - $age + 5,
                'evidence_issue' => $i === 2 ? 'legacy' : null]);
            DB::table('v2_risk_observer_delivery')->insert(['round_id' => $id, 'user_id' => $uid,
                'first_at' => $now - $age - 30, 'online_at' => $now - $age - 10,
                'renewed_at' => $i === 1 ? $now - $age - 5 : null]);
        }
        $request = Request::create('/profile');
        $request->setUserResolver(fn () => (object) ['is_admin' => true]);
        $response = (new SubscriptionControlController())->accountProfile($request, $user->id, $service);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertStringNotContainsString('192.0.2.', $response->getContent());
        self::assertStringNotContainsString('original-link', $response->getContent());
        $profile = $response->getData(true)['data'];
        self::assertSame(14, $profile['retention_days']);
        [$day, $week, $month] = $profile['windows'];
        self::assertSame(['days' => 1, 'events' => 2, 'clients' => 1, 'ips' => 1, 'regions' => 1,
            'subscription_resets' => 1, 'node_resets' => 1, 'observation_rounds' => 2, 'online_rounds' => 1], $day);
        self::assertSame([7, 3, 2, 2, 2], [$week['days'], $week['events'], $week['regions'],
            $week['subscription_resets'], $week['observation_rounds']]);
        self::assertSame([30, null, null, 2], [$month['days'], $month['events'], $month['subscription_resets'], $month['node_resets']]);
        DB::table('v2_user')->where('id', $user->id)->update(['is_staff' => true]);
        self::assertNull($service->accountProfile($user->id));
    }

    public function test_account_profile_rejects_non_admin(): void
    {
        $request = Request::create('/profile');
        $request->setUserResolver(fn () => (object) ['is_admin' => false]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        (new SubscriptionControlController())->accountProfile($request, 1, new SubscriptionControlHighRiskUserService());
    }

    public function test_legacy_event_and_node_receipt_readback_across_both_owners(): void
    {
        (require database_path('migrations/2026_05_30_000001_create_subscription_control_event_table.php'))->up();
        (require database_path('migrations/2026_11_20_000001_create_machine_risk_credential_actions.php'))->up();
        $when = time() - 600;
        DB::table('v2_subscription_control_event')->insert(['event_id' => 'fixture-event', 'code' => 'rate_limit',
            'reason' => 'fixture', 'action' => 'throttle', 'user_id' => 7, 'created_at' => $when, 'updated_at' => $when]);
        $ledger = DB::table('v2_machine_risk_credential_action');
        $receiptId = $ledger->insertGetId(['event_id' => 17, 'user_id' => 7, 'site_id' => 1,
            'policy_revision' => 2, 'leak_review_id' => 3, 'action' => 'reset_both', 'pre_epoch' => 'before',
            'post_epoch' => 'after', 'rotated_at' => $when]);
        $read = function () {
            $events = (new SubscriptionControlEventStore())->recent();
            $receipts = app(MachineRiskCredentialActions::class)->receiptsFor([['user_id' => 7]]);
            return [array_column($events, 'id'), (array) $receipts[7]];
        };
        $original = $read();
        self::assertSame(['fixture-event'], $original[0]);
        self::assertSame($receiptId, (int) $original[1]['id']);
        self::assertSame($when, (int) $original[1]['rotated_at']);
        self::assertSame(0, $this->runImport($this->stage(['enable_rate_limit' => false]))[0]);
        foreach ([true, false] as $builtin) {
            config(['risk_center.builtin_subscription' => $builtin]);
            self::assertSame($original, $read());
            self::assertSame(1, $ledger->count());
            self::assertSame(1, DB::table('v2_subscription_control_event')->count());
        }
    }

    public function test_builtin_bad_ua_denies_future_requests_until_manual_unblock(): void
    {
        $this->runImport($this->stage(['enable_ua_blacklist' => true, 'ua_blacklist' => 'synthetic-bad',
            'enable_source_ip_denylist' => false, 'source_ip_deny_cidrs' => '192.0.2.19/32',
            'enable_auto_trusted_node_ips' => false, 'enable_ip_intelligence' => false, 'enable_email_notice' => false,
            'enable_telegram_notice' => false]));
        config(['risk_center.builtin_subscription' => true]);
        $this->createUserTable();
        $user = User::create(['uuid' => 'keep', 'token' => 'synthetic']);
        $engine = SubscriptionPolicy::engine();
        $request = fn ($ua) => Request::create('/subscribe', 'GET', [], [], [],
            ['REMOTE_ADDR' => '8.8.8.8', 'HTTP_USER_AGENT' => $ua]);
        try {
            $engine->checkSubscribeAccess([1], $user, $request('synthetic-bad'));
            self::fail('Bad UA must be denied');
        } catch (InterceptResponseException $e) {
            self::assertSame(403, $e->getResponse()->getStatusCode());
        }
        $rules = SubscriptionPolicy::decode(SubscriptionPolicy::row()->config);
        self::assertSame("192.0.2.19/32\n8.8.8.8", $rules['source_ip_deny_cidrs']);
        try {
            SubscriptionPolicy::engine()->checkSubscribeAccess([1], $user, $request('sing-box/1.0'));
            self::fail('Changing UA must not bypass the persisted IP ban');
        } catch (InterceptResponseException $e) {
            self::assertSame(403, $e->getResponse()->getStatusCode());
        }
        $service = new \App\Services\RiskCenter\Rules\SubscriptionSourceIpBlockService();
        self::assertTrue($service->unblock('8.8.8.8')['removed']);
        self::assertSame('192.0.2.19/32', SubscriptionPolicy::decode(SubscriptionPolicy::row()->config)['source_ip_deny_cidrs']);
        self::assertSame([1], SubscriptionPolicy::engine()->checkSubscribeAccess([1], $user, $request('sing-box/1.0')));
        self::assertSame(['keep', 'synthetic'], [$user->refresh()->uuid, $user->token]);
    }

    public function test_reclassifying_uas_preserves_existing_bans_and_only_bans_verified_scanner_sources(): void
    {
        $legacy = json_decode(file_get_contents(base_path('plugins-core/SubscriptionControl/config.json')), true, 512, JSON_THROW_ON_ERROR)['config'];
        $before = ['enable_ua_blacklist' => true, 'enable_ua_block_only' => true,
            'ua_blacklist' => $legacy['ua_blacklist']['default'], 'ua_block_only_keywords' => $legacy['ua_block_only_keywords']['default'],
            'enable_source_ip_denylist' => true, 'source_ip_deny_cidrs' => '8.8.4.4',
            'enable_auto_trusted_node_ips' => false, 'enable_ip_intelligence' => false,
            'enable_email_notice' => false, 'enable_telegram_notice' => false];
        self::assertSame(0, $this->runImport($this->stage($before))[0]);
        config(['risk_center.builtin_subscription' => true]);
        $controller = new SubscriptionControlController();
        $changes = [];
        foreach (['ua_blacklist', 'ua_block_only_keywords'] as $key) {
            $changes[$key] = SubscriptionPolicy::fields()[$key]['default'];
        }
        $request = Request::create('/', 'POST', ['revision' => $controller->policy()->getData(true)['data']['revision'], 'rules' => $changes]);
        self::assertSame(200, $controller->savePolicy($request)->getStatusCode());
        self::assertSame(409, $controller->savePolicy($request)->getStatusCode());
        $saved = SubscriptionPolicy::decode(SubscriptionPolicy::row()->config);
        self::assertSame(array_replace($before, $changes), $saved);

        $this->createUserTable();
        $user = User::create(['uuid' => 'keep', 'token' => 'synthetic']);
        $pull = function (string $ua, string $ip = '8.8.8.8') use ($user): int {
            $r = Request::create('/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
            try {
                self::assertSame([1], SubscriptionPolicy::engine()->checkSubscribeAccess([1], $user, $r));
                return 200;
            } catch (InterceptResponseException $e) {
                return $e->getResponse()->getStatusCode();
            }
        };
        $refuse = explode("\n", $changes['ua_block_only_keywords']);
        self::assertCount(62, $refuse);
        foreach (array_merge($refuse, ['', 'daed v2rayA WebRequestHelper', 'Mozilla v2rayA WebRequestHelper']) as $ua) {
            self::assertSame(403, $pull($ua), $ua);
        }
        self::assertSame(200, $pull('v2rayA/2.2.7.5 WebRequestHelper'));
        self::assertSame(200, $pull('sing-box/1.0'));
        self::assertSame(403, $pull('sing-box/1.0', '8.8.4.4'));
        self::assertSame($saved, SubscriptionPolicy::decode(SubscriptionPolicy::row()->config));

        $denied = [$before['source_ip_deny_cidrs']];
        foreach (explode("\n", $changes['ua_blacklist']) as $i => $scanner) {
            $ip = '9.9.9.' . ($i + 1);
            self::assertSame(403, $pull(strtoupper($scanner) . ' v2rayA WebRequestHelper', $ip), $scanner);
            $denied[] = $ip;
            self::assertSame($denied, explode("\n", SubscriptionPolicy::decode(SubscriptionPolicy::row()->config)['source_ip_deny_cidrs']));
            self::assertSame(403, $pull('sing-box/1.0', $ip));
        }
        $request = Request::create('/', 'POST', ['revision' => $controller->policy()->getData(true)['data']['revision'],
            'rules' => ['response_malicious_ua' => 'block']]);
        self::assertSame(200, $controller->savePolicy($request)->getStatusCode());
        self::assertSame(403, $pull('SHODAN', '9.9.9.49'));
        self::assertSame(200, $pull('sing-box/1.0', '9.9.9.49'));
        self::assertSame($denied, explode("\n", SubscriptionPolicy::decode(SubscriptionPolicy::row()->config)['source_ip_deny_cidrs']));
        self::assertSame(['keep', 'synthetic', false], [$user->refresh()->uuid, $user->token, (bool) $user->banned]);
    }

    public function test_bad_ua_remains_forbidden_if_the_permanent_ban_cannot_be_written(): void
    {
        $this->runImport($this->stage(['enable_ua_blacklist' => true, 'ua_blacklist' => 'synthetic-bad',
            'enable_auto_trusted_node_ips' => false, 'enable_email_notice' => false, 'enable_telegram_notice' => false]));
        config(['risk_center.builtin_subscription' => true]);
        $this->createUserTable();
        $user = User::create(['uuid' => 'keep', 'token' => 'synthetic']);
        $before = SubscriptionPolicy::row()->config;
        \Illuminate\Support\Facades\DB::statement("CREATE TRIGGER reject_source_write BEFORE UPDATE ON v2_subscription_risk_policy BEGIN SELECT RAISE(ABORT,'test'); END");
        $r = Request::create('/subscribe', 'GET', [], [], [], ['REMOTE_ADDR' => '8.8.8.8', 'HTTP_USER_AGENT' => 'synthetic-bad']);
        try {
            SubscriptionPolicy::engine()->checkSubscribeAccess([], $user, $r);
            self::fail('A failed policy write must not admit a malicious UA');
        } catch (InterceptResponseException $e) {
            self::assertSame(403, $e->getResponse()->getStatusCode());
            self::assertStringContainsString('未确认永久封禁', $e->getResponse()->getContent());
        }
        self::assertSame($before, SubscriptionPolicy::row()->config);
        self::assertSame(['keep', 'synthetic'], [$user->refresh()->uuid, $user->token]);
    }

    public function test_quota_changes_reuse_live_counters_expire_old_entries_and_keep_accounts_independent(): void
    {
        $this->createUserTable();
        $first = User::create(['uuid' => 'first', 'token' => 'synthetic-first']);
        $other = User::create(['uuid' => 'other', 'token' => 'synthetic-other']);
        $q = new \App\Services\RiskCenter\Rules\SubscriptionUsageQuota();
        $key = 'subscription_control:ip_limit:' . $first->id;
        Cache::put($key, ['192.0.2.1' => time(), '192.0.2.2' => time() - 301], 300);
        self::assertTrue($q->admitIp($first->id, '192.0.2.3', 2, 300));
        self::assertFalse($q->admitIp($first->id, '192.0.2.4', 2, 300));
        self::assertTrue($q->admitIp($other->id, '192.0.2.4', 2, 300));
        self::assertSame(['192.0.2.1', '192.0.2.3'], array_keys(Cache::get($key)));
        $usage = "subscription_control:usage:{$first->id}:synthetic-first";
        $created = time() - 100;
        Cache::put($usage, ['uses' => 3, 'created_at' => $created, 'last_used' => time()], 300);
        self::assertSame($q::ADMITTED, $q->consumeLink($first->id, $first->token, 4, 300));
        self::assertSame(4, Cache::get($usage)['uses']);
        self::assertSame($created, Cache::get($usage)['created_at']);
        Cache::put($usage, ['uses' => 4, 'created_at' => time() - 301, 'last_used' => time()], 300);
        self::assertSame($q::ADMITTED, $q->consumeLink($first->id, $first->token, 4, 300));
        self::assertSame(1, Cache::get($usage)['uses']);
        self::assertSame('first', $first->fresh()->uuid);
    }

    public function test_two_quota_decisions_for_the_same_credential_cannot_rotate_it_twice(): void
    {
        $this->runImport($this->stage(['enable_one_time' => true]));
        config(['risk_center.builtin_subscription' => true]);
        $this->createUserTable();
        $user = User::create(['uuid' => 'old', 'token' => 'synthetic-epoch']);
        $quota = app(\App\Services\RiskCenter\Rules\SubscriptionUsageQuota::class);
        self::assertSame($quota::ADMITTED, $quota->consumeLink($user->id, 'synthetic-epoch', 1, 60));
        self::assertSame($quota::ROTATED, $quota->consumeLink($user->id, 'synthetic-epoch', 1, 60));
        $first = $user->fresh();
        self::assertNotSame('old', $first->uuid);
        self::assertSame($quota::STALE, $quota->consumeLink($user->id, 'synthetic-epoch', 1, 60));
        self::assertSame([$first->uuid, $first->token], [$user->refresh()->uuid, $user->token]);
    }

    public function test_legacy_and_panel_scheduling_share_one_owner_and_keep_existing_mutex_names(): void
    {
        $this->runImport($this->stage(['enable_node_source_ip_managed_routes' => true, 'enable_online_ip_threshold' => true]));
        config(['risk_center.builtin_subscription' => true]);
        app()->instance(\Illuminate\Console\Scheduling\EventMutex::class, $this->createMock(\Illuminate\Console\Scheduling\EventMutex::class));
        app()->instance(\Illuminate\Console\Scheduling\SchedulingMutex::class, $this->createMock(\Illuminate\Console\Scheduling\SchedulingMutex::class));
        $schedule = new \Illuminate\Console\Scheduling\Schedule();
        (new Plugin('subscription_control'))->schedule($schedule);
        SubscriptionPolicy::engine()->registerRiskSchedule($schedule);
        self::assertSame(['plugin:subscription_control:prune_events', 'risk:subscription:repair_audit',
            'plugin:subscription_control:managed_node_routes', 'plugin:subscription_control:online_ip_threshold'],
            array_column($schedule->events(), 'description'));
    }

    public function test_kernel_registers_each_subscription_job_once_before_after_and_on_rollback(): void
    {
        $digest = $this->stage(['enable_node_source_ip_managed_routes' => true, 'enable_online_ip_threshold' => true]);
        self::assertSame(0, $this->runImport($digest)[0]);
        $backup = $this->createMock(\App\Services\Backup\BackupService::class);
        $backup->method('settings')->willReturn(['enabled' => false]);
        app()->instance(\App\Services\Backup\BackupService::class, $backup);
        app()->instance(\Illuminate\Console\Scheduling\EventMutex::class, $this->createMock(\Illuminate\Console\Scheduling\EventMutex::class));
        app()->instance(\Illuminate\Console\Scheduling\SchedulingMutex::class, $this->createMock(\Illuminate\Console\Scheduling\SchedulingMutex::class));
        $kernel = new \App\Console\Kernel(app(), new \Illuminate\Events\Dispatcher(app()));
        foreach ([false, true, false] as $builtin) {
            config(['risk_center.builtin_subscription' => $builtin]);
            $schedule = new \Illuminate\Console\Scheduling\Schedule();
            (new \ReflectionMethod($kernel, 'schedule'))->invoke($kernel, $schedule);
            $repair = array_values(array_filter($schedule->events(), fn ($job) => $job->description === 'risk:subscription:repair_audit'));
            self::assertCount($builtin ? 1 : 0, $repair);
            if ($builtin) self::assertTrue($repair[0]->onOneServer && $repair[0]->withoutOverlapping);
            $jobs = [];
            foreach ($schedule->events() as $event) {
                if (!str_starts_with($event->description ?? '', 'plugin:subscription_control:')) continue;
                self::assertTrue($event->onOneServer && $event->withoutOverlapping);
                $jobs[] = $event->description;
            }
            self::assertSame(['plugin:subscription_control:prune_events', 'plugin:subscription_control:managed_node_routes',
                'plugin:subscription_control:online_ip_threshold'], $jobs);
            self::assertSame(!$builtin, array_key_exists(SubscriptionPolicy::CODE, app(\App\Services\Plugin\PluginManager::class)->getEnabledPlugins()));
            self::assertFalse(SubscriptionPolicy::aiEnabled());
        }
    }
}
