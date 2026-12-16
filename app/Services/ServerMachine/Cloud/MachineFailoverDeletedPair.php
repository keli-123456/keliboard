<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Models\MachineDnsTransition;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverDnsRun as DnsRun;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverRuntime as Runtime;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/** Reconcile externally deleted instances. No provider write or queue dispatch belongs here. */
final class MachineFailoverDeletedPair
{
    private const LEGACY_ORIGIN = 'managed_pair_absent_v1';
    private const ORIGIN = 'managed_pair_absent_v2';

    public function __construct(private MachineFailoverServiceRegistry $registry, private MachineFailoverManagedDns $dns,
        private MachineCloudService $cloud, private MachineFailoverNativeBridge $bridge) {}

    public function reconcile(string $execution, string $source, string $candidate, int $admin, bool $apply = false): array
    {
        if (!Str::isUuid($execution) || $source === $candidate || !self::possibleId($source) || !self::possibleId($candidate))
            throw new CloudException('invalid_resource');
        $this->registry->actor($admin);
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $args = [$execution, $source, $candidate, $admin];
        $prior = Grant::query()->useWritePdo()->where('execution_id', $execution)->first();
        if ($prior && $prior->admin_id === $admin && $prior->released_at && $prior->writer_slot === null
            && in_array($prior->closure_receipt['origin'] ?? null, [self::ORIGIN, self::LEGACY_ORIGIN], true)
            && ($prior->closure_receipt['ids'] ?? null) === [$source, $candidate]) return ['state' => 'closed', 'absence_reads' => 2];
        $first = $this->context(...$args);
        $authority = $this->observe($first);
        $at = now()->timestamp;
        Sleep::sleep(10);
        // Never hold a DB transaction open while waiting for the second provider observation.
        $finish = function () use ($first, $args, $at, $admin, $apply, $authority) {
            $current = $this->context(...$args);
            if ($current['hash'] !== $first['hash']) $this->changed();
            if ($this->observe($current, $authority) !== $authority) $this->changed();
            $end = now()->timestamp;
            if ($end - $at < 10 || $end - $at > 60) $this->changed();
            if (!$apply) return ['state' => 'verified', 'absence_reads' => 2];
            DB::transaction(function () use ($args, $current, $at, $end, $admin, $authority) {
                $c = $this->context(...[...$args, true]);
                if ($c['hash'] !== $current['hash'] || now()->timestamp - $end > 10) $this->changed();
                $receipt = ['origin' => self::ORIGIN, 'ids' => $c['ids'], 'read_at' => [$at, $end], 'authority' => $authority,
                    'source_hash' => MachineFailoverHandoverEvidence::hash($c['pin']), 'member_id' => $c['member']->member_id,
                    'result' => 'source_and_candidate_confirmed_absent', 'dns_baseline' => $c['grant']->stop_receipt['baseline_sha256'],
                    'attempt_id' => $c['attempt']->id, 'previous_task_status' => $c['task']->status];
                // Keep the original DNS origin and its historical identity until an explicit new cutover.
                $c['sourceTask']->fill(['evidence' => array_merge($c['sourceTask']->evidence ?? [], ['absent_grant' => $c['grant']->id])])->save();
                foreach ([$c['owner'], $c['next']] as $instance) $instance->fill(['status' => 'absent'])->save();
                foreach ([$c['oldResource'], $c['resource']] as $resource) $resource->fill(['status' => 'missing'])->save();
                $c['task']->fill(['status' => 'cancelled', 'reason' => 'external_absence_confirmed', 'finished_at' => $end])->save();
                $c['attempt']->fill(['status' => 'released'])->save();
                $c['grant']->fill(['writer_slot' => null, 'released_at' => $end, 'released_by' => $admin, 'closure_receipt' => $receipt])->save();
            });
            return ['state' => 'closed', 'absence_reads' => 2];
        };
        return $apply ? $this->registry->locked($finish) : $finish();
    }

