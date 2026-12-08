<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Models\MachineDnsBinding;
use App\Models\MachineDnsTransition;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverDnsRun as DnsRun;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverRuntime as Runtime;
use App\Models\MachineOwnedDns;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask as Task;
use App\Models\Server;
use App\Services\Node\NodeMachineBinding;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Recovery for an unadmitted candidate, not permission to advance a stopped execution. */
final class MachineFailoverStoppedCandidateCleanup
{
    public const KEY = 'stopped_candidate_cleanup';
    private const ORIGIN = 'stopped_candidate_cleanup_v1';
    private const GAP = 10;
    private const MAX_READ_GAP = 60;

    public function __construct(private MachineFailoverServiceRegistry $registry, private MachineFailoverHandover $handover,
        private MachineFailoverManagedDns $dns, private MachineCandidateCleanupClient $client) {}

    public function review(string $execution, string $instance, int $admin): array
    {
        $this->input($execution, $instance, $admin);
        if ($receipt = $this->closed($execution, $instance, $admin)) return $receipt;
        $context = $this->context($execution, $instance, $admin);
        $this->verifyDns($context);
        $cloud = $this->client->inspect($context['task']);
        if ($cloud === null) $this->absenceProof($context);
        return ['state' => 'reviewed', 'instance_id' => $instance, 'present' => $cloud !== null,
            'dns_unchanged' => true, 'delete_already_requested' => $context['journal']['delete_at'] !== null];
    }

    public function advance(string $execution, string $instance, int $admin): array
    {
        $this->input($execution, $instance, $admin);
        // The account lock is taken before the cleanup client's identity lock.
        return $this->registry->locked(function () use ($execution, $instance, $admin) {
            if ($receipt = $this->closed($execution, $instance, $admin)) return $receipt;
            $context = $this->context($execution, $instance, $admin);
            $key = 'machine-cloud:account:' . $context['task']->account_id;
            $lock = class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::lock($key, 120) : Cache::lock($key, 120);
            return $lock->block(2, fn () => $this->step($this->checked($context)));
        });
    }

    private function step(array $context): array
    {
        $journal = $context['journal'];
        if ($journal['blocked']) throw new CloudException('stopped_candidate_presence_conflict');
        if ($journal['next_check_at'] > $this->clock()) return $this->pending($context, $journal);
        $this->verifyDns($context);
        try {
            $cloud = $this->client->inspect($context['task']);
        } catch (CloudRequestFailure $error) {
            // A transport failure or non-404 cannot corroborate an absence.
            if ($journal['delete_at'] === null && !$journal['seen_absent']) throw $error;
            $journal['absent_at'] = [];
            $journal['next_check_at'] = $this->clock() + self::GAP;
            $this->persist($context, $journal);
            return $this->pending($context, $journal);
        }
        if ($cloud !== null && $journal['delete_at'] === null && !$journal['seen_absent']) return $this->dispatch($context);
        if ($cloud !== null) {
            $journal['blocked'] = $journal['delete_at'] === null;
            $journal['absent_at'] = [];
        } else {
            $proof = $this->absenceProof($context);
            if ($proof !== null) $journal['destruction'] = $proof;
            $journal['seen_absent'] = true;
            $now = $this->clock();
            if (($journal['absent_at'][0] ?? $now) < $now - self::MAX_READ_GAP) $journal['absent_at'] = [];
            $journal['absent_at'][] = $now;
        }
        $journal['next_check_at'] = $this->clock() + self::GAP;
        $finished = count($journal['absent_at']) === 2;
        if ($finished) $this->verifyDns($context);
        $this->persist($context, $journal, $finished);
        if ($journal['blocked']) throw new CloudException('stopped_candidate_presence_conflict');
        return $finished ? ['state' => 'closed', 'instance_id' => $context['task']->external_id, 'absence_reads' => 2]
            : $this->pending($context, $journal);
    }

    private function dispatch(array $context): array
    {
        $journal = $context['journal'];
        $sent = false;
        try {
            $this->client->delete($context['task'], function () use ($context, &$journal, &$sent) {
                $this->verifyDns($this->checked($context));
                $journal['delete_at'] = $this->clock();
                $journal['next_check_at'] = $this->clock() + self::GAP;
                $this->persist($context, $journal);
                $sent = true;
            }, function (Account $account) use ($context, &$journal) {
                if ($account->provider === 'linode') return;
                $previous = array_replace($context, ['journal' => $journal]);
                $journal['delete_ack_scope'] = app(MachineCloudDeletionProof::class)->scope($account, $context['task']);
                $this->persist($previous, $journal);
            });
        } catch (CloudRequestFailure $error) {
            if (!$sent) throw $error;
            // The durable intent already exists. The next invocation only reads this exact instance.
        }
        return $this->pending($context, $journal);
    }

