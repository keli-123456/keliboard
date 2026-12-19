<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\RiskCenter\SubscriptionPolicy;
use App\Services\ServerMachine\MachineRiskCredentialActions;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$mode = $argv[1] ?? '';
check(PHP_SAPI === 'cli' && in_array($mode, ['web', 'scheduler'], true), 'Expected web or scheduler');
$source = dirname(__DIR__, 2);
require $source . '/vendor/autoload.php';
$fs = new Filesystem();
$base = sys_get_temp_dir() . '/keli-risk-boot-' . bin2hex(random_bytes(12));
check(mkdir($base, 0700), 'Cannot create private fixture');
try {
    foreach (['bootstrap/cache', 'vendor', 'config', 'database', 'storage/logs', 'storage/framework/views', 'resources/risk-center'] as $dir) {
        $fs->ensureDirectoryExists("$base/$dir");
    }
    $fs->put("$base/vendor/autoload.php", '<?php return require ' . var_export("$source/vendor/autoload.php", true) . ';');
    foreach (['app', 'routes'] as $dir) check($fs->copyDirectory("$source/$dir", "$base/$dir"), 'Source copy failed');
    foreach (['bootstrap/app.php', 'composer.json', 'resources/risk-center/subscription-fields.json',
        'resources/risk-center/subscription-window.lua', 'resources/risk-center/multi-ua-burst.lua'] as $file) {
        check(copy("$source/$file", "$base/$file"), 'Fixture copy failed');
    }
    foreach (explode(' ', 'app auth backup broadcasting cache cors database filesystems hashing horizon logging mail octane queue risk_center sanctum services session view') as $name) {
        check(copy("$source/config/$name.php", "$base/config/$name.php"), 'Config copy failed');
    }
    // Never bootstrap the source installation, load a .env, use old plugin code, or inherit its cache paths.
    foreach (['APP_BASE_PATH' => $base, 'APP_ENV' => 'testing', 'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        'APP_URL' => 'http://localhost', 'DB_CONNECTION' => 'sqlite', 'CACHE_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        'SESSION_DRIVER' => 'array', 'RISK_CENTER_BUILTIN_SUBSCRIPTION' => 'true', 'COMPOSER_VENDOR_DIR' => "$source/vendor",
        'APP_CONFIG_CACHE' => "bootstrap/cache/config.php", 'APP_SERVICES_CACHE' => "bootstrap/cache/services.php",
        'APP_PACKAGES_CACHE' => "bootstrap/cache/packages.php", 'APP_ROUTES_CACHE' => "bootstrap/cache/routes.php",
        'APP_EVENTS_CACHE' => "bootstrap/cache/events.php"] as $k => $v) {
        putenv("$k=$v"); $_ENV[$k] = $_SERVER[$k] = $v;
    }
    $blocked = [];
    spl_autoload_register(static function (string $class) use (&$blocked, $base) {
        if (str_starts_with($class, 'Plugin\\SubscriptionControl\\')) {
            $blocked[] = $class;
            throw new LogicException('Legacy plugin requested');
        }
        if (str_starts_with($class, 'App\\')) {
            $file = "$base/app/" . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) require $file;
        }
    }, true, true);
    chdir($base);
    $app = require "$base/bootstrap/app.php";
    $app->afterBootstrapping(LoadConfiguration::class, static function ($app) {
        $app['config']->set('database.connections', ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $app['config']->set('database.redis', ['client' => 'phpredis', 'default' => ['host' => $app->basePath('no-redis.sock'), 'port' => 0]]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('v2board.secure_path', 'fixture-admin');
    });
    $app->beforeBootstrapping(BootProviders::class, static function () use ($source) {
        check(DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:', 'Not an ephemeral database');
        Schema::create('v2_plugins', static function ($t) { $t->id(); $t->string('code'); $t->string('type'); $t->boolean('is_enabled'); $t->text('config'); });
        foreach (['2026_12_10_230000_create_subscription_risk_policy', '2026_05_30_000001_create_subscription_control_event_table',
            '2026_11_20_000001_create_machine_risk_credential_actions'] as $migration) {
            (require "$source/database/migrations/$migration.php")->up();
        }
        DB::table('v2_subscription_risk_policy')->insert(['id' => 1, 'is_enabled' => true, 'ai_gate_enabled' => false,
            'import_digest' => str_repeat('a', 64), 'config' => '{"enable_rate_limit":true,"rate_limit_requests":30,"rate_limit_window":300,"enable_node_source_ip_managed_routes":true}']);
        DB::table('v2_subscription_control_event')->insert(['event_id'=>'history-1','user_id'=>7,'action'=>'throttle',
            'code'=>'rate_limit','reason'=>'fixture','created_at'=>time()-60,'updated_at'=>time()-60]);
        DB::table('v2_machine_risk_credential_action')->insert(['id'=>13,'user_id'=>7,'site_id'=>1,'event_id'=>17,
            'policy_revision'=>2,'leak_review_id'=>3,'action'=>'reset_both','pre_epoch'=>'before','post_epoch'=>'after','rotated_at'=>time()-60]);
    });
    if ($mode === 'web') {
        $req = Request::create('/api/v2/fixture-admin/risk/subscription-control/policy', 'GET', [], [], [], ['HTTP_ACCEPT'=>'application/json']);
        $app->instance('request', $req);
        $kernel = $app->make(HttpKernel::class);
        $kernel->bootstrap();
        $user = new User(); $user->id = 7; $user->is_admin = true;
        Auth::guard()->setUser($user);
        $call = static function (string $path, string $method = 'GET', array $params = []) use ($kernel) {
            $req = Request::create('/api/v2/fixture-admin/risk/subscription-control/'.$path, $method, $params, [], [], ['HTTP_ACCEPT'=>'application/json']);
            $response = $kernel->handle($req);
            check($response->getStatusCode() === 200, "$method $path: ".$response->getStatusCode());
            $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
            check(($body['status'] ?? null) === 'success', 'Invalid envelope');
            return $body['data'];
        };
        $p = $call('policy');
        check($p['owner'] === 'builtin' && $p['enabled'] && isset($p['fields']['rate_limit_requests']), 'Cold policy read failed');
        check($p['recent_errors'] === [] && $p['rules']['enable_multi_ua_burst'] === false, 'Unexpected initial rule health or burst gate');
        $stored = static fn () => json_decode(DB::table('v2_subscription_risk_policy')->value('config'), true, 512, JSON_THROW_ON_ERROR);
        $expected = array_replace($stored(), ['event_retention_days' => 4]);
        $edited = $call('policy', 'POST', ['revision'=>$p['revision'], 'rules'=>['event_retention_days'=>4]]);
        check($stored() === $expected, 'Partial edit changed persisted rules');
        // The API appends the virtual default after persisted keys, including newly saved fields.
        check($edited['rules'] === $expected + ['enable_multi_ua_burst' => false], 'Partial edit changed effective rules');
        $off = $call('policy', 'POST', ['revision'=>$edited['revision'], 'enabled'=>false]);
        $on = $call('policy', 'POST', ['revision'=>$off['revision'], 'enabled'=>true]);
        check(!$off['enabled'] && $on['enabled'] && $on['rules'] === $edited['rules'], 'Toggle changed rules');
        check(array_column($call('overview')['recent_events'], 'id') === ['history-1'], 'Missing historical event');
        $receipts = app(MachineRiskCredentialActions::class)->receiptsFor([['user_id'=>7]]);
        check((int) $receipts[7]->id === 13 && DB::table('v2_machine_risk_credential_action')->count() === 1, 'Missing or duplicate receipt');
    } else {
        $kernel = $app->make(ConsoleKernel::class);
        $kernel->bootstrap();
        $jobs = array_filter(array_column($kernel->resolveConsoleSchedule()->events(), 'description'),
            static fn ($v) => str_starts_with((string) $v, 'plugin:subscription_control:'));
        check(array_values($jobs) === ['plugin:subscription_control:prune_events','plugin:subscription_control:managed_node_routes'], 'Unexpected risk jobs');
    }
    check(SubscriptionPolicy::builtin() && !SubscriptionPolicy::aiEnabled(), 'Effective AI gate changed');
    check(!$blocked && !is_dir("$base/plugins-core/SubscriptionControl") && !is_dir("$base/plugins/SubscriptionControl")
        && DB::table('v2_plugins')->count() === 0 && Cache::get('plugins:enabled:list', []) === [], 'Unexpected legacy dependency');
    echo "$mode cold boot passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    $failed = true;
} finally {
    chdir($source);
    check($fs->deleteDirectory($base), 'Fixture cleanup failed');
}
exit(isset($failed) ? 1 : 0);
