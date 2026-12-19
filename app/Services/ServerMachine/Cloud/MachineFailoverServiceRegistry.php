<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverManagedRecord;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverObservation;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverRun as Run;
use App\Models\MachineFailoverService as Service;
use App\Models\MachineOwnedInstance;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MachineFailoverServiceRegistry
{
    public function available(): bool
    {
        foreach (['service', 'member', 'run', 'run_member', 'action'] as $table) if (!Schema::hasTable('v2_machine_failover_' . $table)) return false;
        return app(MachineFailoverPolicyService::class)->available();
    }
    public function actor(int $admin): void
    {
        $row = User::query()->find($admin, ['id', 'is_admin', 'banned']);
        if (!$row || !$row->is_admin || $row->banned) throw new CloudException('permission_revoked');
    }
    private function writeLock(): \Illuminate\Contracts\Cache\Lock
    {
        return class_exists(MachineFailoverDomainState::class)
            ? MachineFailoverDomainState::lock('machine-failover:write', 120)
            : Cache::lock('machine-failover:write', 120);
    }

    public function locked(callable $work): mixed { return $this->writeLock()->block(2, $work); }

    // Cleanup already owns the resource lock. Never wait for a writer holding
    // the opposite lock order; the next sweep will re-read the entire proof.
    public function tryRetirementCommit(callable $commit): void
    {
        $lock = $this->writeLock();
        if (!$lock->get()) throw new CloudException('task_active');
        try { $commit(); }
        finally { $lock->release(); }
    }

    public function withDnsLocks(string $hostname, int $credential, callable $work): mixed
    {
        $locks = [$this->writeLock(), MachineFailoverDnsRegistry::hostnameLock($hostname),
            MachineFailoverDnsRegistry::credentialLock($credential)];
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            $held = [];
            try {
                foreach ($locks as $lock) {
                    if (!$lock->get()) break;
                    $held[] = $lock;
                }
                // Retry acquisition only. Even a timeout inside the callback must not replay a write.
                if (count($held) === count($locks)) return $work();
            } finally {
                foreach (array_reverse($held) as $lock) $lock->release();
            }
            // Never queue behind one credential while holding the global service lock.
            usleep(random_int(50_000, 120_000));
        } while (hrtime(true) < $deadline);
        throw new LockTimeoutException('dns_acquisition_timeout');
    }

    public function lockedStart(?int $expiresAt, callable $work): mixed
    {
        if ($expiresAt === null) return $this->locked($work);
        $remaining = $expiresAt - now()->getTimestamp();
        if ($remaining <= 0) throw new CloudException('operator_confirmation_expired');
        $lock = $this->writeLock();
        // Only acquisition can be retried. A timeout from the callback is not a rejection.
        try {
            $lock->block(min(6, $remaining));
        } catch (LockTimeoutException) {
            throw new CloudException('operator_start_busy');
        }
        try {
            if ($expiresAt <= now()->getTimestamp()) throw new CloudException('operator_confirmation_expired');
            return $work();
        } finally {
            $lock->release();
        }
    }

    public function overview(?int $monitorService = null): array
    {
        $result = ['available' => $this->available(), 'simulation_only' => true, 'execution_enabled' => false, 'dns_cutover' => false,
            'services' => [], 'policies' => [], 'scenarios' => MachineFailoverSimulationDriver::SCENARIOS, 'service_first_available' => true];
        $result['shadow_available'] = app(MachineFailoverShadow::class)->available();
        $result['member_limits_available'] = Schema::hasColumn('v2_machine_failover_member', 'attempt_limit');
        $result['budget_available'] = app(MachineFailoverBudget::class)->available();
        $result['dns_sets_available'] = app(MachineFailoverDnsRegistry::class)->available();
        $result['source_monitoring_available'] = $this->monitoringAvailable();
        if (!$result['available']) return $result;
        $result['shared_machine_members_available'] = Schema::hasIndex('v2_machine_failover_member', 'failover_member_machine_policy');
        $result['pending_members_available'] = $result['shared_machine_members_available'] && Schema::hasColumn('v2_machine_failover_service', 'pending_members');
        $members = Member::query()->get()->keyBy('policy_id');
        $result['policies'] = Policy::query()->selectable()->orderBy('id')->limit(100)->get()->map(fn ($policy) => $policy->only(['id', 'name', 'revision', 'machine_id',
            'region', 'size', 'image', 'dns_hostname', 'monthly_limit_usd', 'isolation_confirmed']) + ['provider' => app(MachineFailoverCredentials::class)->provider($policy),
                'used_service_id' => $members->get($policy->id)?->service_id])->all();
        $services = Service::query()->orderBy('id')->limit(50)->get();
        $activity = app(MachineFailoverServiceActivity::class)->overview($services->modelKeys());
        $reviews = $result['budget_available'] ? app(MachineFailoverHistory::class)->servicesWithOpenReviews($services->modelKeys()) : [];
        $result['service_auto_available'] = app(MachineFailoverServiceAuto::class)->available();
        $result['member_rebind_available'] = $result['service_auto_available'] && $result['source_monitoring_available'];
        $result['member_unbind_available'] = $result['member_rebind_available'];
        $result['template_rebind_available'] = $result['member_unbind_available'] && $result['pending_members_available'];
        $managed = Schema::hasTable(MachineFailoverManagedRecord::TABLE)
            ? DB::table(MachineFailoverManagedRecord::TABLE)->whereIn('active_service_id', $services->modelKeys())->pluck('active_service_id')->flip() : collect();
        $slots = Schema::hasTable('v2_machine_failover_dns_slot')
            ? DB::table('v2_machine_failover_dns_slot')->whereIn('member_id', $members->modelKeys())->distinct()->pluck('member_id')->flip() : collect();
        $timing = $result['service_auto_available'] && app(MachineFailoverServiceAuto::class)->timingAvailable();
        $auto = $result['service_auto_available'] ? DB::table(MachineFailoverServiceAuto::TABLE)
            ->whereIn('service_id', $services->modelKeys())->get()->keyBy('service_id') : collect();
        $now = now()->timestamp;
        $samples = $timing ? $this->monitorSamples($auto->where('enabled', true)->keys()->all()) : [];
        $consumer = false;
        if ($auto->contains(fn ($row) => $row->enabled)) {
            try {
                MachineFailoverOperatorPermit::requireEnabled();
                MachineFailoverOperatorPermit::requireConsumer();
                $consumer = true;
            } catch (CloudException) {
                // A missing heartbeat is independent of the last successful collection.
            }
        }
        $result['services'] = $services->map(function ($service) use ($auto, $timing, $monitorService, $activity, $samples, $now, $consumer, $managed, $slots, $reviews) {
            $scan = $auto->get($service->id);
            $automatic = MachineFailoverServiceAuto::present($scan, $timing);
            $automatic['readiness'] = MachineFailoverServiceAuto::readiness($automatic, $consumer, $now);
            $diagnose = $automatic['enabled'] && $scan->service_revision === $service->revision
                && in_array($automatic['blocker'], ['credential_group_exhausted', 'waiting_for_credential', 'credential_cooldown', 'capacity_busy',
                    'credential_capacity_full', 'candidate_cleanup_unconfirmed', 'daily_budget', 'readiness_unconfirmed', 'template_unavailable'], true);
            $view = $this->present($service, $timing && $service->id === $monitorService, $diagnose, $managed->has($service->id));
            $interrupted = false;
            foreach ($view['members'] as $i => $member) {
                if ($timing && $automatic['enabled'] && $member['enabled'] && !isset($member['binding_state'])) {
                    $last = $samples[$member['id']] ?? null;
                    $sample = $member['policy_current'] && $last && $last->policy_id == $member['policy_id']
                        && $last->policy_revision == $member['policy_revision'] ? $this->monitorSample($last, $now) : null;
                    $view['members'][$i]['monitor_sample'] = $sample;
                    if ($sample && ($sample['valid_until'] ?? 0) < $now) $interrupted = true;
                }
                if ($automatic['enabled'] || $scan?->scan_ticket || ($view['latest_run']['status'] ?? '') === 'running')
                    unset($view['members'][$i]['switch_template_available'], $view['members'][$i]['legacy_template_required']);
                if (isset($member['auto_task_id']) || isset($member['credential_wait_task_id'])) $view['members'][$i]['rebind_blocker'] = 'task_active';
                elseif (!in_array($member['binding_state'] ?? null,['unbound','first_pending'],true) && ($managed->has($service->id) || $slots->has($member['id'])))
                    $view['members'][$i]['rebind_blocker'] = 'rebind_dns_bound';
            }
            return $view
                + ['activity' => $activity[$service->id] ?? null, 'collection_interrupted' => $interrupted,
                    'open_review' => isset($reviews[$service->id]), 'automatic' => $automatic];
        })->all();
        $result['server_time'] = now()->timestamp;
        return $result;
    }

    // Both collapsed and expanded rows use the same snapshot. Live diagnostics stay opt-in.
    private function monitorSamples(array $ids): array
    {
        if (!$ids || !Schema::hasTable('v2_machine_failover_observation') || !Schema::hasTable('v2_machine_owned_instance')) return [];
        $last = DB::table('v2_machine_failover_member as m')
            ->join('v2_machine_owned_instance as i', 'i.active_policy_id', '=', 'm.policy_id')
            ->join('v2_machine_failover_observation as o', 'o.policy_id', '=', 'm.policy_id')
            ->whereIn('m.service_id', $ids)->where('m.enabled', true)->where('i.status', 'active')
            ->whereColumn('i.policy_revision', 'm.policy_revision')->whereColumn('o.policy_revision', 'm.policy_revision')
            ->whereColumn('o.observed_at', '>=', 'i.created_at')
            // An unattributed diagnostic can invalidate an old success, never establish a new one.
            ->where(fn ($q) => $q->whereColumn('o.installation_id', 'i.installation_id')
                ->orWhere(fn ($q) => $q->whereNull('o.installation_id')->where('o.state', 'unknown')))
            ->groupBy('m.id')->selectRaw('m.id AS member_id, MAX(o.id) AS latest_id,
                MAX(CASE WHEN o.state IN (?, ?) AND o.reason <> ? AND o.checked_at > 0
                    AND o.checked_at <= o.observed_at AND o.observed_at <= ? AND o.valid_until >= o.observed_at
                    THEN o.observed_at END) AS stored_at',
                ['healthy', 'failed', MachineFailoverOffline::FAILED, now()->timestamp]);
        return DB::query()->fromSub($last, 'samples')
            ->join('v2_machine_failover_observation as o', 'o.id', '=', 'samples.latest_id')
            ->get(['samples.member_id', 'samples.stored_at', 'o.policy_id', 'o.policy_revision', 'o.state', 'o.reason', 'o.threshold_reached',
                'o.observed_at', 'o.checked_at', 'o.valid_until'])->keyBy('member_id')->all();
    }

    private function monitorSample(object $row, int $now): array
    {
        $storage = ['stored_at' => isset($row->stored_at) ? (int) $row->stored_at : null];
        if (!$row->checked_at || $row->checked_at > $now || $row->observed_at > $now
            || !$row->valid_until || !in_array($row->state, ['healthy', 'failed'], true)) {
            return ['state' => 'unknown', 'checked_at' => null, 'valid_until' => null] + $storage;
        }
        $state = match (true) {
            $row->reason === MachineFailoverOffline::FAILED => 'report_missing',
            $row->state === 'failed' && $row->threshold_reached => 'unreachable',
            default => $row->state,
        };
        return ['state' => $state, 'checked_at' => (int) $row->checked_at, 'valid_until' => (int) $row->valid_until] + $storage;
    }
    public function present(Service $service, bool $monitor = false, bool $diagnoseCredentials = false, bool $managedDns = false): array
    {
        $members = Member::query()->where('service_id', $service->id)->orderBy('priority')->orderBy('id')->get();
        $policies = Policy::query()->whereIn('id', $members->pluck('policy_id'))->get()->keyBy('id');
        $paused = Schema::hasTable('v2_machine_owned_instance') ? MachineOwnedInstance::query()->whereIn('policy_id', $policies->keys())
            ->whereIn('status', ['unbound','dns_pending'])->get()->keyBy('policy_id') : collect();
        $managed = $policies->filter(fn ($policy) => MachineFailoverSourceAdmission::managed($policy));
        $dnsCount = Schema::hasTable('v2_machine_failover_dns_set')
            ? \App\Models\MachineFailoverDnsSet::where('service_id',$service->id)->count() : null;
        $legacy = $dnsCount === 0 && $members->count() === 1 && !$service->pending_members && $paused->isEmpty()
            && $policies->isNotEmpty() && MachineTemplateRebind::legacySource($policies->first())
            && app(MachineFailoverCredentials::class)->available();
        $lookup = $monitor || $legacy ? $policies : $managed;
        $registered = $lookup->isNotEmpty() && Schema::hasTable('v2_machine_owned_instance')
            ? MachineOwnedInstance::query()->whereIn('active_policy_id', $lookup->keys())->where('status', 'active')
                ->get(['active_policy_id', 'policy_revision', 'installation_id', 'created_at'])->groupBy('active_policy_id') : collect();
        $interval = $monitor && app(MachineFailoverServiceAuto::class)->timingAvailable()
            ? DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $service->id)->where('enabled', true)
                ->value('check_interval_seconds') : null;
        $run = Run::query()->where('service_id', $service->id)->latest('created_at')->latest('id')->first();
        $view = $service->toArray();
        $firstIds = array_column($service->pending_members ?? [], 'first_task_id');
        if ($firstIds) {
            $tasks = \App\Models\MachineProvisionTask::query()->whereIn('id', $firstIds)->get(['id','status','dispatched_at'])->keyBy('id');
            foreach ($view['pending_members'] as &$entry) {
                if (!isset($entry['first_task_id'])) continue;
                $task = $tasks->get($entry['first_task_id']);
                $entry['first_status'] = $task?->status ?? 'needs_review';
                $entry['first_locked'] = !$task || $task->dispatched_at || !in_array($task->status, ['failed','cancelled'], true);
            }
        }
        // A first build for a rebound member is a task, not a second row in the roster.
        $building = [];
        foreach ($view['pending_members'] ?? [] as $item) {
            if (isset($item['rebind'])) $building[$item['rebind']['member']] = [
                'binding_state'=>'first_pending','first_status'=>$item['first_status'] ?? 'pending',
                'first_template_editable'=>!isset($item['first_task_id']) && !isset($item['retry_after_task']),
            ];
        }
        if ($building) $view['pending_members'] = array_values(array_filter($view['pending_members'], fn($e) => !isset($e['rebind']))) ?: null;
        $idleBatch = ($building || ($managedDns && $dnsCount === 1)) && !$firstIds
            && !array_column($service->pending_members ?? [], 'retry_after_task') && $paused->isEmpty()
            && !in_array(false,array_column($building,'first_template_editable'),true);
        $readiness = $monitor && $diagnoseCredentials ? app(MachineFailoverReadiness::class) : null;
        return $view + ['simulation_only' => true, 'execution_enabled' => false, 'dns_cutover' => false,
            'dns_sets_count' => $dnsCount ?? 0,
            'members' => $members->map(function ($member) use ($readiness, $policies, $managed, $registered, $monitor, $interval, $diagnoseCredentials, $paused, $building, $idleBatch, $legacy) {
                $policy = $policies->get($member->policy_id);
                $current = $policy?->revision === $member->policy_revision;
                $sources = $registered->get($member->policy_id, collect());
                $monitoring = $policy && MachineFailoverExistingSource::isDraft($policy) ? 'pending' : null;
                if ($managed->has($member->policy_id)) $monitoring = $current && $sources->count() === 1
                    && $sources->first()->policy_revision === $member->policy_revision ? 'registered' : 'unverified';
                $info = null;
                $blockers = [];
                $binding = $paused->get($member->policy_id);
                if (!$binding && !isset($building[$member->id]) && $monitor && $current && $member->enabled && $policy->machine_id === $member->machine_id) {
                    $info = $this->monitorEvidence($policy, $sources->count() === 1 ? $sources->first() : null, $interval);
                    if ($diagnoseCredentials && $policy->credential_group_id && $policy->provider) {
                        try {
                            $blockers = app(MachineCloudCredentialHealth::class)->groupBlockers($policy->credential_group_id,
                                $policy->provider, $policy->only(['region', 'size', 'image']));
                        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                            // Unreadable local secrets are not evidence of a provider rejection.
                        }
                    }
                }
                $state = $building[$member->id] ?? [];
                if ($state) $state['first_template_editable'] = $idleBatch;
                if ($legacy && $current && $member->enabled && !$member->auto_task_id && !$member->credential_wait_task_id
                    && $sources->count() === 1 && $sources->first()->policy_revision === $member->policy_revision) {
                    $state['switch_template_available'] = true;
                    $state['legacy_template_required'] = true;
                }
                if ($idleBatch && !$state && $monitoring === 'registered' && $policy?->credential_group_id
                    && !$policy->dns_scope && !$policy->dns_credential_id && !$policy->dns_hostname
                    && $member->enabled && !$member->auto_task_id && !$member->credential_wait_task_id)
                    $state['switch_template_available'] = true;
                if (isset($binding?->verification['binding_dns']['rebind'])) $state = ['binding_state'=>'first_dns'];
                if ($readiness && $current && $member->enabled && !$member->auto_task_id && !$binding && !$state)
                    $state['readiness_issue'] = $readiness->policy($policy);
                return $member->toArray() + $state + ($binding ? ['binding_state' => $binding->status,
                    'binding_dns' => $binding->verification['binding_dns']['preview'] ?? null] : [])
                    + ['policy_name' => $policy?->name, 'policy_current' => $current,
                    'source_monitoring' => $monitoring] + ($monitor ? ['check_evidence' => $info] : [])
                    + ($blockers ? ['credential_blockers' => $blockers] : []);
            })->all(),
            'latest_run' => $run?->only(['id', 'status', 'reason', 'service_revision', 'created_at', 'finished_at'])];
    }
    private function monitorEvidence(Policy $policy, ?MachineOwnedInstance $source, ?int $interval): array
    {
        $now = now()->timestamp;
        $id = $source?->policy_revision === $policy->revision ? $source->installation_id : null;
        $summary = $this->withSourceEvidence(fn () => MachineFailoverAcceptedReports::forMonitoring($policy->id,
            fn () => app(MachineFailoverObserver::class)->summary($policy, $now, $id)));
        $probe = $summary['probe'] ?? [];
        $offline = ($probe['reason'] ?? null) === MachineFailoverOffline::FAILED && $summary['evidence_current'];
        $live = !$offline && in_array($probe['state'] ?? null, ['healthy','failed'], true) && ($probe['valid_until'] ?? 0) >= $now;
        $targets = $live ? collect($probe['targets'])->groupBy('target_ip') : collect();
        $current = $live && $summary['evidence_current'];
        // Never turn a last known observation into a live probe or carry a streak across an identity change.
        $last = null;
        if ($summary['available'] && $source && $source->policy_revision === $policy->revision) {
            $last = MachineFailoverObservation::query()->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)
                ->where('installation_id', $source->installation_id)->whereIn('state', ['healthy','failed'])
                ->where('reason','!=',MachineFailoverOffline::FAILED)->where('checked_at', '<=', $now)->latest('id')->first();
        }
        $pending = !$current && $live && $summary['collecting'] && $last && $last->valid_until >= $now
            && $last->checked_at < $probe['checked_at'] && $last->installation_id === $probe['installation_id']
            && hash_equals($last->context_key, $probe['context_key'])
            && !MachineFailoverObservation::query()->where('policy_id', $policy->id)->where('id', '>', $last->id)->exists();
        $recent = $summary['available'] && $id ? MachineFailoverObservation::query()
            ->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)
            ->whereBetween('observed_at', [$source->created_at ?? 0, $now])
            ->where(fn ($q) => $q->where('installation_id', $id)->orWhereNull('installation_id'))
            ->latest('id')->limit(128)->get(['installation_id','context_key','state','reason','checked_at','observed_at'])->all() : [];
        $diagnostic = MachineSamplingDiagnostics::present($summary, $id ?? '', $recent, $interval, $now);
        $awaitingWrite = $pending || (!$last && $live) || $diagnostic['state'] === 'pending';
        return [
            'diagnostic' => $diagnostic,
            // Preserve the legacy last-seen timestamp, but never a validity window for historical evidence.
            'probe_at' => $live ? $probe['checked_at'] : $last?->checked_at, 'valid_until' => $live ? $probe['valid_until'] : null,
            'reachable' => $targets->filter(fn ($group) => $group->contains('status', 'reachable'))->count(),
            'targets' => $targets->count(), 'last_probe_at' => $last?->checked_at, 'collected_at' => $last?->observed_at,
            'collection' => !$summary['collecting'] ? 'disabled' : ($current || $offline ? 'current' : ($awaitingWrite ? 'pending'
                : ($last ? 'interrupted' : 'waiting'))),
            'failures' => $current || $offline ? $summary['observed_failures'] : null, 'threshold' => $policy->failure_threshold,
            'previous_failures' => $pending ? $last->consecutive_failures : null,
            'previous_valid_until' => $pending ? $last->valid_until : null,
        ];
    }

    public function save(array $input, int $admin, bool $monitor = false): array
    {
        $this->actor($admin);
        if (!$this->available()) throw new CloudException('migration_required');
        if (array_diff(array_keys($input), ['id', 'expected_revision', 'name', 'max_parallel', 'attempt_limit', 'monthly_cap_usd', 'members'])) throw new CloudException('invalid_service');
        if (!array_key_exists('id', $input)) $input += ['max_parallel' => 1, 'attempt_limit' => 2, 'members' => []];
        $name = $this->name($input['name'] ?? null);
        foreach (['max_parallel' => [1, 10], 'attempt_limit' => [1, 100]] as $key => [$min, $max]) {
            if (!is_int($input[$key] ?? null) || $input[$key] < $min || $input[$key] > $max) throw new CloudException('invalid_service');
        }
        $cap = $input['monthly_cap_usd'] ?? 0;
        if (!is_numeric($cap) || !is_finite((float) $cap) || $cap < 0 || $cap > 10000 || round((float) $cap, 2) !== (float) $cap) throw new CloudException('invalid_budget');
        if (!is_array($input['members'] ?? null) || !array_is_list($input['members']) || count($input['members']) > 10) throw new CloudException('invalid_members');
        if (isset($input['id']) && (!is_int($input['id']) || $input['id'] < 1 || !is_int($input['expected_revision'] ?? null))) throw new CloudException('config_changed');
        [$view, $newlyEnabled] = $this->locked(fn () => DB::transaction(function () use ($input, $admin, $name, $cap, $monitor) {
            $this->actor($admin); $service = isset($input['id']) ? Service::query()->lockForUpdate()->findOrFail($input['id']) : new Service();
            if ($service->exists && $service->revision !== $input['expected_revision']) throw new CloudException('config_changed');
            if (MachineTemplateRebind::entry($service)) throw new CloudException('binding_incomplete');
            if (count($input['members']) + count($service->pending_members ?? []) > 10) throw new CloudException('invalid_members');
            if (!$service->exists && Service::query()->count() >= 50) throw new CloudException('limit_reached');
            if ($service->exists && Run::query()->where('service_id', $service->id)->where('status', 'running')->exists()) throw new CloudException('run_active');
            if ($service->exists && $this->nativeHistory($service->id, true)) throw new CloudException('run_active');
            if ($service->exists) app(MachineFailoverManagedDns::class)->rememberSettingsScope($service->id, $service->revision, $admin);
            $seen = []; $machines = []; $values = [];
            $previous = $monitor && $service->exists ? Member::query()->where('service_id', $service->id)->get()->keyBy('policy_id') : collect();
            foreach ($input['members'] as $row) {
                if (!is_array($row) || array_diff(array_keys($row), ['policy_id', 'policy_revision', 'name', 'priority', 'enabled', 'attempt_limit'])
                    || !is_int($row['policy_id'] ?? null) || !is_int($row['policy_revision'] ?? null) || !is_bool($row['enabled'] ?? null)
                    || !is_int($row['priority'] ?? null) || $row['priority'] < 1 || $row['priority'] > 100) throw new CloudException('invalid_members');
                $policy = Policy::query()->selectable()->find($row['policy_id']);
                if (!$policy || $policy->revision !== $row['policy_revision']) throw new CloudException('member_policy_changed');
                if (isset($seen[$policy->id]) || (isset($machines[$policy->machine_id]) && (!$service->exists ||
                    Member::query()->where('service_id', $service->id)->where('machine_id', $policy->machine_id)
                        ->whereIn('policy_id', [$machines[$policy->machine_id], $policy->id])->count() !== 2))) throw new CloudException('duplicate_member');
                if (Member::query()->where(fn ($query) => $query->where('policy_id', $policy->id)->orWhere('machine_id', $policy->machine_id))
                    ->when($service->exists, fn ($query) => $query->where('service_id', '!=', $service->id))->exists()) throw new CloudException('member_in_use');
                if (MachineFailoverExistingSource::isDraft($policy)
                    && (!$service->exists || !Member::query()->where('service_id', $service->id)->where('policy_id', $policy->id)->exists())) {
                    app(MachineFailoverExistingSource::class)->assertDraftCurrent($policy);
                }
                $seen[$policy->id] = true; $machines[$policy->machine_id] = $policy->id;
                if (array_key_exists('attempt_limit', $row)) {
                    if (!Schema::hasColumn('v2_machine_failover_member', 'attempt_limit')) throw new CloudException('migration_required');
                    if ($row['attempt_limit'] !== null && (!is_int($row['attempt_limit']) || $row['attempt_limit'] < 1 || $row['attempt_limit'] > 20)) throw new CloudException('invalid_members');
                }
                $values[] = $row + ['machine_id' => $policy->machine_id];
                $values[array_key_last($values)]['name'] = $this->name($row['name'] ?? null);
            }
            foreach ($service->pending_members ?? [] as $pending) {
                if (!isset($machines[$pending['policy']['machine_id']])) throw new CloudException('member_in_use');
            }
            $removed = $service->exists ? Member::query()->where('service_id', $service->id)->whereNotIn('policy_id', array_keys($seen)) : null;
            if ($removed && (clone $removed)->whereIn('policy_id', Policy::query()->select('id')
                ->where('slot', 'like', MachineFailoverPendingSource::SLOT_PREFIX . '%'))->exists()) throw new CloudException('member_audit_retained');
            if ($removed && Schema::hasTable('v2_machine_failover_dns_slot') && \App\Models\MachineFailoverDnsSlot::query()
                ->whereIn('member_id', (clone $removed)->select('id'))->exists()) throw new CloudException('dns_member_in_use');
            if ($removed && (clone $removed)->exists() && (Run::query()->where('service_id', $service->id)->exists() || $this->nativeHistory($service->id))) throw new CloudException('member_audit_retained');
            $removed?->delete();
            $service->fill(['name' => $name, 'max_parallel' => $input['max_parallel'], 'attempt_limit' => $input['attempt_limit'],
                'monthly_cap_usd' => array_key_exists('monthly_cap_usd', $input) ? (float) $cap : ($service->monthly_cap_usd ?? 0),
                'revision' => $service->exists ? $service->revision + 1 : 1, 'updated_by' => $admin])->save();
            $newlyEnabled = [];
            $auto = app(MachineFailoverServiceAuto::class);
            if ($service->wasRecentlyCreated && $auto->timingAvailable()) $auto->initialize($service->id, $service->revision, $admin);
            foreach ($values as $row) {
                $member = Member::query()->updateOrCreate(['service_id' => $service->id, 'policy_id' => $row['policy_id']], $row);
                if ($monitor && $member->enabled && !$previous->get($member->policy_id)?->enabled) $newlyEnabled[] = $member->id;
            }
            return [$this->present($service->fresh()), $newlyEnabled];
        }));
        return $this->registerSources($view, $newlyEnabled, $admin);
    }

    public function addSourceMember(array $input, int $admin, bool $monitor = false): array
    {
        $this->actor($admin);
        if (!$this->available()) throw new CloudException('migration_required');
        $mode = $input['mode'] ?? 'admit';
        if ($monitor && in_array($mode, ['rebind_template','edit_rebind_template','switch_template'],true)) {
            if (!$this->monitoringAvailable() || !app(MachineFailoverServiceAuto::class)->available()
                || !Schema::hasColumn('v2_machine_failover_service','pending_members')) throw new CloudException('migration_required');
            return app(MachineFailoverSourceAdmission::class)->bindTemplate($input,$admin);
        }
        if ($monitor && in_array($mode, ['rebind','end_wait','unbind','restore_binding','sync_binding_dns'], true)) {
            if (!$this->monitoringAvailable() || !app(MachineFailoverServiceAuto::class)->available())
                throw new CloudException('migration_required');
            return $this->withSourceEvidence(fn () => $mode === 'rebind'
                ? app(MachineFailoverSourceAdmission::class)->rebind($input, $admin)
                : app(MachineFailoverSourceAdmission::class)->bindingAction($input, $admin));
        }
        $pendingId = $input['pending_id'] ?? null;
        if (!in_array($mode, ['template', 'discard', 'admit'], true)
            || (($pendingId !== null || isset($input['pending_revision'])) && (!is_string($pendingId) || !\Illuminate\Support\Str::isUuid($pendingId)
                || !is_int($input['pending_revision'] ?? null) || $input['pending_revision'] < 1))
            || ($mode === 'discard' && !$pendingId)
            || array_diff(array_keys($input), ['service_id', 'expected_revision', 'policy', 'mode', 'pending_id', 'pending_revision'])
            || !is_int($input['service_id'] ?? null) || $input['service_id'] < 1
            || !is_int($input['expected_revision'] ?? null) || $input['expected_revision'] < 1
            || ($mode !== 'discard' && !is_array($input['policy'] ?? null))
            || ($mode === 'admit' && !$monitor && !is_string($input['policy']['existing_source_proof'] ?? null))) throw new CloudException('invalid_members');
        if ($mode !== 'admit' || $pendingId !== null) {
            if (!Schema::hasColumn('v2_machine_failover_service', 'pending_members')
                || !Schema::hasIndex('v2_machine_failover_member', 'failover_member_machine_policy')) throw new CloudException('migration_required');
            if ($mode !== 'admit') return $this->editPending($input, $admin, $mode === 'discard');
            if (isset($input['policy']['id']) || isset($input['policy']['expected_revision'])) throw new CloudException('invalid_members');
            if (!is_string($input['policy']['existing_source_proof'] ?? null)) throw new CloudException('source_identity_unverified');
        }
        $draft = $input['policy'];
        if (array_key_exists('id', $draft) || array_key_exists('expected_revision', $draft)) {
            if (!is_int($draft['id'] ?? null) || $draft['id'] < 1 || !is_int($draft['expected_revision'] ?? null)
                || $draft['expected_revision'] < 1) throw new CloudException('invalid_members');
        }
        $id = $input['service_id']; $revision = $input['expected_revision'];
        $policyId = $monitor ? ($draft['id'] ?? null) : null;
        $target = $this->memberTarget($id, $revision, $policyId, $pendingId);
        if ($pendingId !== null) {
            $pos = $this->pendingPosition($target->pending_members ?? [], $input);
            if (isset($target->pending_members[$pos]['first_task_id'])) throw new CloudException('task_active');
            if ($target->pending_members[$pos]['policy']['machine_id'] !== ($draft['machine_id'] ?? null)) throw new CloudException('config_changed');
            $this->assertPendingPeersOwned($id, $draft['machine_id']);
        }
        // Policy saving already holds the writer lock and rechecks source identity in its transaction.
        [$view, $memberId] = $this->withSourceEvidence(fn () => app(MachineFailoverPolicyService::class)->save($draft, $admin,
            function (Policy $policy) use ($id, $revision, $admin, $policyId, $pendingId, $input) {
            $service = $this->memberTarget($id, $revision, $policyId, $pendingId);
            if ($pendingId !== null) {
                $this->assertPendingPeersOwned($id, $policy->machine_id);
                $rows = $service->pending_members ?? [];
                $pos = $this->pendingPosition($rows, $input);
                if (isset($rows[$pos]['first_task_id'])) throw new CloudException('task_active');
                $draft = $input['policy'];
                unset($draft['existing_source_proof']);
                if ($rows[$pos]['policy'] != app(MachineFailoverPolicyService::class)->pendingTemplate($draft))
                    throw new CloudException('config_changed');
                array_splice($rows, $pos, 1);
                $service->pending_members = $rows ?: null;
            } elseif (collect($service->pending_members ?? [])->contains(fn ($row) => $row['policy']['machine_id'] === $policy->machine_id
                && $row['policy']['name'] === $policy->name)) throw new CloudException('duplicate_member');
            if (!MachineFailoverExistingSource::isDraft($policy)) throw new CloudException('existing_source_draft_only');
            if (Member::query()->where('machine_id', $policy->machine_id)->where('service_id', '!=', $id)->exists()) throw new CloudException('member_in_use');
            $linked = Member::query()->where('policy_id', $policy->id)->first();
            if ($linked && (!$policyId || $linked->service_id !== $id || $linked->machine_id !== $policy->machine_id
                || $linked->policy_id !== $policyId)) throw new CloudException('member_in_use');
            // Policy saving already verified the editor's expected revision. Rebind the same member
            // after an older, separately saved policy edit, but never downgrade its revision.
            if ($linked && $linked->policy_revision >= $policy->revision) throw new CloudException('member_policy_changed');
            $provider = app(MachineFailoverCredentials::class)->provider($policy);
            if ($provider === null || !MachineProvisionProviders::validTemplateIds($provider, $policy->region, $policy->size, $policy->image)) {
                throw new CloudException('template_unsupported');
            }
            $member = $linked ?? new Member(['service_id' => $id, 'policy_id' => $policy->id, 'machine_id' => $policy->machine_id,
                'priority' => min(100, 1 + (int) Member::query()->where('service_id', $id)->max('priority')), 'enabled' => true]);
            $member->fill(['policy_revision' => $policy->revision, 'name' => $policy->name])->save();
            $service->fill(['revision' => $service->revision + 1, 'updated_by' => $admin])->save();
            return [$this->present($service), $member->id];
        }, $monitor, $id));
        return $monitor ? $this->registerSources($view, [$memberId], $admin) : $view;
    }

    /** Called under the policy writer lock, in the same transaction as the policy save. */
    public function memberForTemplateChange(Policy $policy, array $edit, array $values): Member
    {
        $service = Service::query()->lockForUpdate()->findOrFail($edit['service_id']);
        $member = Member::query()->where('service_id', $service->id)->where('policy_id', $policy->id)->lockForUpdate()->find($edit['member_id']);
        if (!$member || $member->machine_id !== $policy->machine_id || $service->revision !== $edit['revision']
            || $member->policy_revision !== $policy->revision || ($values['size'] === $policy->size
                && ($values['create_ipv6'] ?? true) === ($policy->create_ipv6 ?? true))) throw new CloudException('config_changed');
        if (!MachineProvisionProviders::validTemplateIds(app(MachineFailoverCredentials::class)->provider($policy) ?? '',
            $policy->region, $values['size'], $policy->image)) throw new CloudException('template_unsupported');
        if (($values['credential_group_id'] ?? null) !== $policy->credential_group_id || ($values['provider'] ?? null) !== $policy->provider)
            throw new CloudException('owned_identity_locked');
        app(MachineFailoverHandover::class)->assertSettledForManaged($service->id);
        if ($this->nativeHistory($service->id, true) || Run::query()->where('service_id', $service->id)->where('status', 'running')->exists()
            || \App\Models\MachineFailoverHandoverGrant::query()->where('service_id', $service->id)->whereNotNull('writer_slot')->exists()
            || \App\Models\MachineProvisionTask::query()->where('machine_id', $policy->machine_id)->where('slot', $policy->slot)
                ->whereNotIn('status', ['accepted', 'failed', 'cancelled'])->exists()) throw new CloudException('run_active');
        if (Schema::hasTable(MachineFailoverServiceAuto::TABLE) && DB::table(MachineFailoverServiceAuto::TABLE)
            ->where('service_id', $service->id)->where('enabled', true)->exists()) throw new CloudException('disable_auto_for_template');
        app(MachineInstanceOwnership::class)->assertExclusive($policy);
        return $member;
    }

    public function linkMemberTemplate(Policy $next, Member $member, int $admin): void
    {
        $previous = $member->policy_revision;
        if (array_diff(array_keys($next->getDirty()), ['size', 'create_ipv6', 'revision', 'updated_by', 'catalog_fingerprint', 'catalog_checked_at']))
            throw new CloudException('member_size_only');
        $dns = app(MachineFailoverManagedDns::class);
        $service = Service::query()->findOrFail($member->service_id);
        $binding = $dns->find($service->id);
        if ($binding) {
            $snapshot = $this->snapshot($service->id, $service->revision);
            $anchor = $binding->payload['pin']['member_id'] ?? null;
            // Inherited children are not the pinned A owner and cannot change its identity.
            if (!is_int($anchor) || ($member->id !== $anchor && (!$member->auto_joined_at
                || in_array($member->id,array_column($snapshot['members'],'id'),true)))) throw new CloudException('managed_dns_scope_changed');
            $dns->assertCurrent($binding, $snapshot, $admin, $anchor, initiating: true, settingsOnly: true);
        }
        if (DB::transactionLevel() < 1 || $next->revision !== $previous + 1
            || MachineOwnedInstance::query()->where('active_policy_id', $next->id)->where('status', 'active')->where('policy_revision', $previous)
                ->update(['policy_revision' => $next->revision]) !== 1) throw new CloudException('source_ownership_unverified');
        $member->fill(['policy_revision' => $next->revision])->save();
        $next->save();
        $service->fill(['revision' => $service->revision + 1, 'updated_by' => $admin])->save();
        if ($binding) $dns->anchorMemberTemplate($binding, $this->snapshot($service->id, $service->revision), $anchor);
    }

    public function retrySourceMonitoring(array $input, int $admin): array
    {
        $this->actor($admin);
        if (!$this->available()) throw new CloudException('migration_required');
        if (array_diff(array_keys($input), ['service_id', 'expected_revision', 'member_id'])) throw new CloudException('invalid_members');
        foreach (['service_id', 'expected_revision', 'member_id'] as $key)
            if (!is_int($input[$key] ?? null) || $input[$key] < 1) throw new CloudException('invalid_members');
        $service = Service::query()->useWritePdo()->find($input['service_id']);
        if (!$service || $service->revision !== $input['expected_revision']) throw new CloudException('config_changed');
        $view = $this->present($service);
        $member = collect($view['members'])->firstWhere('id', $input['member_id']);
        if (!$member || !$member['enabled'] || !in_array($member['source_monitoring'], ['pending', 'registered'], true))
            throw new CloudException('source_admission_not_pending');
        return $this->registerSources($view, [$member['id']], $admin);
    }

    private function registerSources(array $view, array $memberIds, int $admin): array
    {
        $pending = array_filter($view['members'], fn ($member) => $member['enabled'] && $member['source_monitoring'] === 'pending'
            && in_array($member['id'], $memberIds, true));
        if (!$pending) return $view;
        $available = $this->monitoringAvailable();
        $failures = []; $revision = $view['revision']; $deadline = microtime(true) + 10;
        foreach ($pending as $member) {
            try {
                if (!$available) throw new CloudException('migration_required');
                if (microtime(true) >= $deadline) throw new CloudException('source_monitoring_retry');
                $scope = ['service_id' => $view['id'], 'service_revision' => $revision,
                    'member_id' => $member['id'], 'machine_id' => $member['machine_id'], 'admin_id' => $admin];
                $admitted = $this->withSourceEvidence(fn () => app(MachineFailoverSourceAdmission::class)->admitConfigured($scope));
                $revision = $admitted['service_revision'];
            } catch (CloudException $error) {
                $code = $error->getMessage();
                $failures[$member['id']] = preg_match('/^[a-z0-9_]{1,80}$/D', $code) ? $code : 'source_monitoring_failed';
            } catch (LockTimeoutException) {
                $failures[$member['id']] = 'busy';
            } catch (\Exception) {
                $failures[$member['id']] = 'source_monitoring_failed';
            }
        }
        $this->actor($admin);
        $current = $this->present(Service::query()->useWritePdo()->findOrFail($view['id']));
        foreach ($current['members'] as &$row) {
            if ($row['source_monitoring'] === 'pending' && isset($failures[$row['id']]))
                $row['source_monitoring_error'] = $failures[$row['id']];
        }
        return $current;
    }

    private function monitoringAvailable(): bool
    {
        foreach (['v2_machine_failover_execution', 'v2_machine_failover_handover_grant', 'v2_machine_owned_instance',
            'v2_server_machine_release'] as $table) if (!Schema::hasTable($table)) return false;
        return true;
    }

    private function withSourceEvidence(callable $work): mixed
    {
        return class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::withEvidence($work) : $work();
    }

    private function assertPendingPeersOwned(int $service, int $machine): void
    {
        $peers = Member::query()->where('service_id', $service)->where('machine_id', $machine)->get();
        if ($peers->isEmpty() || !Schema::hasTable('v2_machine_owned_instance')) throw new CloudException('source_identity_unverified');
        foreach ($peers as $peer) {
            if (!MachineOwnedInstance::query()->where('policy_id', $peer->policy_id)->where('active_policy_id', $peer->policy_id)
                ->where('policy_revision', $peer->policy_revision)->where('status', 'active')->whereNotNull('resource_id')->exists())
                throw new CloudException('source_identity_unverified');
        }
    }

    private function pendingPosition(array $rows, array $input): int
    {
        foreach ($rows as $i => $row) if (!isset($row['rebind']) && $row['id'] === $input['pending_id'] && $row['revision'] === $input['pending_revision']) return $i;
        throw new CloudException('config_changed');
    }

    private function editPending(array $input, int $admin, bool $discard): array
    {
        $group = $input['policy']['credential_group_id'] ?? null;
        if (!$discard && !is_int($group)) throw new CloudException('group_missing');
        $write = fn () => DB::transaction(function () use ($input, $admin, $discard) {
            $this->actor($admin);
            $service = Service::query()->lockForUpdate()->findOrFail($input['service_id']);
            if ($service->revision !== $input['expected_revision']) throw new CloudException('config_changed');
            $rows = $service->pending_members ?? [];
            MachineTemplateRebind::assertPeerEditAllowed($service, $admin);
            $pos = isset($input['pending_id']) ? $this->pendingPosition($rows, $input) : null;
            if ($pos !== null && isset($rows[$pos]['first_task_id']) && !\App\Models\MachineProvisionTask::query()
                ->whereKey($rows[$pos]['first_task_id'])->whereNull('dispatched_at')->whereIn('status', ['failed','cancelled'])->exists())
                throw new CloudException('task_active');
            if ($discard) array_splice($rows, $pos, 1);
            else {
                $template = app(MachineFailoverPolicyService::class)->pendingTemplate($input['policy']);
                $members = Member::query()->where('service_id', $service->id);
                $machine = $template['machine_id'];
                if ($pos !== null && $rows[$pos]['policy']['machine_id'] !== $machine) throw new CloudException('config_changed');
                if (!ServerMachine::query()->whereKey($machine)->where('is_active', true)->exists()) throw new CloudException('machine_inactive');
                if (!(clone $members)->where('machine_id', $machine)->exists()
                    || Member::query()->where('machine_id', $machine)->where('service_id', '!=', $service->id)->exists()) throw new CloudException('member_in_use');
                if ((clone $members)->where('machine_id', $machine)->where('name', $template['name'])->exists()) throw new CloudException('duplicate_member');
                foreach ($rows as $i => $row) {
                    if ($i === $pos || $row['policy']['machine_id'] !== $machine || $row['policy']['name'] !== $template['name']) continue;
                    if ($pos === null && $row['policy'] == $template) return $this->present($service);
                    throw new CloudException('duplicate_member');
                }
                if ($pos === null && count(MachineTemplateRebind::pendingPeers($service)) + $members->count() >= 10)
                    throw new CloudException('invalid_members');
                $rows[$pos ?? count($rows)] = ['id' => $input['pending_id'] ?? (string) \Illuminate\Support\Str::uuid(),
                    'revision' => ($input['pending_revision'] ?? 0) + 1, 'policy' => $template];
            }
            // Templates have no cloud identity or execution rights; leave the active service revision intact.
            $service->pending_members = $rows ?: null;
            $service->updated_by = $admin;
            $service->save();
            return $this->present($service);
        });
        return $this->locked(fn () => $discard ? $write() : app(MachineCloudGroupService::class)->withGroup($group, $write));
    }

    private function memberTarget(int $id, int $revision, ?int $policyId = null, ?string $pendingId = null): Service
    {
        $service = Service::query()->find($id);
        if (!$service || $service->revision !== $revision) throw new CloudException('config_changed');
        if (Run::query()->where('service_id', $id)->where('status', 'running')->exists() || $this->nativeHistory($id, true)) {
            throw new CloudException('run_active');
        }
        $members = Member::query()->where('service_id', $id);
        if ($members->count() + count($service->pending_members ?? []) >= 10 && (!$policyId || !$members->where('policy_id', $policyId)->exists())
            && (!$pendingId || !collect($service->pending_members ?? [])->contains('id', $pendingId)))
            throw new CloudException('invalid_members');
        return $service;
    }
    public function drop(int $id, int $revision, int $admin): void
    {
        $this->actor($admin); if (!$this->available()) throw new CloudException('migration_required');
        $this->locked(fn () => DB::transaction(function () use ($id, $revision, $admin) {
            $this->actor($admin); $service = Service::query()->lockForUpdate()->findOrFail($id);
            if ($service->revision !== $revision) throw new CloudException('config_changed');
            if (array_column($service->pending_members ?? [], 'first_task_id')) throw new CloudException('service_in_use');
            if (Member::query()->where('service_id', $id)->whereIn('policy_id', Policy::query()->select('id')
                ->where('slot', 'like', MachineFailoverPendingSource::SLOT_PREFIX . '%'))->exists()) throw new CloudException('service_in_use');
            if (Schema::hasTable('v2_machine_failover_dns_set') && \App\Models\MachineFailoverDnsSet::query()->where('service_id', $id)->exists()) throw new CloudException('dns_set_in_use');
            if (Run::query()->where('service_id', $id)->exists() || $this->nativeHistory($id)) throw new CloudException('service_in_use');
            Member::query()->where('service_id', $id)->delete(); $service->delete();
        }));
    }

    public function snapshot(int $id, int $revision): array
    {
        $service = Service::query()->findOrFail($id);
        if ($service->revision !== $revision) throw new CloudException('config_changed');
        return $this->buildSnapshot($service);
    }

    public function latestSnapshot(int $id): array
    {
        return $this->buildSnapshot(Service::query()->useWritePdo()->findOrFail($id));
    }

    private function buildSnapshot(Service $service): array
    {
        $id = $service->id;
        // This is the pinned execution snapshot, not the roster of sources being observed.
        $members = Member::query()->where('service_id', $id)->where('enabled', true)
            ->when(Schema::hasColumn('v2_machine_failover_member', 'auto_joined_at'), fn ($q) => $q->whereNull('auto_joined_at'))
            ->orderBy('priority')->orderBy('id')->get();
        if ($members->isEmpty()) throw new CloudException('enabled_member_required');
        $result = ['service' => $service->only(['id', 'revision', 'max_parallel', 'attempt_limit', 'monthly_cap_usd']), 'members' => []];
        foreach ($members as $member) {
            $policy = Policy::query()->find($member->policy_id); $machine = $policy ? ServerMachine::query()->find($policy->machine_id) : null;
            if (!$policy || $policy->revision !== $member->policy_revision || $policy->machine_id !== $member->machine_id) throw new CloudException('member_policy_changed');
            if (!$machine || !$machine->is_active || !hash_equals($policy->machine_authority, hash('sha256', (string) $machine->token))) throw new CloudException('source_changed');
            $pool = app(MachineFailoverCredentials::class); $provider = $pool->provider($policy);
            if ($pool->grouped($policy)) $credential = $pool->pool($policy->credential_group_id, $provider)['fingerprint'];
            else {
                $account = MachineCloudAccount::query()->find($policy->account_id);
                if (!$account || $account->revision !== $policy->account_revision) throw new CloudException('account_changed');
                $credential = hash('sha256', $account->id . ':' . $account->revision);
            }
            $dns = $policy->dns_credential_id ? MachineDnsCredential::query()->find($policy->dns_credential_id) : null;
            if ($dns && $dns->revision !== $policy->dns_credential_revision) throw new CloudException('dns_credential_changed');
            $projection = $member->only(['id', 'name', 'policy_id', 'policy_revision', 'machine_id', 'priority']);
            // Preserve old snapshots until an explicit member limit is configured.
            if ($member->attempt_limit !== null) $projection['attempt_limit'] = $member->attempt_limit;
            $projection['policy'] = $policy->only(['region', 'size', 'image', 'slot', 'monthly_limit_usd', 'daily_limit', 'failure_threshold', 'stale_after_seconds',
                'isolation_confirmed', 'dns_hostname', 'dns_credential_id', 'dns_credential_revision']);
            $projection += ['provider' => $provider, 'credential_fingerprint' => $credential, 'dns_exists' => $dns !== null,
                'dns_fingerprint' => $dns ? hash('sha256', $dns->id . ':' . $dns->revision . ':' . $dns->provider) : null];
            if ($provider !== 'linode' && $policy->create_ipv6 === false) $projection['policy']['create_ipv6'] = false;
            $result['members'][] = $projection;
        }
        if (Schema::hasTable('v2_machine_failover_dns_set') && \App\Models\MachineFailoverDnsSet::query()->where('service_id', $id)->exists()) {
            if (!Schema::hasTable('v2_machine_failover_dns_slot') || !Schema::hasTable('v2_machine_failover_dns_run')) throw new CloudException('migration_required');
            $sets = \App\Models\MachineFailoverDnsSet::query()->where('service_id', $id)->orderBy('id')->get();
            $result['dns_sets'] = $sets->map(fn ($set) => $set->only(['id', 'revision', 'credential_id', 'credential_revision', 'provider', 'zone', 'zone_name', 'hostname', 'ttl'])
                + ['slots' => \App\Models\MachineFailoverDnsSlot::query()->where('set_id', $set->id)->orderBy('id')->get()
                    ->map(fn ($slot) => $slot->only(['id', 'member_id', 'type', 'line', 'marker']))->all()])->all();
            if ($sets->count() === 1) $result = MachineMemberDnsExecutionScope::project($result,$sets->first());
        }
        return $result;
    }
    public function fingerprint(array $snapshot): string { return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)); }
    private function nativeHistory(int $service, bool $active = false): bool
    {
        if ($active && Schema::hasTable('v2_machine_failover_dns_run') && \App\Models\MachineFailoverDnsRun::query()
            ->where('service_id', $service)->where('status', 'running')->exists()) return true;
        return Schema::hasTable('v2_machine_failover_execution') && \App\Models\MachineFailoverExecution::query()->where('service_id', $service)
            ->when($active, fn ($query) => $query->where('status', 'running'))->exists();
    }
    private function name(mixed $name): string
    {
        if (!is_string($name) || preg_match('/[\x00-\x1F\x7F]/', $name)) throw new CloudException('invalid_name');
        $name = preg_replace('/\s+/u', ' ', trim($name));
        if (!$name || mb_strlen($name) > 80) throw new CloudException('invalid_name');
        return $name;
    }
}