    public static function absentReceipt(Task $task, array $pin): Grant
    {
        $id = $task->evidence['absent_grant'] ?? null;
        $grant = is_string($id) ? Grant::query()->useWritePdo()->find($id) : null;
        if (!$grant?->released_at || $grant->writer_slot !== null || !is_string($grant->stop_receipt['managed_record_id'] ?? null)
            || !in_array($grant->closure_receipt['origin'] ?? null, [self::ORIGIN, self::LEGACY_ORIGIN], true)
            || ($grant->closure_receipt['ids'][0] ?? null) !== $task->external_id
            || ($grant->closure_receipt['source_hash'] ?? null) !== MachineFailoverHandoverEvidence::hash($pin))
            throw new CloudException('native_source_identity_changed');
        return $grant;
    }

    // A reconciled pair may span two cloud accounts. Match each side to its
    // own task and inventory row, never discard an ID from a sibling account.
    public static function absentResource(Task $task, ?Attempt $attempt): ?int
    {
        $source = isset($task->evidence['absent_grant']);
        if (!$source && ($task->status !== 'cancelled' || $task->reason !== 'external_absence_confirmed'
            || $attempt?->status !== 'released')) return null;
        $owner = Instance::query()->where('task_id', $task->id)->where('status','absent')->first();
        if (!$owner || $owner->installation_id !== $task->installation_id) return null;
        $resource = Resource::find($owner->resource_id);
        if (!$resource || $resource->status !== 'missing' || $resource->active_task_id
            || $resource->account_id !== $task->account_id || $resource->external_id !== $task->external_id
            || $resource->provider_created_at !== $task->provider_created_at) return null;
        $step = $source ? null : Member::find($attempt->execution_member_id);
        $grant = $source ? Grant::find($task->evidence['absent_grant'])
            : ($step ? Grant::where('execution_id', $step->execution_id)->first() : null);
        $receipt = $grant?->closure_receipt;
        $reads = $receipt['read_at'] ?? null;
        if (!$grant?->released_at || $grant->writer_slot !== null
            || !in_array($receipt['origin'] ?? null, [self::ORIGIN, self::LEGACY_ORIGIN], true)
            || ($receipt['result'] ?? null) !== 'source_and_candidate_confirmed_absent'
            || ($receipt['ids'][$source ? 0 : 1] ?? null) !== $task->external_id
            || !isset($receipt['dns_baseline']) || $receipt['dns_baseline'] !== ($grant->stop_receipt['baseline_sha256'] ?? null)
            || !is_array($reads) || count($reads) !== 2 || !is_int($reads[0] ?? null) || !is_int($reads[1] ?? null)
            || $reads[1] - $reads[0] < 10 || $reads[1] - $reads[0] > 60 || $grant->released_at !== $reads[1]) return null;
        $step ??= Member::where('execution_id', $grant->execution_id)->where('member_id', $receipt['member_id'] ?? null)->first();
        if (!$step || $step->attempt_id !== ($receipt['attempt_id'] ?? null)) return null;
        if ($source) {
            if (($step->payload['source_instance_id'] ?? null) !== $owner->id) return null;
        } elseif ($step->attempt_id !== $attempt->id || !app(MachineFailoverNativeBridge::class)->bindingCurrent($attempt, $task)) return null;
        return $resource->id;
    }

    private static function possibleId(string $id): bool
    {
        return MachineProvisionProviders::validInstanceId('digitalocean', $id) || MachineProvisionProviders::validInstanceId('vultr', $id);
    }

