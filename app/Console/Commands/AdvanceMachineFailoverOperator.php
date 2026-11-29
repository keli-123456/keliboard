<?php

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\MachineFailoverObserver;
use App\Services\ServerMachine\Cloud\MachineFailoverRunner;
use Illuminate\Console\Command;

class AdvanceMachineFailoverOperator extends Command
{
    protected $signature = 'machines:advance-operator-failover {--stops-only} {--observe-admitted}';
    protected $description = 'Recover a previously authorized manual failover ticket; never start a new run';

    public function handle(MachineFailoverRunner $runner, MachineFailoverObserver $observer): int
    {
        $stops = (bool) $this->option('stops-only');
        $collection = !$stops && $this->option('observe-admitted') ? $observer->collectOperator() : null;
        $result = $runner->advanceOperator($stops) + ($collection === null ? [] : ['observation' => $collection]);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
