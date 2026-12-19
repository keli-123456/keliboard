<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Jobs\MachineFailoverFirstInstanceJob;
use App\Jobs\MachineFailoverServiceAutoCheckJob;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverHandoverGrant;
use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverObservation;
use App\Models\MachineFailoverPlan;
use App\Models\MachineFailoverPolicy;
use App\Models\MachineFailoverService;
use App\Models\MachineProvisionTask;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverServiceAuto
{
    public const TABLE = 'v2_machine_failover_service_auto';
    public const NEW_INTERVAL = 60;
    public const LEGACY_INTERVAL = 5;
    private const SCAN_LEASE = 180;

    public static function readiness(array $automatic, bool $consumer, int $now): array
    {
        $reason = $automatic['blocker'];
        if (!$automatic['enabled']) return ['state' => 'off', 'reason' => null];
        if (!$consumer) return ['state' => 'attention', 'reason' => 'runner_disabled'];
        if (isset($automatic['next_check_at']) && $automatic['next_check_at'] > 0
            && $automatic['next_check_at'] + self::SCAN_LEASE < $now)
            return ['state' => 'attention', 'reason' => 'scan_overdue'];
        if ($reason) return ['state' => self::transient($reason) ? 'waiting' : 'attention', 'reason' => $reason];
        $last = array_key_exists('last_decision_at', $automatic) ? $automatic['last_decision_at'] : ($automatic['last_checked_at'] ?? null);
        return ['state' => !$last ? 'pending' : 'checked', 'reason' => null];
    }

    public function __construct(private MachineFailoverServiceRegistry $registry) {}

    public function available(): bool { return Schema::hasTable(self::TABLE); }

    public function timingAvailable(): bool { return Schema::hasColumn(self::TABLE, 'last_checked_at'); }

    public static function present(?object $row, bool $timing = false): array
    {
        return ['enabled' => (bool) ($row->enabled ?? false), 'generation' => (int) ($row->generation ?? 0),
            'blocker' => $row->blocker ?? null] + (!$timing ? [] : [
                'interval_seconds' => (int) ($row->check_interval_seconds ?? self::LEGACY_INTERVAL),
                'last_checked_at' => isset($row->last_checked_at) ? (int) $row->last_checked_at : null,
                ...($row && property_exists($row, 'last_decision_at')
                    ? ['last_decision_at' => isset($row->last_decision_at) ? (int) $row->last_decision_at : null] : []),
                'scan_state' => !empty($row->enabled) && isset($row->scan_due_at) && $row->next_check_at > now()->timestamp
                    ? (isset($row->scan_ticket) ? 'queued' : 'scanning') : null,
                'next_check_at' => empty($row->enabled) ? null : (int) ($row->scan_due_at ?? $row->next_check_at),
            ]);
    }

    public function initialize(int $id, int $revision, int $admin, int $interval = self::NEW_INTERVAL): void
    {
        DB::table(self::TABLE)->insert(['service_id' => $id, 'enabled' => false, 'generation' => 0,
            'service_revision' => $revision, 'admin_id' => $admin, 'changed_at' => now()->timestamp, 'check_interval_seconds' => $interval]);
    }

    public function interval(int $service, int $revision, int $generation, int $expected, int $seconds, int $admin): array
    {
        $this->registry->actor($admin);
        if (!$this->timingAvailable()) throw new CloudException('migration_required');
        if ($seconds < self::NEW_INTERVAL || $seconds > 86400) throw new CloudException('invalid_check_interval');
        return $this->registry->locked(fn () => DB::transaction(function () use ($service, $revision, $generation, $expected, $seconds, $admin) {
            $this->registry->actor($admin);
            $current = MachineFailoverService::query()->lockForUpdate()->findOrFail($service);
            $query = DB::table(self::TABLE)->where('service_id', $service);
            $row = (clone $query)->lockForUpdate()->first();
            if ($current->revision !== $revision || (int) ($row->generation ?? 0) !== $generation ||
                (int) ($row->check_interval_seconds ?? self::LEGACY_INTERVAL) !== $expected) throw new CloudException('config_changed');
            if (!$row) $this->initialize($service, $revision, $admin, $seconds);
            else {
                $update = ['check_interval_seconds' => $seconds];
                // A claimed ticket owns next_check_at until it finishes or its lease expires.
                if ($row->enabled && $row->last_checked_at && $row->scan_due_at === null && $row->scan_ticket === null)
                    $update['next_check_at'] = $row->last_checked_at + $seconds;
                $query->update($update);
            }
            return self::present($query->first(), true);
        }));
    }

    // This is a read of an existing authority, never a request to issue one.
    // Recheck the same inputs under the start lock; a scan is not a permit.
    public function replacementAuthority(array $snapshot, int $admin, ?string $bindingId, bool $initiating = false): array
    {
        $service = $snapshot['service']['id'];
        $managed = app(MachineFailoverManagedDns::class);
        $binding = $managed->find($service);
        if ($binding?->id !== $bindingId) throw new CloudException('managed_dns_scope_changed');
        if (!$binding) {
            if (!Schema::hasTable(MachineFailoverHandoverGrant::TABLE)) throw new CloudException('handover_not_authorized');
            [$grant, $release] = app(MachineFailoverOperator::class)->grant($service, $snapshot['service']['revision'],
                $admin, $this->registry->fingerprint($snapshot));
            return [null, $grant, $release];
        }
        $managed->assertCurrent($binding, $snapshot, $admin, $binding->payload['pin']['member_id'], initiating: $initiating);
        // Enabling monitoring must still allow the sync worker to settle outstanding receipts.
        if (!$initiating) MachineFailoverMemberDns::assertAnchorReady($snapshot,$binding->payload['pin']);
        return [$binding, null, null];
    }

    public function configure(int $service, int $revision, int $generation, bool $enabled, int $admin, ?string $firstConfirmation = null): array
    {
        $this->registry->actor($admin);
        if (!$this->available()) throw new CloudException('migration_required');
        return $this->registry->locked(fn () => DB::transaction(function () use ($service, $revision, $generation, $enabled, $admin, $firstConfirmation) {
            $this->registry->actor($admin);
            $current = MachineFailoverService::query()->lockForUpdate()->findOrFail($service);
            $query = DB::table(self::TABLE)->where('service_id', $service);
            $row = $query->lockForUpdate()->first();
            if ($current->revision !== $revision || (int) ($row->generation ?? 0) !== $generation)
                throw new CloudException('config_changed');
            $timing = $this->timingAvailable();
            if ($firstConfirmation !== null && (!$enabled || !empty($row->enabled))) throw new CloudException('config_changed');
            if ((bool) ($row->enabled ?? false) === $enabled) return self::present($row, $timing);
            $hash = $binding = null;
            if ($enabled) {
                $first = MachineTemplateRebind::entry($current);
                $pending = MachineTemplateRebind::pendingDns($service);
                $proof = $pending ? ($pending->verification['binding_dns']['rebind'] ?? null) : ($first['rebind'] ?? null);
                if (($pending && !$proof) || \App\Models\MachineOwnedInstance::where('status','unbound')
                    ->whereIn('policy_id',MachineFailoverMember::where('service_id',$service)->select('policy_id'))->exists())
                    throw new CloudException('binding_incomplete');
                MachineFailoverOperatorPermit::requireEnabled();
                MachineFailoverOperatorPermit::requireConsumer();
                $snapshot = $this->registry->snapshot($service, $revision);
                $hash = $this->registry->fingerprint($snapshot);
                $binding = app(MachineFailoverManagedDns::class)->find($service);
                $inventory = null;
                if (!$pending && !$binding && !empty($first['rebind']['standalone_first'])
                    && isset($snapshot['dns_sets']) && $proof['context'] !== $hash) {
                    $inventory = MachineTemplateRebind::prepareFirstInventory($current,$snapshot,$admin);
                    $first = $inventory[0];
                    $proof = $first['rebind'];
                }
                if ($pending && $first) MachineTemplateRebind::idleBatch($current,$admin,$binding?->id);
                if ($proof) MachineTemplateRebind::verify($proof,$admin,$hash,$binding?->id);
                if ($binding && $proof) {
                    if ($proof['digest'] !== app(MachineFailoverManagedDns::class)->submissionProof($service,$binding->id,$admin))
                        throw new CloudException('managed_dns_scope_changed');
                } elseif (!$binding && ($first['rebind']['standalone_first'] ?? false))
                    MachineTemplateRebind::review($current,$first,$admin,null,$hash);
                elseif ($enrollment=MachineDnsEnrollmentSync::pending($service)) {
                    if ($binding || $enrollment->admin_id!==$admin || $enrollment->service_revision!==$revision
                        || $enrollment->payload['enrollment']['previous_hash']!==$hash)
                        throw new CloudException('managed_dns_scope_changed');
                } else $this->replacementAuthority($snapshot, $admin, $binding?->id, initiating: true);
                $review = MachineTemplateRebind::confirmBuilds($current,$snapshot,$generation,$admin,$binding?->id,$firstConfirmation);
                if ($review !== null) return ['first_review'=>$review];
                if ($inventory !== null) {
                    $current->pending_members = $inventory;
                    $current->updated_by = $admin;
                    $current->saveOrFail();
                }
            }
            DB::table(self::TABLE)->updateOrInsert(['service_id' => $service], ['enabled' => $enabled, 'admin_id' => $admin,
                'service_revision' => $revision, 'generation' => $generation + 1, 'context_hash' => $hash, 'binding_id' => $binding?->id,
                'changed_at' => now()->timestamp, 'next_check_at' => 0, 'scan_ticket' => null, 'blocker' => null]
                + ($timing ? ['scan_due_at' => null] + ($enabled ? ['last_checked_at' => null] : []) : [])
                + ($enabled && Schema::hasColumn(self::TABLE, 'last_decision_at') ? ['last_decision_at' => null] : []));
            return self::present($query->first(), $timing);
        }));
    }

    // Keep provider work out of the worker heartbeat. A lost scan becomes due again without replaying a creation.
    public function schedule(): void
    {
        if (!$this->available()) return;
        $now = now()->timestamp;
        $due = DB::table(self::TABLE)->useWritePdo()->where('enabled', true)->where('next_check_at', '<=', $now);
        foreach ($due->orderBy('next_check_at')->orderBy('service_id')->limit(10)->get() as $row) {
            $ticket = bin2hex(random_bytes(16));
            if (!DB::table(self::TABLE)->where('service_id', $row->service_id)->where('generation', $row->generation)
                ->where('enabled', true)->where('next_check_at', $row->next_check_at)
                ->where('next_check_at', '<=', $now)->update(['next_check_at' => $now + self::SCAN_LEASE, 'scan_ticket' => $ticket]
                    + (property_exists($row, 'scan_due_at') ? ['scan_due_at' => $row->scan_due_at ?? $row->next_check_at] : []))) continue;
            try {
                MachineFailoverServiceAutoCheckJob::dispatch((int) $row->service_id, (int) $row->generation, $ticket);
            } catch (\Throwable $error) {
                // Even if enqueue succeeded before the reply was lost, invalidate only
                // this unclaimed ticket. A worker that already claimed it owns its lease.
                $row->next_check_at = $now + self::SCAN_LEASE;
                $this->retryScan($row, 'scan_enqueue_failed', $ticket);
                report($error);
            }
        }
        $this->scheduleConfirmations($now);
    }

    // Only lease an already journalled DELETE. This must not run a disabled service's scan.
    private function scheduleConfirmations(int $now): void
    {
        if (!Schema::hasColumn('v2_machine_provision_task', 'next_check_at')) return;
        $waiting = MachineProvisionTask::query()->useWritePdo()->where('status', 'waiting_ipv4_probe')
            ->where('slot', 'like', MachineFailoverPendingSource::SLOT_PREFIX.'%')->whereNotNull('dispatched_at')
            ->where('next_check_at', '<=', $now);
        foreach ((clone $waiting)->select(['id', 'payload', 'next_check_at'])->lazyById(50) as $task) {
            try { $payload = $task->payload; }
            catch (DecryptException $error) { report($error); continue; }
            $journal = $payload['auto_candidate_cleanup'] ?? [];
            if (!isset($journal['delete_dispatched_at']) || ($journal['state'] ?? null) !== 'confirming'
                || ($journal['next_check_at'] ?? 0) > $now || MachineManualChildReplacement::is($payload['pending_source'] ?? [])) continue;
            if ((clone $waiting)->whereKey($task->id)->where('next_check_at', $task->next_check_at)
                ->update(['next_check_at' => $now + MachineCandidateRetry::READBACK_GAP]))
                MachineFailoverFirstInstanceJob::dispatch($task->id, true);
        }
    }

    private function retryScan(object $row, string $reason, ?string $ticket = null): void
    {
        $delay = min(self::LEGACY_INTERVAL, (int) ($row->check_interval_seconds ?? self::LEGACY_INTERVAL));
        $this->leaseScope($row)->where('scan_ticket', $ticket)
            ->update(['blocker' => $reason, 'next_check_at' => now()->timestamp + $delay, 'scan_ticket' => null]
                + (property_exists($row, 'scan_due_at') ? ['scan_due_at' => null] : []));
    }

    private function leaseScope(object $row): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE)->where('service_id', $row->service_id)->where('enabled', true)
            ->where('generation', $row->generation)->where('next_check_at', $row->next_check_at);
    }

    private function running(int $service): bool
    {
        return Schema::hasTable('v2_machine_failover_execution') && MachineFailoverExecution::query()->useWritePdo()
            ->where('service_id', $service)->where('status', 'running')->exists();
    }

    public function check(int $service, int $generation, string $ticket): void
    {
        $row = DB::table(self::TABLE)->useWritePdo()->where('service_id', $service)->first();
        if (!$row || !$row->enabled || (int) $row->generation !== $generation || $row->next_check_at <= now()->timestamp) return;
        // Waiting in the shared operator queue must not consume the running job's lease.
        $started = now()->timestamp;
        $until = $started + self::SCAN_LEASE;
        if (!$this->leaseScope($row)->where('next_check_at','>',$started)->where('scan_ticket',$ticket)
            ->update(['scan_ticket'=>null,'next_check_at'=>$until])) return;
        $row->next_check_at = $until;
        $scope = $this->leaseScope($row);
        $decided = false;
        try {
            $reason = $this->scan($row, $decided);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            $this->retryScan($row, 'scan_busy');
            return;
        } catch (CloudException|\App\Services\ServerMachine\Dns\DnsException $error) {
            $reason = self::reason($error);
        } catch (\Throwable $error) {
            // Unknown outcome: retain the operation journal and normal cadence.
            // Never replay the job or mark this scan as successful.
            $scope->whereNull('scan_ticket')->update(['blocker' => 'automatic_check_failed',
                'next_check_at' => now()->timestamp + ($row->check_interval_seconds ?? self::LEGACY_INTERVAL)]
                + (property_exists($row, 'scan_due_at') ? ['scan_due_at' => null] : []));
            throw $error;
        }
        $completed = now()->timestamp;
        $short = in_array($reason, ['dns_writer_busy', 'scan_busy'], true);
        $decision = $decided && property_exists($row, 'last_decision_at') ? ['last_decision_at' => $completed] : [];
        $scope->whereNull('scan_ticket')->update(['blocker' => $reason] + $decision + (property_exists($row, 'check_interval_seconds')
            ? ['last_checked_at' => $completed, 'scan_due_at' => null,
                'next_check_at' => $short ? $completed + self::LEGACY_INTERVAL : DB::raw($completed . ' + check_interval_seconds')]
            : ['next_check_at' => $completed + self::LEGACY_INTERVAL]));
    }

    private function scan(object $row, bool &$decided = false): ?string
    {
        $service = (int) $row->service_id;
        $generation = (int) $row->generation;
        $reason = null; $scopeVerified = false;
        try {
            MachineFailoverOperatorPermit::requireEnabled();
            $this->registry->actor((int) $row->admin_id);
            if ($this->running($service)) return 'run_active';
            if ($enrollment=MachineDnsEnrollmentSync::pending($service)) {
                try { return app(MachineDnsEnrollmentSync::class)->check($enrollment,$row); }
                catch (\App\Services\ServerMachine\Dns\DnsException $error) { return self::reason($error); }
                catch (\Illuminate\Contracts\Cache\LockTimeoutException) { return 'dns_writer_busy'; }
            }
            // Dedicated workers receive service ticks even after a stop has cancelled the run ticket.
            // Spend this tick on readback only, including the tick that releases the slot.
            if (Schema::hasTable(MachineFailoverHandoverGrant::TABLE) && Schema::hasTable('v2_machine_failover_runtime')) {
                $held = MachineFailoverHandoverGrant::query()->useWritePdo()->where('service_id', $service)
                    ->whereNotNull('writer_slot')->whereIn('execution_id', DB::table('v2_machine_failover_runtime')
                        ->where('state', 'stopped')->where('reason', 'cancelled_by_admin')->select('execution_id'))->first();
                if ($held) {
                    app(MachineCandidateRetry::class)->finishStoppedDelete($held->execution_id);
                    return $held->fresh()?->writer_slot !== null ? 'handover_execution_pending' : null;
                }
            }
            $snapshot = $this->registry->latestSnapshot($service);
            $scopeVerified = $snapshot['service']['revision'] === (int) $row->service_revision
                && hash_equals((string) $row->context_hash, $this->registry->fingerprint($snapshot));
            $current = MachineFailoverService::findOrFail($service);
            $first = MachineTemplateRebind::entry($current);
            $pending = MachineTemplateRebind::pendingDns($service);
            $transition = $first || $pending;
            $reserved = [];
            if ($transition) {
                if (!$scopeVerified) return 'config_changed';
                foreach ($current->pending_members ?? [] as $entry) {
                    if (isset($entry['rebind'])) $reserved[$entry['rebind']['policy']] = true;
                }
                if ($pending) $reserved[$pending->policy_id] = true;
                // A failed handoff must not stop unrelated child work. Keep the
                // original DNS writer exclusive until its receipt is complete.
                try {
                    if ($pending) MachineTemplateRebind::publish($pending,$row);
                    else $reason = app(MachineFailoverPendingSource::class)->advance($row);
                } catch (CloudException|\App\Services\ServerMachine\Dns\DnsException $error) {
                    $reason = self::reason($error);
                } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                    $reason = $pending ? 'dns_writer_busy' : 'task_active';
                }
            }
            $observer = app(MachineFailoverObserver::class);
            $evaluated = [];
            $qualified = [];
            $retries = [];
            $deferred = [];
            $anchorIssue = null;
            if ($scopeVerified && !$transition) {
                if (!empty($snapshot['dns_sets'])) {
                    try {
                        $this->replacementAuthority($snapshot, (int)$row->admin_id, $row->binding_id);
                    } catch (CloudException $error) {
                        $anchorIssue = $error->getMessage() === 'handover_not_authorized' ? 'automatic_dns_not_authorized' : self::reason($error);
                    } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                        $anchorIssue = 'dns_writer_busy';
                    }
                }
                try { app(MachineFailoverPowerRead::class)->refresh($row); }
                catch (\Exception $error) { report($error); $reason = 'source_power_unconfirmed'; }
                try { app(MachineFailoverMemberDns::class)->syncTtls($snapshot,$row); }
                catch (CloudException|\App\Services\ServerMachine\Dns\DnsException $error) {
                    $reason = self::preferIssue($reason, preg_match('/^[a-z0-9_]{1,64}$/D',$error->getMessage()) ? $error->getMessage() : 'member_dns_unconfirmed');
                } catch (\Illuminate\Contracts\Cache\LockTimeoutException) { $reason ??= 'dns_writer_busy'; }
            }
            if (Schema::hasColumn('v2_machine_failover_member', 'auto_joined_at')) {
                if ($scopeVerified && !$transition) {
                    try { app(MachineFailoverPendingSource::class)->enrollUntouched($row); }
                    catch (CloudException) { $reason = 'member_enrollment_unverified'; }
                }
                $inherited = MachineFailoverMember::query()->useWritePdo()->where('service_id', $service)
                    ->where('enabled', true)->whereNotNull('auto_joined_at')->whereNotIn('policy_id',array_keys($reserved))
                    ->orderByRaw('CASE WHEN auto_task_id IS NULL THEN 1 ELSE 0 END')->orderBy('id')->get();
                foreach ($inherited as $child) {
                    try {
                        $sample = $observer->latestRegistered($child->policy_id);
                        $evaluated[] = !$child->auto_task_id && in_array($sample['state'] ?? null, ['healthy', 'failed'], true);
                        if ($scopeVerified) {
                            // Do not change another record in the same inventory while
                            // its anchor or signed DNS receipt is being re-established.
                            if ($transition && !$child->auto_task_id && isset($snapshot['member_dns_scope']['owners'][$child->id])) continue;
                            $proof = !$child->auto_task_id && !empty($sample['threshold_reached'])
                                ? app(MachineCandidateRetry::class)->lastAutomatic(MachineFailoverPolicy::findOrFail($child->policy_id)) : null;
                            if (!$proof) app(MachineFailoverChildReplacement::class)->advance($child, $row, $sample);
                            elseif (!app(MachineCandidateRetry::class)->cooling($proof)) {
                                MachineFailoverMemberDns::assertChildReady($snapshot,$child,$row);
                                $deferred[] = [$proof['confirmed_at'], $child, $sample];
                            } else $reason ??= 'replacement_cooldown';
                        }
                    } catch (CloudException $error) {
                        $reason = self::preferIssue($reason, self::reason($error));
                    } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                        $reason ??= 'task_active';
                    }
                    if (!$scopeVerified || $transition) continue;
                    try {
                        app(MachineFailoverMemberDns::class)->sync($child, $row);
                        if (!$child->auto_task_id) MachineFailoverMemberDns::assertChildReady($snapshot, $child, $row);
                    }
                    catch (CloudException|\App\Services\ServerMachine\Dns\DnsException $error) {
                        $reason = self::preferIssue($reason, preg_match('/^[a-z0-9_]{1,64}$/D', $error->getMessage()) ? $error->getMessage() : 'member_dns_unconfirmed');
                    } catch (\Illuminate\Contracts\Cache\LockTimeoutException) { $reason ??= 'dns_writer_busy'; }
                    catch (\Exception) {
                        // Do not leak provider/DB details or skip the remaining members' observations.
                        $reason = self::preferIssue($reason, 'member_dns_unconfirmed');
                    }
                }
            }
            foreach ($snapshot['members'] as $member) {
                if (isset($reserved[$member['policy_id']])) continue;
                try { $sample = $observer->latestRegistered($member['policy_id']); }
                catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                    $reason ??= 'task_active';
                    continue;
                }
                catch (CloudException $error) {
                    $reason = self::preferIssue($reason, self::reason($error));
                    continue;
                }
                $evaluated[] = in_array($sample['state'] ?? null, ['healthy', 'failed'], true);
                if ($transition || $anchorIssue) continue;
                if (($sample['state'] ?? null) !== 'failed' || empty($sample['threshold_reached'])) continue;
                $qualified[] = $member['policy_id'];
                $prior = app(MachineCandidateRetry::class)->lastAutomatic(MachineFailoverPolicy::findOrFail($member['policy_id']));
                if ($prior) $retries[$member['policy_id']] = $prior;
            }
            if (!$scopeVerified) {
                // Observe the saved roster, but never execute with a ticket from before the edit.
                $this->refreshExecutionScope($row, $snapshot, $reason);
                return null;
            }
            // A lease, enrollment step or a partial roster is not a service decision.
            $decided = !$transition && !$anchorIssue && !$reason && $evaluated && !in_array(false, $evaluated, true)
                && count($evaluated) === count($snapshot['members']) + count($inherited ?? []);
            if ($qualified && !(Schema::hasColumn('v2_machine_failover_member','auto_task_id')
                && MachineFailoverMember::query()->where('service_id',$service)->whereNotNull('auto_task_id')->exists())
                && !MachineFailoverExecution::query()->where('service_id', $row->service_id)->where('status', 'running')->exists()) {
                $report = app(MachineFailoverShadow::class)->report($service, (int) $row->service_revision, (int) $row->admin_id, false, $retries, operatorPreview: true);
                foreach ($report['members'] as $member) {
                    if (!in_array($member['policy_id'], $qualified, true)) continue;
                    if ($member['decision'] !== 'would_replace') { $reason = self::preferIssue($reason, $member['blockers'][0] ?? null); continue; }
                    $plan = app(MachineFailoverTriggerPreview::class)->qualifiedPlan($member);
                    if (!$plan || !$this->freshEpisode($plan, $row, $member['source']['required_failures'])) continue;
                    $deferred[] = [$retries[$member['policy_id']]['confirmed_at'] ?? 0, null, $plan];
                    break;
                }
            }
            // A blocked automatic plan only supersedes a planned retry for that
            // same policy. An eligible plan or an active writer still goes first.
            if (!$transition && !$deferred && !$this->running($service)) {
                $roster = array_filter($snapshot['members'], static fn ($member) => !$anchorIssue &&
                    !in_array($member['policy_id'], $qualified, true));
                foreach ($inherited ?? [] as $child) {
                    if (!$child->auto_task_id) $roster[] = ['id'=>$child->id];
                }
                app(MachineFailoverOperator::class)->continuePlanned($row, $roster);
            }
            // Only re-enter after untried members have had their turn, oldest cleanup first.
            usort($deferred, fn ($a, $b) => $a[0] <=> $b[0]);
            foreach ($deferred as [, $child, $decision]) {
                try {
                    if ($child === null) {
                        app(MachineFailoverNativeBridge::class)->startAutomatic($service, $generation, $decision->id);
                    } else {
                        app(MachineFailoverChildReplacement::class)->advance($child, $row, $decision);
                    }
                    break;
                } catch (CloudException $error) {
                    $reason = self::preferIssue($reason, self::reason($error));
                    // Do not try a different member after ambiguous dispatch or cleanup.
                    if (!in_array($error->getMessage(), ['daily_budget_reached','credential_group_daily_budget',
                        'credential_capacity_full','cooldown_active','replacement_cooldown','waiting_for_credential',
                        'credential_group_exhausted','credential_group_empty','credentials_required'], true)) break;
                }
            }
        } catch (CloudException $error) {
            $reason = self::preferIssue(self::reason($error), $reason);
        }
        // A missing/failing probe belongs to that source, not to an unprovisioned sibling.
        if ($scopeVerified && empty($first) && empty($pending) && Schema::hasColumn('v2_machine_failover_service', 'pending_members')) {
            try {
                $firstIssue = app(MachineFailoverPendingSource::class)->advance($row);
                $reason = self::preferIssue($reason, $firstIssue);
            } catch (CloudException|\App\Services\ServerMachine\Dns\DnsException $error) {
                $reason = self::preferIssue($reason, self::reason($error));
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                $reason = self::preferIssue($reason, 'scan_busy');
            }
        }
        $reason = self::preferIssue($reason, $anchorIssue ?? null);
        // Keep monitoring and sibling work independent of a capacity warning.
        if ($scopeVerified && empty($transition) && !$this->running($service)
            && in_array($reason, [null, 'credential_group_exhausted'], true)) {
            $reason = app(MachineFailoverReadiness::class)->check($service) ?? $reason;
        }
        return $reason;
    }

    public static function transient(string $reason): bool
    {
        return in_array($reason, ['dns_writer_busy', 'task_active', 'run_active', 'replacement_cooldown',
            'scan_busy', 'scan_enqueue_failed', 'capacity_busy', 'credential_cooldown', 'daily_budget'], true);
    }

    // This is the service's single display reason, not an execution or retry decision.
    private static function preferIssue(?string $current, ?string $next): ?string
    {
        if ($current && self::transient($current) && $next && !self::transient($next)) return $next;
        return $current ?? $next;
    }

    private static function reason(\Exception $error): string
    {
        return preg_match('/^[a-z0-9_]{1,64}$/D', $error->getMessage()) ? $error->getMessage() : 'automatic_check_failed';
    }

    private function refreshExecutionScope(object $claim, array $snapshot, ?string $observationIssue): void
    {
        $id = (int) $claim->service_id;
        $admin = (int) $claim->admin_id;
        $revision = $snapshot['service']['revision'];
        $hash = $this->registry->fingerprint($snapshot);
        $dns = app(MachineFailoverManagedDns::class);
        $binding = $dns->find($id);
        if ((bool) $binding !== (bool) $claim->binding_id) throw new CloudException('handover_scope_changed');
        $review = null;
        $continuation = $binding && isset($binding->payload['stop_receipt']['manual_attestation_sha256'])
            ? (int)$claim->generation : null;
        if ($binding && ($binding->service_revision !== $revision || !hash_equals($binding->context_hash, $hash))) {
            if ($binding->id !== $claim->binding_id) throw new CloudException('managed_dns_scope_changed');
            // Same-record settings continuity requires provider readback outside the transaction.
            $review = $dns->reviewSettingsChange($binding, $snapshot, $admin, $binding->payload['pin']['member_id'], $continuation);
        }
        $this->registry->locked(fn () => DB::transaction(function () use ($id, $admin, $claim, $revision, $hash, $dns, $binding, $review, $observationIssue, $continuation) {
            MachineFailoverOperatorPermit::requireEnabled();
            MachineFailoverWorkerHeartbeat::requireReady();
            $this->registry->actor($admin);
            $svc = MachineFailoverService::query()->lockForUpdate()->findOrFail($id);
            $prefs = DB::table(self::TABLE)->where('service_id', $id);
            $row = (clone $prefs)->lockForUpdate()->first();
            if (!$row || !$row->enabled || $row->generation !== $claim->generation || $row->scan_ticket !== null
                || $row->service_revision !== $claim->service_revision || $row->context_hash !== $claim->context_hash || $row->binding_id !== $claim->binding_id
                || $row->admin_id !== $claim->admin_id || $row->next_check_at !== $claim->next_check_at
                || $row->next_check_at <= now()->timestamp || $svc->revision !== $revision) throw new CloudException('config_changed');
            $latest = $this->registry->snapshot($id, $revision);
            if (!hash_equals($hash, $this->registry->fingerprint($latest))) throw new CloudException('config_changed');
            if (MachineFailoverExecution::query()->where('service_id', $id)->where('status', 'running')->exists()
                || array_column($svc->pending_members ?? [], 'first_task_id')
                || (Schema::hasColumn('v2_machine_failover_member', 'auto_task_id')
                    && MachineFailoverMember::query()->where('service_id', $id)->whereNotNull('auto_task_id')->exists()))
                throw new CloudException('run_active');
            $active = $dns->find($id);
            if ($active?->id !== $binding?->id) throw new CloudException('managed_dns_scope_changed');
            if ($active) {
                if (MachineFailoverPool::conflicts($id, $active->payload['pin']['hostname'] ?? ''))
                    throw new CloudException('run_active');
                app(MachineFailoverHandover::class)->assertSettledForManaged($id);
                $member = $active->payload['pin']['member_id'];
                if ($review !== null) $active = $dns->bindingForStart($active, $latest, $admin, $member, $review, $continuation);
                $dns->assertCurrent($active, $latest, $admin, $member, initiating: $continuation === null || $review === null);
            } else {
                // Lookup only: never issue a grant or substitute a new writer on a scan.
                app(MachineFailoverOperator::class)->grant($id, $revision, $admin, $hash);
            }
            $now = now()->timestamp;
            $prefs->update(['service_revision' => $revision, 'context_hash' => $hash, 'binding_id' => $active?->id,
                'generation' => $row->generation + 1, 'changed_at' => $now, 'blocker' => $observationIssue,
                'next_check_at' => $now + ($row->check_interval_seconds ?? self::LEGACY_INTERVAL)]
                + (property_exists($row, 'scan_due_at') ? ['scan_due_at' => null, 'last_checked_at' => $now] : [])
                + (property_exists($row, 'last_decision_at') ? ['last_decision_at' => null] : []));
        }));
    }

    public function freshEpisode(MachineFailoverPlan $plan, object $row, int $threshold): bool
    {
        $sample = MachineFailoverObservation::query()->find($plan->observation_id);
        if (!$sample || !$sample->first_failure_at || $threshold < 1) return false;
        $prior = app(MachineCandidateRetry::class)->lastAutomatic(MachineFailoverPolicy::findOrFail($plan->policy_id));
        if ($prior && (app(MachineCandidateRetry::class)->cooling($prior) || $sample->first_failure_at <= $prior['confirmed_at'])) return false;
        return MachineFailoverObservation::query()->where('policy_id', $plan->policy_id)->where('policy_revision', $plan->policy_revision)
            ->where('context_key', $sample->context_key)->where('first_failure_at', $sample->first_failure_at)->where('state', 'failed')
            ->where('checked_at', '>', $row->changed_at)->distinct()->count('checked_at') >= $threshold;
    }
}
