<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudResource;
use App\Models\MachineCloudTask;
use App\Models\MachineFailoverObservation as Observation;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Node\NodeReportSource;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MachineFailoverObserver
{
    public function __construct(private MachineAddressInventory $addresses, private MachineEntryProbe $probe) {}

    public function available(): bool
    {
        return Schema::hasTable('v2_machine_failover_policy') && Schema::hasTable('v2_machine_failover_observation')
            && Schema::hasTable('v2_machine_failover_plan') && Schema::hasTable('v2_machine_cloud_account')
            && Schema::hasTable('v2_server_machine');
    }

    public function collect(): array
    {
        $result = ['enabled' => config('machine_failover.observe_enabled') === true, 'policies_checked' => 0, 'errors' => 0, 'executed' => false];
        if (!$result['enabled'] || !$this->available()) return $result;
        $policies = $this->legacyPolicies();
        if (Schema::hasColumn('v2_machine_failover_member', 'auto_joined_at'))
            $policies->whereNotIn('id', Member::query()->whereNotNull('auto_joined_at')->select('policy_id'));
        foreach ($policies->orderBy('id')->limit(100)->pluck('id') as $id) {
            try { $this->observe($id); $result['policies_checked']++; }
            catch (\Throwable) { $result['errors']++; }
        }
        foreach ([Observation::class => 'observed_at', Plan::class => 'created_at'] as $model => $time) {
            $expired = $model::query()->whereNotIn('policy_id', Policy::query()->select('id'))
                ->where($time, '<', now()->getTimestamp() - max(1, min(30, (int) config('machine_failover.history_days', 7))) * 86400)->limit(500)->pluck('id');
            $model::query()->whereIn('id', $expired)->delete();
        }
        return $result;
    }

    public function observe(int $id): array
    {
        if (config('machine_failover.observe_enabled') !== true) throw new CloudException('observation_disabled');
        return $this->recordObservation($id);
    }

    private function legacyPolicies(): \Illuminate\Database\Eloquent\Builder
    {
        $policies = Policy::query()->selectable();
        if (Schema::hasTable(MachineFailoverServiceAuto::TABLE)) {
            $policies->whereNotIn('id', Member::query()->select('policy_id')->where('enabled', true)
                ->whereIn('service_id', DB::table(MachineFailoverServiceAuto::TABLE)->select('service_id')->where('enabled', true)));
        }
        return $policies;
    }

    public function collectOperator(): array
    {
        MachineFailoverOperatorPermit::requireLegacyClosed();
        if (!$this->available()) throw new CloudException('migration_required');
        $result = ['policies_checked' => 0, 'errors' => 0, 'executed' => false];
        $ids = Policy::query()
            ->whereIn('id', Member::query()->where('enabled', true)
                ->when(Schema::hasColumn('v2_machine_failover_member', 'auto_joined_at'), fn ($q) => $q->whereNull('auto_joined_at'))
                ->select('policy_id'))
            ->whereIn('id', MachineOwnedInstance::query()->whereNotNull('active_policy_id')->select('active_policy_id'))
            ->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            try {
                if (!$this->operatorSource(Policy::query()->findOrFail($id))) continue;
                // Legacy scoped timers still verify admission, but must not advance the sampling clock.
                if ($this->legacyPolicies()->whereKey($id)->exists()) {
                    $this->recordObservation($id, operator: true);
                }
                $result['policies_checked']++;
            }
            catch (\Throwable) { $result['errors']++; }
        }
        return $result;
    }

    public function observeRegistered(int $id): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        return $this->recordObservation($id, operator: true);
    }

    private function recordObservation(int $id, bool $operator = false): array
    {
        if (!$this->available()) throw new CloudException('migration_required');
        return MachineFailoverDomainState::lock('machine-failover:write', 60)->block(2, function () use ($id, $operator) {
            $policy = Policy::query()->findOrFail($id);
            $lock = $policy->credential_group_id ? 'machine-cloud:credential-groups' : 'machine-cloud:account:' . $policy->account_id;
            return MachineFailoverDomainState::lock($lock, 60)->block(2, fn () => DB::transaction(fn () =>
                $this->recordLocked(Policy::query()->lockForUpdate()->findOrFail($id), $operator)));
        });
    }

    /** Execution consumes evidence, never manufactures another observation while advancing a task. */
    public function latestRegistered(int $id): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $policy = Policy::query()->useWritePdo()->findOrFail($id);
        if (!$this->operatorSource($policy)) throw new CloudException('source_admission_not_pending');
        $row = Observation::query()->useWritePdo()->where('policy_id', $id)
            ->where('policy_revision', $policy->revision)->latest('id')->first();
        if (!$row || $row->valid_until < now()->timestamp || !MachineOwnedInstance::query()->useWritePdo()
            ->where('active_policy_id', $id)->where('policy_revision', $policy->revision)
            ->where('status', 'active')->where('installation_id', $row->installation_id)->exists()) return [];
        if ($row->reason === MachineFailoverOffline::FAILED) {
            $read = fn () => MachineFailoverAcceptedReports::forMonitoring($id, fn () => $this->summary($policy, now()->timestamp));
            $current = class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::withEvidence($read) : $read();
            $probe = $current['probe'] ?? [];
            if (!$current['evidence_current'] || ($probe['reason'] ?? null) !== MachineFailoverOffline::FAILED
                || $probe['context_key'] !== $row->context_key || $probe['checked_at'] !== $row->checked_at) return [];
        }
        return $this->present($row);
    }

    /** The collector already holds this policy's row lock. No provider or global writer lock is needed. */
    public function collectLocked(Policy $policy): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        if (DB::transactionLevel() < 1) throw new \LogicException('observation_transaction_required');
        return $this->recordLocked($policy, true, true);
    }

    private function recordLocked(Policy $policy, bool $operator, bool $scheduled = false): array
    {
        $id = $policy->id;
        if ($operator && !$this->operatorSource($policy)) throw new CloudException('source_admission_not_pending');
        $now = now()->getTimestamp();
        $sample = $operator
            ? MachineFailoverAcceptedReports::forMonitoring($policy->id, fn () => $this->capture($policy, $now))
            : $this->capture($policy, $now);
        $previous = Observation::query()->where('policy_id', $id)->where('policy_revision', $policy->revision)->latest('id')->first();
        if ($scheduled) $sample = MachineFailoverOffline::sample($policy, $sample, $previous, $now, true);
        // A slow service may wake just before its worker's next GET. Do not count or replace the expired observation.
        if (!empty($sample['awaiting_power_read'])) return $this->present($previous);
        $valid = in_array($sample['state'], ['healthy', 'failed'], true);
        $same = $previous && hash_equals($previous->context_key, $sample['context_key']);
        $key = $this->hash([$id, $policy->revision, $sample['context_key'], $valid ? $sample['checked_at']
            : [$sample['state'], $sample['reason'], $previous?->id]]);
        if ($valid) {
            $lastAt = Observation::query()->where('policy_id', $id)->where('policy_revision', $policy->revision)
                ->where('context_key', $sample['context_key'])->whereIn('state', ['healthy', 'failed'])->max('checked_at');
            if ($lastAt !== null && $sample['checked_at'] < $lastAt + $sample['interval']) {
                $this->prune($id, $now); return $this->present($previous);
            }
        } elseif ($same && $previous->state === $sample['state'] && $previous->reason === $sample['reason']) {
            $this->prune($id, $now); return $this->present($previous);
        }
        $baseline = $sample['offline_since'] ?? ($same ? $previous->baseline_at : null);
        $count = 0; $firstFailure = null;
        if ($sample['state'] === 'healthy') $baseline = $sample['checked_at'];
        if ($sample['state'] === 'failed') {
            $maxGap = $sample['reason'] === MachineFailoverOffline::FAILED
                ? $sample['interval'] + min(10, $sample['interval'] - 1) : $sample['interval'] * 2 + 10;
            $continuous = $same && $previous->state === 'failed' && $previous->checked_at < $sample['checked_at']
                && $sample['checked_at'] - $previous->checked_at <= $maxGap;
            // Only a sealed cleanup can split a continuing outage into a new automatic intent.
            if ($operator && $continuous) {
                $cutoff = app(MachineCandidateRetry::class)->lastAutomatic($policy)['confirmed_at'] ?? 0;
                if ($previous->first_failure_at <= $cutoff && $sample['checked_at'] > $cutoff) $continuous = false;
            }
            $count = $continuous ? min(1000000, $previous->consecutive_failures + 1) : 1;
            $firstFailure = $continuous ? $previous->first_failure_at : $sample['checked_at'];
        }
        $reached = $count >= $policy->failure_threshold;
        $row = Observation::query()->create(array_intersect_key($sample, array_flip(['context_key', 'installation_id', 'state', 'reason', 'checked_at', 'valid_until']))
            + ['policy_id' => $id, 'policy_revision' => $policy->revision, 'sample_key' => $key, 'observed_at' => $now,
                'baseline_at' => $baseline, 'first_failure_at' => $firstFailure, 'consecutive_failures' => $count, 'threshold_reached' => $reached]);
        // A plan is an immutable decision snapshot, never a provisioning request or budget reservation.
        if (!$reached || !$same) {
            $this->supersedeBlocked($id, $now, $sample['state'] === 'healthy' ? 'recovered' : 'evidence_changed');
        } else {
            $this->supersedeBlocked($id, $now, 'policy_changed', $policy->revision);
        }
        if ($reached) $this->plan($policy, $row, $now, $operator);
        $this->prune($id, $now);
        return $this->present($row);
    }

    /** Read the accepted source's actual Agent report, never offline inference or a replacement plan. */
    public function observationNodeSample(Policy $policy, int $now): array
    {
        $read = fn () => MachineFailoverAcceptedReports::forObservation($policy->id, fn () => $this->capture($policy,$now));
        return class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::withEvidence($read) : $read();
    }

    public function history(int $id, int $revision): array
    {
        if (!$this->available()) return ['available' => false, 'execution_enabled' => false, 'observations' => [], 'plans' => []];
        $policy = Policy::query()->findOrFail($id);
        if ($policy->revision !== $revision) throw new CloudException('config_changed');
        return ['available' => true, 'execution_enabled' => false, 'current' => $this->summary($policy, now()->getTimestamp()),
            'observations' => Observation::query()->where('policy_id', $id)->latest('id')->limit(50)->get()->map(fn ($row) => $this->present($row)),
            'plans' => Plan::query()->where('policy_id', $id)->latest('id')->limit(20)->get()->map(fn ($row) => $this->presentPlan($row))];
    }

    public function summary(Policy $policy, int $now, ?string $diagnosticInstallation = null): array
    {
        $result = ['available' => $this->available(), 'collecting' => config('machine_failover.observe_enabled') === true || $this->operatorSource($policy),
            'evidence_current' => false, 'collection_pending' => false, 'pending_plan' => null,
            'observed_failures' => null, 'threshold_reached' => false, 'reason' => 'sample_not_collected', 'plan' => null, 'probe' => null];
        if (!$result['available']) return $result;
        $sample = $this->capture($policy, $now, $diagnosticInstallation);
        $row = Observation::query()->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)->latest('id')->first();
        if ($row?->reason === MachineFailoverOffline::FAILED && $result['collecting'])
            $sample = MachineFailoverOffline::sample($policy, $sample, $row, $now, false);
        if ($diagnosticInstallation !== null) $result['diagnostic_trace'] = $sample['diagnostic_trace'] ?? [];
        $result['probe'] = array_intersect_key($sample, array_flip(['context_key', 'state', 'reason', 'installation_id', 'checked_at', 'valid_until', 'ipv4', 'targets']));
        $matches = $result['collecting'] && $row && in_array($sample['state'], ['healthy', 'failed'], true)
            && hash_equals($row->context_key, $sample['context_key']) && $row->checked_at === $sample['checked_at'] && $row->state === $sample['state'];
        $result['reason'] = !$result['collecting'] ? 'observation_disabled' : ($matches ? $row->reason
            : (in_array($sample['state'], ['healthy', 'failed'], true) ? 'sample_not_collected' : $sample['reason']));
        if (!$matches) {
            // A newer report is not a new authorization. Wait for the collector without resetting the original intent.
            $result['collection_pending'] = $result['collecting'] && $row && $row->state === 'failed' && $row->threshold_reached
                && $sample['state'] === 'failed' && hash_equals($row->context_key, $sample['context_key'])
                && $row->installation_id === $sample['installation_id'] && is_int($sample['checked_at'])
                && $sample['checked_at'] > $row->checked_at
                && $sample['checked_at'] - $row->checked_at <= $sample['interval'] * 2 + 10;
            if ($result['collection_pending']) {
                $plan = Plan::query()->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)
                    ->where('status', 'blocked')->latest('id')->first();
                if ($plan) $result['pending_plan'] = $this->presentPlan($plan);
            }
            return $result;
        }
        $result['evidence_current'] = true;
        $result['observed_failures'] = $row->consecutive_failures;
        $result['threshold_reached'] = $row->threshold_reached;
        if ($row->threshold_reached) {
            $plan = Plan::query()->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)->where('status', 'blocked')->latest('id')->first();
            if ($plan) $result['plan'] = $this->presentPlan($plan);
        }
        return $result;
    }

    private function operatorSource(Policy $policy): bool
    {
        if (!Schema::hasTable('v2_machine_owned_instance') || !Schema::hasTable('v2_machine_failover_member')) return false;
        $active = MachineOwnedInstance::query()->where('active_policy_id', $policy->id)->where('policy_revision', $policy->revision)
            ->where('status', 'active')->exists();
        $member = $active ? Member::query()->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)->where('enabled', true)->first() : null;
        if (!$member) return false;
        if ($member->auto_joined_at !== null && !DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()
            ->where('service_id', $member->service_id)->where('enabled', true)->exists()) return false;
        if (MachineFailoverSourceAdmission::managed($policy)) return true;
        if (!str_starts_with($policy->slot, 'independent:') || !Schema::hasTable('v2_machine_provision_task')) return false;
        // A later healthy replacement keeps collecting for the same seeded member.
        $seed = MachineProvisionTask::query()->where('machine_id', $policy->machine_id)->where('slot', $policy->slot)
            ->where('status', 'accepted')->orderBy('created_at')->orderBy('id')->first();
        return ($seed->payload['initial_source']['policy_id'] ?? null) === $policy->id
            && ($seed->evidence['initial_source_verified'] ?? null) === true;
    }

    private function capture(Policy $policy, int $now, ?string $diagnosticInstallation = null): array
    {
        $config = $this->probe->configuration();
        $result = ['context_key' => $this->hash([$policy->revision, $config['revision'], 'missing']), 'installation_id' => null,
            'state' => 'unknown', 'reason' => 'initialization_required', 'checked_at' => null, 'valid_until' => null,
            'interval' => $config['interval_seconds'], 'ipv4' => [], 'targets' => []];
        $machine = ServerMachine::query()->find($policy->machine_id);
        if (!$machine || !$machine->is_active || !hash_equals($policy->machine_authority, hash('sha256', (string) $machine->token))) {
            return array_replace($result, ['reason' => 'machine_identity_changed']);
        }
        $rows = $this->addresses->snapshots([$machine], true)[$machine->id] ?? [];
        $active = null;
        if (Schema::hasTable('v2_machine_owned_instance')) {
            $active = MachineOwnedInstance::query()->where('active_policy_id', $policy->id)->first(['installation_id', 'version', 'binary_sha256', 'ip']);
            if ($active) $rows = isset($rows[$active->installation_id]) ? [$active->installation_id => $rows[$active->installation_id]] : [];
            elseif (Schema::hasTable('v2_machine_failover_member') && Member::query()->where('machine_id', $machine->id)
                ->where('policy_id', '!=', $policy->id)->exists()) {
                // A lone fresh heartbeat can be the sibling's, not this member's source.
                return array_replace($result, ['reason' => 'source_unverified']);
            }
        }
        if ($diagnosticInstallation !== null && $active?->installation_id === $diagnosticInstallation) {
            $record = $rows[$diagnosticInstallation] ?? [];
            if (($record['installation_id'] ?? null) === $diagnosticInstallation) {
                $at = max($record['at'] ?? 0, $record['sampling_reported_at'] ?? 0);
                $trace = $record['sampling_trace'] ?? [];
                $scope = MachineSamplingDiagnostics::scope($record, $record['entry_probe'] ?? []);
                $result['diagnostic_trace'] = ['probe_interval' => $config['interval_seconds'],
                    'reported_at' => is_int($at) && $at > 0 && $at <= $now ? $at : null,
                    'times' => $scope !== null && $scope === ($trace['scope'] ?? null) ? MachineSamplingDiagnostics::recent($trace, $now) : []];
            }
        }
        $fresh = array_filter($rows, fn ($row) => is_int($row['at'] ?? null) && $row['at'] >= max((int) $policy->created_at, $now - $policy->stale_after_seconds) && $row['at'] <= $now);
        if (!$fresh) {
            $own = $active ? ($rows[$active->installation_id] ?? []) : [];
            $lastSeen = max((int)($own['at'] ?? 0), (int)($own['sampling_reported_at'] ?? 0));
            return array_replace($result, ['reason' => $rows ? 'agent_stale' : 'initialization_required',
                'last_report_at' => $lastSeen, 'offline_watchable' => $config['enabled'] && $active !== null]);
        }
        if (count($fresh) !== 1) return array_replace($result, ['reason' => 'ambiguous_instances']);
        $id = array_key_first($fresh); $row = $fresh[$id];
        if (NodeReportSource::installation($id) === null || ($row['installation_id'] ?? null) !== $id) return array_replace($result, ['reason' => 'source_unverified']);
        $ips = [];
        foreach ((array) ($row['ips'] ?? []) as $item) {
            $ip = MachineEntryProbe::publicIp($item['ip'] ?? null);
            if ($ip && !str_contains($ip, ':')) $ips[$ip] = true;
        }
        ksort($ips);
        $result['ipv4'] = array_keys($ips);
        $result['installation_id'] = $id;
        $context = [$policy->revision, $config['revision'], $id, array_keys($ips)];
        $joined = Schema::hasColumn('v2_machine_failover_member', 'auto_joined_at')
            ? Member::query()->where('policy_id', $policy->id)->value('auto_joined_at') : null;
        if ($joined !== null) $context[] = ['auto_joined_at' => (int) $joined];
        if (MachineFailoverSourceAdmission::managed($policy)) {
            $runtime = $row['runtime'] ?? [];
            $session = $runtime['observation_session'] ?? null;
            if (!$active || !isset($ips[$active->ip]) || ($runtime['version'] ?? null) !== $active->version
                || ($runtime['binary_sha256'] ?? null) !== $active->binary_sha256
                || !is_string($session) || !preg_match('/^[a-f0-9]{32}$/D', $session))
                return array_replace($result, ['reason' => 'source_unverified']);
            $context[] = $session;
        }
        $result['context_key'] = $this->hash($context);
        if (!$ips) return array_replace($result, ['reason' => 'ipv4_missing']);
        if (!$config['enabled']) return array_replace($result, ['reason' => 'probe_disabled']);
        $raw = $this->probe->normalizeReport($row['entry_probe'] ?? null);
        if (!$raw || $raw['revision'] !== $config['revision'] || $raw['state'] !== 'ready') return array_replace($result, ['reason' => 'probe_unknown']);
        if ($joined !== null && $raw['checked_at'] <= $joined) return array_replace($result, ['reason' => 'awaiting_new_probe']);
        if ($raw['checked_at'] > $now) return array_replace($result, ['reason' => 'probe_clock_skew']);
        $snapshot = $this->probe->snapshot($row + ['entry_probe_installation_id' => $id], $now);
        if ($snapshot['checked_at'] === null || $snapshot['valid_until'] < $now) return array_replace($result, ['reason' => 'probe_stale']);
        $result['checked_at'] = $snapshot['checked_at']; $result['valid_until'] = $snapshot['valid_until'];
        $grouped = []; $reachable = false;
        foreach ($raw['targets'] as $target) {
            $source = $target['source_ip'] ?? '';
            if (!isset($ips[$source])) continue;
            if ($target['status'] === 'reachable') $reachable = true;
            $grouped[$source][$target['id']] = $target['status'];
        }
        foreach ($ips as $ip => $_) foreach ($config['targets'] as $target) {
            $result['targets'][] = ['source_ip' => $ip, 'target_ip' => $target['ip'], 'status' => $grouped[$ip][$target['id']] ?? 'unknown'];
        }
        if ($reachable) return array_replace($result, ['state' => 'healthy', 'reason' => 'ipv4_reachable']);
        // All known public IPv4 sources need complete failed target sets; IPv6 and unattributed reports cannot establish failure.
        foreach ($ips as $ip => $_) {
            $targets = $grouped[$ip] ?? [];
            if (count($targets) !== count($config['targets']) || array_diff($targets, ['unreachable'])) return array_replace($result, ['reason' => 'source_unverified']);
        }
        return array_replace($result, ['state' => 'failed', 'reason' => 'ipv4_all_failed']);
    }

    private function supersedeBlocked(int $policyId, int $now, string $reason, ?int $keepRevision = null): void
    {
        // The policy row serializes observers. A range UPDATE can also wait on an uncommitted
        // operator_planned insert in MySQL, so discover IDs without locks and recheck each by PK.
        $blocked = Plan::query()->where('policy_id', $policyId)->where('status', 'blocked');
        if ($keepRevision !== null) $blocked->where('policy_revision', '!=', $keepRevision);
        foreach ((clone $blocked)->orderBy('id')->pluck('id') as $id) {
            (clone $blocked)->whereKey($id)->update(['status' => 'superseded', 'closed_at' => $now, 'closed_reason' => $reason]);
        }
    }

    private function plan(Policy $policy, Observation $row, int $now, bool $operator): void
    {
        $episode = $this->hash([$policy->id, $policy->revision, $row->context_key, $row->baseline_at, $row->first_failure_at]);
        $checks = app(MachineFailoverPolicyService::class)->localChecks($policy, observationOnly: true, operatorPreview: $operator);
        $blockers = array_column(array_filter($checks, fn ($check) => $check['status'] !== 'passed'), 'code');
        $actor = User::query()->find($policy->getRawOriginal('updated_by'), ['id', 'is_admin', 'banned']);
        if (!$actor || !$actor->is_admin || $actor->banned) $blockers[] = 'permission_revoked';
        $attempts = null; $lastDispatch = null;
        $selection = null;
        try { $selection = app(MachineFailoverCredentials::class)->selection($policy, operatorPreview: $operator); }
        catch (CloudException $error) { $blockers[] = $error->getMessage(); }
        $accountId = $selection['account_id'] ?? null;
        if (!Schema::hasTable('v2_machine_provision_task')) $blockers[] = 'budget_history_unavailable';
        elseif ($accountId !== null) {
            $account = \App\Models\MachineCloudAccount::query()->findOrFail($accountId);
            $tasks = MachineProvisionTask::query()->whereIn('account_id', app(MachineCloudCredentialHealth::class)->sameAccountIds($account));
            $attempts = (clone $tasks)->where('created_at', '>=', $now - 86400)->count();
            $limits = app(MachineProvisionLimits::class);
            try {
                $settings = $limits->settings($account); $usage = $limits->usage($account);
                if ($limits->memberDailyLimitBlocksReplacement($policy, operatorPreview: $operator)
                    || MachineProvisionLimits::reached($usage['attempts_24h'], $settings['daily_limit'])) $blockers[] = 'daily_budget_reached';
                if ($usage['active'] >= $settings['max_parallel']) $blockers[] = 'active_creation_task';
                if (MachineProvisionLimits::reached($usage['used'], $settings['max_instances'])) $blockers[] = 'credential_capacity_full';
            } catch (CloudException $error) { $blockers[] = $error->getMessage(); }
            $lastDispatch = (clone $tasks)->max('dispatched_at');
        }
        if (!Schema::hasTable('v2_machine_cloud_task') || !Schema::hasTable('v2_machine_cloud_resource')) $blockers[] = 'cloud_history_unavailable';
        elseif (MachineCloudTask::query()->whereIn('resource_id', MachineCloudResource::query()->where('account_id', $accountId)->select('id'))
            ->whereNotIn('status', MachineCloudTask::TERMINAL)->exists()) $blockers[] = 'active_cloud_task';
        $blockers[] = 'pricing_unverified';
        $blockers = array_values(array_unique($blockers)); sort($blockers);
        $guard = $this->hash([$blockers, $attempts, $lastDispatch, $selection]);
        $previous = Plan::query()->where('policy_id', $policy->id)->where('status', '!=', MachineFailoverPlannedReplacement::MODE)->latest('id')->first();
        if ($previous && $previous->status === 'blocked' && ($previous->evidence['episode_key'] ?? null) === $episode
            && ($previous->evidence['guard_key'] ?? null) === $guard) return;
        $this->supersedeBlocked($policy->id, $now, 'guards_changed');
        $key = $this->hash([$episode, $guard, $previous?->id]);
        Plan::query()->create(['policy_id' => $policy->id, 'policy_revision' => $policy->revision, 'observation_id' => $row->id,
            'decision_key' => $key, 'status' => 'blocked', 'created_at' => $now, 'blockers' => $blockers,
            'evidence' => ['episode_key' => $episode, 'guard_key' => $guard,
                'installation_id' => $row->installation_id, 'baseline_at' => $row->baseline_at, 'first_failure_at' => $row->first_failure_at,
                'sample_at' => $row->checked_at, 'observed_failures' => $row->consecutive_failures, 'required_failures' => $policy->failure_threshold,
                'account_id' => $accountId, 'credential_group_id' => $policy->credential_group_id, 'machine_id' => $policy->machine_id, 'slot' => $policy->slot,
                'region' => $policy->region, 'size' => $policy->size, 'image' => $policy->image,
                'monthly_limit_usd' => $policy->monthly_limit_usd, 'daily_limit' => $policy->daily_limit, 'account_attempts_24h' => $attempts,
                'last_dispatched_at' => $lastDispatch === null ? null : (int) $lastDispatch,
                'cooldown_until' => null,
                'pricing_checked' => false, 'external_ownership_verified' => false, 'forwarding_verified' => false]]);
    }

    private function prune(int $id, int $now): void
    {
        foreach ([[Observation::class, 'observed_at', 'sample_history_limit', 500], [Plan::class, 'created_at', 'plan_history_limit', 100]] as [$model, $time, $setting, $default]) {
            $limit = max(50, min(2000, (int) config('machine_failover.' . $setting, $default)));
            $history = $model::query()->where('policy_id', $id)
                ->when($model === Plan::class, fn ($q) => $q->where('status', '!=', MachineFailoverPlannedReplacement::MODE));
            $old = (clone $history)->latest('id')->skip($limit)->take(100)->pluck('id');
            $expired = (clone $history)->where($time, '<', $now - max(1, min(30, (int) config('machine_failover.history_days', 7))) * 86400)
                ->where('id', '!=', (clone $history)->max('id'))->limit(100)->pluck('id');
            if ($old->isEmpty() && $expired->isEmpty()) continue;
            // A slow service scan can still need the start of an open failure episode after history rolls over.
            if ($model === Observation::class) {
                $history->whereNotIn('id', Plan::query()->where('policy_id', $id)->where('status', 'blocked')->select('observation_id'));
            }
            $history->whereIn('id', $old->merge($expired))->delete();
        }
    }

    private function hash(array $value): string { return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR)); }
    private function present(?Observation $row): array { return $row ? $row->toArray() + ['execution_enabled' => false] : []; }
    private function presentPlan(Plan $row): array { return $row->toArray() + ['executed' => false, 'execution_enabled' => false, 'requires_new_authorization' => true]; }
}
