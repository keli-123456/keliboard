<?php

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\MachineFailoverHistory;
use Illuminate\Console\Command;

final class PruneMachineFailoverHistory extends Command
{
    protected $signature = 'machines:prune-failover-history';
    protected $description = 'Prune expired dispatch details of settled failover runs';

    public function handle(MachineFailoverHistory $history): int
    {
        $this->line('Expired dispatch details removed: ' . $history->prune());
        return self::SUCCESS;
    }
}
