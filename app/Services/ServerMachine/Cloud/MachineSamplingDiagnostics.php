<?php

namespace App\Services\ServerMachine\Cloud;

/** Presentation evidence only. Never replay these samples into the observer. */
final class MachineSamplingDiagnostics
{
    public const WINDOW = 120;
    private const LIMIT = 32;

    public static function append(array $row, array $probe, int $now): array
    {
        $at = $probe['checked_at'] ?? null;
        if (($probe['state'] ?? null) !== 'ready' || !is_int($at) || $at <= 0
            || $at > $now || $at < $now - self::WINDOW) return [];
        $scope = self::scope($row, $probe);
        if ($scope === null) return [];
        $trace = $row['sampling_trace'] ?? [];
        $times = ($trace['scope'] ?? null) === $scope ? self::recent($trace, $now) : [];
        $times[$at] ??= $now;
        ksort($times, SORT_NUMERIC);
        return ['scope' => $scope, 'times' => array_slice($times, -self::LIMIT, null, true)];
    }

    public static function scope(array $row, array $probe): ?string
    {
        $sources = [];
        foreach ($probe['targets'] ?? [] as $target) {
            if (empty($target['id']) || empty($target['source_ip'])
                || !in_array($target['status'] ?? null, ['reachable', 'unreachable'], true)) return null;
            $sources[] = $target['id'].'/'.$target['source_ip'];
        }
        if (!$sources || empty($row['installation_id']) || empty($probe['revision'])) return null;
        sort($sources, SORT_STRING);
        return hash('sha256', implode('|', [$row['installation_id'], $row['runtime']['observation_session'] ?? '',
            $probe['revision'], ...$sources]));
    }

    public static function recent(mixed $trace, int $now): array
    {
        if (!is_array($trace) || !is_array($trace['times'] ?? null)) return [];
        return array_filter($trace['times'], static fn ($received, $at) =>
            is_int($at) && is_int($received) && $now-self::WINDOW <= $at && $at <= $received && $received <= $now,
            ARRAY_FILTER_USE_BOTH);
    }

    public static function present(array $summary, string $installation, array $rows, ?int $serviceInterval, int $now): array
    {
        $probe = $summary['probe'] ?? [];
        $trace = $summary['diagnostic_trace'] ?? [];
        $own = ($probe['installation_id'] ?? null) === $installation;
        $offline = $own && ($probe['reason'] ?? null) === MachineFailoverOffline::FAILED;
        $valid = !$offline && $own && in_array($probe['state'] ?? null, ['healthy', 'failed'], true) && ($probe['valid_until'] ?? 0) >= $now;
        $saved = []; $last = $latestProbe = $historical = null;
        foreach ($rows as $row) {
            $last ??= $row; // Newest first; an unattributed diagnostic belongs to the member, not the Agent.
            if (($row->reason ?? null) === MachineFailoverOffline::FAILED || $row->installation_id !== $installation || !$row->checked_at || $row->checked_at > $now
                || !in_array($row->state, ['healthy','failed'], true)) continue;
            $historical ??= $row->checked_at;
            if (!$own || $row->context_key !== $probe['context_key']) continue;
            $latestProbe ??= $row->checked_at;
            $saved[$row->checked_at] = $row->observed_at;
        }
        $state = 'unknown'; $samples = [];
        $times = $own && $valid ? ($trace['times'] ?? []) : [];
        $at = $valid ? $probe['checked_at'] : null;
        $interval = $serviceInterval && $own ? ($trace['probe_interval'] ?? null) : null;
        $next = $valid && $interval && $latestProbe !== null ? $latestProbe + $interval : null;
        $firstPending = null;
        foreach ($times as $checked => $received) {
            if ($checked > $at) continue;
            $samples[] = ['probe_at' => $checked, 'received_at' => $received, 'stored_at' => $saved[$checked] ?? null];
            if ($next !== null && $checked >= $next) $firstPending ??= $received;
        }
        $reportAt = $trace['reported_at'] ?? null;
        if ($offline && !empty($summary['evidence_current'])) $state = 'report_missing';
        if ($interval && $valid && isset($times[$at]) && $reportAt && ($summary['collecting'] ?? false)) {
            $current = ($summary['evidence_current'] ?? false) && isset($saved[$at]);
            if ($current && $probe['state'] === 'failed' && $summary['threshold_reached']) $state = 'unreachable';
            elseif ($current && $probe['state'] === 'healthy') $state = $now >= $next ? 'waiting_sample' : 'current';
            elseif (!$current && $latestProbe !== null && $firstPending !== null
                && ($last->state !== 'unknown' || $last->observed_at < $firstPending)) {
                $due = max($firstPending, $next);
                $state = $now > $due + 1 ? 'delayed' : 'pending';
            }
        }
        return ['state' => $state, 'reported_at' => $reportAt, 'probe_at' => $at ?? $historical,
            'probe_interval_seconds' => $interval, 'next_sample_at' => $next,
            'stored_at' => $last?->observed_at, 'valid_until' => $valid || $state === 'report_missing' ? $probe['valid_until'] : null, 'samples' => $samples];
    }
}
