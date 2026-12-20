<?php

namespace App\Jobs;

use App\Services\ServerMachine\Cloud\MachineFailoverQueue as Queue;
use App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class MachineMemberIpv6CheckJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;
    public int $tries = 1, $timeout = Queue::JOB_TIMEOUT;
    public function __construct(public readonly int $setId, public readonly int $generation)
    {
        $this->onConnection(Queue::dedicatedConnection())->onQueue(Queue::OPERATOR_NAME);
    }
    public function handle(MachineMemberIpv6Sync $sync): void
    {
        if ($this->job?->getConnectionName() !== Queue::dedicatedConnection() || $this->job->getQueue() !== Queue::OPERATOR_NAME) return;
        $sync->check($this->setId,$this->generation);
    }
}
