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
        if (!$pair && self::validGroup($installations) && \Illuminate\Support\Facades\Schema::hasColumn('v2_machine_failover_member','auto_task_id')
            && ($host = ServerMachine::query()->find($machine)))
            $pair = MachineFailoverAcceptedReports::recognized($host,$installations);
        // A narrower, delayed report must not erase an unrecognized or legacy identity.
        if (!$pair) $redis->setex($key . ':ambiguous', $ttl, '1');
        $redis->setex($key, $ttl, '1');
        if ($pair) $redis->setex($key . ':pair', $ttl, json_encode($installations, JSON_THROW_ON_ERROR));
    }

    public static function pair(Connection $redis, int $machine): ?array
    {
        $key = 'state:conflict:' . $machine;
        if (!self::unambiguous($redis, $machine)) return null;
        $raw = $redis->get($key . ':pair');
        $ids = is_string($raw) && strlen($raw) <= 360 ? json_decode($raw, true, 3) : null;
        return is_array($ids) && (self::validPair($ids) || self::validGroup($ids)) ? $ids : null;
    }

    public static function unambiguous(Connection $redis, int $machine): bool
    {
        return in_array($redis->get('state:conflict:' . $machine . ':ambiguous'), [false, null], true);
    }

    public static function scope(Connection $redis, ServerMachine $machine): MachineFailoverReportPair|MachineFailoverPendingReportPair|null
    {
        $ids = self::pair($redis, (int) $machine->id);
        $pair = $ids !== null ? (MachineFailoverReportPair::current($machine) ?? MachineFailoverPendingReportPair::current($machine, $ids)) : null;
        return $pair && $pair->matches($ids) && $pair->matches(self::pair($redis, (int) $machine->id) ?? []) ? $pair : null;
    }

    public static function workerReports(Connection $redis, ServerMachine $machine, callable $read): array
    {
        if (MachineFailoverAcceptedReports::reading() !== null) {
            if (!($ids = self::pair($redis, (int) $machine->id))) return [];
            $rows = MachineFailoverAcceptedReports::verified($machine, $ids, null, $read);
            return $ids === self::pair($redis, (int) $machine->id) ? $rows : [];
        }
        if (MachineFailoverOperatorPermit::current() === null) return [];
        $pair = self::scope($redis, $machine);
        if (!$pair || !$pair->allowsWorker()) {
            if (!($ids = self::pair($redis,(int)$machine->id))) return [];
            $rows = MachineFailoverAcceptedReports::verified($machine,$ids,null,$read);
            return $ids === self::pair($redis,(int)$machine->id) ? $rows : [];
        }
        $rows = $pair->reports($read());
        return $pair->matches(self::pair($redis, (int) $machine->id) ?? []) ? $rows : [];
    }

    public static function mergeReports(Connection $redis, ServerMachine $machine, array $rows, callable $merge, ?string $requiredReporter = null): array
    {
        $id = (int) $machine->id;
        if ($requiredReporter !== null && ($redis->get('state:conflict:' . $id) !== '1'
            || !in_array($requiredReporter, self::pair($redis, $id) ?? [], true))) return $rows;
        $pair = self::scope($redis, $machine);
        // The pending permit only covers the candidate. Keep already accepted
        // siblings publishing through their own ownership checks.
        if (!$pair || ($pair instanceof MachineFailoverPendingReportPair && $requiredReporter !== $pair->reporter())) {
            if ($requiredReporter === null || !($ids = self::pair($redis, $id))) return $rows;
            $old = array_intersect_key($rows, [$requiredReporter => true]);
            $delta = MachineFailoverAcceptedReports::verified($machine, $ids, $requiredReporter, fn () => $merge($old, time()));
            if ($delta) $delta = MachineFailoverAcceptedReports::verified($machine, $ids, $requiredReporter, fn () => $delta);
            if (($delta[$requiredReporter]['at'] ?? 0) < ($old[$requiredReporter]['at'] ?? 0)) return $rows;
            return $delta && $ids === self::pair($redis, $id) ? array_replace($rows, $delta) : $rows;
        }
        if ($pair instanceof MachineFailoverPendingReportPair) {
            // Only a new authenticated packet for this installation may update its own evidence.
            $delta = $pair->reports($merge($pair->reports($rows), time()));
            if (!$delta || ($rows[$requiredReporter] ?? null) === $delta[$requiredReporter]) return $rows;
            $fresh = self::scope($redis, $machine);
            if (!$fresh instanceof MachineFailoverPendingReportPair || !$pair->sameTask($fresh) || $redis->get('state:conflict:' . $machine->id) !== '1'
                || !$pair->matches(self::pair($redis, (int) $machine->id) ?? [])) return $rows;
            return array_replace($rows, $fresh->reports($delta));
        }
        $accepted = $pair->reports($merge($pair->reports($rows), time()));
        if ($requiredReporter === null) return $accepted;
        // A bad or late packet cannot evict the last valid receipt or switch to the ordinary writer.
        if (!isset($accepted[$requiredReporter]) || ($rows[$requiredReporter] ?? null) === $accepted[$requiredReporter]) return $rows;
        $current = self::scope($redis, $machine);
        $delta = $current?->reports([$requiredReporter => $accepted[$requiredReporter]]) ?? [];
        if (!$delta || !$pair->matches(self::pair($redis, $id) ?? []) || $redis->get('state:conflict:' . $id) !== '1') return $rows;
        // A delayed two-Agent observation must not evict another member's cached report.
        return array_replace($rows, $delta);
    }

    private static function validPair(array $ids): bool
    {
        return array_is_list($ids) && count($ids) === 2 && $ids[0] !== $ids[1]
            && NodeReportSource::installation($ids[0]) !== null && NodeReportSource::installation($ids[1]) !== null;
    }

    private static function validGroup(array $ids): bool
    {
        return array_is_list($ids) && count($ids) >= 3 && count($ids) <= 8
            && !array_filter($ids,fn ($id) => !is_string($id) || NodeReportSource::installation($id) === null)
            && count(array_unique($ids)) === count($ids);
    }
}
