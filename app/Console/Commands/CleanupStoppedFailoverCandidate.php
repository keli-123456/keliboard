<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverStoppedCandidateCleanup;
use Illuminate\Console\Command;

final class CleanupStoppedFailoverCandidate extends Command
{
    protected $signature = 'machines:cleanup-stopped-failover-candidate {execution} {instance} {admin} {--apply}';
    protected $description = 'Review or settle one stopped manual failover candidate by its exact provider instance ID';

    public function handle(MachineFailoverStoppedCandidateCleanup $cleanup): int
    {
        try {
            if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_geteuid') || posix_geteuid() !== 0)
                throw new CloudException('stopped_candidate_local_root_required');
            $execution = $this->argument('execution');
            $instance = $this->argument('instance');
            $admin = filter_var($this->argument('admin'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_string($execution) || !is_string($instance) || $admin === false)
                throw new CloudException('stopped_candidate_invalid_scope');
            if (!$this->option('apply')) {
                $this->line(json_encode($cleanup->review($execution, $instance, $admin), JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            }
            $deadline = hrtime(true) + 35_000_000_000;
            for ($step = 0; $step < 3; $step++) {
                $result = $cleanup->advance($execution, $instance, $admin);
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
                if ($result['state'] === 'closed') return self::SUCCESS;
                $wait = max(0, $result['next_check_at'] - time());
                if ($step === 2 || hrtime(true) + $wait * 1_000_000_000 >= $deadline) break;
                sleep($wait);
            }
            return self::FAILURE; // Absence unconfirmed; the writer slot remains held.
        } catch (\Throwable $error) {
            $reason = $error instanceof CloudException && preg_match('/^[a-z0-9_]{1,100}$/D', $error->getMessage())
                ? $error->getMessage() : 'stopped_candidate_cleanup_failed';
            $this->line(json_encode(['error' => $reason], JSON_THROW_ON_ERROR));
            return self::FAILURE;
        }
    }
}
