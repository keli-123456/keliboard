<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverMember as ConfiguredMember;
use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineFailoverRuntime as Runtime;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Services\Node\NodeReportSource;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Evidence-only scope for the temporary overlap during a planned Agent-only replacement. */
final class MachineFailoverReportPair
{
    private function __construct(
        private string $source, private Task $candidate, private string $ipv4, private array $release,
        private int $service, private int $policy, private int $sourceId,
    ) {}

    public static function current(ServerMachine $machine): ?self
    {
        $pair = self::bound($machine);
        return $pair?->initialized() ? $pair : null;
    }

    private function initialized(): bool
    {
        return $this->candidate->bootstrap_state === 'succeeded'
            && $this->candidate->bootstrap_at >= $this->candidate->dispatched_at;
    }

    // A bound Agent can report before its bootstrap callback. Recognize its identity only.
    public static function shared(ServerMachine $machine, int $service, Collection $known): ?self
    {
        if (!Schema::hasTable((new Grant())->getTable())) return null;
        $pair = self::bound($machine);
        if (!$pair || $pair->service !== $service) return null;
        $source = $known->firstWhere('id', $pair->sourceId);
        if (!$source?->resource_id || $source->status !== 'active' || $source->active_policy_id !== $pair->policy
            || $source->policy_id !== $pair->policy || $source->installation_id !== $pair->source || $source->ip !== $pair->ipv4) return null;
        $ips = array_values(array_filter($pair->candidate->public_ips ?? [], static fn ($ip) =>
            is_string($ip) && !str_contains($ip, ':') && MachineEntryProbe::publicIp($ip) === $ip));
        if (count($ips) !== 1) return null;
        foreach ($known as $instance) {
            if ($instance->ip !== $ips[0] && $instance->installation_id !== $pair->reporter()) continue;
            // Acceptance may already have materialized this exact candidate.
            if (!in_array($instance->status, ['candidate', 'ready'], true) || $instance->active_policy_id !== null
                || $instance->task_id !== $pair->candidate->id || $instance->policy_id !== $pair->policy
                || $instance->ip !== $ips[0] || $instance->installation_id !== $pair->reporter()) return null;
        }
        return $pair;
    }

    public function reporter(): string
    {
        return $this->candidate->installation_id;
    }

    public function candidateReports(?string $publisher, callable $read): array
    {
        if (!$this->initialized() || $this->candidate->deadline_at <= time()
            || ($publisher === null ? !$this->allowsWorker() : $publisher !== $this->reporter())) return [];
        return $this->reports(array_intersect_key($read(), [$this->reporter() => true]));
    }

