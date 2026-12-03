<?php

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverDeletedPair;
use Illuminate\Console\Command;

final class ReconcileDeletedFailoverPair extends Command
{
    protected $signature = 'machines:reconcile-deleted-failover {execution} {source} {candidate} {admin} {--apply}';
    protected $description = 'Verify two externally removed cloud instances and unchanged managed DNS; --apply closes only their finished execution';

    public function handle(MachineFailoverDeletedPair $recovery): int
    {
        try {
            if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_geteuid') || posix_geteuid() !== 0)
                throw new CloudException('local_root_required');
            $admin = filter_var($this->argument('admin'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($admin === false) throw new CloudException('invalid_admin');
            $result = $recovery->reconcile($this->argument('execution'), $this->argument('source'),
                $this->argument('candidate'), $admin, $this->option('apply'));
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e instanceof CloudException && preg_match('/^[a-z0-9_]{1,100}$/D', $e->getMessage())
                ? $e->getMessage() : 'deleted_pair_verification_failed');
            return self::FAILURE;
        }
    }
}
