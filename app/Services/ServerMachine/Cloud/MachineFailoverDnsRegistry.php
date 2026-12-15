<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverDnsRun as Run;
use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverDnsSlot as Slot;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MachineFailoverDnsRegistry
{
    public const CLOSED = ['simulation_only' => true, 'execution_enabled' => false, 'automatic_rotation' => false,
        'dns_cutover' => false, 'cloud_writes' => 0, 'dns_writes' => 0, 'propagation_verified' => false];

    public function __construct(private MachineFailoverServiceRegistry $registry) {}

    private static function dnsLock(string $key, int $seconds = 120): \Illuminate\Contracts\Cache\Lock
    {
        return class_exists(MachineFailoverDomainState::class)
            ? MachineFailoverDomainState::lock($key, $seconds)
            : Cache::lock($key, $seconds);
    }

    public static function hostnameLock(string $hostname): \Illuminate\Contracts\Cache\Lock
    {
        return self::dnsLock('machine-dns:hostname:' . hash('sha256', $hostname));
    }

    public static function credentialLock(int $credential, int $seconds = 120): \Illuminate\Contracts\Cache\Lock
    {
        return self::dnsLock('machine-dns:credential:' . $credential, $seconds);
    }

    public function available(): bool
    {
        foreach (['set', 'slot', 'run'] as $name) if (!Schema::hasTable('v2_machine_failover_dns_' . $name)) return false;
        foreach (['runtime', 'fixture'] as $name) if (!Schema::hasTable('v2_machine_dns_set_' . $name)) return false;
        return $this->registry->available() && Schema::hasTable('v2_machine_dns_credential');
    }

    public function overview(int $service, int $revision, int $admin): array
    {
        $this->registry->actor($admin);
        if (!$this->available()) return self::CLOSED + ['available' => false, 'service_id' => $service, 'service_revision' => $revision,
            'members' => [], 'credentials' => [], 'sets' => [], 'scenarios' => MachineFailoverDnsSimulation::SCENARIOS];
        $row = $this->service($service, $revision);
        $managed = app(MachineFailoverManagedDns::class)->find($service);
        $pending = MachineDnsEnrollmentSync::pending($service);
        return self::CLOSED + ['available' => true, 'service_id' => $row->id, 'service_revision' => $row->revision,
            'members' => Member::query()->where('service_id', $service)->orderBy('priority')->orderBy('id')->get()->toArray(),
            'credentials' => MachineDnsCredential::query()->whereIn('provider', ['cloudflare', 'aliyun'])->orderBy('id')
                ->limit(100)->get(['id', 'name', 'provider', 'revision'])->toArray(),
            'sets' => DnsSet::query()->where('service_id', $service)->orderBy('id')->get()->map(function ($set) use ($managed,$pending) {
                $view = $this->present($set);
                $extra = array_diff(MachineMemberAInspection::memberIds($set), array_column($view['slots'], 'member_id'));
                return $view + ['managed' => ($managed?->payload['pin']['set_id'] ?? null) === $set->id,
                    'enrollment_pending'=>($pending?->payload['pin']['set_id'] ?? null)===$set->id,
                    'enrollment_unconfirmed'=>($pending?->payload['pin']['set_id'] ?? null)===$set->id
                        && isset($pending->payload['enrollment']['sending']),
                    'publication_member_ids' => array_values($extra), 'ipv6_sync' => MachineMemberIpv6Sync::view($set)];
            })->all(),
            'inspection_available' => true, 'ttl_policy_available' => true, 'propagation_available' => true, 'scenarios' => MachineFailoverDnsSimulation::SCENARIOS];
    }

    public function present(DnsSet $set): array
    {
        return $set->toArray() + ['slots' => Slot::query()->where('set_id', $set->id)->orderBy('member_id')->orderBy('line')->orderBy('type')->get()->toArray(),
            'latest_run' => Run::query()->where('set_id', $set->id)->latest('created_at')->latest('id')->first()?->only(['id', 'status', 'reason', 'scenario', 'created_at'])];
    }

    public function ttlPolicy(int $credentialId, int $revision, string $zone, int $admin): array
    {
        $this->registry->actor($admin); $this->storage();
        $zone = $this->domain($zone);
        $credential = $this->aliyunCredential($credentialId, $revision);
        $minimum = app(DnsProviderClient::class)->aliyunDomainMinTtl($credential, $zone);
        $this->registry->actor($admin);
        $this->aliyunCredential($credentialId, $revision);
        return ['credential_id' => $credentialId, 'credential_revision' => $revision, 'provider' => 'aliyun', 'zone' => $zone,
            'min_ttl' => $minimum ?? DnsProviderClient::ALIYUN_STANDARD_TTL, 'max_ttl' => 86400, 'verified' => $minimum !== null];
    }

    private function aliyunCredential(int $id, int $revision): MachineDnsCredential
    {
        $credential = MachineDnsCredential::query()->find($id);
        if (!$credential || $credential->revision !== $revision || $credential->provider !== 'aliyun') throw new CloudException('dns_credential_changed');
        return $credential;
    }

    public function save(array $input, int $admin): array
    {
        $this->registry->actor($admin); $this->storage();
        if (array_diff(array_keys($input), ['id', 'expected_revision', 'service_id', 'service_revision', 'credential_id', 'credential_revision',
            'zone', 'zone_name', 'hostname', 'ttl', 'members'])) throw new CloudException('invalid_dns_set');
        foreach (['service_id', 'service_revision', 'credential_id', 'credential_revision'] as $key)
            if (!is_int($input[$key] ?? null) || $input[$key] < 1) throw new CloudException('invalid_dns_set');
        if (isset($input['id']) && (!is_int($input['id']) || $input['id'] < 1 || !is_int($input['expected_revision'] ?? null))) throw new CloudException('config_changed');
        if (!isset($input['id']) && isset($input['expected_revision'])) throw new CloudException('invalid_dns_set');
        $hostname = $this->domain($input['hostname'] ?? null); $zoneName = $this->domain($input['zone_name'] ?? null);
        if ($hostname !== $zoneName && !str_ends_with($hostname, '.' . $zoneName)) throw new CloudException('invalid_dns_set');
        $ttl = $input['ttl'] ?? null;
        if (!is_int($ttl) || $ttl < 1 || $ttl > 86400) throw new CloudException('invalid_dns_set');
        $aliyunMinimum = DnsProviderClient::ALIYUN_STANDARD_TTL;
        // Read the provider outside the write locks; the transaction checks the pinned credential again.
        if ($ttl < $aliyunMinimum && is_string($input['zone'] ?? null) && strtolower(rtrim(trim($input['zone']), '.')) === $zoneName) {
            $this->service($input['service_id'], $input['service_revision']);
            $policy = $this->ttlPolicy($input['credential_id'], $input['credential_revision'], $zoneName, $admin);
            if (!$policy['verified']) throw new CloudException('dns_ttl_unverified');
            $aliyunMinimum = $policy['min_ttl'];
            if ($ttl < $aliyunMinimum) throw new CloudException('dns_ttl_below_minimum');
        }
        return $this->registry->locked(fn () => self::hostnameLock($hostname)->block(2,
            fn () => self::credentialLock($input['credential_id'])->block(2,
                fn () => DB::transaction(function () use ($input, $admin, $hostname, $zoneName, $ttl, $aliyunMinimum) {
                    $this->registry->actor($admin); $service = $this->service($input['service_id'], $input['service_revision']); $this->idle($service->id);
                    $credential = MachineDnsCredential::query()->find($input['credential_id']);
                    if (!$credential || $credential->revision !== $input['credential_revision'] || !in_array($credential->provider, ['cloudflare', 'aliyun'], true))
                        throw new CloudException('dns_credential_changed');
                    $zone = $credential->provider === 'aliyun' ? $this->domain($input['zone'] ?? null) : ($input['zone'] ?? null);
                    if (!is_string($zone) || ($credential->provider === 'cloudflare' ? !preg_match('/^[a-f0-9]{32}$/D', $zone) : $zone !== $zoneName)
                        || $ttl < ($credential->provider === 'cloudflare' ? 60 : $aliyunMinimum))
                        throw new CloudException('invalid_dns_set');
                    $set = isset($input['id']) ? DnsSet::query()->findOrFail($input['id']) : new DnsSet();
                    if ($set->exists && ($set->service_id !== $service->id || $set->revision !== $input['expected_revision'])) throw new CloudException('config_changed');
                    if (Schema::hasTable(MachineEntryDomainChange::TABLE) && DB::table(MachineEntryDomainChange::TABLE)
                        ->where('pending_host',hash('sha256',$hostname))->when($set->exists,fn ($q) => $q->orWhere('pending_set',$set->id))->exists())
                        throw new CloudException('entry_change_pending');
                    if (!$set->exists && DnsSet::query()->where('service_id', $service->id)->count() >= 5) throw new CloudException('dns_set_limit');
                    $values = ['credential_id' => $credential->id, 'credential_revision' => $credential->revision, 'provider' => $credential->provider,
                        'zone' => $zone, 'zone_name' => $zoneName, 'hostname' => $hostname, 'ttl' => $input['ttl']];
                    if ($set->exists && (Run::query()->where('set_id', $set->id)->exists() || $this->hasFollowers($set->id))) foreach (['credential_id', 'provider', 'zone', 'zone_name', 'hostname'] as $key)
                        if ($set->{$key} !== $values[$key]) throw new CloudException('dns_set_identity_locked');
                    $this->conflict($hostname, $set->exists ? $set->id : null);
                    $members = $input['members'] ?? null;
                    if (!is_array($members) || !array_is_list($members) || !$members || count($members) > 10) throw new CloudException('invalid_dns_members');
                    $seen = []; $slots = [];
                    foreach ($members as $row) {
                        if (!is_array($row) || array_diff(array_keys($row), ['member_id', 'types', 'lines']) || !is_int($row['member_id'] ?? null)
                            || isset($seen[$row['member_id']]) || !Member::query()->where('service_id', $service->id)->whereKey($row['member_id'])->exists()) throw new CloudException('invalid_dns_members');
                        $seen[$row['member_id']] = true;
                        foreach (['types' => ['A', 'AAAA'], 'lines' => $credential->provider === 'cloudflare' ? ['default'] : MachineDnsRecordSetProvider::LINES] as $key => $allowed) {
                            if (!is_array($row[$key] ?? null) || !array_is_list($row[$key]) || !$row[$key] || count(array_unique($row[$key], SORT_REGULAR)) !== count($row[$key]))
                                throw new CloudException('invalid_dns_members');
                            foreach ($row[$key] as $value) if (!is_string($value) || !in_array($value, $allowed, true)) throw new CloudException('invalid_dns_members');
                        }
                        foreach ($row['lines'] as $line) foreach ($row['types'] as $type) $slots[] = ['member_id' => $row['member_id'], 'line' => $line, 'type' => $type];
                    }
                    $ttlEdit = false;
                    if ($set->exists) {
                        $fields = ['member_id','line','type'];
                        $shape = static fn ($rows) => collect($rows)->map(fn ($r) => implode(':',[$r['member_id'],$r['line'],$r['type']]))->sort()->values()->all();
                        $original = $set->only(array_keys($values));
                        $ttlEdit = $set->ttl !== $ttl && array_replace($original,['ttl'=>$ttl]) === $values
                            && $shape($slots) === $shape(Slot::where('set_id',$set->id)->get($fields)->toArray())
                            && Schema::hasTable(MachineManagedDnsTtl::PENDING);
                        if ($ttlEdit) MachineMemberIpv6Sync::prepareTtlEdit($set,$admin);
                        else MachineMemberIpv6Sync::assertEditable($set);
                    }
                    $set->fill($values + ['service_id' => $service->id, 'scope' => hash('sha256', $hostname), 'updated_by' => $admin,
                        'revision' => $set->exists ? $set->revision + 1 : 1])->save();
                    if ($ttlEdit) MachineMemberIpv6Sync::finishTtlEdit($set);
                    $keep = [];
                    foreach ($slots as $slot) {
                        $row = Slot::query()->firstOrCreate(['set_id' => $set->id] + $slot, ['marker' => 'keli-set-' . bin2hex(random_bytes(24))]); $keep[] = $row->id;
                    }
                    Slot::query()->where('set_id', $set->id)->whereNotIn('id', $keep)->delete();
                    $service->fill(['revision' => $service->revision + 1, 'updated_by' => $admin])->save();
                    return $this->overview($service->id, $service->revision, $admin);
                }))));
    }

    public function drop(int $id, int $revision, int $service, int $serviceRevision, int $admin): void
    {
        $this->registry->actor($admin); $this->storage();
        $this->registry->locked(fn () => DB::transaction(function () use ($id, $revision, $service, $serviceRevision, $admin) {
            $this->registry->actor($admin); $parent = $this->service($service, $serviceRevision); $this->idle($service);
            $set = DnsSet::query()->findOrFail($id);
            if ($set->service_id !== $service || $set->revision !== $revision) throw new CloudException('config_changed');
            if ($this->hasFollowers($id) || (Schema::hasTable(MachineEntryDomainChange::TABLE) && DB::table(MachineEntryDomainChange::TABLE)->where('pending_set',$id)->exists()))
                throw new CloudException('entry_domain_in_use');
            MachineMemberIpv6Sync::assertEditable($set);
            if (Run::query()->where('set_id', $id)->exists()) throw new CloudException('dns_set_audit_retained');
            Slot::query()->where('set_id', $id)->delete(); $set->delete();
            $parent->fill(['revision' => $parent->revision + 1, 'updated_by' => $admin])->save();
        }));
    }

    public function snapshot(int $id, int $serviceRevision, int $revision, bool $native = false): array
    {
        $this->storage(); $set = DnsSet::query()->findOrFail($id); $service = $this->service($set->service_id, $serviceRevision);
        if (!$native && $set->revision !== $revision) throw new CloudException('config_changed');
        $credential = MachineDnsCredential::query()->find($set->credential_id);
        if (!$credential || $credential->revision !== $set->credential_revision || $credential->provider !== $set->provider) throw new CloudException('dns_credential_changed');
        $members = Member::query()->where('service_id', $set->service_id)->orderBy('id')->get();
        foreach ($members as $member) if (Policy::query()->whereKey($member->policy_id)->value('revision') !== $member->policy_revision) throw new CloudException('member_policy_changed');
        $slots = Slot::query()->where('set_id', $id)->orderBy('id')->get();
        if ($slots->isEmpty() || $slots->count() > 120 || $slots->whereNotIn('member_id', $members->pluck('id'))->isNotEmpty()) throw new CloudException('invalid_dns_members');
        $snapshot = ['service_context' => $this->registry->snapshot($service->id, $service->revision),
            'set' => $set->only(['id', 'revision', 'service_id', 'credential_id', 'credential_revision', 'provider', 'zone', 'zone_name', 'hostname', 'ttl']),
            'members' => $members->map(fn ($row) => $row->only(['id', 'policy_id', 'policy_revision', 'name', 'enabled']))->all(),
            'slots' => $slots->map(fn ($row) => $row->only(['id', 'member_id', 'type', 'line', 'marker']))->all()];
        if ($native && isset($snapshot['service_context']['member_dns_scope'])) {
            $context = $snapshot['service_context'];
            $saved = $context['member_dns_scope']['saved_set'];
            $enrolled = $context['dns_sets'][0];
            if ($enrolled['revision'] !== $revision || !MachineIntentJson::same($saved,array_diff_key($snapshot['set'],['service_id'=>true]) + ['slots'=>$snapshot['slots']]))
                throw new CloudException('dns_context_changed');
            $snapshot['set']['revision'] = $revision;
            $binding = app(MachineFailoverManagedDns::class)->find($service->id);
            $snapshot['set']['ttl'] = $binding?->payload['publication_ttl'] ?? $enrolled['ttl'];
            $snapshot['slots'] = $enrolled['slots'];
            $snapshot['members'] = array_values(array_filter($snapshot['members'],fn ($m) => $m['id'] === $snapshot['slots'][0]['member_id']));
        } elseif ($set->revision !== $revision) throw new CloudException('config_changed');
        return $snapshot;
    }

    public function service(int $id, int $revision): Service
    {
        $row = Service::query()->findOrFail($id);
        if ($row->revision !== $revision) throw new CloudException('config_changed');
        return $row;
    }
    private function idle(int $service): void
    {
        MachineDnsEnrollmentSync::invalidateUnsent($service);
        foreach (['run', 'execution', 'dns_run'] as $table) if (Schema::hasTable('v2_machine_failover_' . $table)
            && DB::table('v2_machine_failover_' . $table)->where('service_id', $service)->where('status', 'running')->exists()) throw new CloudException('run_active');
    }
    public function conflict(string $hostname, ?int $except): void
    {
        if (DnsSet::query()->where('hostname', $hostname)->when($except, fn ($q) => $q->where('id', '!=', $except))->exists()) throw new CloudException('dns_record_conflict');
        foreach (['v2_machine_dns_binding' => 'hostname', 'v2_machine_owned_dns' => 'hostname',
            'v2_machine_failover_policy' => 'dns_hostname', 'v2_node_cf_entry' => 'hostname'] as $table => $field)
            if (Schema::hasTable($table) && DB::table($table)->where($field, $hostname)->exists()) throw new CloudException('dns_record_conflict');
    }
    private function hasFollowers(int $set): bool
    {
        return Schema::hasTable(MachineEntryDomainNodes::TABLE) && DB::table(MachineEntryDomainNodes::TABLE)->where('set_id',$set)->exists();
    }
    private function domain(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 254) throw new CloudException('invalid_dns_set');
        $value = strtolower(rtrim(trim($value), '.'));
        if (!$value || !filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) throw new CloudException('invalid_dns_set');
        return $value;
    }
    private function storage(): void { if (!$this->available()) throw new CloudException('migration_required'); }
}