    private static function bound(ServerMachine $machine): ?self
    {
        if (!MachineFailoverOperatorPermit::enabled() || !$machine->is_active) return null;
        $now = time();
        $grant = Grant::query()->useWritePdo()->where('writer_slot', 1)->whereNull('revoked_at')->whereNull('released_at')
            ->where('issued_at', '<=', $now)->where('expires_at', '>', $now)->whereNotNull('execution_id')->first();
        if (!MachineFailoverOperatorPermit::issuedForOperator($grant)) return null;
        $run = Execution::query()->useWritePdo()->find($grant->execution_id);
        if (!$run || !MachineFailoverOperatorPermit::matches($run) || $run->status !== 'running' || $run->deadline_at <= $now
            || $run->admin_id !== $grant->admin_id || $run->service_id !== $grant->service_id
            || $run->service_revision !== $grant->service_revision || !hash_equals($grant->context_hash, $run->context_hash)
            || ($run->payload['handover_grant_id'] ?? null) !== $grant->id
            || ($run->payload['workflow'] ?? null) !== MachineFailoverWorkflow::READINESS
            || !MachineIntentJson::same($run->payload['release'] ?? [], $grant->release)) return null;
        $runtime = Runtime::query()->useWritePdo()->find($run->id);
        if (!$runtime || $runtime->stop_requested_at !== null || !in_array($runtime->state, ['queued','processing','idle'], true)) return null;
        $members = Member::query()->useWritePdo()->where('execution_id', $run->id)->limit(2)->get();
        $member = $members->first();
        if ($members->count() !== 1 || !$member?->attempt_id || ($member->payload['agent_only'] ?? false) !== true
            || ($member->payload['planned'] ?? false) !== true
            || in_array($member->phase, ['cancelled', 'retained', 'needs_review', 'completed'], true)) return null;
        if (!ConfiguredMember::query()->useWritePdo()->whereKey($member->member_id)->where([
            'service_id' => $run->service_id, 'machine_id' => $machine->id, 'enabled' => true,
            'policy_id' => $member->policy_id, 'policy_revision' => $member->policy_revision,
        ])->exists() || !MachineFailoverAgentOnly::unbound($machine->id)) return null;

        $plan = Plan::query()->useWritePdo()->find($member->plan_id);
        $pin = $plan?->evidence['pin'] ?? [];
        $source = NodeReportSource::installation($pin['source_installation_id'] ?? null);
        $sourceId = $pin['source_instance_id'] ?? null;
        $sourceEvidence = $member->payload['dns_source'] ?? [];
        if (!$source || $plan->status !== MachineFailoverPlannedReplacement::MODE || $plan->policy_id !== $member->policy_id
            || $plan->policy_revision !== $member->policy_revision || ($plan->evidence['grant_id'] ?? null) !== $grant->id
            || ($pin['member_id'] ?? null) !== $member->member_id
            || $sourceId === null || $sourceId !== ($member->payload['source_instance_id'] ?? null)
            || $sourceId !== ($sourceEvidence['instance']['id'] ?? null)
            || ($sourceEvidence['instance']['installation_id'] ?? null) !== $source
            || ($sourceEvidence['task']['machine_id'] ?? null) !== $machine->id) return null;
        $attempt = Attempt::query()->useWritePdo()->find($member->attempt_id);
        $task = $attempt?->task_id ? Task::query()->useWritePdo()->find($attempt->task_id) : null;
        if (!$task || $attempt->execution_member_id !== $member->id || $attempt->ordinal !== 1
            || $task->machine_id !== $machine->id || $task->admin_id !== $run->admin_id
            || in_array($task->status, ['cancelled', 'failed', 'needs_review'], true)
            || $task->installation_id === $source || !NodeReportSource::installation($task->installation_id)
            || !$task->external_id || !$task->provider_created_at || !$task->dispatched_at
            || !hash_equals((string) $task->machine_authority, hash('sha256', (string) $machine->token))
            || !is_string($grant->release['version'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $grant->release['binary_sha256'] ?? '')
            || !app(MachineFailoverNativeBridge::class)->bindingCurrent($attempt, $task)) return null;
        $ipv4 = MachineEntryProbe::publicIp($sourceEvidence['addresses']['A'] ?? null);
        if ($ipv4 === null || str_contains($ipv4, ':')) return null;
        return new self($source, $task, $ipv4, $grant->release, $run->service_id, $member->policy_id, $sourceId);
    }

    public function matches(array $installations): bool
    {
        return array_is_list($installations) && count($installations) === 2
            && in_array($this->source, $installations, true)
            && in_array($this->candidate->installation_id, $installations, true);
    }

    public function allowsWorker(): bool
    {
        $permit = MachineFailoverOperatorPermit::current();
        return $permit?->allows('queue') === true && $permit->allowsTask($this->candidate);
    }

    public function reports(array $rows): array
    {
        if (!$this->initialized()) return [];
        return array_filter($rows, function (array $row, string|int $id): bool {
            if (($row['installation_id'] ?? null) !== $id) return false;
            $explicit = array_column(array_filter($row['ips'] ?? [], fn ($ip) => ($ip['observed'] ?? null) === false), 'ip');
            if ($id === $this->source) return in_array($this->ipv4, $explicit, true);
            if ($id !== $this->candidate->installation_id || ($row['at'] ?? 0) <= $this->candidate->dispatched_at
                || ($row['runtime']['binary_sha256'] ?? null) !== ($this->release['binary_sha256'] ?? false)
                || ltrim((string) ($row['runtime']['version'] ?? ''), 'v') !== ltrim($this->release['version'], 'v')
                || ($row['runtime']['configured_nodes'] ?? null) !== []) return false;
            foreach ($this->candidate->public_ips ?? [] as $address) {
                if (is_string($address) && !str_contains($address, ':') && $address !== $this->ipv4
                    && in_array($address, $explicit, true)) return true;
            }
            return false;
        }, ARRAY_FILTER_USE_BOTH);
    }
}
