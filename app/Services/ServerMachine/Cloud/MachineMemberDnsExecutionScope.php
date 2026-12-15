<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverDnsSet;
use App\Models\MachineFailoverDnsSlot;
use App\Models\MachineFailoverMember;
use Illuminate\Support\Facades\Schema;

/** Separate an enrolled A writer's view from the saved multi-member DNS inventory. */
final class MachineMemberDnsExecutionScope
{
    public static function project(array $snapshot, MachineFailoverDnsSet $set): array
    {
        $wire = $snapshot['dns_sets'][0];
        if (!in_array($set->provider,['aliyun','cloudflare'],true) || !$wire['slots'] || count($snapshot['members']) !== 1
            || $snapshot['service']['max_parallel'] !== 1 || !Schema::hasColumn('v2_machine_failover_member','auto_joined_at')) return $snapshot;
        if (count($wire['slots']) === 1 && !MachineMemberIpv6Sync::hasTtlEdit($set)) return $snapshot;
        if (count($wire['slots']) > 1) {
            $binding = app(MachineFailoverManagedDns::class)->find($set->service_id);
            if (isset($binding?->payload['record_set_policy']) && $binding->payload['pin']['set_id'] === $set->id
                && $binding->payload['pin']['set_revision'] === $set->revision) return self::forEnrollment($snapshot);
        }
        $scope = MachineMemberAInspection::scope($set);
        if (empty($scope['explicit']) || !MachineMemberIpv6Sync::ownsSavedScope($set)) return $snapshot;
        $pin = $scope['pin'];
        $anchor = $snapshot['members'][0];
        $peers = MachineMemberAInspection::configuredPeers($scope['peers'],$wire['slots']);
        if (!is_string($pin['id']) || $pin['id'] === '' || $anchor['id'] !== $pin['member_id']
            || MachineMemberAInspection::savedSlots($set,$pin,$scope['peers'],$wire['slots']) !== $scope['explicit'])
            throw new CloudException('member_dns_scope_changed');
        $owners = [$anchor['id'] => $pin['id']];
        $members = MachineFailoverMember::query()->useWritePdo()->where('service_id',$set->service_id)
            ->where('enabled',true)->whereNotNull('auto_joined_at')->whereIn('id',array_keys($peers))->get()->keyBy('id');
        $policies = [];
        foreach ($peers as $member => $peer) {
            if (!$members->has($member) || !is_string($peer['id']) || $peer['id'] === ''
                || in_array($peer['id'],$owners,true)) throw new CloudException('member_dns_scope_changed');
            $owners[$member] = $peer['id'];
            $policies[$member] = $members[$member]->only(['policy_id','policy_revision','machine_id']);
        }
        // Keep the entire saved layout in the run fingerprint. Only the enrolled A is executable here.
        $snapshot['member_dns_scope'] = ['saved_set'=>$wire,'owners'=>$owners,'peer_policies'=>$policies];
        $wire['revision'] = $pin['set_revision'];
        $wire['ttl'] = $pin['ttl'];
        $wire['slots'] = array_values(array_filter($wire['slots'], fn ($s) => $s['id'] === $scope['explicit'][$anchor['id']]['A']));
        $snapshot['dns_sets'][0] = $wire;
        return $snapshot;
    }

    // A checked child slot is a declaration, not a provider receipt. Keep it in the
    // fingerprint while the primary writer sees only the one record being confirmed.
    public static function forEnrollment(array $snapshot): array
    {
        $wire = $snapshot['dns_sets'][0] ?? [];
        if (count($wire['slots'] ?? []) <= 1) return $snapshot;
        $anchor = $snapshot['members'][0]['id'] ?? null;
        $layout = self::declaredSlots($wire['slots'],$anchor);
        $peers = array_diff(array_keys($layout),[$anchor]);
        $policies = MachineFailoverMember::query()->useWritePdo()->where('service_id',$snapshot['service']['id'])
            ->where('enabled',true)->whereNotNull('auto_joined_at')->whereIn('id',$peers)->orderBy('id')
            ->get()->mapWithKeys(fn ($m) => [$m->id=>$m->only(['policy_id','policy_revision','machine_id'])])->all();
        if (count($policies) !== count($peers)) throw new CloudException('member_dns_scope_changed');
        $snapshot['member_dns_scope'] = ['saved_set'=>$wire,'owners'=>[],'peer_policies'=>$policies,'declared'=>$layout];
        $snapshot['dns_sets'][0]['slots'] = array_values(array_filter($wire['slots'],fn ($s) => $s['id'] === $layout[$anchor]['A']));
        return $snapshot;
    }

    public static function declaredSlots(array $slots, ?int $anchor): array
    {
        $layout = [];
        foreach ($slots as $slot) {
            $member = $slot['member_id'];
            $type = $slot['type'];
            if ($slot['line'] !== 'default' || !in_array($type,['A','AAAA'],true) || isset($layout[$member][$type]))
                throw new CloudException('member_dns_scope_changed');
            $layout[$member][$type] = $slot['id'];
        }
        if (!isset($layout[$anchor]['A']) || count($layout) > 10 || count(array_column($layout,'A')) !== count($layout))
            throw new CloudException('member_dns_scope_changed');
        return $layout;
    }

    public static function allowsChild(array $snapshot, MachineFailoverMember $member): bool
    {
        if (!Schema::hasTable('v2_machine_failover_dns_slot')) return true;
        $ids = MachineFailoverDnsSlot::query()->where('member_id',$member->id)->orderBy('id')->pluck('id')->all();
        $scope = $snapshot['member_dns_scope'] ?? [];
        if (!$ids) return !isset($scope['owners'][$member->id]);
        $set = $scope['saved_set'] ?? [];
        if ((!isset($scope['owners'][$member->id]) && !isset($scope['declared'][$member->id]['A'])) || $member->id === $snapshot['members'][0]['id']
            || $member->service_id !== $snapshot['service']['id']) return false;
        $pin = app(MachineFailoverManagedDns::class)->find($member->service_id)?->payload['pin'] ?? [];
        $allowed = MachineFailoverManagedDns::memberAllowance($member->service_id);
        if (!$pin || !is_array($allowed) || !MachineIntentJson::same(MachineFailoverMemberDns::scope($pin),$allowed)) return false;
        return $ids === array_column(array_filter($set['slots'], fn ($s) => $s['member_id'] === $member->id),'id');
    }
}
