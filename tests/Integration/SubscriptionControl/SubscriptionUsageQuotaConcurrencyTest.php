<?php

declare(strict_types=1);

namespace Tests\Integration\SubscriptionControl;

use Illuminate\Filesystem\Filesystem;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class SubscriptionUsageQuotaConcurrencyTest extends TestCase
{
    public static function stores(): array { return [['sqlite'], ['mysql']]; }

    #[DataProvider('stores')]
    public function test_parallel_admissions_and_exactly_one_durable_rotation(string $driver): void
    {
        $binary = getenv('KELI_QUOTA_TEST_MYSQLD');
        if ($driver === 'mysql' && !$binary) self::markTestSkipped('Set KELI_QUOTA_TEST_MYSQLD to start a disposable local MySQL.');
        $dir = sys_get_temp_dir() . '/keli-quota-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        $server = null; $pdo = null; $workers = [];
        try {
            if ($driver === 'mysql') {
                self::assertFileExists($binary);
                $data = $dir . '/db';
                mkdir($data, 0700);
                $args = [$binary, '--no-defaults', '--basedir=' . dirname($binary, 2), '--datadir=' . $data];
                (new Process([...$args, '--initialize-insecure']))->mustRun();
                $s = stream_socket_server('tcp://127.0.0.1:0');
                $port = (int) explode(':', stream_socket_get_name($s, false))[1];
                fclose($s);
                $server = new Process([...$args, '--console', '--bind-address=127.0.0.1', '--port=' . $port, '--skip-log-bin']);
                $server->start();
                $end = microtime(true) + 20;
                do {
                    try { $pdo = new PDO("mysql:host=127.0.0.1;port=$port", 'root', ''); break; }
                    catch (\PDOException $e) { $last = $e->getMessage(); usleep(100000); }
                } while ($server->isRunning() && microtime(true) < $end);
                self::assertNotNull($pdo, 'Isolated MySQL unavailable: ' . ($last ?? 'unknown') . substr($server->getErrorOutput(), -1200));
                self::assertSame(realpath($data), realpath($pdo->query('SELECT @@datadir')->fetchColumn()));
                $pdo->exec('CREATE DATABASE isolated_quota');
                $pdo->exec('USE isolated_quota');
                $cfg = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port, 'database' => 'isolated_quota',
                    'username' => 'root', 'password' => ''];
            } else {
                $cfg = ['driver' => 'sqlite', 'database' => $dir . '/fixture.sqlite'];
                $pdo = new PDO('sqlite:' . $cfg['database']);
            }
            $pdo->exec('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, token VARCHAR(100), uuid VARCHAR(100), updated_at VARCHAR(30))'
                . ($driver === 'mysql' ? ' ENGINE=InnoDB' : ''));
            $pdo->exec("INSERT INTO v2_user VALUES (1,'synthetic-old','synthetic-uuid',NULL)");
            $pdo->exec('CREATE TABLE rotations (user_id INTEGER)');
            if ($driver === 'mysql') {
                $pdo->exec('CREATE TABLE v2_subscription_risk_policy (id INTEGER PRIMARY KEY, config TEXT, updated_at TIMESTAMP NULL) ENGINE=InnoDB');
                $pdo->prepare('INSERT INTO v2_subscription_risk_policy (id,config) VALUES (1,?)')->execute([
                    json_encode(['enable_source_ip_denylist' => true, 'source_ip_deny_cidrs' => '9.9.9.9/32']),
                ]);
            }
            $pdo->exec($driver === 'mysql'
                ? 'CREATE TRIGGER quota_rotation AFTER UPDATE ON v2_user FOR EACH ROW INSERT INTO rotations VALUES (NEW.id)'
                : 'CREATE TRIGGER quota_rotation AFTER UPDATE ON v2_user BEGIN INSERT INTO rotations VALUES (NEW.id); END');
            file_put_contents($dir . '/db.json', json_encode($cfg, JSON_THROW_ON_ERROR));
            for ($i = 0; $i < 8; $i++) {
                $worker = new Process([PHP_BINARY, __DIR__ . '/fixtures/usage_worker.php', $dir, (string) $i]);
                $workers[] = $worker;
                $worker->start();
            }
            $end = microtime(true) + 20;
            while (count(glob($dir . '/ready-*')) < count($workers) && microtime(true) < $end) {
                foreach ($workers as $w) {
                    if (!$w->isRunning()) self::fail('Worker exited before barrier: ' . $w->getErrorOutput());
                }
                usleep(50000);
            }
            self::assertCount(count($workers), glob($dir . '/ready-*'));
            touch($dir . '/start');
            $ips = 0; $uses = [];
            foreach ($workers as $w) {
                self::assertSame(0, $w->wait(), $w->getErrorOutput());
                [$common, $first, $again, $outcomes] = json_decode($w->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertTrue($common);
                self::assertSame($first, $again);
                $ips += (int) $first;
                array_push($uses, ...$outcomes);
            }
            self::assertSame(3, $ips, 'Four distinct IPs including the common IP');
            $counts = array_count_values($uses); ksort($counts);
            self::assertSame(['admitted' => 7, 'rotated' => 1, 'stale' => 24], $counts);
            self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM rotations')->fetchColumn());
            if ($driver === 'mysql') {
                $rules = json_decode($pdo->query('SELECT config FROM v2_subscription_risk_policy WHERE id=1')->fetchColumn(), true);
                $entries = explode("\n", $rules['source_ip_deny_cidrs']);
                self::assertCount(10, $entries);
                self::assertEqualsCanonicalizing(['9.9.9.9/32', '8.8.8.8', ...array_map(fn ($i) => "8.8.4.$i", range(1, 8))], $entries);
            }
            $row = $pdo->query('SELECT token,uuid FROM v2_user WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            self::assertNotSame('synthetic-old', $row['token']);
            self::assertNotSame('synthetic-uuid', $row['uuid']);
        } finally {
            foreach ($workers as $w) $w->stop(1);
            $pdo = null;
            $server?->stop(2);
            (new Filesystem())->deleteDirectory($dir);
        }
    }
}
