<?php

declare(strict_types=1);

namespace App\Services\ServerMachine;

use App\Jobs\RecordMachineRiskEventJob;
use App\Models\MachineRiskEvent;
use App\Models\MachineRiskInvestigation;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\SubscriptionAiBehaviorService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MachineRiskEventService
{
    public function authority(ServerMachine $machine): string
    {
        return hash_hmac('sha256', $machine->id . ':' . $machine->token, (string) config('app.key'));
    }

    /** Cache-only edge detection on the existing report path. No model/SQL writes. */
    public function observe(ServerMachine $machine, ?array $report, ?string $installation = null, array $status = []): void
    {
        if ($report === null || isset($report['candidate_session']) || !$machine->is_active || !config('app.key')) return;
        if ($installation !== null && !\App\Services\Node\NodeReportSource::installation($installation)) return;
        try { $policy = app(MachineRiskSettings::class)->snapshot(); }
        catch (\Throwable) { return; }
        if ($policy['settings']['enabled'] !== true) return;
        $validator = app(MachineEntryProbe::class);
        $config = $validator->configuration();
        if (!$config['enabled'] || ($report['revision'] ?? null) !== $config['revision']) return;
        $now = time();
        $probe = $validator->snapshot(['entry_probe' => $report, 'updated_at' => $now], $now, includeToolError: $installation !== null);
        if (!is_int($probe['checked_at'] ?? null) || ($probe['valid_until'] ?? 0) < $now) return;
        $revision = $config['revision'];
        $policyRevision = $policy['revision'];
        $authority = $this->authority($machine);
        $ref = $installation === null ? null : MachineRiskActivity::installationRef((int) $machine->id, $installation);
        $scope = $authority . ':' . $revision . ($ref === null ? '' : ':' . $ref);
        $key = 'machine_risk:edge:v2:' . $scope;
        Cache::lock($key . ':lock', 3)->get(function () use ($key, $scope, $probe, $revision, $policyRevision, $authority, $machine, $config, $ref, $status, $now): void {
            // Probe continuity is independent of the policy that authorizes an event.
            $legacy = 'machine_risk:edge:' . $scope . ':';
            $priorKeys = [$legacy . $policyRevision, $legacy . ($policyRevision - 1)];
            $keys = $ref === null ? [$key, ...$priorKeys] : [$key];
            $states = Cache::many($keys);
            // A compatible rollback can have advanced the legacy key after v2 stopped writing.
            $state = MachineRiskContinuity::newest(...array_map(fn ($cacheKey) => $states[$cacheKey] ?? null, $keys));
            $at = $probe['checked_at'];
            $last = $state['last_checked_at'] ?? 0;
            if ($at <= $last) {
                // Materialize a matching fresh report without counting or dispatching it again.
                if ($at === $last && $state !== ($states[$key] ?? null)) Cache::put($key, $state, 21600);
                return;
            }
            if ($at - ($state['last_checked_at'] ?? $at) > $config['interval_seconds'] * 2 + 30) {
                $state['failure_rounds'] = 0; unset($state['first_failure_at']);
            }
            $state['last_checked_at'] = $at;
            $complete = $probe['unknown_targets'] === 0;
            if ($probe['status'] === 'reachable' && ($ref === null || $complete)) {
                if (isset($state['episode'])) RecordMachineRiskEventJob::dispatch($state['episode'], $at);
                $state = ['last_checked_at' => $at, 'last_reachable_at' => $at, 'failure_rounds' => 0,
                    'last_event_at' => $state['last_event_at'] ?? null];
            } elseif ($probe['configured_targets'] > 0 && $probe['unknown_targets'] === 0
                && $probe['unreachable_targets'] === $probe['configured_targets']) {
                $state['first_failure_at'] ??= $at;
                $state['failure_rounds'] = min(2, ($state['failure_rounds'] ?? 0) + 1);
                $confirmed = ($probe['consecutive_failures'] ?? $state['failure_rounds']) >= 2;
                if ($confirmed && ($ref === null || $state['failure_rounds'] >= 2) && !isset($state['episode']) && $at - (int) ($state['last_event_at'] ?? 0) >= 300) {
                    $lastReachable = $state['last_reachable_at'] ?? null;
                    if (!is_int($lastReachable) || $lastReachable >= $state['first_failure_at']
                        || $state['first_failure_at'] - $lastReachable > MachineRiskOverlap::MAX_BASELINE_AGE) $lastReachable = null;
                    $episode = ['machine_id' => (int) $machine->id, 'authority_hash' => $authority, 'probe_revision' => $revision, 'policy_revision' => $policyRevision,
                        'detected_at' => $at, 'first_failure_at' => $state['first_failure_at'],
                        'last_reachable_at' => $lastReachable,
                        'probe' => array_intersect_key($probe, array_flip(['status', 'checked_at', 'configured_targets', 'reachable_targets', 'unreachable_targets', 'unknown_targets', 'consecutive_failures']))];
                    if ($ref !== null) $episode['installation_ref'] = $ref;
                    $episode['episode_key'] = hash('sha256', $scope . ':' . $at);
                    RecordMachineRiskEventJob::dispatch($episode);
                    $state['episode'] = $episode;
                    $state['last_event_at'] = $at;
                }
            } else {
                // A tool error or incomplete round breaks failure confirmation, not an open incident.
                $state['failure_rounds'] = 0; unset($state['first_failure_at']);
            }
            if ($ref !== null) {
                $state['probe'] = array_intersect_key($probe, array_flip(['status', 'checked_at', 'valid_until',
                    'configured_targets', 'reachable_targets', 'unreachable_targets', 'unknown_targets', 'consecutive_failures']));
                if (!$complete || ($probe['status'] === 'suspected_blocked' && $state['failure_rounds'] < 2)) {
                    $state['probe']['status'] = 'unknown';
                }
                $state['received_at'] = $now;
                $state['resources'] = [];
                foreach (['cpu', 'mem.total', 'mem.used', 'uptime'] as $field) {
                    $value = data_get($status, $field);
                    if (is_numeric($value) && is_finite((float) $value)) data_set($state['resources'], $field, $value + 0);
                }
            }
            // Keep the open event link across an offline period, not the validity of its last probe.
            Cache::put($key, $state, $ref !== null && isset($state['episode']) ? 7 * 86400 : 21600);
        });
    }

    // Archive is an admin view, not a recovery. Never close an episode or clear
    // its cache on expiry: the same installation can still report a real recovery.
    public function historyStates(\Illuminate\Database\Eloquent\Builder $query): array
    {
        $result = [];
        $revision = app(MachineEntryProbe::class)->configuration()['revision'];
        $query->where('status', 'open')
            ->whereHas('investigation', fn ($q) => $q->whereIn('state', ['expired', 'context_changed']))
            ->select(['id','machine_id','authority_hash','probe_revision','episode_key',
                'evidence->collection_context->installation_ref as installation_ref'])
            ->chunkById(100, function ($rows) use (&$result, $revision) {
                $machines = ServerMachine::query()->whereIn('id', $rows->pluck('machine_id')->unique())
                    ->get(['id', 'is_active', 'token'])->keyBy('id');
                $keys = [];
                foreach ($rows as $event) {
                    $machine = $machines->get($event->machine_id);
                    $ref = $event->installation_ref;
                    if (!$machine?->is_active || $event->probe_revision !== $revision
                        || !hash_equals($this->authority($machine), $event->authority_hash)) {
                        $result[$event->id] = 'context_changed';
                    } elseif (!is_string($ref) || !preg_match('/^[a-f0-9]{64}$/D', $ref)) {
                        $result[$event->id] = 'legacy_identity';
                    } else {
                        $keys[$event->id] = "machine_risk:edge:v2:{$event->authority_hash}:{$revision}:{$ref}";
                    }
                }
                if (!$keys) return;
                $states = Cache::many(array_values(array_unique($keys)));
                $now = time();
                foreach ($rows as $event) {
                    if (!isset($keys[$event->id])) continue;
                    $state = $states[$keys[$event->id]] ?? [];
                    $probe = $state['probe'] ?? [];
                    $same = ($state['episode']['episode_key'] ?? null) === $event->episode_key;
                    $result[$event->id] = match (true) {
                        !$state || ($probe['valid_until'] ?? 0) < $now => 'stale',
                        !$same => 'episode_changed',
                        ($probe['status'] ?? '') === 'suspected_blocked' => 'still_failing',
                        default => 'incomplete',
                    };
                }
            });
        return $result;
    }

    public function installationState(string $authority, string $revision, string $ref): array
    {
        return (array) Cache::get("machine_risk:edge:v2:$authority:$revision:$ref", []);
    }

    public function snapshotForEvent(ServerMachine $machine, MachineRiskEvent $event, bool $forAction = false): array
    {
        $unknown = ['entry_probe' => ['status' => 'unknown', 'checked_at' => null, 'valid_until' => null],
            'load_status' => [], 'telemetry' => ['received_at' => null, 'state' => 'never']];
        if (!$machine->is_active || !hash_equals($this->authority($machine), $event->authority_hash)
            || $event->probe_revision !== app(MachineEntryProbe::class)->configuration()['revision']) return $unknown;
        $ref = $event->evidence['collection_context']['installation_ref'] ?? null;
        if ($ref === null) {
            if (app(MachineIdentityGuard::class)->conflicted((int) $machine->id)) return $unknown;
            $snapshot = app(MachineTelemetryService::class)->snapshot($machine);
            return isset($snapshot['load_status']['entry_probe_installation_id']) ? $unknown : $snapshot;
        }
        if (!is_string($ref) || !preg_match('/^[a-f0-9]{64}$/D', $ref)) return $unknown;
        $state = $this->installationState($event->authority_hash, $event->probe_revision, $ref);
        if (($state['probe']['valid_until'] ?? 0) < time()) return $unknown;
        if ($forAction) {
            if (($state['episode']['episode_key'] ?? null) !== $event->episode_key) return $unknown;
            $known = app(MachineIdentityGuard::class)->knownInstallations((int) $machine->id);
            if (!$known) return $unknown;
            $matches = array_filter($known, fn ($id) => hash_equals($ref, MachineRiskActivity::installationRef((int) $machine->id, $id)));
            if (count($matches) !== 1 || (count($known) > 1
                && !app(MachineRiskNodeSync::class)->currentRuntime($machine, reset($matches)))) return $unknown;
        }
        $age = time() - $state['received_at'];
        return ['entry_probe' => $state['probe'], 'load_status' => $state['resources'],
            'telemetry' => ['received_at' => $state['received_at'], 'state' => $age <= 90 ? 'fresh' : ($age <= 300 ? 'delayed' : 'stale')]];
    }

    public function persist(array $episode, ?int $recoveredAt = null): ?MachineRiskEvent
    {
        $policy = app(MachineRiskSettings::class);
        try { $snapshot = $policy->snapshot(); }
        catch (\Throwable) { return null; }
        $now = time();
        $revision = $episode['policy_revision'] ?? null;
        $current = $revision === $snapshot['revision'];
        $fresh = $episode['detected_at'] >= $now - 1800;
        if ($snapshot['settings']['enabled'] !== true || !is_int($revision) || $revision < 1 || $revision > $snapshot['revision']
            || $episode['detected_at'] > $now + 30
            || ($recoveredAt === null && (!$current || !$fresh))
            || ($recoveredAt !== null && ($recoveredAt < max($episode['detected_at'], $now - 1800) || $recoveredAt > $now + 30))) return null;
        $machine = ServerMachine::query()->find($episode['machine_id']);
        if (!$machine || !$machine->is_active || !hash_equals($this->authority($machine), $episode['authority_hash'])) return null;
        if ($episode['probe_revision'] !== app(MachineEntryProbe::class)->configuration()['revision']) return null;
        $event = MachineRiskEvent::query()->where('episode_key', $episode['episode_key'])
            ->where('machine_id', $machine->id)->where('authority_hash', $episode['authority_hash'])
            ->where('probe_revision', $episode['probe_revision'])->first();
        if (!$event) {
            // An old episode can recover, but it cannot be created or evaluated again.
            if (!$current || !$fresh) return null;
            // Observation rounds are attribution for human review, never automatic credential evidence.
            if (\App\Services\RiskCenter\Ipv4Observation::reviewOnlyEpisode((int)$machine->id,$episode['installation_ref'] ?? null,$episode['detected_at'])) return null;
            $evidence = $this->evidence($machine, $episode, $snapshot['settings']['overlap']['window_minutes'] * 60);
            $action = $snapshot['settings']['overlap']['action'];
            if ($action !== 'review' && $recoveredAt === null && MachineRiskOverlap::hasActionCandidate($evidence['priority_review'] ?? [])) {
                $evidence['credential_action'] = ['action' => $action, 'state' => 'pending', 'at' => time(), 'ref' => null];
            }
            $event = DB::transaction(function () use ($episode, $machine, $recoveredAt, $evidence): MachineRiskEvent {
                $event = MachineRiskEvent::query()->firstOrCreate(['episode_key' => $episode['episode_key']], [
                'machine_id' => $machine->id, 'authority_hash' => $episode['authority_hash'], 'probe_revision' => $episode['probe_revision'],
                'status' => $recoveredAt === null ? 'open' : 'recovered', 'detected_at' => $episode['detected_at'],
                'first_failure_at' => $episode['first_failure_at'], 'last_reachable_at' => $episode['last_reachable_at'],
                'recovered_at' => $recoveredAt, 'evidence' => $evidence,
                'notification_status' => app(MachineRiskSettings::class)->settings()['notify_admin'] ? 'pending' : 'disabled',
                ]);
                if ($event->wasRecentlyCreated) app(MachineRiskInvestigationService::class)->register($event, $episode['policy_revision']);
                return $event;
            });
            if ($event->wasRecentlyCreated) {
                app(MachineRiskCredentialActions::class)->onIncident($event, $episode['policy_revision']);
                app(MachineRiskInvestigationService::class)->notify($event, 'opened');
                if ($recoveredAt === null && app(MachineRiskSettings::class)->settings()['auto_ai']) {
                    app(MachineRiskAnalysis::class)->request($event, true);
                }
            }
        }
        if ($recoveredAt !== null && $recoveredAt >= $event->detected_at && $event->recovered_at === null) {
            $event->forceFill(['status' => 'recovered', 'recovered_at' => $recoveredAt])->save();
            if ($current) app(MachineRiskInvestigationService::class)->recordRecovery($event, $recoveredAt);
        }
        return $event;
    }

    private function evidence(ServerMachine $machine, array $episode, int $failureWindow): array
    {
        $failureAt = MachineRiskOverlap::onset($episode);
        $activity = app(MachineRiskActivity::class)->forMachine((int) $machine->id, $episode['detected_at'], failureAt: $failureAt,
            failureWindow: $failureWindow, installationRef: $episode['installation_ref'] ?? null);
        $candidates = $activity['users']; unset($activity['users']);
        $nodes = $activity['nodes']; unset($activity['nodes']);
        // A render receipt identifies a panel node, not the Agent that handled traffic.
        // Null preserves legacy machine-wide context; an empty scope must never fall back to it.
        $renderScope = isset($episode['installation_ref']) ? [] : null;
        if ($renderScope !== null && $failureAt === null) $candidates = [];
        $subscriptionUntil = $renderScope !== null && $failureAt !== null ? $failureAt - 1 : $episode['detected_at'];
        uasort($candidates, fn ($a, $b) => !empty($b['failure_window_by_node']) <=> !empty($a['failure_window_by_node']) ?: $b['last_at'] <=> $a['last_at']);
        $users = [];
        $accounts = User::query()->whereIn('id', array_slice(array_keys($candidates), 0, 128))
            ->get(['id', 'site_id', 'group_id', 'is_admin', 'is_staff', 'token', 'uuid'])->keyBy('id');
        $eligible = 0;
        foreach ($candidates as $id => $row) {
            $user = $accounts->get($id);
            if (!$user) continue;
            if ($user->is_admin || $user->is_staff) continue;
            $authorized = array_filter($row['node_ids'], fn ($id) => in_array((string) $user->group_id, $nodes[$id] ?? [], true));
            if ($authorized === []) continue;
            $eligible++;
            if (count($users) >= 20) continue;
            $failureSamples = array_intersect_key($row['failure_window_by_node'] ?? [], array_fill_keys($authorized, true));
            $observedNodes = array_fill_keys(array_keys($failureSamples), true);
            usort($failureSamples, fn ($a, $b) => $b['at'] <=> $a['at']);
            $failureSample = $failureSamples[0] ?? [];
            $ref = substr(hash_hmac('sha256', $episode['episode_key'] . ':' . $user->id, (string) config('app.key')), 0, 16);
            if ($renderScope !== null && $observedNodes !== []) {
                $renderScope[(int) $user->id] = ['ref' => $ref, 'nodes' => $observedNodes,
                    'credential' => app(SubscriptionAiBehaviorService::class)->credential($user)];
            }
            $users[] = ['ref' => $ref, 'user_id' => (int) $user->id, 'site_id' => (int) ($user->site_id ?? 0),
                'identity_epoch' => app(MachineRiskComparison::class)->identity($user),
                'activity' => array_diff_key($row, ['node_ids' => true, 'failure_window_by_node' => true]),
                'failure_window_at' => $failureSample['at'] ?? null,
                'failure_window_node_sync' => $failureSample['node_sync'] ?? null,
                'within_5_seconds' => $row['last_at'] >= $episode['detected_at'] - 5,
                'within_5_minutes' => $row['last_at'] >= $episode['detected_at'] - 300,
                'subscription' => $this->subscription($user, array_values($authorized), $subscriptionUntil)];
        }
        $activity['related_users_lower_bound'] = $eligible;
        $activity['users_included'] = count($users);
        $activity['users_capped'] = $eligible > count($users);
        try { $comparison = app(MachineRiskComparison::class)->capture($machine, $episode, $users); }
        catch (\Throwable) { $comparison = ['schema' => 1, 'state' => 'unavailable', 'users' => [], 'absence_is_evidence' => false]; }
        $priorityReview = $comparison['priority_review'] ?? null;
        unset($comparison['priority_review']);
        return ['mode' => 'observe_only', 'kind' => 'outbound_probe_failure', 'probe' => $episode['probe'],
            'collection_context' => ['schema' => 1, 'policy_revision' => $episode['policy_revision']] + array_intersect_key($episode, ['installation_ref' => true]),
            'activity' => $activity, 'users' => $users,
            'comparison' => $comparison,
            'priority_review' => $priorityReview,
            'subscription_generation' => app(SubscriptionRenderEvidence::class)->forMachine((int) $machine->id, $subscriptionUntil, $episode['episode_key'], $renderScope),
            'entry_security' => app(MachineEntryProtection::class)->snapshot((array) $machine->load_status, time()),
            'limits' => ['outbound_icmp_is_not_independent_censorship_proof', 'connection_start_times_not_collected',
                'online_samples_may_arrive_late_or_be_missing', 'no_account_causality_from_time_correlation',
                'healthy_probe_controls_are_not_verified_benign_or_client_forwarding_proof',
                'missing_from_capped_controls_is_not_new_or_suspicious', 'recurrence_is_not_independent_account_misuse_evidence',
                'unauthenticated_scans_have_no_account_identity', 'high_usage_and_network_changes_can_be_legitimate',
                'credential_rotation_and_historical_node_binding_are_not_fully_measured']];
    }

    private function subscription(User $user, array $nodeIds, int $at): array
    {
        $service = app(SubscriptionAiBehaviorService::class);
        if (!$service->available()) return ['state' => 'unavailable'];
        $rows = DB::table(SubscriptionAiBehaviorService::TABLE)->where('user_id', $user->id)
            ->where('site_id', (int) ($user->site_id ?? 0))->where('credential_hash', $service->credential($user))
            ->whereBetween('bucket_at', [$at - 1800, $at])->orderBy('bucket_at')->limit(7)->get();
        $pulls = 0; $capped = false; $candidate = false; $clients = []; $networks = []; $buckets = 0;
        foreach ($rows as $row) {
            $sample = json_decode($row->sample, true) ?: [];
            // Never include a bucket containing observations after the incident.
            if (($sample['last_at'] ?? PHP_INT_MAX) > $at) { $capped = true; continue; }
            $buckets++;
            $pulls += max(0, (int) ($sample['pulls'] ?? 0)); $capped = $capped || ($sample['capped'] ?? false);
            foreach (array_slice((array) ($sample['ips'] ?? []), 0, 16, true) as $key => $count) {
                if (preg_match('/^[a-f0-9]{64}$/D', (string) $key) && (int) $count > 0) $networks[$key] = true;
            }
            foreach ((array) ($sample['clients'] ?? []) as $name => $count) {
                if (preg_match('/^[a-zA-Z0-9_-]{1,40}$/D', (string) $name)) $clients[$name] = min(1000000, ($clients[$name] ?? 0) + max(0, (int) $count));
            }
            if (array_intersect(array_map('intval', array_keys((array) ($sample['response_nodes'] ?? []))), $nodeIds) !== []) $candidate = true;
        }
        return ['state' => $rows->isEmpty() ? 'not_observed' : 'sampled', 'pulls_lower_bound' => min(1000000, $pulls),
            'observed_buckets' => $buckets, 'sampled_networks' => count($networks),
            'client_categories' => array_slice($clients, 0, 16, true), 'render_candidate_observed' => $candidate,
            'capped' => $capped, 'bucket_seconds' => 300, 'reference' => $this->reference($user, $at, $service)];
    }

    private function reference(User $user, int $at, SubscriptionAiBehaviorService $service): array
    {
        $rows = DB::table(SubscriptionAiBehaviorService::TABLE)->where('user_id', $user->id)
            ->where('site_id', (int) ($user->site_id ?? 0))->where('credential_hash', $service->credential($user))
            ->whereBetween('bucket_at', [$at - 86400, $at - 3600])->orderByDesc('bucket_at')->limit(48)->get(['sample', 'bucket_at']);
        $counts = [];
        foreach ($rows as $row) {
            $sample = json_decode($row->sample, true) ?: [];
            if (($sample['last_at'] ?? PHP_INT_MAX) > $at - 3600) continue;
            $counts[] = min(1000000, max(0, (int) ($sample['pulls'] ?? 0)));
        }
        return ['bucket_count' => count($counts), 'pull_counts' => $counts, 'sampled_only' => true,
            'verified_legitimate' => false, 'excludes_latest_hour' => true];
    }

    public function advance(): array
    {
        if (!app(MachineRiskSettings::class)->available()) return ['recovered' => 0];
        app(MachineRiskCredentialActions::class)->reconcilePending();
        app(SubscriptionRenderEvidence::class)->prune();
        $timedOut = MachineRiskEvent::query()->whereIn('ai_status', ['pending', 'analyzing'])->where('ai_requested_at', '<', time() - 300)->limit(100)->get();
        foreach ($timedOut as $event) {
            if (MachineRiskEvent::query()->whereKey($event->id)->whereIn('ai_status', ['pending', 'analyzing'])->where('ai_requested_at', '<', time() - 300)
                ->update(['ai_status' => 'failed', 'ai_error_code' => 'worker_timeout', 'ai_finished_at' => time(), 'updated_at' => time()])) {
                app(MachineRiskInvestigationService::class)->notify($event->fresh(), 'report');
            }
        }
        $ids = MachineRiskEvent::query()->where('created_at', '<', time() - 7 * 86400)->limit(200)->pluck('id');
        MachineRiskInvestigation::query()->whereIn('event_id', $ids)->delete();
        MachineRiskEvent::query()->whereIn('id', $ids)->delete();
        $orphans = MachineRiskInvestigation::query()->whereDoesntHave('event')->limit(200)->pluck('event_id');
        MachineRiskInvestigation::query()->whereIn('event_id', $orphans)->delete();
        $attempts = DB::table('v2_machine_risk_ai_attempt')->where('created_at', '<', time() - 7 * 86400)->limit(200)->pluck('attempt');
        DB::table('v2_machine_risk_ai_attempt')->whereIn('attempt', $attempts)->delete();
        $followup = app(MachineRiskInvestigationService::class);
        $followup->recoverNotices();
        $result = $followup->advance();
        $result['ai_scheduled'] = app(MachineRiskSettings::class)->enabled() ? app(MachineRiskAnalysis::class)->drain() : 0;
        try { $result['healthy_controls'] = app(MachineRiskComparison::class)->collect(); }
        catch (\Throwable) { $result['healthy_controls'] = ['checked' => 0, 'collected' => 0, 'errors' => 1]; }
        return $result;
    }
}
