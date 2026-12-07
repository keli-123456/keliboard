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

    public function handle(MachineFailoverSourceCollector $collector): int
    {
        $stop = false;
        $daemon = !$this->option('once');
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
            $connection->statement('SET SESSION lock_wait_timeout = 1');
            $connection->statement('SET SESSION innodb_lock_wait_timeout = 1');
            if ($daemon) {
                $prefix = preg_quote($connection->getTablePrefix(), '/');
                $connection->beforeExecuting(static function ($sql) use ($prefix) {
                    if (preg_match('/^\s*(?:select|show)\b/i', $sql)) return;
                    if (preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+\x60' . $prefix
                        . 'v2_machine_failover_(?:observation|plan)\x60(?:\s|\()/i', $sql)) return;
                    throw new \LogicException('collector_database_scope_rejected');
                });
            }
        } elseif ($connection->getDriverName() === 'pgsql') {
            $connection->statement("SET lock_timeout = '1s'");
        }
        $previous = [];
        do {
            $started = hrtime(true);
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
