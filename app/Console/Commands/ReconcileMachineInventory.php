<?php

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\MachineCloudCleanup;
use Illuminate\Console\Command;

final class ReconcileMachineInventory extends Command
{
    protected $signature = 'machines:reconcile-inventory';
    protected $description = 'Reconcile tracked cloud instance IDs across all credentials';

    public function handle(MachineCloudCleanup $cleanup): int
    {
        $counts = $cleanup->run();
        $this->line(sprintf('Accounts checked: %d; incomplete checks: %d.', $counts['accounts'], $counts['errors']));
        return $counts['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
