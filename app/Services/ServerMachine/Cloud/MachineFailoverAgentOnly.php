<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverAttempt;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverExecutionMember;
use App\Models\MachineFailoverPolicy;
use App\Models\MachineProvisionTask;
use App\Services\Node\NodeMachineBinding;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverAgentOnly
{
    public static function unbound(int $machine): bool
    {
        // Disabled bindings are still bindings, not an opt-out of node verification.
        return Schema::hasColumn('v2_server', 'machine_id') && !NodeMachineBinding::query($machine)->exists();
    }

    public static function eligible(MachineFailoverPolicy $policy, ?array $scope, string $workflow): bool
    {
        if ($workflow !== MachineFailoverWorkflow::READINESS || empty($scope['dns_sets'])) return false;
        $members = array_values(array_filter($scope['members'], fn ($m) => $m['policy_id'] === $policy->id
            && $m['policy_revision'] === $policy->revision && $m['machine_id'] === $policy->machine_id));
        if (count($members) !== 1) return false;
        foreach ($scope['dns_sets'] as $set) {
            if (in_array($members[0]['id'], array_column($set['slots'], 'member_id'), true)) return self::unbound($policy->machine_id);
        }
        return false;
    }

    public static function forTask(MachineProvisionTask $task): bool
    {
        if (isset($task->payload['pending_source'])) return self::unbound($task->machine_id);
        if (isset($task->payload['initial_source'])) {
            if (!self::unbound($task->machine_id)) throw new CloudException('initial_source_scope_changed');
            return true;
        }
        $member = self::memberForTask($task);
        if (($member->payload['agent_only'] ?? false) !== true) return false;
        $run = MachineFailoverExecution::query()->findOrFail($member->execution_id);
        $policy = MachineFailoverPolicy::query()->findOrFail($member->policy_id);
        if ($task->machine_id !== $policy->machine_id || !self::eligible($policy, $run->payload['snapshot'], MachineFailoverWorkflow::forTask($task)))
            throw new CloudException('agent_only_scope_changed');
        return true;
    }

    public static function plannedForTask(MachineProvisionTask $task): bool
    {
        return (self::memberForTask($task)->payload['planned'] ?? false) === true;
    }

    // Node heartbeats supplement the installation's three reports; they never replace them.
    public static function reportsReady(MachineProvisionTask $task, array $row, int $now, array $ips, bool $agentOnly): bool
    {
        $required = $agentOnly || isset($task->payload['pending_source'])
            || (isset($task->payload['coordinated_attempt']) && (
                MachineFailoverWorkflow::forTask($task) === MachineFailoverWorkflow::READINESS || self::plannedForTask($task)));
        return !$required || self::consecutive($row, $task->dispatched_at, $now, $ips, $agentOnly);
    }

    private static function memberForTask(MachineProvisionTask $task): ?MachineFailoverExecutionMember
    {
        $id = $task->payload['coordinated_attempt'] ?? null;
        $attempt = is_string($id) ? MachineFailoverAttempt::query()->find($id) : null;
        return $attempt?->task_id === $task->id ? MachineFailoverExecutionMember::query()->find($attempt->execution_member_id) : null;
    }

    public static function consecutive(array $row, int $after, int $now, array $ips, bool $agentOnly = true): bool
    {
        $streak = $row['report_streak'] ?? [];
        $ats = $streak['at'] ?? [];
        $nodes = $row['runtime']['configured_nodes'] ?? null;
        if (!is_array($ats) || !array_is_list($ats) || count($ats) !== 3
            || !is_int($ats[0]) || !is_int($ats[1]) || !is_int($ats[2])) return false;
        foreach (['session'=>'observation_session','binary'=>'binary_sha256','version'=>'version'] as $field=>$runtime) {
            if (isset($streak[$field]) && $streak[$field] !== ($row['runtime'][$runtime] ?? null)) return false;
        }
        return $ats[0] > $after && $ats[0] >= $now - 180
            && $ats[0] < $ats[1] && $ats[1] < $ats[2] && $ats[2] >= $now - 90
            && $ats[2] <= ($row['at'] ?? 0) && ($row['at'] ?? PHP_INT_MAX) <= $now + 3
            && ($streak['uptime'] ?? null) === ($row['runtime']['observation_uptime'] ?? -1)
            && in_array($streak['ipv4'] ?? null, $ips, true)
            && is_array($nodes) && ($agentOnly ? $nodes === [] : ($streak['nodes'] ?? null) === hash('sha256', json_encode($nodes)));
    }
}