    private function context(string $execution, string $instance, int $admin, bool $lock = false): array
    {
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $query = fn (string $model) => $model::query()->useWritePdo()->when($lock, fn ($q) => $q->lockForUpdate());
        $runtime = $query(Runtime::class)->find($execution);
        $grant = $query(Grant::class)->where('execution_id', $execution)->first();
        $run = $query(Execution::class)->find($execution);
        $this->handover->stoppedOriginal($execution, $admin);
        if (!$runtime || $runtime->state !== 'stopped' || !$run || $run->status !== 'stopped'
            || $grant?->admin_id !== $admin || !MachineFailoverOperatorPermit::issuedForOperator($grant)
            || !isset($grant->stop_receipt['manual_attestation_sha256'])) $this->changed();
        $binding = $this->dns->forGrant($grant);
        if (!$binding || $binding->active_service_id !== $run->service_id) $this->changed();
        $snapshot = $this->registry->snapshot($run->service_id, $run->service_revision);
        $member = $query(Member::class)->where('execution_id', $execution)->sole();
        if ($member->phase !== 'retained' || ($member->payload['agent_only'] ?? false) !== true
            || ($member->payload['planned'] ?? false) !== true) $this->changed();
        $this->dns->assertCurrent($binding, $snapshot, $admin, $member->member_id, initiating: true);
        $attempt = $query(Attempt::class)->where('execution_member_id', $member->id)->sole();
        $task = $attempt->task_id ? $query(Task::class)->find($attempt->task_id) : null;
        if (!$task || $task->external_id !== $instance || $task->admin_id !== $admin || !$task->dispatched_at
            || $task->status !== 'needs_review' || $task->reason !== 'native_stop_requested'
            || $attempt->id !== $member->attempt_id || $attempt->ordinal !== 1 || $attempt->status !== 'retained'
            || !app(MachineFailoverNativeBridge::class)->bindingCurrent($attempt, $task)
            || $task->request_key !== hash('sha256', $admin . ':' . $attempt->request_id)
            || array_intersect(['instance_id','transition_id','candidate_retry'], array_keys($attempt->payload))
            || !empty($attempt->payload['dns_set_runs'])) $this->changed();

        $account = $query(Account::class)->find($task->account_id);
        if (!$account || !MachineProvisionProviders::validInstanceId($account->provider, $instance)
            || ($task->payload['plan']['provider'] ?? 'linode') !== $account->provider
            || $account->revision !== $task->account_revision) $this->changed();
        $source = app(MachineNativeDnsAdmission::class)->sourceForMember($member);
        $addresses = $task->public_ips ?? [];
        if (!$addresses || $source['task']['machine_id'] !== $task->machine_id
            || $source['task']['external_id'] === $instance || $source['instance']['installation_id'] === $task->installation_id
            || array_intersect($addresses, $source['addresses'])) $this->changed();
        $set = $snapshot['dns_sets'][0];
        if (DnsRun::query()->useWritePdo()->where('request_key', MachineNativeDnsAdmission::requestKey($attempt->id, $set['id']))->exists()
            || MachineDnsTransition::query()->useWritePdo()->where('request_key',
                app(MachineFailoverNativeBridge::class)->dnsRequestKey($attempt, $admin))->exists()
            || !MachineFailoverAgentOnly::unbound($task->machine_id)
            || NodeMachineBinding::query($task->machine_id)->useWritePdo()->exists()
            || Server::query()->useWritePdo()->whereIn('host', [...$addresses, $set['hostname']])->exists()
            || MachineOwnedInstance::query()->useWritePdo()->where('task_id', $task->id)->orWhere('installation_id', $task->installation_id)
                ->orWhereIn('ip', $addresses)->exists()
            || Resource::query()->useWritePdo()->where('provider', $account->provider)->where('external_id', $instance)->exists()
            || Task::query()->useWritePdo()->where('external_id', $instance)->whereKeyNot($task->id)->exists()
            || MachineOwnedDns::query()->useWritePdo()->whereIn('ip', $addresses)->exists()
            || MachineDnsBinding::query()->useWritePdo()->where('enabled', true)
                ->where(fn ($q) => $q->where('installation_id', $task->installation_id)->orWhereIn('last_ip', $addresses))->exists()) $this->changed();

        $identity = MachineFailoverHandoverEvidence::hash([$grant->id, $binding->id, $binding->proof_hash, $grant->context_hash,
            $runtime->generation, $member->id, $attempt->id, $task->getRawOriginal(), $source]);
        $journal = $attempt->payload[self::KEY] ?? ['schema' => 1, 'identity' => $identity, 'delete_at' => null,
            'absent_at' => [], 'seen_absent' => false, 'next_check_at' => 0, 'blocked' => false];
        if (($journal['schema'] ?? null) !== 1 || ($journal['identity'] ?? null) !== $identity
            || !array_key_exists('delete_at', $journal) || !is_array($journal['absent_at'] ?? null)
            || !array_is_list($journal['absent_at']) || count($journal['absent_at']) > 1
            || ($journal['delete_at'] !== null && !$this->journalTime($journal['delete_at'], $task->dispatched_at))
            || !is_bool($journal['seen_absent'] ?? null) || !is_int($journal['next_check_at'] ?? null)
            || !is_bool($journal['blocked'] ?? null)
            || ($journal['absent_at'] && (!$journal['seen_absent'] || !$this->journalTime($journal['absent_at'][0], $task->dispatched_at)
                || $journal['next_check_at'] < $journal['absent_at'][0] + self::GAP))) $this->changed();
        return compact('run', 'runtime', 'grant', 'binding', 'member', 'attempt', 'task', 'account', 'admin', 'identity', 'journal');
    }

