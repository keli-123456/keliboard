<?php

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverInitialSource;
use Illuminate\Console\Command;

final class SeedMachineFailoverSources extends Command
{
    protected $signature = 'machines:seed-failover-sources {service}';
    protected $description = 'Advance a revision-pinned first source without using the shared job queue or changing DNS';

    public function handle(MachineFailoverInitialSource $sources): int
    {
        $service = filter_var($this->argument('service'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($service === false) return self::INVALID;
        try {
            $this->line(json_encode($sources->advance($service), JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (\Throwable $error) {
            $reason = $error instanceof CloudException && preg_match('/^[a-z0-9_]{1,80}$/D', $error->getMessage())
                ? $error->getMessage() : 'initial_source_failed';
            $this->line(json_encode(['error' => $reason], JSON_THROW_ON_ERROR));
            return self::FAILURE;
        }
    }
}
