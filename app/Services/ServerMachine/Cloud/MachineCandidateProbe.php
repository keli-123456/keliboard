<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;

final class MachineCandidateProbe
{
    // Keep the shared target revision stable. Only this installation receives the temporary profile.
    public static function configuration(array $config, ServerMachine $machine, ?string $installation): array
    {
        if (!$config['enabled'] || $installation === null) return $config;
        try {
            $task = Task::query()->where('installation_id', $installation)->where('machine_id', $machine->id)
                ->where('machine_authority', hash('sha256', (string) $machine->token))
                ->whereNotNull('dispatched_at')->where('deadline_at', '>', time())
                ->whereIn('status', ['dispatching', 'outcome_unknown', 'waiting_provider', 'waiting_initialization',
                    'waiting_agent', 'waiting_node_reports', 'waiting_ipv4_probe', 'awaiting_acceptance'])
                ->first(['payload']);
            if (($task?->payload['candidate_probe'] ?? false) === true) $config['candidate'] = true;
        } catch (\Throwable) {
            // Ordinary monitoring stays available; a default report cannot authorize candidate cleanup.
        }
        return $config;
    }

    public static function failureBoundary(array $previous, ?array $probe): array
    {
        $old = $previous['entry_probe'] ?? [];
        // Preserve interruptions between worker polls without treating replays as new evidence.
        if ($probe !== null && (isset($probe['candidate_session']) || isset($old['candidate_session']))
            && $probe['checked_at'] > ($old['checked_at'] ?? 0) && !self::continuesCandidateFailure($probe, $old)) {
            return ['candidate_failure_break_at' => max($probe['checked_at'], $previous['candidate_failure_break_at'] ?? 0)];
        }
        return array_intersect_key($previous, ['candidate_failure_break_at' => true]);
    }

    private static function continuesCandidateFailure(array $probe, array $previous): bool
    {
        $sources = $probe['source_failures'] ?? [];
        $ip = array_key_first($sources);
        if ($ip === null || count($sources) !== 1 || $sources[$ip] < 2 || ($probe['consecutive_failures'] ?? 0) < 2
            || $probe['state'] !== 'ready' || ($probe['failed_target_attempts'] ?? 0) !== 3
            || ($probe['candidate_elapsed_seconds'] ?? 0) < 60 || !isset($previous['candidate_session'])
            || ($probe['candidate_session'] ?? null) !== $previous['candidate_session'] || $probe['revision'] !== $previous['revision']
            || !isset($previous['source_failures'][$ip]) || count($probe['targets']) !== count($previous['targets'])) return false;
        $prior = array_column($previous['targets'], 'id', 'id');
        foreach ($probe['targets'] as $target) {
            if (!isset($prior[$target['id']]) || $target['status'] !== 'unreachable' || ($target['source_ip'] ?? null) !== $ip) return false;
        }
        return true;
    }

    public static function display(?Task $task): ?string
    {
        if ($task?->reason === 'candidate_ipv4_unreachable') return 'unreachable';
        if ($task?->status === 'waiting_agent') return 'waiting_agent';
        if ($task?->status !== 'waiting_ipv4_probe') return null;
        $state = $task->evidence['ipv4_probe'] ?? null;
        return in_array($state, ['waiting_agent', 'stabilizing', 'waiting_probe', 'probe_error', 'round_failed'], true)
            ? $state : null;
    }

    public static function state(Task $task, array $row, array $snapshot, int $now): ?string
    {
        if (empty($task->payload['candidate_probe'])) return null;
        $runtime = $row['runtime'] ?? [];
        if (!isset($runtime['observation_session'])) return 'waiting_agent';
        if (($runtime['observation_uptime'] ?? 60) < 60) return 'stabilizing';
        $probe = $row['entry_probe'] ?? [];
        if (!$probe || ($probe['state'] ?? null) === 'pending') return 'waiting_probe';
        $at = $snapshot['checked_at'] ?? 0;
        if (($probe['candidate_session'] ?? null) !== $runtime['observation_session']
            || ($probe['candidate_elapsed_seconds'] ?? 0) < 60 || $at > $now
            || $at <= $task->dispatched_at || ($snapshot['valid_until'] ?? 0) < $now
            || ($snapshot['address_installation_id'] ?? null) !== $task->installation_id) return 'probe_error';
        $ips = array_values(array_filter($task->public_ips ?? [], fn ($ip) => !str_contains($ip, ':')));
        if (count($ips) !== 1) return 'probe_error';
        if (($snapshot['addresses'][$ips[0]]['status'] ?? null) === 'reachable') return 'reachable';
        if (($probe['failed_target_attempts'] ?? null) !== 3 || ($probe['source_failures'][$ips[0]] ?? 0) < 1
            || ($probe['consecutive_failures'] ?? 0) < 1
            || count($probe['targets']) !== ($snapshot['configured_targets'] ?? 0)) return 'probe_error';
        foreach ($probe['targets'] as $target) {
            if (($target['source_ip'] ?? null) !== $ips[0] || $target['status'] !== 'unreachable') return 'probe_error';
        }
        return 'round_failed';
    }
}
