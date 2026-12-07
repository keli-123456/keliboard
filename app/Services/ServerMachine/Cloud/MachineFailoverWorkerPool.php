<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use Symfony\Component\Process\Process;

// The supervisor holds the legacy exclusive lock; children start with fresh
// Redis/SQL connections and one durable failure journal per slot.
final class MachineFailoverWorkerPool
{
    private array $workers = [];
    private array $draining = [];
    private bool $stop = false;

    public function run(MachineFailoverOperatorFailureJournal $journal): int
    {
        if (MachineFailoverQueue::operatorConnection() !== MachineFailoverQueue::OPERATOR_CONNECTION
            || !function_exists('proc_open') || !function_exists('posix_getppid'))
            throw new CloudException('runner_disabled');
        $owner = bin2hex(random_bytes(16));
        $journal->registerPool($owner);
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) pcntl_signal($signal, function () { $this->stop = true; });
        try {
            while (!$this->stop) {
                $settings = MachineFailoverPool::settings();
                if (!$settings) throw new CloudException('runtime_migration_required');
                $this->resize($settings['parallelism'], function (int $slot) use ($owner) {
                    $worker = new Process([PHP_BINARY, '-d', 'display_errors=0', '-d', 'memory_limit='.ini_get('memory_limit'),
                        base_path('artisan'), 'machines:work-operator-failover'],
                        base_path(), ['KELI_WORKER_POOL'=>$owner.':'.getmypid().':'.$slot]);
                    $worker->setTimeout(null)->disableOutput()->start();
                    return $worker;
                });
                sleep(2);
            }
        } finally {
            $this->resize(0, static fn () => throw new \LogicException());
            $deadline = time() + MachineFailoverQueue::JOB_TIMEOUT + 3;
            foreach ($this->workers as $worker) $worker->stop(max(0, $deadline-time()), SIGTERM);
        }
        return 0;
    }

    public function resize(int $target, callable $start): void
    {
        if ($target < 0 || $target > MachineFailoverPool::MAX) throw new CloudException('invalid_pool_settings');
        foreach ($this->workers as $slot => $worker) {
            if (!$worker->isRunning()) {
                unset($this->workers[$slot], $this->draining[$slot]);
            } elseif ($slot > $target && !isset($this->draining[$slot])) {
                // Laravel handles TERM after the current job and its receipt.
                $worker->signal(15);
                $this->draining[$slot] = true;
            }
        }
        for ($slot = 1; $slot <= $target && count($this->workers) < $target; ++$slot) {
            $this->workers[$slot] ??= $start($slot);
        }
    }

    public static function child(string $identity, string $root): array
    {
        if (!preg_match('/^([a-f0-9]{32}):([1-9]\d*):([1-9]|10)$/D', $identity, $match)
            || MachineFailoverQueue::operatorConnection() !== MachineFailoverQueue::OPERATOR_CONNECTION
            || (int)$match[2] !== posix_getppid()) throw new CloudException('runner_disabled');
        $lock = $root.'/worker.lock';
        if (realpath($lock) !== $lock || !is_file($lock) || !($stream = fopen($lock, 'rb')))
            throw new CloudException('runner_disabled');
        try {
            if (flock($stream, LOCK_SH | LOCK_NB, $busy) || !$busy
                || !hash_equals(hash('sha256',$match[1].':'.$match[2]), (string)fread($stream, 65)))
                throw new CloudException('runner_disabled');
        } finally {
            fclose($stream);
        }
        $path = $root.'/slot-'.$match[3];
        if (!is_dir($path) && !mkdir($path, 0700)) throw new CloudException('operator_journal_path_unavailable');
        if (realpath($path) !== $path) throw new CloudException('operator_journal_path_unavailable');
        return [$match[1], (int)$match[2], $path];
    }
}
