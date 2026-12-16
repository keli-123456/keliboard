<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsCredential;
use App\Models\MachineCloudAccount;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverManagedRecord as Binding;
use App\Models\MachineFailoverMember as ConfiguredMember;
use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use App\Services\ServerMachine\Dns\DnsException;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetPlanner;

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
        $now = now()->timestamp;
        if ($active->status === 'absent') {
            $closed = MachineFailoverDeletedPair::absentReceipt(Task::query()->findOrFail($active->task_id), $owner);
            if ($closed->service_id !== $snapshot['service']['id'] || ($closed->closure_receipt['member_id'] ?? null) !== $memberId
                || app(MachineFailoverManagedDns::class)->find($closed->service_id)?->id !== ($closed->stop_receipt['managed_record_id'] ?? null)
                || !MachineFailoverAgentOnly::eligible($policy, $snapshot, MachineFailoverWorkflow::configured()))
                throw new CloudException('planned_source_unverified');
            $context = $this->hash(['deleted_pair', $closed->id, $closed->closure_receipt]);
            $until = $now + 30;
        } else {
            // Two reporters can also be one member's source and candidate. Keep that worker's bound pair intact.
            $shared = ConfiguredMember::query()->useWritePdo()->where('machine_id', $policy->machine_id)
                ->where('service_id', $snapshot['service']['id'])->where('policy_id', '!=', $policy->id)->exists();
            $read = fn () => app(MachineFailoverObserver::class)->summary($policy, $now)['probe'] ?? [];
            $probe = $shared ? MachineFailoverAcceptedReports::forMonitoring($policy->id, $read) : $read();
            if (!in_array($probe['state'] ?? null, ['healthy', 'failed'], true)
                || ($probe['valid_until'] ?? 0) <= now()->timestamp || ($probe['installation_id'] ?? null) !== $active->installation_id
                || !is_string($probe['context_key'] ?? null) || !in_array($active->ip, $probe['ipv4'] ?? [], true))
                throw new CloudException('planned_source_unverified');
            $context = $probe['context_key'];
            $until = $probe['valid_until'];
        }
        return [
            'pin' => ['member_id' => $memberId, 'policy_id' => $policy->id, 'policy_revision' => $policy->revision,
                'source_instance_id' => $active->id, 'source_installation_id' => $active->installation_id,
                'source_context_key' => $context, 'source_hash' => $this->hash($owner)],
            'valid_until' => $until,
        ];
    }

    public function issue(array $snapshot, array $pin, string $grant): Plan
    {
        $member = $pin['member_id'];
        if (empty($pin['dns_baseline']) || !MachineIntentJson::same($this->inspect($snapshot, $member)['pin'], $this->sourceOnly($pin))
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
        if (!MachineIntentJson::same($this->inspect($snapshot, $pin['member_id'])['pin'], $this->sourceOnly($pin)))
            throw new CloudException('planned_source_changed');
        return $pin;
    }

    public function dnsBaseline(array $snapshot, int $member, ?Binding $managed = null): array
    {
        $sets = array_values(array_filter($snapshot['dns_sets'] ?? [], fn ($set) => in_array($member, array_column($set['slots'], 'member_id'), true)));
        if (!$sets) throw new CloudException('planned_dns_required');
        $sources = app(MachineNativeDnsAdmission::class)->pinSources($snapshot);
        $addresses = array_map(fn ($source) => $source['addresses'], $sources);
        $client = app(DnsProviderClient::class);
        $registry = app(MachineFailoverDnsRegistry::class);
        $deadline = microtime(true) + 10;
        $result = [];
        foreach ($sets as $set) {
            $current = $registry->snapshot($set['id'], $snapshot['service']['revision'], $set['revision'], native: $managed !== null);
            $credential = MachineDnsCredential::query()->useWritePdo()->find($set['credential_id']);
            if (!$credential || $credential->revision !== $set['credential_revision'] || $credential->provider !== $set['provider'])
                throw new CloudException('dns_credential_changed');
            try {
                $records = $client->inspectRecordSet($credential, $current['set'], $deadline);
            } catch (DnsException) {
                throw new CloudException('dns_inventory_unconfirmed');
            }
            if ($managed) $records = app(MachineFailoverManagedDns::class)->applyIdentity($managed, $current['set'], $records);
            $result[$set['id']] = $this->recordBaseline($current, $addresses, $records);
        }
        return $result;
    }

    public function assertBeforeCreate(Task $task): void
    {
        $id = $task->payload['coordinated_attempt'] ?? null;
        if ($id === null) return;
        $attempt = Attempt::query()->findOrFail($id);
        $member = Member::query()->findOrFail($attempt->execution_member_id);
        if (($member->payload['planned'] ?? false) !== true) return;
        $expected = $this->storedBaseline($member);
        if (!$expected) throw new CloudException('planned_dns_baseline_missing');
        $run = Execution::query()->findOrFail($member->execution_id);
        $source = Instance::query()->useWritePdo()->findOrFail($member->payload['source_instance_id']);
        if ($source->status === 'absent') {
            $pin = app(MachineNativeDnsAdmission::class)->sourceForMember($member);
            $account = MachineCloudAccount::query()->useWritePdo()->findOrFail($pin['task']['account_id']);
            app(MachineFailoverDeletedPair::class)->recheckSource($account, Task::query()->useWritePdo()->findOrFail($source->task_id), $pin);
        }
        $managed = app(MachineFailoverManagedDns::class)->forRun($run->id);
        if (!MachineIntentJson::same($expected, $this->dnsBaseline($run->payload['snapshot'], $member->member_id, $managed)))
            throw new CloudException('planned_dns_baseline_changed');
    }

    public function storedBaseline(Member $member): ?array
    {
        if (($member->payload['planned'] ?? false) !== true) return null;
        return Plan::query()->findOrFail($member->plan_id)->evidence['pin']['dns_baseline'] ?? null;
    }

    public function recordBaseline(array $set, array $addresses, array $records): string
    {
        $plan = app(MachineDnsRecordSetPlanner::class)->plan($set, $addresses, $records);
        if ($plan['actions'] !== []) throw new CloudException('native_dns_source_unverified');
        $protected = array_column($plan['protected'], null, 'id');
        ksort($protected, SORT_STRING);
        return $this->hash(array_values($protected));
    }

    private function sourceOnly(array $pin): array
    {
        unset($pin['dns_baseline']);
        return $pin;
    }

    private function hash(array $value): string
    {
        return hash('sha256', MachineIntentJson::encode($value));
    }
}
