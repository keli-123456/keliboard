<?php

namespace App\Jobs;

use App\Services\ServerMachine\Cloud\MachineFailoverPendingSource;
use App\Services\ServerMachine\Cloud\MachineFailoverQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class MachineFailoverFirstInstanceJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = MachineFailoverQueue::JOB_TIMEOUT;
    public int $uniqueFor = 90;

    public function __construct(public readonly string $taskId)
    {
        $this->onConnection(MachineFailoverQueue::CONNECTION)->onQueue(MachineFailoverQueue::OPERATOR_NAME);
    }

    public function uniqueId(): string { return $this->taskId; }

    public function handle(MachineFailoverPendingSource $sources): void
    {
        if ($this->job && ($this->job->getConnectionName() !== $this->connection || $this->job->getQueue() !== $this->queue)) return;
        $sources->resume($this->taskId);
    }
}
