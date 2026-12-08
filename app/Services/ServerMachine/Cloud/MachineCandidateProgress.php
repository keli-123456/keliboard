<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Step;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Display only. A live Agent sample is not a worker acceptance or a cleanup receipt.
final class MachineCandidateProgress
{
    public function read(array $ids, bool $detail = false): array
    {
        if (!$ids || !Schema::hasTable('v2_machine_failover_attempt')) return [];
        $runs = Execution::whereIn('id', $ids)->get()->keyBy('id');
        $steps = Step::whereIn('execution_id', $ids)->whereNotNull('attempt_id')->get();
        $attempts = Attempt::whereIn('id', $steps->pluck('attempt_id'))->get()->keyBy('id');
        if ($attempts->isEmpty()) return [];
        $tasks = Task::whereIn('id', $attempts->pluck('task_id'))->get()->keyBy('id');
        $history = app(MachineFailoverHistory::class);
        $released = $history->cleanedAttempts($attempts->where('status', 'cleaned')->keys()->all());
        $auto = $released && Schema::hasTable(MachineFailoverServiceAuto::TABLE)
            ? DB::table(MachineFailoverServiceAuto::TABLE)->whereIn('service_id', $runs->pluck('service_id'))->get()->keyBy('service_id') : collect();
        $machines = ServerMachine::whereIn('id', $tasks->whereIn('status', ['waiting_agent', 'waiting_node_reports', 'waiting_ipv4_probe'])
            ->pluck('machine_id'))->get()->keyBy('id');
        $inventory = app(MachineAddressInventory::class);
        $rows = $inventory->snapshots($machines);
        $now = time();
        $result = [];
        foreach ($steps as $step) {
            $run = $runs->get($step->execution_id);
            $attempt = $attempts->get($step->attempt_id);
            if (!$run || !$attempt || $attempt->execution_member_id !== $step->id
                || MachineFailoverWorkflow::forRun($run) !== MachineFailoverWorkflow::READINESS) continue;
            $task = $tasks->get($attempt->task_id);
            if (!$task || !($task->payload['candidate_probe'] ?? false)) continue;
            $journal = $attempt->payload['candidate_retry'] ?? $task->payload['auto_candidate_cleanup'] ?? [];
            $closed = $released[$attempt->id] ?? null;
            $timeline = $history->timeline($step, $attempt, $closed, null, $task);
            $data = ['member_id' => $step->member_id, 'task_state' => $task->status,
                'reports' => null, 'probe' => MachineCandidateProbe::display($task), 'stable_at' => null,
                'reachable' => null, 'targets' => null, 'failed_rounds' => $journal['failures'] ?? 0,
                'threshold' => $journal['threshold'] ?? null,
                'absences' => isset($journal['delete_dispatched_at']) ? min(2, count(array_unique($journal['absent_at'] ?? []))) : null,
                'cleaned_at' => $closed, 'retry_at' => null];
            if ($detail) $data += ['parent' => $timeline['parent'], 'next' => null, 'attempt' => $attempt->id];
            if ($closed && $timeline['cooldown_until']) {
                $this->retry($data, $run, $step, $timeline['cooldown_until'], $auto->get($run->service_id), $detail);
            }
            $machine = $machines->get($task->machine_id);
            $row = $rows[$task->machine_id][$task->installation_id] ?? [];
            if ($run->status === 'running' && !$closed && $data['absences'] === null && $machine?->is_active && $row
                && in_array($task->status, ['waiting_agent', 'waiting_node_reports', 'waiting_ipv4_probe'], true)
                && hash_equals((string) $task->machine_authority, hash('sha256', (string) $machine->token))) {
                $this->sample($data, $task, $row, $inventory, $now);
            }
            $result[$run->id][$step->id] = $data;
        }
        return $result;
    }

    private function sample(array &$data, Task $task, array $row, MachineAddressInventory $inventory, int $now): void
    {
        $runtime = $row['runtime'] ?? [];
        $pin = $task->payload['agent_release'] ?? [];
        $streak = $row['report_streak'] ?? [];
        $at = $row['at'] ?? 0;
        if (!$task->dispatched_at || $at <= $task->dispatched_at || $at > $now || $at < $now - 90
            || ($row['installation_id'] ?? null) !== $task->installation_id
            || !isset($runtime['observation_session'], $runtime['observation_uptime'], $pin['binary_sha256'], $pin['version'])
            || ($runtime['binary_sha256'] ?? null) !== $pin['binary_sha256'] || ($runtime['version'] ?? null) !== $pin['version']
            || ($streak['session'] ?? null) !== $runtime['observation_session'] || ($streak['uptime'] ?? null) !== $runtime['observation_uptime']
            || !in_array($streak['ipv4'] ?? null, $task->public_ips ?? [], true)) return;
        $times = array_values(array_filter($streak['at'] ?? [], fn ($t) => $t > $task->dispatched_at && $t >= $now - 180 && $t <= $at));
        if (!$times || end($times) !== $at || ($streak['binary'] ?? null) !== $pin['binary_sha256']
            || ($streak['version'] ?? null) !== $pin['version']) return;
        $data['reports'] = min(3, count(array_unique($times)));
        $data['stable_at'] = $at - $runtime['observation_uptime'] + 60;
        $snapshot = $inventory->probes([$task->installation_id => $row], $now)[$task->installation_id] ?? [];
        $state = MachineCandidateProbe::state($task, $row, $snapshot, $now);
        $data['probe'] = $state;
        if (in_array($state, ['round_failed', 'reachable'], true)) {
            $ip = $snapshot['addresses'][$streak['ipv4']] ?? [];
            $data['targets'] = $ip['configured_targets'] ?? null;
            $data['reachable'] = $ip['reachable_targets'] ?? null;
        }
    }

    private function retry(array &$data, Execution $run, Step $step, int $until, ?object $auto, bool $detail): void
    {
        $intent = $step->payload['planned_retry'];
        if ($run->status !== 'cancelled' || !$auto?->enabled || (int) $auto->generation !== $intent['generation']
            || (int) $auto->service_revision !== $run->service_revision || $auto->context_hash !== $run->context_hash
            || $auto->binding_id !== $intent['scope']['managed_record'] || (int) $auto->admin_id !== $run->admin_id) return;
        if (!$detail) {
            $data['retry_at'] = $until;
            $data['execution'] = $run->id;
            return;
        }
        // Only a direct successor of this exact member can take over the live drawer.
        $next = Step::where('member_id', $step->member_id)->where('id', '>', $step->id)->orderBy('id')->first();
        if (!$next) {
            $data['retry_at'] = $until;
        } elseif (($next->payload['planned_retry']['parent'] ?? null) === $run->id
            && ($next->payload['planned_retry']['generation'] ?? null) === $intent['generation']
            && Execution::whereKey($next->execution_id)->where('service_id', $run->service_id)
                ->where('service_revision', $run->service_revision)->where('admin_id', $run->admin_id)->exists()) {
            $data['next'] = $next->execution_id;
        }
    }
}
