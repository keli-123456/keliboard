<?php

declare(strict_types=1);

use App\Services\RiskCenter\Rules\SubscriptionUsageQuota;
use App\Services\RiskCenter\Rules\SubscriptionRuleRotation;
use App\Services\RiskCenter\SubscriptionPolicy;
use App\Models\User;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
// Use the checked-out application even if Composer dependencies are shared between worktrees.
$loader = new Composer\Autoload\ClassLoader();
$loader->addPsr4('App\\', $root . '/app');
$loader->register(true);
[, $dir, $index] = $argv;
$app = new Application($root);
Facade::setFacadeApplication($app);
$db = new Manager($app);
$cfg = json_decode(file_get_contents($dir . '/db.json'), true, flags: JSON_THROW_ON_ERROR);
$db->addConnection($cfg);
$db->bootEloquent();
if ($cfg['driver'] === 'sqlite') $db->getConnection()->statement('PRAGMA busy_timeout = 15000');
$store = new class(new Filesystem(), $dir . '/cache') extends FileStore {
    public function get($key) {
        $result = parent::get($key);
        usleep(4000); // Force overlapping read/modify/write attempts from separate workers.
        return $result;
    }
};
Cache::swap(new Repository($store));
$app->instance('db', $db->getDatabaseManager());
$app['config']['risk_center'] = ['builtin_subscription' => true];
$account = User::findOrFail(2);
$combinedAccount = User::findOrFail(3);
$snapshot = SubscriptionPolicy::engineValues(SubscriptionPolicy::row()->config);
touch($dir . '/ready-' . $index);
$until = microtime(true) + 25;
while (!is_file($dir . '/start')) {
    if (microtime(true) > $until) exit(3);
    usleep(5000);
}
$q = new SubscriptionUsageQuota();
$rotator = new SubscriptionRuleRotation();
$rotator->apply($account, 'ua_reset', 'reset_subscription', $snapshot);
$rotator->apply($account->fresh(), 'ua_reset', 'reset_subscription', $snapshot);
$rotator->apply($combinedAccount, 'ua_blacklist', 'reset_subscription', $snapshot, null, '1.1.1.1');
if ($cfg['driver'] === 'mysql') {
    $engine = new \App\Services\RiskCenter\SubscriptionProtection([]);
    $deny = new ReflectionMethod($engine, 'denyMaliciousSource');
    $shared = $deny->invoke($engine, '8.8.8.8');
    $own = $deny->invoke($engine, '8.8.4.' . (1 + (int) $index));
    if (!in_array($shared, ['added', 'already_blocked'], true) || $own !== 'added') {
        throw new RuntimeException("Unexpected source deny results: $shared, $own");
    }
}
$common = $q->admitIp(1, '192.0.2.1', 4, 300);
$ip = '192.0.2.' . (10 + (int) $index);
$first = $q->admitIp(1, $ip, 4, 300);
$again = $q->admitIp(1, $ip, 4, 300);
$outcomes = [];
for ($i = 0; $i < 4; $i++) $outcomes[] = $q->consumeLink(1, 'synthetic-old', 7, 300);
echo json_encode([$common, $first, $again, $outcomes], JSON_THROW_ON_ERROR);
