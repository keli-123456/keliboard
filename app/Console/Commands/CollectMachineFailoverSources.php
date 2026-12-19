<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\MachineFailoverSourceCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Queue\Queue;

final class CollectMachineFailoverSources extends Command
{
    protected $signature = 'machines:collect-failover-sources {--once}';
    protected $description = 'Sample registered failover sources independently of the execution queue';

    // Watch the collector's own mounted release. Worker-only rollouts do not change this view.
    private function samplingRevision(): array
    {
        $hashes = [];
        foreach (['SourceCollector', 'Observer', 'Offline', 'AcceptedReports', 'ReportPair', 'Pool', 'OperatorPermit', 'Ipv4Observation'] as $name) {
            $path = $name === 'Ipv4Observation' ? app_path('Services/RiskCenter/Ipv4Observation.php')
                : app_path("Services/ServerMachine/Cloud/MachineFailover{$name}.php");
            clearstatcache(true, $path);
            $hash = hash_file('sha256', $path);
            if ($hash === false) throw new \RuntimeException('collector_source_unreadable');
            $hashes[$name] = $hash;
        }
        return $hashes;
    }

    public function handle(MachineFailoverSourceCollector $collector): int
    {
        $stop = false;
        $daemon = !$this->option('once');
        $revision = $daemon ? $this->samplingRevision() : null;
        if ($daemon && function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $quit = static function () use (&$stop) { $stop = true; };
            pcntl_signal(SIGTERM, $quit);
            pcntl_signal(SIGINT, $quit);
        }
        // The standalone collector must never make a provider call or enqueue work.
        if ($daemon) {
            Http::globalRequestMiddleware(static function () { throw new \LogicException('collector_http_rejected'); });
            Queue::createPayloadUsing(static function () { throw new \LogicException('collector_queue_rejected'); });
        }
        // Bound lock waits on this CLI connection only.
        $connection = DB::connection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            // A long-running collector can reconnect after idle timeout. Session
            // limits must be set on the replacement PDO before the next row lock.
            $session = null;
            $connection->beforeExecuting(static function ($sql, $bindings, $db) use (&$session) {
                $pdo = $db->getPdo();
                if ($session?->get() === $pdo) return;
                $pdo->exec('SET SESSION lock_wait_timeout = 1, SESSION innodb_lock_wait_timeout = 1');
                $session = \WeakReference::create($pdo);
            });
            if ($daemon) {
                $connection->beforeExecuting($collector->databaseGuard($connection->getTablePrefix()));
            }
        } elseif ($connection->getDriverName() === 'pgsql') {
            $connection->statement("SET lock_timeout = '1s'");
        }
        $previous = [];
        do {
            $started = hrtime(true);
            if ($daemon && $revision !== $this->samplingRevision()) {
                // Exit between ticks. The supervisor starts a fresh interpreter;
                // the per-policy database check preserves the sampling interval.
                $this->line('collector_source_changed');
                return self::SUCCESS;
            }
            $result = $collector->tick();
            foreach (array_diff_assoc($result['errors'], $previous) as $scope => $type)
                $this->error("collection_failed $scope $type");
            $previous = $result['errors'];
            if (!$daemon) {
                $this->line('checked=' . $result['checked']);
                return $previous ? self::FAILURE : self::SUCCESS;
            }
            $remaining = 1000000 - intdiv(hrtime(true) - $started, 1000);
            if (!$stop && $remaining > 0) usleep($remaining);
        } while (!$stop);
        return self::SUCCESS;
    }
}
