<?php

namespace App\Jobs;

use App\Services\ServerMachine\Cloud\MachineFailoverQueue;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class MachineFailoverServiceAutoCheckJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = MachineFailoverQueue::JOB_TIMEOUT;

    public function __construct(
        public readonly int $service, public readonly int $generation, public readonly ?string $ticket,
        public readonly ?int $lease = null, public readonly ?int $until = null,
    ) {
        $this->onConnection(MachineFailoverQueue::operatorConnection())->onQueue(MachineFailoverQueue::OPERATOR_NAME);
    }

    public function handle(MachineFailoverServiceAuto $auto): void
    {
        if ($this->job && ($this->job->getConnectionName() !== MachineFailoverQueue::operatorConnection()
            || $this->job->getQueue() !== MachineFailoverQueue::OPERATOR_NAME)) return;
        // Old observation-only tickets must never become execution tickets.
        if ($this->ticket !== null) $auto->check($this->service, $this->generation, $this->ticket);
    }
}
