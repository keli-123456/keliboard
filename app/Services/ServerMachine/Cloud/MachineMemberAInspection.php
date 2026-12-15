<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverDnsSet;
use App\Models\MachineFailoverDnsSlot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read model for independently published A records. Never creates editable DNS slots. */
final class MachineMemberAInspection
{
    public static function memberIds(MachineFailoverDnsSet $set): array
    {
        // A stale publication must block inspection, not prevent opening/editing the saved configuration.
        try { return array_keys(self::scope($set)['peers'] ?? []); }
        catch (CloudException) { return []; }
    }

    public static function scope(MachineFailoverDnsSet $set): ?array
    {
        if (!Schema::hasTable(MachineFailoverMemberDns::TABLE)) return null;
        $binding = app(MachineFailoverManagedDns::class)->find($set->service_id);
        $pin = $binding?->payload['pin'] ?? [];
        if (($pin['set_id'] ?? null) !== $set->id) return null;
        if (!MachineFailoverMemberDns::matchesProvider($pin,$set->provider,$set->zone)) throw new CloudException('member_dns_scope_changed');
        $rows = DB::table(MachineFailoverMemberDns::TABLE)->where('service_id', $set->service_id)->orderBy('member_id')->limit(11)->get();
        $enrolled = isset($binding->payload['record_set_policy']);
        if (!$enrolled && $rows->isEmpty() && !MachineMemberIpv6Sync::independentOfA($pin) && !MachineMemberIpv6Sync::ownsSavedScope($set)) return null;
        if ($rows->count() > 9 || $pin['credential_id'] !== $set->credential_id
            || $pin['credential_revision'] !== $set->credential_revision || $pin['hostname'] !== $set->hostname)
            throw new CloudException('member_dns_scope_changed');
        $hash = MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($pin));
        $peers = [];
        foreach ($rows as $row) {
            if ($row->scope_hash !== $hash || (int)$row->member_id === $pin['member_id']) throw new CloudException('member_dns_scope_changed');
            $peers[(int)$row->member_id] = ['id' => $row->record_id, 'task' => $row->task_id, 'ip' => $row->published_ip,
                'verified' => $row->verified_at > 0 && $row->published_ip !== null && $row->published_ip === $row->desired_ip]
                + (!empty($row->inherited) ? ['inherited'=>true] : [])
                + (isset($row->publication_ttl) ? ['ttl'=>(int)$row->publication_ttl] : []);
        }
        $explicit = [];
        if ($pin['set_revision'] !== $set->revision || $pin['ttl'] !== $set->ttl) {
            // Validate against the enrollment layout; the mutable publication TTL is not a new identity.
            if ($set->revision <= $pin['set_revision']) throw new CloudException('member_dns_scope_changed');
            $fields = ['id','member_id','type','line','marker'];
            $slots = MachineFailoverDnsSlot::where('set_id',$set->id)->orderBy('id')->limit(21)->get($fields)
                ->map(fn ($slot) => $slot->only($fields))->all();
            $explicit = self::savedSlots($set,$pin,$peers,$slots);
            if (!$explicit) throw new CloudException('member_dns_scope_changed');
        } elseif ($enrolled) {
            $slots = MachineFailoverDnsSlot::where('set_id',$set->id)->orderBy('id')->limit(21)->get(['id','member_id','type','line'])->toArray();
            if (count($slots) > 1) $explicit = MachineMemberDnsExecutionScope::declaredSlots($slots,$pin['member_id']);
        }
        return ['pin' => $pin, 'peers' => $peers,'anchor_ttl'=>$binding->payload['publication_ttl'] ?? $pin['ttl']] + ($explicit ? ['explicit'=>$explicit] : []);
    }

    public static function savedSlots(MachineFailoverDnsSet $set,array $pin,array $peers,array $slots): array
    {
        $ids = array_keys(self::configuredPeers($peers,$slots));
        $paired = self::pairedSlots($pin,$ids,$slots);
        if ($paired || !MachineMemberIpv6Sync::hasTtlEdit($set) || count($slots) !== count($ids)+1) return $paired;
        $layout = [];
        foreach ($slots as $slot) {
            $id = $slot['member_id'];
            if ($slot['type'] !== 'A' || $slot['line'] !== 'default' || isset($layout[$id])
                || ($id === $pin['member_id'] ? $slot['marker'] !== $pin['slot_marker'] : !in_array($id,$ids,true))) return [];
            $layout[$id] = ['A'=>$slot['id']];
        }
        return $layout;
    }

    // Implicit publications extend inventory, not the administrator's saved execution layout.
    public static function configuredPeers(array $peers, array $slots): array
    {
        $configured = array_flip(array_column($slots,'member_id'));
        return array_filter($peers, fn ($peer,$id) => empty($peer['inherited']) || isset($configured[$id]), ARRAY_FILTER_USE_BOTH);
    }

    public static function pairedSlots(array $pin, array $peers, array $slots): array
    {
        $owners = [$pin['member_id'], ...$peers]; $pairs = [];
        if (count($slots) !== 2 * count($owners) || count($owners) > 10) return [];
        foreach ($slots as $slot) {
            $id = $slot['member_id']; $family = $slot['type'];
            if (!in_array($id,$owners,true) || !in_array($family,['A','AAAA'],true) || $slot['line'] !== 'default'
                || isset($pairs[$id][$family]) || ($id === $pin['member_id'] && $family === 'A' && ($slot['marker'] ?? null) !== $pin['slot_marker'])) return [];
            $pairs[$id][$family] = $slot['id'];
        }
        return $pairs;
    }

    public static function compare(array $scope, array $slot, array $members, array $addresses, array $tasks, array $records): array
    {
        $pin = $scope['pin']; $anchor = $pin['member_id'];
        if ($slot['member_id'] !== $anchor || $slot['type'] !== 'A' || $slot['line'] !== 'default' || $slot['marker'] !== $pin['slot_marker'])
            throw new CloudException('member_dns_scope_changed');
        $owners = [$anchor => ['id' => $pin['id'],'ttl'=>$scope['anchor_ttl'] ?? $pin['ttl']]] + $scope['peers'];
        foreach ($scope['explicit'] ?? [] as $member => $_) $owners[$member] ??= ['id'=>null];
        $ids = array_count_values(array_filter(array_column($owners, 'id'), 'is_string'));
        $alias = in_array('CNAME', array_column($records, 'type'), true);
        $ips = array_count_values(array_column(array_filter($records, fn ($r) => $r['type'] === 'A' && $r['line'] === 'default'), 'content'));
        $expected = array_count_values(array_column($addresses, 'A'));
        $cfScope = ($pin['provider'] ?? null) === 'cloudflare' ? MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($pin)) : null;
        $rows = [];
        foreach ($owners as $member => $owner) {
            $id = $owner['id'];
            $claims = $id === null ? [] : array_values(array_filter($records, fn ($r) => $r['id'] === $id));
            $r = $claims[0] ?? null;
            $ip = $addresses[$member]['A'] ?? null;
            $remark = $r && ($member === $anchor ? hash_equals($pin['remark_hash'], hash('sha256', $r['marker']))
                : $r['marker'] === ($cfScope === null ? '' : MachineFailoverMemberDns::marker($cfScope,$member)));
            [$state, $reason] = match (true) {
                !$members[$member]['enabled'] => ['unconfirmed', 'member_disabled'],
                $alias => ['conflict', 'alias_conflict'],
                $id === null => ['unconfirmed', 'ownership_unconfirmed'],
                count($claims) > 1 || $ids[$id] !== 1 => ['conflict', 'duplicate_marker'],
                !$r => ['unconfirmed', 'missing_record'],
                $r['hostname'] !== $pin['hostname'] || $r['type'] !== 'A' || $r['line'] !== 'default' => ['conflict', 'routing_changed'],
                !$remark => ['conflict', 'foreign_record'],
                $r['locked'] || $r['proxied'] => ['conflict', 'record_protected'],
                $r['ttl'] !== ($owner['ttl'] ?? $pin['ttl']) => ['conflict', 'ttl_mismatch'],
                ($ips[$r['content']] ?? 0) > 1 || ($expected[$ip] ?? 0) > 1 => ['conflict', 'shared_address'],
                $ip === null => ['unconfirmed', 'address_unconfirmed'],
                $r['content'] !== $ip => ['conflict', 'address_mismatch'],
                $member !== $anchor && (!$owner['verified'] || $owner['ip'] !== $ip || ($tasks[$member] ?? null) !== $owner['task']) => ['unconfirmed', 'ownership_unconfirmed'],
                default => ['match', 'exact_match'],
            };
            $rows[] = ['slot_id' => $scope['explicit'][$member]['A'] ?? ($member === $anchor ? $slot['id'] : null), 'member_id' => $member, 'type' => 'A', 'line' => 'default',
                'state' => $state, 'reason' => $reason, 'panel_marker' => (bool)$remark, 'expected_ip' => $ip,
                'observed_ips' => array_slice(array_values(array_unique(array_column(array_filter($claims, fn ($r) => $r['type'] === 'A'), 'content'))), 0, 8),
                'record_count' => count($claims)];
        }
        return ['rows' => $rows, 'unassigned_records' => count(array_filter($records, fn ($r) => !isset($ids[$r['id']])))];
    }
}