    private function absenceProof(array $context): ?array
    {
        $account = $context['account'];
        if ($account->provider === 'linode') return null;
        $proof = app(MachineCloudDeletionProof::class);
        $ack = $context['journal']['delete_ack_scope'] ?? null;
        if ($ack !== null) {
            if ($context['journal']['delete_at'] === null || $ack !== $proof->scope($account, $context['task'])) $this->changed();
            return null;
        }
        $prior = $context['journal']['destruction'] ?? null;
        if ($prior !== null && !is_array($prior)) $this->changed();
        app(MachineCloudCredentialHealth::class)->deletedPairBinding($account);
        return $proof->event($account, $context['task'], $prior);
    }

    private function verifyDns(array $context): void
    {
        $grant = $context['grant'];
        $review = $this->dns->review($grant->only(['service_id', 'service_revision', 'context_hash']), $context['member']->member_id);
        if (!MachineIntentJson::same($context['binding']->payload['pin'], $review['pin'])
            || ($grant->stop_receipt['baseline_sha256'] ?? null) !== $review['baseline_sha256']) $this->changed();
    }

    private function checked(array $previous, bool $lock = false): array
    {
        $context = $this->context($previous['run']->id, $previous['task']->external_id, $previous['admin'], $lock);
        if ($context['identity'] !== $previous['identity'] || !MachineIntentJson::same($context['journal'], $previous['journal']))
            $this->changed();
        return $context;
    }

    private function persist(array $previous, array $journal, bool $finished = false): void
    {
        DB::transaction(function () use ($previous, $journal, $finished) {
            ['attempt' => $attempt, 'task' => $task, 'grant' => $grant] = $this->checked($previous, true);
            $payload = $attempt->payload;
            $payload[self::KEY] = $journal;
            $attempt->payload = $payload;
            if ($finished) {
                [$first, $second] = $journal['absent_at'];
                if ($second - $first < self::GAP || $this->clock() - $second > self::GAP) $this->changed();
                $attempt->status = 'released';
                $task->fill(['status' => 'cancelled', 'reason' => 'stopped_candidate_absent', 'finished_at' => $this->clock()])->save();
                $grant->fill(['writer_slot' => null, 'released_at' => $this->clock(), 'released_by' => $previous['admin'],
                    'closure_receipt' => ['origin' => self::ORIGIN, 'result' => 'candidate_confirmed_absent',
                        'instance_id' => $task->external_id, 'absence_reads' => 2,
                        'journal_sha256' => MachineFailoverHandoverEvidence::hash($journal)]])->save();
            }
            $attempt->save();
        });
    }

