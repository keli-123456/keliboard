<?php

namespace App\Services\ServerMachine\Cloud;

final class MachineFailoverQueue
{
    public const CONNECTION = 'redis_failover';
    public const OPERATOR_CONNECTION = 'redis_failover_operator';
    public const NAME = 'machine_failover';
    public const OPERATOR_NAME = 'machine_failover_operator';
    public const OPERATOR_HEARTBEAT = 'machine-failover:operator-worker:ready';
    public const OPERATOR_HEARTBEAT_SECONDS = 15;
    public const JOB_TIMEOUT = 75;
    public const RETRY_AFTER = 90;

    // Legacy installations do not have the dedicated queue profile. Deferred starts
    // always require that profile and must never be submitted to the legacy queue.
    public static function operatorConnection(): string
    {
        if (MachineFailoverDomainState::enabled()) return self::dedicatedConnection();
        return config()->has('queue.connections.'.self::OPERATOR_CONNECTION) ? self::OPERATOR_CONNECTION : self::CONNECTION;
    }

    public static function dedicatedConnection(): string
    {
        if (MachineFailoverDomainState::enabled()) MachineFailoverOperatorRedis::assertTransport();
        return self::OPERATOR_CONNECTION;
    }

    public static function supervisor(): array
    {
        return ['connection' => self::CONNECTION, 'queue' => [self::NAME], 'balance' => false,
            'minProcesses' => 1, 'maxProcesses' => 1, 'tries' => 1, 'timeout' => 80, 'sleep' => 1,
            'memory' => 128, 'maxJobs' => 100, 'maxTime' => 900, 'nice' => 10];
    }
}