    private function observe(array $c, array $prior = []): array
    {
        $pins = [];
        foreach ($c['ids'] as $index => $id) {
            $account = $c['accounts'][$index];
            $pins[] = $account->provider === 'linode'
                ? app(LinodeFailoverCostClient::class)->deletedPairAuthority($account, $c['bindings'][$index])
                : app(MachineCloudDeletionProof::class)->event($account, $index === 0 ? $c['sourceTask'] : $c['task'],
                    $prior[$index] ?? null);
            $this->requireInstanceMissing($c['accounts'][$index], $id);
        }
        if ($c['accounts'][0]->provider === 'linode' && $c['accounts'][0]->id === $c['accounts'][1]->id && $pins[0] !== $pins[1]) $this->changed();
        $review = $this->dns->review($c['grant']->only(['service_id', 'service_revision', 'context_hash']), $c['member']->member_id);
        if (!MachineIntentJson::same($c['binding']->payload['pin'], $review['pin'])
            || ($c['grant']->stop_receipt['baseline_sha256'] ?? null) !== $review['baseline_sha256']) $this->changed();
        return $pins;
    }

    public function recheckSource(Account $account, Task $sourceTask, array $pin): void
    {
        $receipt = self::absentReceipt($sourceTask, $pin)->closure_receipt;
        $client = app(LinodeFailoverCostClient::class);
        if ($receipt['origin'] === self::LEGACY_ORIGIN) {
            if ($account->provider !== 'linode' || !$client->authority($account)) throw new CloudException('provider_scope_unverified');
        } else {
            $binding = app(MachineCloudCredentialHealth::class)->deletedPairBinding($account);
            $prior = $receipt['authority'][0] ?? null;
            if ($account->provider === 'linode') {
                if ($prior !== $client->deletedPairAuthority($account, $binding)) $this->changed();
            } elseif (!is_array($prior) || !MachineIntentJson::same($prior, app(MachineCloudDeletionProof::class)
                ->event($account, $sourceTask, $prior))) $this->changed();
        }
        $this->requireInstanceMissing($account, $sourceTask->external_id);
    }

    private function requireInstanceMissing(Account $account, string $id): void
    {
        try { $this->cloud->provider($account)->instance($account, $id); }
        catch (CloudRequestFailure $e) {
            if (($e->decision['http_status'] ?? null) === 404 && ($e->decision['kind'] ?? null) === 'resource_missing') return;
            throw $e;
        }
        throw new CloudException('instance_still_present');
    }

