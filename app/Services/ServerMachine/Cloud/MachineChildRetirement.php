<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Models\MachineFailoverAttempt;
use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use Illuminate\Support\Facades\DB;

/** A child has no native DNS run. Bind its handover to the encrypted replacement task instead. */
final class MachineChildRetirement
{
    private const KEY = 'child_retirement';

    // Called under the promotion lock, before the active source changes. Never infer a
    // cleanup entitlement from historical retained rows or a newly added DNS record.
    public static function stage(Member $member, Policy $policy, Instance $old, Task $task): void
    {
        if (!isset(config('machine_failover.member_a_sets')[$member->service_id])) return;
        $peer = self::peer($member);
        if (!$peer || !$peer->verified_at || !$peer->record_id || $peer->task_id !== $old->task_id
            || $peer->published_ip !== $old->ip || $peer->desired_ip !== $old->ip) return;
        $resource = Resource::query()->lockForUpdate()->findOrFail($old->resource_id);
        if (!$resource->dns_hold || $resource->cleanup_state || $resource->cleanup_archived_at
            || $resource->cleanup_meta || $resource->external_id === $task->external_id) return;
        $scope = self::scope($member, $peer);
        if (!$scope) return;
        $from = app(MachineNativeDnsAdmission::class)->sourcePin($policy, $old);
        $task->payload = array_replace($task->payload, [self::KEY => [
            'task' => $task->id, 'source' => $from, 'scope' => $scope,
            'pin' => MachineCloudRetirement::pin($resource, Account::findOrFail($resource->account_id)),
        ]]);
    }

    private static function peer(Member $member): ?object
    {
        return DB::table(MachineFailoverMemberDns::TABLE)->useWritePdo()
            ->where('service_id', $member->service_id)->where('member_id', $member->id)->first();
    }

