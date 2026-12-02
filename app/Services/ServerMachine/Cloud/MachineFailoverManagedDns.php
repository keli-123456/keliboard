<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsBinding;
use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverDnsRun as DnsRun;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverManagedRecord as Binding;
use App\Models\ServerMachineRelease;
use App\Services\ServerMachine\Dns\DnsException;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class MachineFailoverManagedDns
{
    public const PURPOSE = 'managed_record_enrollment_v1';

    public function __construct(private MachineFailoverServiceRegistry $registry, private DnsProviderClient $provider) {}

    public function find(int $service): ?Binding
    {
        return Schema::hasTable(Binding::TABLE) ? Binding::query()->useWritePdo()->where('active_service_id', $service)->first() : null;
    }

    public function review(array $scope, int $member): array
    {
        if (!Schema::hasTable(Binding::TABLE)) throw new CloudException('managed_dns_migration_required');
        $snapshot = $this->registry->snapshot($scope['service_id'], $scope['service_revision']);
        $set = $this->oneA($snapshot, $member);
        $this->assertNoLegacyWriter($set['hostname']);
        $credential = MachineDnsCredential::query()->useWritePdo()->find($set['credential_id']);
        if (!$credential || $credential->revision !== $set['credential_revision'] || $credential->provider !== 'aliyun')
            throw new CloudException('dns_credential_changed');
        try {
            $rows = $this->provider->inspectRecordSet($credential, $set);
        } catch (DnsException) { throw new CloudException('dns_inventory_unconfirmed'); }
        $record = $this->singleRecord($rows);
        $source = app(MachineNativeDnsAdmission::class)->pinSources($snapshot)[$member];
        if ($record['ttl'] !== $set['ttl'] || $record['content'] !== $source['addresses']['A']
            || (str_starts_with($record['marker'], 'keli-') && $record['marker'] !== $set['slots'][0]['marker']))
            throw new CloudException('managed_dns_identity_changed');
        $pin = ['id' => $record['id'], 'set_id' => $set['id'], 'set_revision' => $set['revision'],
            'member_id' => $member, 'hostname' => $set['hostname'], 'credential_id' => $set['credential_id'],
            'credential_revision' => $set['credential_revision'], 'ttl' => $set['ttl'], 'remark_hash' => hash('sha256', $record['marker']),
            'slot_marker' => $set['slots'][0]['marker']];
        return ['pin' => $pin, 'baseline_sha256' => MachineFailoverHandoverEvidence::hash([$scope['context_hash'], $pin, $record['content']])];
    }

    public function enroll(array $scope, array $review, array $proof, int $admin, MachineFailoverHandoverEvidence $evidence): Binding
    {
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $receipt = $evidence->stopped($scope, $admin, $proof, time());
        return $this->registry->locked(fn () => DB::transaction(function () use ($scope, $review, $receipt, $admin) {
            $this->registry->actor($admin);
            if (($scope['launch_mode'] ?? null) !== self::PURPOSE
                || !hash_equals($scope['baseline_sha256'], $receipt['baseline_sha256'] ?? '')
                || !hash_equals($scope['baseline_sha256'], $review['baseline_sha256'])
                || ($scope['record_id'] ?? null) !== $review['pin']['id']
                || ($receipt['observed_at'] ?? 0) < time() - 300 || $scope['expires_at'] <= time())
                throw new CloudException('handover_stop_unconfirmed');
            $snapshot = $this->registry->snapshot($scope['service_id'], $scope['service_revision']);
            if (!hash_equals($scope['context_hash'], $this->registry->fingerprint($snapshot))) throw new CloudException('handover_scope_changed');
            $this->assertNoLegacyWriter($review['pin']['hostname']);
            if (Grant::query()->useWritePdo()->whereNotNull('writer_slot')->exists())
                throw new CloudException('run_active');
            app(MachineFailoverHandover::class)->assertSettledForManaged($scope['service_id']);
            if ($current = $this->find($scope['service_id'])) {
                if (hash_equals($current->proof_hash, $receipt['proof_sha256'])) return $current;
                if ($current->admin_id === $admin && hash_equals($current->context_hash, $scope['context_hash'])
                    && MachineIntentJson::same($current->payload['pin'], $review['pin'])
                    && MachineIntentJson::same($current->payload['release'], $scope['release'])) throw new CloudException('managed_dns_already_enrolled');
                $current->fill(['active_service_id' => null, 'superseded_at' => time()])->save();
            }
            return Binding::query()->create(['id' => (string) Str::uuid(), 'service_id' => $scope['service_id'],
                'active_service_id' => $scope['service_id'],
                'service_revision' => $scope['service_revision'], 'admin_id' => $admin, 'context_hash' => $scope['context_hash'],
                'proof_hash' => $receipt['proof_sha256'], 'enrolled_at' => time(),
                'payload' => ['pin' => $review['pin'], 'release' => $scope['release'], 'stop_receipt' => $receipt,
                    'authority_sha256' => $scope['authority_sha256']]]);
        }));
    }

    public function manualReview(array $snapshot, int $member, int $admin): ?array
    {
        $service = $snapshot['service'];
        $policy = $this->manualPolicy($service['id']);
        if (!is_array($policy) || ($policy['service_revision'] ?? null) !== $service['revision']
            || ($policy['admin_id'] ?? null) !== $admin || ($policy['member_id'] ?? null) !== $member) return null;

        MachineFailoverOperatorPermit::requireLegacyClosed();
        $this->assertIdle($service['id']);
        $releaseId = $policy['release_id'] ?? null;
        if (!is_int($releaseId) || $releaseId < 1) throw new CloudException('release_unavailable');
        $release = ServerMachineRelease::query()->useWritePdo()->find($releaseId);
        if (!$release || $release->status !== ServerMachineRelease::STATUS_ACTIVE || $release->component !== 'kelinode-rs'
            || $release->platform !== 'linux-x86_64' || !is_string($release->version) || trim($release->version) === ''
            || strlen($release->version) > 120 || !preg_match('/^[a-f0-9]{64}$/D', (string) $release->sha256)
            || !preg_match('/^[a-f0-9]{64}$/D', (string) $release->binary_sha256)) throw new CloudException('release_unavailable');
        $scope = ['service_id' => $service['id'], 'service_revision' => $service['revision'],
            'context_hash' => $this->registry->fingerprint($snapshot),
            'release' => $release->only(['id', 'component', 'platform', 'version', 'sha256', 'binary_sha256'])];
        $review = $this->review($scope, $member);
        if (($policy['record_id'] ?? null) !== $review['pin']['id']
            || ($policy['hostname'] ?? null) !== $review['pin']['hostname'])
            throw new CloudException('managed_dns_identity_changed');
        return $scope + $review + ['authority_sha256' => MachineFailoverHandoverEvidence::hash($policy)];
    }

    public function enrollManual(int $service, int $revision, int $member, int $admin, string $reviewHash, string $requestHash, int $expires): void
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $this->registry->actor($admin);
        $this->registry->locked(function () use ($service, $revision, $member, $admin, $reviewHash, $requestHash, $expires) {
            $this->registry->actor($admin);
            $snapshot = $this->registry->snapshot($service, $revision);
            if ($current = $this->find($service)) {
                if (!hash_equals($current->proof_hash, $requestHash)) throw new CloudException('managed_dns_already_enrolled');
                $this->assertCurrent($current, $snapshot, $admin, $member, initiating: true);
                return;
            }
            $review = $this->manualReview($snapshot, $member, $admin);
            if (!$review || !hash_equals($reviewHash, MachineFailoverHandoverEvidence::hash($review)))
                throw new CloudException('managed_dns_scope_changed');
            DB::transaction(function () use ($service, $revision, $admin, $review, $requestHash, $expires) {
                $this->registry->actor($admin);
                $snapshot = $this->registry->snapshot($service, $revision);
                if (!hash_equals($review['context_hash'], $this->registry->fingerprint($snapshot)))
                    throw new CloudException('managed_dns_scope_changed');
                $this->assertNoLegacyWriter($review['pin']['hostname']);
                $this->assertIdle($service);
                if ($expires <= now()->getTimestamp()) throw new CloudException('operator_confirmation_expired');
                Binding::query()->create(['id' => (string) Str::uuid(), 'service_id' => $service, 'active_service_id' => $service,
                    'service_revision' => $revision, 'admin_id' => $admin, 'context_hash' => $review['context_hash'],
                    'proof_hash' => $requestHash, 'enrolled_at' => time(),
                    'payload' => ['pin' => $review['pin'], 'release' => $review['release'], 'authority_sha256' => $review['authority_sha256'],
                        'stop_receipt' => ['manual_attestation_sha256' => $requestHash, 'baseline_sha256' => $review['baseline_sha256'],
                            'observed_at' => time()]]]);
            });
        });
    }

    private function assertIdle(int $service): void
    {
        if (Grant::query()->useWritePdo()->whereNotNull('writer_slot')->exists()
            || Execution::query()->useWritePdo()->where('service_id', $service)->where('status', 'running')->exists())
            throw new CloudException('run_active');
        app(MachineFailoverHandover::class)->assertSettledForManaged($service);
    }

    private function manualPolicy(int $service): ?array
    {
        // The Web container's scope may be supplied independently of the shared configuration cache.
        $env = env('MACHINE_FAILOVER_MANUAL_RECORD_ENROLLMENT');
        $scopes = is_string($env) ? json_decode($env, true) : config('machine_failover.manual_record_enrollment_scopes');
        $policy = is_array($scopes) ? ($scopes[$service] ?? null) : null;
        return is_array($policy) ? $policy : null;
    }

    public function assertCurrent(Binding $binding, array $snapshot, int $admin, int $member, bool $initiating = false): void
    {
        if ($binding->admin_id !== $admin || $binding->active_service_id !== $snapshot['service']['id']
            || $binding->service_revision !== $snapshot['service']['revision']
            || !hash_equals($binding->context_hash, $this->registry->fingerprint($snapshot))
            || ($binding->payload['pin']['member_id'] ?? null) !== $member)
            throw new CloudException('managed_dns_scope_changed');
        $this->assertNoLegacyWriter($this->oneA($snapshot, $member)['hostname']);
        if ($initiating && isset($binding->payload['stop_receipt']['manual_attestation_sha256'])) {
            $policy = $this->manualPolicy($binding->service_id);
            if ($policy === null
                || !hash_equals($binding->payload['authority_sha256'], MachineFailoverHandoverEvidence::hash($policy)))
                throw new CloudException('managed_dns_scope_changed');
        }
        $release = $binding->payload['release'];
        $current = ServerMachineRelease::query()->useWritePdo()->find($release['id'] ?? null);
        if (!$current || $current->status !== ServerMachineRelease::STATUS_ACTIVE
            || !MachineIntentJson::same($current->only(array_keys($release)), $release)) throw new CloudException('release_changed');
    }

    public function forGrant(?Grant $grant): ?Binding
    {
        $id = $grant?->stop_receipt['managed_record_id'] ?? null;
        if ($id === null) return null;
        if (!is_string($id) || !Schema::hasTable(Binding::TABLE)
            || !($binding = Binding::query()->useWritePdo()->find($id))
            || $binding->service_id !== $grant->service_id || $binding->service_revision !== $grant->service_revision
            || $binding->admin_id !== $grant->admin_id || !hash_equals($binding->context_hash, $grant->context_hash)
            || !hash_equals($binding->proof_hash, $grant->stop_receipt['ownership_proof'] ?? '')
            || ($binding->payload['authority_sha256'] ?? null) !== ($grant->stop_receipt['authority_sha256'] ?? null)
            || !MachineIntentJson::same($binding->payload['stop_receipt'],
                array_intersect_key($grant->stop_receipt, $binding->payload['stop_receipt']))
            || !MachineIntentJson::same($binding->payload['release'], $grant->release))
            throw new CloudException('managed_dns_scope_changed');
        return $binding;
    }

    public function forRun(string $run): ?Binding
    {
        if (!Schema::hasTable(Binding::TABLE)) return null;
        $parent = Execution::query()->useWritePdo()->find($run);
        if (!$parent && ($child = DnsRun::query()->useWritePdo()->find($run)))
            $parent = Execution::query()->useWritePdo()->find($child->payload['native_binding']['context']['execution_id'] ?? '');
        $id = $parent?->payload['handover_grant_id'] ?? null;
        return is_string($id) ? $this->forGrant(Grant::query()->useWritePdo()->find($id)) : null;
    }

    public function applyIdentity(Binding $binding, array $set, array $rows): array
    {
        $pin = $binding->payload['pin'];
        $record = $this->singleRecord($rows);
        if ($set['provider'] !== 'aliyun' || $set['id'] !== $pin['set_id'] || $set['revision'] !== $pin['set_revision']
            || $set['credential_id'] !== $pin['credential_id'] || $set['credential_revision'] !== $pin['credential_revision']
            || $record['hostname'] !== $pin['hostname'] || $record['ttl'] !== $pin['ttl'] || $record['id'] !== $pin['id']
            || !hash_equals($pin['remark_hash'], hash('sha256', $record['marker'])))
            throw new CloudException('managed_dns_identity_changed');
        // The journal uses the registered slot identity; the provider remark is never changed.
        return [array_replace($record, ['marker' => $pin['slot_marker']])];
    }

    public function assertUpdate(Binding $binding, array $set, array $action, ?string $knownId = null): void
    {
        $pin = $binding->payload['pin'];
        if (($action['kind'] ?? null) !== 'update' || $set['provider'] !== 'aliyun' || $set['id'] !== $pin['set_id']
            || ($knownId !== null && $knownId !== $pin['id'])
            || $set['revision'] !== $pin['set_revision'] || $set['credential_id'] !== $pin['credential_id']
            || $set['credential_revision'] !== $pin['credential_revision']
            || ($action['before']['id'] ?? null) !== $pin['id'] || ($action['member_id'] ?? null) !== $pin['member_id']
            || ($action['after']['hostname'] ?? null) !== $pin['hostname'] || ($action['after']['ttl'] ?? null) !== $pin['ttl']
            || ($action['after']['marker'] ?? null) !== $pin['slot_marker']
            || ($action['after']['type'] ?? null) !== 'A' || ($action['after']['line'] ?? null) !== 'default')
            throw new CloudException('managed_dns_identity_changed');
    }

    private function oneA(array $snapshot, int $member): array
    {
        $sets = $snapshot['dns_sets'] ?? [];
        $set = $sets[0] ?? [];
        $slot = $set['slots'][0] ?? [];
        if (count($sets) !== 1 || count($set['slots'] ?? []) !== 1 || count($snapshot['members']) !== 1
            || $snapshot['service']['max_parallel'] !== 1
            || ($snapshot['members'][0]['id'] ?? null) !== $member || ($slot['member_id'] ?? null) !== $member
            || ($set['provider'] ?? null) !== 'aliyun' || ($slot['type'] ?? null) !== 'A' || ($slot['line'] ?? null) !== 'default')
            throw new CloudException('managed_dns_single_a_required');
        return $set;
    }

    private function singleRecord(array $rows): array
    {
        $record = $rows[0] ?? [];
        if (count($rows) !== 1 || ($record['type'] ?? null) !== 'A' || ($record['line'] ?? null) !== 'default'
            || ($record['locked'] ?? true) || ($record['proxied'] ?? true))
            throw new CloudException('managed_dns_single_a_required');
        return $record;
    }

    private function assertNoLegacyWriter(string $hostname): void
    {
        if (Schema::hasTable('v2_machine_dns_binding')
            && MachineDnsBinding::query()->useWritePdo()->where('hostname', $hostname)->where('enabled', true)->exists())
            throw new CloudException('legacy_dns_writer_active');
    }
}
