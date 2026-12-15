<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverDnsSet;
use App\Models\MachineFailoverDnsSlot;
use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverPolicy;
use App\Models\MachineOwnedInstance;
use App\Models\ServerMachine;
use App\Services\ServerMachine\Dns\DnsException;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetInspector;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetProvider;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverDnsInspection
{
    public function __construct(private MachineFailoverDnsRegistry $dns, private MachineFailoverServiceRegistry $services,
        private DnsProviderClient $provider, private MachineDnsRecordSetInspector $inspector, private MachineAddressInventory $addresses) {}

    public function inspect(int $service, int $revision, int $setId, int $setRevision, int $admin, bool $requireEnrolledAnchor = false): array
    {
        return $this->inspectWithInventory($service, $revision, $setId, $setRevision, $admin, $requireEnrolledAnchor)[0];
    }

    // Internal verification only. The raw provider inventory must not be returned by the admin API.
    public function inspectWithInventory(int $service, int $revision, int $setId, int $setRevision, int $admin, bool $requireEnrolledAnchor = false): array
    {
        [$context, $credential] = $this->scope($service, $revision, $setId, $setRevision, $admin, $requireEnrolledAnchor);
        $before = $this->expected($context['members']);
        try {
            $records = $this->provider->inspectRecordSet($credential, $context['set']);
        } catch (DnsException) {
            throw new CloudException('dns_inventory_unconfirmed');
        }
        [$current] = $this->scope($service, $revision, $setId, $setRevision, $admin, $requireEnrolledAnchor);
        if ($current !== $context) throw new CloudException('config_changed');
        $after = $this->expected($current['members']); $addresses = []; $tasks = [];
        // A changed or expired address observation cannot confirm a provider record.
        foreach ($after as $member => $evidence) {
            if (($before[$member]['identity'] ?? null) === $evidence['identity']) {
                $addresses[$member] = array_intersect_assoc($evidence['addresses'], $before[$member]['addresses']);
                $tasks[$member] = $evidence['task'];
            }
        }
        $set = $context['set'];
        $report = $context['publications'] !== null
            ? MachineMemberAInspection::compare($context['publications'], $context['slots'][0], $context['members'], $addresses, $tasks, $records)
            : ['rows' => $this->inspector->compare($set, $context['slots'], $context['members'], $addresses, $records)];
        app(MachineMemberIpv6Sync::class)->inspectRecords($setId,$context['members'],$addresses,$records,$report);
        if (!empty($context['publications']['explicit'])) {
            $this->includeConfiguredIpv6($report, $context, $addresses, $records);
        }
        return [['schema' => 1, 'read_only' => true, 'dns_writes' => 0, 'cloud_writes' => 0, 'service_id' => $service, 'service_revision' => $revision,
            'set_id' => $setId, 'set_revision' => $setRevision, 'credential_id' => $set['credential_id'], 'credential_revision' => $set['credential_revision'],
            'hostname' => $set['hostname'], 'provider' => $set['provider'], 'checked_at' => time()] + $report, $records];
    }

    private function includeConfiguredIpv6(array &$report, array $context, array $addresses, array $records): void
    {
        // An explicit slot belongs in rows even before first publication. Only the ledger proves ownership.
        $ledger = array_column($report['ipv6_rows'] ?? [], null, 'member_id');
        unset($report['ipv6_rows']);
        foreach ($context['slots'] as $slot) {
            if ($slot['type'] !== 'AAAA') continue;
            $member = $slot['member_id'];
            if (isset($ledger[$member])) {
                $report['rows'][] = ['slot_id' => $slot['id']] + $ledger[$member];
                unset($ledger[$member]);
                continue;
            }
            $ip = $addresses[$member]['AAAA'] ?? null;
            $family = array_filter($records, fn ($r) => $r['type'] === 'AAAA' && $r['line'] === $slot['line']);
            $matches = array_filter($family, fn ($r) => $r['content'] === $ip);
            $reason = match (true) {
                !$context['members'][$member]['enabled'] => 'member_disabled',
                !$family => 'missing_record',
                $ip === null => 'address_unconfirmed',
                default => 'ownership_unconfirmed',
            };
            $report['rows'][] = ['slot_id' => $slot['id'], 'member_id' => $member, 'type' => 'AAAA', 'line' => $slot['line'],
                'state' => 'unconfirmed', 'reason' => $reason, 'panel_marker' => false, 'expected_ip' => $ip,
                'observed_ips' => $matches ? [$ip] : [], 'record_count' => count($matches)];
        }
        if ($ledger) $report['ipv6_rows'] = array_values($ledger);
    }

    private function scope(int $service, int $revision, int $setId, int $setRevision, int $admin, bool $requireEnrolledAnchor): array
    {
        $this->services->actor($admin);
        if (!$this->dns->available()) throw new CloudException('migration_required');
        $this->dns->service($service, $revision);
        $set = MachineFailoverDnsSet::query()->where('service_id', $service)->find($setId);
        if (!$set || $set->revision !== $setRevision) throw new CloudException('config_changed');
        $credential = MachineDnsCredential::query()->find($set->credential_id);
        if (!$credential || $credential->revision !== $set->credential_revision || $credential->provider !== $set->provider) {
            throw new CloudException('dns_credential_changed');
        }
        $slots = MachineFailoverDnsSlot::query()->where('set_id', $setId)->orderBy('id')->limit(121)->get();
        if ($slots->isEmpty() || $slots->count() > 120 || $slots->pluck('marker')->unique()->count() !== $slots->count()) throw new CloudException('invalid_dns_members');
        foreach ($slots as $slot) {
            if (!in_array($slot->type, ['A', 'AAAA'], true)
                || !in_array($slot->line, $set->provider === 'aliyun' ? MachineDnsRecordSetProvider::LINES : ['default'], true)
                || !preg_match('/^keli-set-[a-f0-9]{48}$/D', $slot->marker)) throw new CloudException('invalid_dns_members');
        }
        $ids = $slots->pluck('member_id')->unique()->all();
        $publications = MachineMemberAInspection::scope($set);
        if ($requireEnrolledAnchor && $publications === null) {
            $binding = app(MachineFailoverManagedDns::class)->find($service);
            $pin = $binding?->payload['pin'] ?? [];
            if (($pin['set_id'] ?? null) !== $setId || $pin['set_revision'] !== $setRevision || $pin['hostname'] !== $set->hostname
                || $pin['credential_id'] !== $credential->id || $pin['credential_revision'] !== $credential->revision
                || !MachineFailoverMemberDns::matchesProvider($pin,$set->provider,$set->zone))
                throw new CloudException('managed_dns_scope_changed');
            $publications = ['pin'=>$pin,'peers'=>[],'anchor_ttl'=>$binding->payload['publication_ttl'] ?? $pin['ttl']];
        }
        if ($publications !== null) {
            if ($slots->count() !== 1 && empty($publications['explicit'])) throw new CloudException('member_dns_scope_changed');
            $anchor = $slots->first(fn ($s) => $s->member_id === $publications['pin']['member_id'] && $s->type === 'A' && $s->line === 'default');
            if (!$anchor) throw new CloudException('member_dns_scope_changed');
            $slots = $slots->reject(fn ($s) => $s->id === $anchor->id)->prepend($anchor)->values();
            $ids = array_values(array_unique(array_merge($ids, array_keys($publications['peers']))));
        }
        $members = MachineFailoverMember::query()->where('service_id', $service)->whereIn('id', $ids)->orderBy('id')->get();
        if ($members->count() !== count($ids) || $members->count() > 10) throw new CloudException('invalid_dns_members');
        return [['set' => $set->only(['id', 'revision', 'provider', 'credential_id', 'credential_revision', 'zone', 'zone_name', 'hostname', 'ttl']),
            'publications' => $publications, 'members' => $members->keyBy('id')->map(fn ($m) => $m->only(['id', 'policy_id', 'policy_revision', 'machine_id', 'enabled']))->all(),
            'slots' => $slots->map(fn ($s) => $s->only(['id', 'member_id', 'type', 'line', 'marker']))->all()], $credential];
    }

    private function expected(array $members): array
    {
        $result = [];
        foreach ($members as $member) {
            if (!$member['enabled']) continue;
            $policy = MachineFailoverPolicy::query()->find($member['policy_id']);
            if (!$policy || $policy->revision !== $member['policy_revision'] || $policy->machine_id !== $member['machine_id'] || !is_string($policy->machine_authority)) continue;
            try {
                [$identity, $ips, $task] = MachineFailoverExistingSource::isDraft($policy)
                    ? [$policy->slot, app(MachineFailoverExistingSource::class)->dnsInspectionAddresses($policy), null]
                    : $this->ownedAddresses($policy);
            } catch (CloudException) {
                continue;
            }
            $families = [];
            foreach (['A', 'AAAA'] as $family) {
                $familyIps = array_values(array_unique(array_filter($ips, fn ($ip) => str_contains($ip, ':') === ($family === 'AAAA'))));
                if (count($familyIps) === 1) $families[$family] = $familyIps[0];
            }
            if ($families) $result[$member['id']] = ['identity' => $identity, 'addresses' => $families, 'task' => $task];
        }
        return $result;
    }

    public function ownedAddresses(MachineFailoverPolicy $policy): array
    {
        // A shared machine exposes only the selected installation. Keep Web reads request-scoped.
        $read = fn () => $this->readOwnedAddresses($policy);
        if (app()->runningInConsole() && MachineFailoverAcceptedReports::reading() === null)
            return MachineFailoverAcceptedReports::forDnsObservation($policy->id, $read);
        return MachineFailoverAcceptedReports::forMonitoring($policy->id, $read);
    }

    private function readOwnedAddresses(MachineFailoverPolicy $policy): array
    {
        if (!Schema::hasTable('v2_machine_owned_instance')) return [null, [], null];
        $instances = MachineOwnedInstance::query()->where('active_policy_id', $policy->id)->limit(2)->get();
        if ($instances->count() !== 1 || $instances->first()->status !== 'active') return [null, [], null];
        $instance = $instances->first();
        $pin = app(MachineNativeDnsAdmission::class)->sourcePin($policy, $instance);
        $machine = ServerMachine::query()->find($policy->machine_id);
        if (!$machine?->is_active || !hash_equals($policy->machine_authority, hash('sha256', (string) $machine->token))) return [null, [], null];
        $now = time();
        $reports = $this->addresses->snapshots([$machine])[$machine->id] ?? [];
        $fresh = array_filter($reports, fn ($r) => ($r['at'] ?? 0) >= $now - 180);
        if (count($fresh) > 1) {
            // Exclude only authenticated, active installations belonging to this machine's sibling policies.
            $siblings = app(MachineInstanceOwnership::class)->siblings($machine, $policy->id)->whereIn('status', ['active','detached','unbound','dns_pending']);
            if ($siblings->contains('installation_id', $instance->installation_id)) return [null, [], null];
            foreach ($siblings as $sibling) {
                $id = $sibling->installation_id;
                if (($fresh[$id]['installation_id'] ?? null) === $id) unset($fresh[$id]);
            }
        }
        $report = $fresh[$instance->installation_id] ?? null;
        if (count($fresh) !== 1 || !$report || $report['at'] > $now + 30 || ($report['installation_id'] ?? null) !== $instance->installation_id) return [null, [], null];
        $reported = [];
        foreach ($report['ips'] ?? [] as $row) {
            if (($row['observed'] ?? true) === false && ($ip = MachineEntryProbe::publicIp($row['ip'] ?? null))) $reported[] = $ip;
        }
        return [hash('sha256', json_encode($pin, JSON_THROW_ON_ERROR)), array_values(array_intersect($pin['addresses'], $reported)), $instance->task_id];
    }
}