    private static function scope(Member $member, object $peer): ?array
    {
        $binding = app(MachineFailoverManagedDns::class)->find($member->service_id);
        $pin = $binding?->payload['pin'] ?? [];
        if (!$binding || !$pin || $pin['member_id'] === $member->id
            || $peer->scope_hash !== MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($pin))) return null;
        $set = DnsSet::query()->useWritePdo()->find($pin['set_id']);
        if (!$set || $set->service_id !== $member->service_id || $set->hostname !== $pin['hostname']
            || $set->credential_id !== $pin['credential_id'] || $set->credential_revision !== $pin['credential_revision']
            || !MachineFailoverMemberDns::matchesProvider($pin, $set->provider, $set->zone)
            || (int)($peer->publication_ttl ?? $pin['ttl']) !== $set->ttl) return null;
        $v6 = DB::table(MachineMemberIpv6Sync::SETTINGS)->useWritePdo()->where('set_id', $set->id)->first();
        if ($v6 && $v6->scope_hash !== MachineMemberIpv6Sync::scope($set)) return null;
        return ['service' => $member->service_id, 'member' => $member->id, 'binding' => $binding->id,
            'set' => $set->id, 'scope' => MachineMemberIpv6Sync::scope($set), 'record' => $peer->record_id,
            'ttl' => $set->ttl, 'ipv6' => (bool)($v6->enabled ?? false), 'generation' => $v6->generation ?? null];
    }

    // A is read back first. If IPv6 is enabled, only its subsequent reconciliation
    // (including verified withdrawal) can start the grace period. Never reset the clock.
    public static function published(Task $task, Member $member, int $set, bool $ipv6): void
    {
        $proof = $task->payload[self::KEY] ?? null;
        if (!$proof || isset($proof['completed_at']) || $proof['scope']['set'] !== $set
            || $proof['scope']['ipv6'] !== $ipv6) return;
        DB::transaction(function () use ($task, $member, $proof) {
            $current = Task::query()->lockForUpdate()->findOrFail($task->id);
            if (($current->payload[self::KEY] ?? null) !== $proof) return;
            $new = Instance::query()->where('active_policy_id', $member->policy_id)->where('status', 'active')->sole();
            $records = self::records($current, $new, $member, $proof);
            if (!$records) return;
            $current->payload = array_replace($current->payload, [self::KEY => $proof + [
                'completed_at' => now()->timestamp, 'published' => $records,
            ]]);
            $current->saveOrFail();
        });
    }

    private static function records(Task $task, Instance $new, Member $member, array $proof): ?array
    {
        $pin = $task->payload['pending_source'] ?? [];
        $source = $proof['source']['instance'];
        if (!MachineFailoverChildReplacement::is($pin) || $task->id !== $proof['task'] || $task->id !== $new->task_id
            || $task->status !== 'accepted' || $task->bootstrap_state !== 'succeeded'
            || $pin['service'] !== $member->service_id || $pin['member'] !== $member->id || !$member->enabled
            || $member->auto_joined_at !== $pin['joined'] || $member->auto_task_id
            || $pin['source'] !== $source['id'] || $pin['policy'] !== $member->policy_id || $pin['revision'] !== $member->policy_revision
            || $source['policy_id'] !== $member->policy_id || $source['policy_revision'] !== $member->policy_revision
            || $new->policy_revision !== $member->policy_revision || $new->active_policy_id !== $member->policy_id
            || ($task->evidence['replaced_source_id'] ?? null) !== $pin['source']
            || ($task->evidence['first_resource_id'] ?? null) !== $new->resource_id
            || !MachineFailoverMemberDns::accepted($task->evidence ?? [], (int)$task->dispatched_at, (int)$task->finished_at)) return null;
        $policy = Policy::findOrFail($member->policy_id);
        $peer = self::peer($member);
        if (!$peer || $policy->revision !== $member->policy_revision || $member->machine_id !== $policy->machine_id
            || $peer->task_id !== $task->id || $peer->verified_at < $task->finished_at || $peer->desired_ip !== $new->ip
            || $peer->published_ip !== $new->ip || self::scope($member, $peer) !== $proof['scope']) return null;
        $to = app(MachineNativeDnsAdmission::class)->sourcePin($policy, $new);
        $scope = $proof['scope'];
        $v6 = DB::table(MachineMemberIpv6Sync::RECORDS)->useWritePdo()->where('set_id', $scope['set'])
            ->where('member_id', $member->id)->first();
        $ip = $scope['ipv6'] ? ($to['addresses']['AAAA'] ?? null) : null;
        if ($ip === null ? $v6 !== null : (!$v6 || !$v6->record_id || $v6->state !== 'verified'
            || $v6->address !== $ip || (int)($v6->publication_ttl ?? $scope['ttl']) !== $scope['ttl'])) return null;
        return ['target' => $to, 'aaaa' => $v6?->record_id];
    }

    public static function currentPublication(Task $task, Instance $new): ?array
    {
        $proof = $task->payload[self::KEY] ?? null;
        if (!isset($proof['completed_at'], $proof['published']) || $proof['completed_at'] < $task->finished_at) return null;
        $member = Member::find($proof['scope']['member']);
        if (!$member || self::records($task, $new, $member, $proof) !== $proof['published']) return null;
        return self::completedLink($task, $proof['published']['target'], $proof['scope']);
    }

    public static function completedLink(Task $task, array $target, array $scope): ?array
    {
        $proof = $task->payload[self::KEY] ?? null;
        $pin = $task->payload['pending_source'] ?? [];
        if (!isset($proof['completed_at'], $proof['source']['instance']['id']) || $proof['completed_at'] < $task->finished_at
            || $task->status !== 'accepted' || $task->bootstrap_state !== 'succeeded' || $proof['task'] !== $task->id
            || !MachineFailoverChildReplacement::is($pin) || $pin['member'] !== $scope['member'] || $pin['service'] !== $scope['service']
            || $pin['source'] !== $proof['source']['instance']['id'] || ($task->evidence['replaced_source_id'] ?? null) !== $pin['source']
            || $proof['scope'] !== $scope || !MachineIntentJson::same($proof['published']['target'] ?? [], $target)) return null;
        if (MachineManualChildReplacement::is($task->payload['pending_source'])) {
            $attempt = MachineFailoverAttempt::query()->where('task_id', $task->id)->where('status', 'completed')->first();
            if (($attempt?->payload['verified_child_task'] ?? null) !== $task->id) return null;
        }
        return $proof;
    }

    public static function verifyDns(array $proof, DnsSet $set, array $rows): void
    {
        $scope = $proof['scope'];
        $member = Member::findOrFail($scope['member']);
        $peer = self::peer($member);
        $binding = app(MachineFailoverManagedDns::class)->find($member->service_id);
        if (!$peer || self::scope($member, $peer) !== $scope || MachineMemberIpv6Sync::scope($set) !== $scope['scope']
            || $peer->published_ip !== $proof['published']['target']['addresses']['A'])
            throw new CloudException('dns_ownership_changed');
        MachineFailoverMemberDns::removePeer($rows, $peer, $binding->payload['pin']);
        $id = $proof['published']['aaaa'];
        if ($id !== null) {
            $v6 = DB::table(MachineMemberIpv6Sync::RECORDS)->useWritePdo()->where('set_id', $set->id)
                ->where('member_id', $member->id)->first();
            if (!$v6 || $v6->record_id !== $id || $v6->address !== $proof['published']['target']['addresses']['AAAA']
                || !app(MachineMemberIpv6Sync::class)->exact($set, $v6, $rows)) throw new CloudException('dns_ownership_changed');
        }
    }
}
