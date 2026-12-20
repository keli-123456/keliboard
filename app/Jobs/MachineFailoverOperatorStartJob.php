<?php

namespace App\Jobs;

use App\Services\ServerMachine\Cloud\MachineFailoverOperator;
use App\Services\ServerMachine\Cloud\MachineFailoverQueue as Queue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

final class MachineFailoverOperatorStartJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = Queue::JOB_TIMEOUT;

    public function __construct(public readonly int $service, public readonly int $admin, private readonly string $confirmation)
    {
        $this->onConnection(Queue::dedicatedConnection())->onQueue(Queue::OPERATOR_NAME);
    }

    public function handle(MachineFailoverOperator $operator): void
    {
        if ($this->job?->getConnectionName() !== Queue::dedicatedConnection()
            || $this->job->getQueue() !== Queue::OPERATOR_NAME) return;
        $operator->processStart($this->service, $this->confirmation, $this->admin);
    }
}