    private function context(string $execution, string $source, string $candidate, int $admin, bool $lock = false): array
    {
        $this->registry->actor($admin);
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $q = fn ($class) => $class::query()->useWritePdo()->when($lock, fn ($q) => $q->lockForUpdate());
        $rt = $q(Runtime::class)->findOrFail($execution);
        $run = $q(Execution::class)->findOrFail($execution);
        $grant = $q(Grant::class)->where('execution_id', $execution)->sole();
        app(MachineFailoverHandover::class)->assertOriginal($grant, $run);
        if ($run->status !== 'needs_review' || $rt->state !== 'finished' || $rt->lease_until || $rt->ticket_hash || $rt->stop_requested_at
            || $run->admin_id !== $admin || $grant->admin_id !== $admin || !MachineFailoverPool::valid($grant)
            || $grant->released_at || $grant->revoked_at || $grant->closure_receipt !== null || $grant->expires_at > now()->timestamp
            || !MachineFailoverOperatorPermit::issuedForOperator($grant)
            || $q(Execution::class)->where('service_id', $run->service_id)->where('status', 'running')->exists()) $this->changed();
        $snapshot = $this->registry->snapshot($run->service_id, $run->service_revision);
        $member = $q(Member::class)->where('execution_id', $execution)->sole();
        $attempt = $q(Attempt::class)->where('execution_member_id', $member->id)->sole();
        $binding = $this->dns->forGrant($grant);
        if (!$binding || $member->phase !== 'needs_review' || ($member->payload['agent_only'] ?? false) !== true
            || ($member->payload['planned'] ?? false) !== true || $attempt->ordinal !== 1 || $attempt->status !== 'dispatched'
            || $attempt->id !== $member->attempt_id || !empty($attempt->payload['dns_set_runs']) || isset($attempt->payload['transition_id'])) $this->changed();
        $this->dns->assertCurrent($binding, $snapshot, $admin, $member->member_id, initiating: true);
        $set = $snapshot['dns_sets'][0];
        if ($q(DnsRun::class)->where('request_key', MachineNativeDnsAdmission::requestKey($attempt->id, $set['id']))->exists()
            || $q(MachineDnsTransition::class)->where('request_key', $this->bridge->dnsRequestKey($attempt, $admin))->exists()) $this->changed();
        $task = $q(Task::class)->findOrFail($attempt->task_id);
        $owner = $q(Instance::class)->findOrFail($member->payload['source_instance_id']);
        $sourceTask = $q(Task::class)->findOrFail($owner->task_id);
        $oldResource = $q(Resource::class)->findOrFail($owner->resource_id);
        $pin = app(MachineNativeDnsAdmission::class)->sourceForMember($member);
        $next = $q(Instance::class)->where('task_id', $task->id)->sole();
        $resource = $q(Resource::class)->findOrFail($next->resource_id);
        $account = $q(Account::class)->findOrFail($task->account_id);
        $sourceAccount = $q(Account::class)->findOrFail($sourceTask->account_id);
        $accounts = [$sourceAccount, $account];
        if ($owner->status !== 'active' || $sourceTask->external_id !== $source || $task->external_id !== $candidate
            || !MachineProvisionProviders::validInstanceId($account->provider, $candidate)
            || !MachineProvisionProviders::validInstanceId($sourceAccount->provider, $source)
            || ($task->payload['plan']['provider'] ?? 'linode') !== $account->provider
            || $oldResource->provider !== $sourceAccount->provider || $oldResource->external_id !== $source
            || $oldResource->provider_created_at !== $sourceTask->provider_created_at
            || $oldResource->account_id !== $sourceAccount->id || $sourceAccount->revision !== $sourceTask->account_revision
            || $task->account_revision !== $account->revision || !MachineFailoverAgentOnly::unbound($task->machine_id)
            || $task->admin_id !== $admin || !$task->dispatched_at || $task->status !== 'awaiting_acceptance'
            || $task->request_key !== hash('sha256', $admin . ':' . $attempt->request_id)
            || ($task->evidence['dns_changed'] ?? null) !== false || ($task->evidence['old_resources_changed'] ?? null) !== false
            || $task->machine_id !== $sourceTask->machine_id || $task->installation_id === $sourceTask->installation_id
            || !$this->bridge->bindingCurrent($attempt, $task) || $next->policy_id !== $owner->policy_id
            || $next->policy_revision !== $owner->policy_revision || $next->active_policy_id !== null || $next->status !== 'ready'
            || $next->installation_id !== $task->installation_id || $resource->installation_id !== $task->installation_id
            || $resource->external_id !== $candidate || $resource->account_id !== $account->id || $resource->provider !== $account->provider
            || $resource->provider_created_at !== $task->provider_created_at || $resource->machine_id !== $task->machine_id
            || $resource->active_task_id || $resource->armed || $resource->auto_boot
            || $resource->machine_authority !== $task->machine_authority || $oldResource->id === $resource->id) $this->changed();
        $ids = [$source, $candidate];
        $health = app(MachineCloudCredentialHealth::class);
        $bindings = array_map(fn ($a) => $health->deletedPairBinding($a, $lock), $accounts);
        $hash = MachineFailoverHandoverEvidence::hash([$ids, $pin, $grant->id, $grant->context_hash, $binding->proof_hash,
            $rt->generation, $attempt->id, $member->id, $task->id, $next->id, $resource->id, $account->revision, $task->installation_id,
            $sourceAccount->id, $sourceAccount->revision, $sourceTask->provider_created_at, $task->provider_created_at, $bindings]);
        return compact('ids', 'hash', 'pin', 'member', 'attempt', 'grant', 'binding', 'task', 'owner', 'sourceTask',
            'oldResource', 'next', 'resource', 'accounts', 'bindings');
    }

    private function changed(): never { throw new CloudException('deleted_pair_scope_changed'); }
}
