<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\ServerMachine;
use App\Services\Node\NodeReportSource;
use Illuminate\Redis\Connections\Connection;

final class MachineFailoverReportConflict
{
    public static function observe(Connection $redis, int $machine, int $ttl, array $installations): void
    {
        $key = 'state:conflict:' . $machine;
        $pair = self::validPair($installations);
        // Ambiguity is sticky. A narrower, delayed report must not erase a third or legacy identity.
        if (!$pair) $redis->setex($key . ':ambiguous', $ttl, '1');
        $redis->setex($key, $ttl, '1');
        if ($pair) $redis->setex($key . ':pair', $ttl, json_encode($installations, JSON_THROW_ON_ERROR));
    }

    public static function pair(Connection $redis, int $machine): ?array
    {
        $key = 'state:conflict:' . $machine;
        if (!self::unambiguous($redis, $machine)) return null;
        $raw = $redis->get($key . ':pair');
        $ids = is_string($raw) && strlen($raw) <= 96 ? json_decode($raw, true, 3) : null;
        return is_array($ids) && self::validPair($ids) ? $ids : null;
    }

    public static function unambiguous(Connection $redis, int $machine): bool
    {
        return in_array($redis->get('state:conflict:' . $machine . ':ambiguous'), [false, null], true);
    }

    public static function scope(Connection $redis, ServerMachine $machine): ?MachineFailoverReportPair
    {
        $ids = self::pair($redis, (int) $machine->id);
        $pair = $ids !== null ? MachineFailoverReportPair::current($machine) : null;
        return $pair && $pair->matches($ids) && $pair->matches(self::pair($redis, (int) $machine->id) ?? []) ? $pair : null;
    }

    public static function workerReports(Connection $redis, ServerMachine $machine, callable $read): array
    {
        if (MachineFailoverOperatorPermit::current()?->allows('queue') !== true) return [];
        $pair = self::scope($redis, $machine);
        if (!$pair || !$pair->allowsWorker()) return [];
        $rows = $pair->reports($read());
        return $pair->matches(self::pair($redis, (int) $machine->id) ?? []) ? $rows : [];
    }

    public static function mergeReports(Connection $redis, ServerMachine $machine, array $rows, callable $merge): array
    {
        $pair = self::scope($redis, $machine);
        if (!$pair) return $rows;
        return $pair->reports($merge($pair->reports($rows), time()));
    }

    private static function validPair(array $ids): bool
    {
        return array_is_list($ids) && count($ids) === 2 && $ids[0] !== $ids[1]
            && NodeReportSource::installation($ids[0]) !== null && NodeReportSource::installation($ids[1]) !== null;
    }
}
