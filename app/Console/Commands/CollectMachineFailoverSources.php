<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\MachineFailoverSourceCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CollectMachineFailoverSources extends Command
{
    protected $signature = 'machines:collect-failover-sources {--once}';
    protected $description = 'Sample registered failover sources independently of the execution queue';

    public function handle(MachineFailoverSourceCollector $collector): int
    {
        $stop = false;
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $quit = static function () use (&$stop) { $stop = true; };
            pcntl_signal(SIGTERM, $quit);
            pcntl_signal(SIGINT, $quit);
        }
        // Bound secondary lock waits (e.g. closing an old plan) on this CLI connection only.
        $connection = DB::connection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement('SET SESSION innodb_lock_wait_timeout = 1');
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
            if ($this->option('once')) {
                $this->line('checked=' . $result['checked']);
                return $previous ? self::FAILURE : self::SUCCESS;
            }
            $remaining = 1000000 - intdiv(hrtime(true) - $started, 1000);
            if (!$stop && $remaining > 0) usleep($remaining);
        } while (!$stop);
        return self::SUCCESS;
    }
}
