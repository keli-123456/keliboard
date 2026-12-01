<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance as Instance;

final class MachineFailoverPlannedReplacement
{
    public const MODE = 'operator_planned';

    public function inspect(array $snapshot, int $memberId): array
    {
        $member = collect($snapshot['members'])->firstWhere('id', $memberId);
        if (!$member) throw new CloudException('member_missing');
        if (MachineFailoverExistingSource::isDraftSlot($member['policy']['slot'])) throw new CloudException('existing_source_draft_only');
        if (empty($snapshot['dns_sets'])) throw new CloudException('planned_dns_required');
        $policy = Policy::query()->useWritePdo()->findOrFail($member['policy_id']);
        if ($policy->revision !== $member['policy_revision']) throw new CloudException('config_changed');
        app(MachineNativeDnsAdmission::class)->families($snapshot, $memberId);
        $active = Instance::query()->useWritePdo()->where('active_policy_id', $policy->id)->first();
        if (!$active || $active->policy_revision !== $policy->revision) throw new CloudException('source_ownership_unverified');
        $owner = app(MachineNativeDnsAdmission::class)->sourcePin($policy, $active);
        $probe = app(MachineFailoverObserver::class)->summary($policy, time())['probe'] ?? [];
        if (!in_array($probe['state'] ?? null, ['healthy', 'failed'], true)
            || ($probe['valid_until'] ?? 0) <= time() || ($probe['installation_id'] ?? null) !== $active->installation_id
            || !is_string($probe['context_key'] ?? null) || !in_array($active->ip, $probe['ipv4'] ?? [], true))
            throw new CloudException('planned_source_unverified');
        return [
            'pin' => ['member_id' => $memberId, 'policy_id' => $policy->id, 'policy_revision' => $policy->revision,
                'source_instance_id' => $active->id, 'source_installation_id' => $active->installation_id,
                'source_context_key' => $probe['context_key'], 'source_hash' => $this->hash($owner)],
            'valid_until' => $probe['valid_until'],
        ];
    }

    public function issue(array $snapshot, array $pin, string $grant): Plan
    {
        $member = $pin['member_id'];
        if (!MachineIntentJson::same($this->inspect($snapshot, $member)['pin'], $pin)
            || MachineFailoverOperatorPermit::current()?->allowsStart($grant, [], $member) !== true)
            throw new CloudException('operator_scope_changed');
        $episode = $this->hash([self::MODE, $grant, $member]);
        // Zero marks a manual intent with no fault observation. Automatic readers select blocked fault plans only.
        return Plan::query()->create(['policy_id' => $pin['policy_id'], 'policy_revision' => $pin['policy_revision'],
            'observation_id' => 0, 'decision_key' => $episode, 'status' => self::MODE, 'created_at' => time(), 'blockers' => [],
            'evidence' => ['mode' => self::MODE, 'grant_id' => $grant, 'episode_key' => $episode, 'pin' => $pin]]);
    }

    public function validate(Plan $plan, array $snapshot): array
    {
        $evidence = $plan->evidence;
        $pin = $evidence['pin'] ?? [];
        if ($plan->status !== self::MODE || $plan->observation_id !== 0 || ($evidence['mode'] ?? null) !== self::MODE
            || !is_string($evidence['grant_id'] ?? null) || !is_int($pin['member_id'] ?? null)
            || $plan->policy_id !== ($pin['policy_id'] ?? null) || $plan->policy_revision !== ($pin['policy_revision'] ?? null)
            || ($evidence['episode_key'] ?? null) !== $this->hash([self::MODE, $evidence['grant_id'], $pin['member_id']]))
            throw new CloudException('operator_scope_changed');
        if (!MachineIntentJson::same($this->inspect($snapshot, $pin['member_id'])['pin'], $pin))
            throw new CloudException('planned_source_changed');
        return $pin;
    }

    private function hash(array $value): string
    {
        return hash('sha256', MachineIntentJson::encode($value));
    }
}