    // The conflict cache can still contain the installation after the writer slot is released.
    // This proof identifies a retired reporter only; it cannot authorize a report or another DELETE.
    public static function confirmedRelease(Execution $run, Member $member, Attempt $attempt, Task $task, int $now): bool
    {
        if ($attempt->status !== 'released' || $task->status !== 'cancelled' || $task->reason !== 'stopped_candidate_absent'
            || $attempt->task_id !== $task->id || $attempt->execution_member_id !== $member->id || $member->execution_id !== $run->id
            || $task->request_key !== hash('sha256', $run->admin_id . ':' . $attempt->request_id)
            || !$task->external_id || !$task->dispatched_at || $task->admin_id !== $run->admin_id
            || !in_array($run->status, ['stopped', 'needs_review'], true)
            || !MachineFailoverOperatorPermit::matches($run)
            || ($member->payload['agent_only'] ?? false) !== true || ($member->payload['planned'] ?? false) !== true
            || !app(MachineFailoverNativeBridge::class)->bindingCurrent($attempt, $task)) return false;

        $grant = Grant::query()->useWritePdo()->find($run->payload['handover_grant_id'] ?? null);
        if (!$grant || $grant->execution_id !== $run->id || $grant->service_id !== $run->service_id
            || $grant->service_revision !== $run->service_revision || $grant->context_hash !== $run->context_hash
            || $grant->writer_slot !== null || !$grant->released_at || $grant->released_at > $now || $grant->released_by !== $run->admin_id
            || $grant->admin_id !== $run->admin_id || !MachineFailoverOperatorPermit::issuedForOperator($grant)) return false;

        $receipt = $grant->closure_receipt;
        $journal = $attempt->payload[self::KEY] ?? [];
        $reads = $journal['absent_at'] ?? null;
        $delete = $journal['delete_at'] ?? null;
        return ($receipt['origin'] ?? null) === self::ORIGIN && ($receipt['result'] ?? null) === 'candidate_confirmed_absent'
            && ($receipt['instance_id'] ?? null) === $task->external_id && ($receipt['absence_reads'] ?? null) === 2
            && ($journal['schema'] ?? null) === 1 && ($journal['blocked'] ?? null) === false && ($journal['seen_absent'] ?? null) === true
            && is_array($reads) && array_is_list($reads) && count($reads) === 2 && is_int($reads[0]) && is_int($reads[1])
            && $reads[0] >= $task->dispatched_at && $reads[1] - $reads[0] >= self::GAP && $reads[1] - $reads[0] <= self::MAX_READ_GAP
            && array_key_exists('delete_at', $journal)
            && ($delete === null || (is_int($delete) && $delete >= $task->dispatched_at && $delete <= $reads[0]))
            && $reads[1] <= $task->finished_at && $grant->released_at >= $task->finished_at
            && ($receipt['journal_sha256'] ?? null) === MachineFailoverHandoverEvidence::hash($journal);
    }

    private function closed(string $execution, string $instance, int $admin): ?array
    {
        $grant = Grant::query()->useWritePdo()->where('execution_id', $execution)->first();
        if ($grant?->admin_id !== $admin || $grant->released_at === null || $grant->writer_slot !== null
            || ($grant->closure_receipt['origin'] ?? null) !== self::ORIGIN
            || ($grant->closure_receipt['instance_id'] ?? null) !== $instance) return null;
        return ['state' => 'closed', 'instance_id' => $instance, 'absence_reads' => 2];
    }

    private function pending(array $context, array $journal): array
    {
        return ['state' => 'awaiting_absence', 'instance_id' => $context['task']->external_id,
            'absence_reads' => count($journal['absent_at']), 'next_check_at' => $journal['next_check_at']];
    }

    private function input(string $execution, string $instance, int $admin): void
    {
        if (!Str::isUuid($execution) || (!MachineProvisionProviders::validInstanceId('digitalocean', $instance)
            && !MachineProvisionProviders::validInstanceId('vultr', $instance)))
            throw new CloudException('stopped_candidate_invalid_scope');
        $this->registry->actor($admin);
    }

    private function changed(): never
    {
        throw new CloudException('stopped_candidate_scope_changed');
    }

    private function clock(): int { return now()->getTimestamp(); }

    private function journalTime(mixed $value, int $since): bool
    {
        return is_int($value) && $value >= $since && $value <= $this->clock();
    }
}
