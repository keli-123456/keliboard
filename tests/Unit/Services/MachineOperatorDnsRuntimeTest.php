<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Console\Commands\WorkMachineFailoverOperator;
use App\Services\ServerMachine\Cloud\MachineUsdo1SingleAExecution;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class MachineOperatorDnsRuntimeTest extends TestCase
{
    public static function overlays(): array
    {
        return [
            'complete release' => [null, 0],
            'missing DNS guard' => ['MachineUsdo1SingleAExecution', 1],
            'missing second-level scope validator' => ['MachineUsdo1HandoverScope', 1],
        ];
    }

    #[DataProvider('overlays')]
    public function test_release_overlay_can_load_both_dependencies_in_a_fresh_process(?string $omit, int $exit): void
    {
        $root = base_path();
        $paths = file($root . '/scripts/failover-operator-dns-runtime.files', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $dir = sys_get_temp_dir() . '/keli-dns-runtime-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($dir, 0700));
        try {
            foreach ($paths as $path) {
                self::assertMatchesRegularExpression('~^app/(Console/Commands|Services/ServerMachine/Cloud)/[A-Za-z][A-Za-z0-9]*\.php$~D', $path);
                if (basename($path, '.php') !== $omit) self::assertTrue(copy($root . '/' . $path, $dir . '/' . basename($path)));
            }
            // These runtime files must come only from the staged overlay, never from Composer's checkout.
            $code = <<<'PHP'
                require $argv[1] . '/vendor/autoload.php';
                spl_autoload_register(static function ($class) {
                    $prefix = 'App\\Services\\ServerMachine\\Cloud\\';
                    foreach (['MachineFailoverOperatorPermit','MachineUsdo1SingleAExecution','MachineUsdo1HandoverScope'] as $name) {
                        if ($class !== $prefix . $name) continue;
                        if (!is_file($name . '.php')) throw new RuntimeException('fixture missing file');
                        require $name . '.php';
                        return;
                    }
                }, true, true);
                try {
                    App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit::requireDnsRuntime();
                    echo 'ready';
                } catch (App\Services\ServerMachine\Cloud\CloudException $error) {
                    echo $error->getMessage(); exit(1);
                }
                PHP;
            $process = new Process([PHP_BINARY, '-r', $code, '--', $root], $dir);
            self::assertSame($exit, $process->run(), $process->getErrorOutput());
            self::assertSame($exit ? 'operator_dns_runtime_incomplete' : 'ready', $process->getOutput());
        } finally {
            foreach (glob($dir . '/*.php') as $file) unlink($file);
            rmdir($dir);
        }
    }

    public static function modes(): array
    {
        return [
            'release probe does not run the closed worker' => [true, false, 0],
            'release probe rejects missing dependency' => [true, true, 1],
            'real worker refuses before accessing the queue' => [false, true, 1],
        ];
    }

    #[DataProvider('modes')]
    public function test_runtime_is_checked_before_journal_heartbeat_and_queue(bool $probe, bool $missing, int $exit): void
    {
        config(['machine_failover.operator_enabled' => false]);
        if ($missing) app()->bind(MachineUsdo1SingleAExecution::class, static fn () => throw new \RuntimeException('private details'));
        $command = new WorkMachineFailoverOperator();
        $command->setLaravel(app());
        $tester = new CommandTester($command);
        self::assertSame($exit, $tester->execute($probe ? ['--check-dns-runtime' => true] : []));
        self::assertSame($missing ? 'operator_dns_runtime_incomplete' : 'operator_dns_runtime_ready', trim($tester->getDisplay()));
    }
}
