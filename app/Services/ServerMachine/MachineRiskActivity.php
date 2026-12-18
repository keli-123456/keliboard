<?php

declare(strict_types=1);

namespace App\Services\ServerMachine;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;

/** Bounded existing online-report samples, never exact connection-start events. */
class MachineRiskActivity
{
    public const USERS = 64;
    public const SAMPLES = 60;
    public const RETENTION = 1860;
    private const MAX_ACTION_SAMPLE_AGE = 120;

    public function record(string $nodeType, int $nodeId, array $sample, float $reportedAt, ?int $sourceMachineId = null, bool $identified = false, ?string $sourceKey = null): void
    {
        if (!app(MachineRiskSettings::class)->enabled() || $nodeId <= 0) return;
        $now = time(); $at = (int) $reportedAt;
        if ($at > $now + 5 || $at < $now - 300) return;
        $node = Server::query()->whereKey($nodeId)->where('type', $nodeType)->first(['id', 'machine_id', 'show']);
        if (!$node) return;
        $owners = \App\Services\Node\NodeMachineBinding::machineIds($node);
        $machineId = $sourceMachineId ?? (!$identified && count($owners) === 1 ? $owners[0] : null);
        if (!$machineId || !in_array($machineId, $owners, true)) return;
        $nodeSync = app(MachineRiskNodeSync::class);
        $installation = $sourceMachineId === $machineId ? $nodeSync->installation($sourceKey, $machineId) : null;
        $known = $installation !== null && $identified && count($owners) === 1
            ? app(MachineIdentityGuard::class)->knownInstallations($machineId) : null;
        $shared = count($known ?? []) > 1;
        $verified = $known !== null && (!$known || in_array($installation, $known, true));
        $proof = $sample['core_online_proof'] ?? null;
        $applied = $verified ? $nodeSync->forActivity($machineId, $sourceKey, $nodeId, $at, $proof, $shared,
            isset($proof['bitmap']) ? array_keys($sample['users'] ?? []) : []) : null;
        $bitmapVerified = isset($proof['bitmap']) && $applied !== null;
        $limit = $bitmapVerified ? MachineRiskNodeSync::MAX_ONLINE_USERS : self::USERS;
        $users = [];
        foreach (array_slice((array) ($sample['users'] ?? []), 0, $limit, true) as $id => $count) {
            if ((int) $id > 0 && is_numeric($count) && (int) $count > 0) $users[(int) $id] = min(1000000, (int) $count);
        }
        $sample['total_users'] = max((int) ($sample['total_users'] ?? 0), count($sample['users'] ?? []));
        if (isset($proof['bitmap'])) {
            $sample['sampling'] = 'online_bitmap_v2';
            // v4 subtracts only the explicit close mask. Holes stay review-only.
            // Ordinary presence and device counts have already used the full report.
            if (isset($applied['closed_count']) && count($users) === $sample['total_users'] && empty($sample['capped'])) {
                if (isset($applied['closed_users'])) {
                    $users = array_diff_key($users, array_fill_keys($applied['closed_users'], true));
                    $sample['sampling'] = 'online_bitmap_v4';
                } else {
                    $users = array_intersect_key($users, array_fill_keys($applied['users'], true));
                    $sample['sampling'] = 'online_bitmap_v3';
                }
                $sample['total_users'] = count($users);
            }
            unset($applied['closed_users']);
            $sample['incomplete_proof'] = !empty($sample['incomplete_proof']) || !$bitmapVerified || count($applied['users']) !== count($users)
                || (isset($proof['closed_count']) && $sample['sampling'] !== 'online_bitmap_v3');
            $verified = $bitmapVerified;
        }
        if ($applied !== null) {
            $applied['users'] = array_values(array_filter($applied['users'], static fn ($id) => isset($users[$id])));
            if ($applied['users'] === []) $applied = null;
        }
        $key = $this->key($machineId, $nodeId);
        // A shared rollup can coalesce simultaneous samples. Only the scoped row can prove activity.
        $summary = $shared ? array_slice($users, 0, self::USERS, true) : $users;
        $this->append($key, $summary, $sample, $at, $now, $verified && !$shared, $shared ? null : $applied);
        if ($installation !== null) {
            // A sibling going offline cannot make a missing scoped proof sufficient.
            $verified = $applied !== null;
            if ($verified && count($applied['users']) !== count($users)) $sample['incomplete_proof'] = true;
            $this->append($key . ':' . self::installationRef($machineId, $installation), $users, $sample, $at, $now, $verified, $applied);
            if ($applied !== null && $node->show === false) {
                \App\Services\RiskCenter\ObservationDelivery::online($machineId,$nodeId,$installation,$applied,$now);
            }
        }
    }

    public static function installationRef(int $machineId, string $installation): string
    {
        return hash_hmac('sha256', $machineId . ':' . $installation, (string) config('app.key'));
    }

    private function append(string $key, array $users, array $sample, int $at, int $now, bool $verified, ?array $applied): void
    {
        Cache::lock($key . ':lock', 3)->get(function () use ($key, $users, $sample, $at, $now, $verified, $applied): void {
            $state = json_decode((string) Cache::get($key, '{}'), true) ?: [];
            if ($at <= (int) ($state['latest_at'] ?? 0)) return;
            $rows = $state['samples'] ?? [];
            $through = $this->truncatedThrough($state);
            $row = ['at' => $at, 'received_at' => $now, 'users' => $users,
                'total_users' => max(count($users), (int) ($sample['total_users'] ?? 0)),
                'sampling' => in_array($sample['sampling'] ?? null, ['rotating_offset_v1', 'online_bitmap_v2', 'online_bitmap_v3', 'online_bitmap_v4'], true)
                    ? $sample['sampling'] : 'bounded_report_order',
                'capped' => (bool) ($sample['capped'] ?? false) || (int) ($sample['total_users'] ?? 0) > count($users),
                'verified_source' => $verified, 'node_sync' => $applied] + (!empty($sample['incomplete_proof']) ? ['incomplete_proof' => true] : []);
            if (count($users) > self::USERS) {
                // Keep the 128 KiB window index small. A missing payload (or an old reader)
                // sees an explicitly incomplete sample, never a successful empty one.
                $payload = json_encode($row, JSON_THROW_ON_ERROR);
                $digest = hash('sha256', $key . ':' . $payload);
                $row = ['at' => $at, 'received_at' => $now, 'capped' => true, 'verified_source' => false,
                    'sampling' => $row['sampling'], 'users' => [], 'node_sync' => null, 'total_users' => $row['total_users']];
                if (Cache::put($key . ':online:' . $digest, $payload, self::RETENTION)) $row['online_digest'] = $digest;
            }
            $rows[] = $row;
            $expired = [];
            while (count($rows) > self::SAMPLES || $rows[0]['at'] < $now - 1800) {
                $removed = array_shift($rows);
                $through = max($through, (int) $removed['at']);
                if (isset($removed['online_digest'])) $expired[] = $removed['online_digest'];
            }
            $value = ['latest_at' => $at, 'samples' => $rows, 'truncated' => $through > 0, 'truncated_through' => $through];
            while (strlen(json_encode($value, JSON_THROW_ON_ERROR)) > 131072 && count($value['samples']) > 1) {
                $removed = array_shift($value['samples']);
                $value['truncated_through'] = (int) $removed['at'];
                if (isset($removed['online_digest'])) $expired[] = $removed['online_digest'];
                $value['truncated'] = true;
            }
            if (Cache::put($key, json_encode($value, JSON_THROW_ON_ERROR), self::RETENTION)) {
                foreach ($expired as $digest) Cache::forget($key . ':online:' . $digest);
            }
        });
    }

    public function key(int $machineId, int $nodeId): string
    {
        return 'machine_risk:activity:' . $machineId . ':' . $nodeId;
    }

    private function windowRows(string $key, array $state, int $from, int $until): \Generator
    {
        $rows = []; $keys = [];
        foreach (array_reverse((array) ($state['samples'] ?? [])) as $row) {
            $at = (int) ($row['at'] ?? 0);
            if ($at < $from || $at > $until) continue;
            if (isset($row['online_digest'])) $keys[count($rows)] = $key . ':online:' . $row['online_digest'];
            $rows[] = $row;
        }
        // Keep only one decoded large snapshot at a time, newest first.
        $payloads = $keys ? Cache::many(array_values($keys)) : [];
        foreach ($rows as $i => $row) {
            $payload = isset($keys[$i]) ? ($payloads[$keys[$i]] ?? null) : null;
            if (is_string($payload) && hash_equals($row['online_digest'], hash('sha256', $key . ':' . $payload))) {
                $full = json_decode($payload, true);
                if (($full['at'] ?? null) === $row['at'] && ($full['received_at'] ?? null) === $row['received_at']) {
                    $row = $full;
                }
            }
            yield $row;
        }
    }

    private function truncatedThrough(array $state): int
    {
        if (isset($state['truncated_through'])) return (int) $state['truncated_through'];
        if (empty($state['truncated'])) return 0;
        // Legacy writers only evicted a chronological prefix. Do not clear an unknown loss inside the window.
        return isset($state['samples'][0]['at']) ? (int) $state['samples'][0]['at'] - 1 : (int) ($state['latest_at'] ?? time());
    }

    public function forMachine(int $machineId, int $detectedAt, int $windowSeconds = 1800, ?int $failureAt = null, int $failureWindow = 300, ?string $installationRef = null): array
    {
        $windowSeconds = max(1, min(1800, $windowSeconds));
        $from = $failureAt === null ? $detectedAt - $windowSeconds : $failureAt - $failureWindow;
        $until = $failureAt === null ? $detectedAt : $failureAt - 1;
        $nodes = \App\Services\Node\NodeMachineBinding::query($machineId)->where('enabled', true)->limit(33)->get(['id', 'group_ids']);
        $users = []; $times = []; $methods = []; $capped = $nodes->count() > 32; $samples = 0;
        $actionCoverage = $failureAt !== null && $nodes->isNotEmpty() && !$capped;
        foreach ($nodes->take(32) as $node) {
            $nextVerified = $failureAt;
            $key = $this->key($machineId, (int) $node->id) . ($installationRef === null ? '' : ':' . $installationRef);
            $state = json_decode((string) Cache::get($key, '{}'), true) ?: [];
            $capped = $capped || $this->truncatedThrough($state) >= $from;
            foreach ($this->windowRows($key, $state, $from, $until) as $row) {
                $at = (int) ($row['at'] ?? 0);
                $samples++; $times[] = $at; $capped = $capped || (bool) ($row['capped'] ?? false);
                $methods[$row['sampling'] ?? 'bounded_report_order'] = true;
                if ($failureAt !== null) {
                    if (($row['verified_source'] ?? false) !== true || !empty($row['incomplete_proof'])
                        || ($row['capped'] ?? true) || ($row['received_at'] ?? PHP_INT_MAX) >= $failureAt) {
                        $actionCoverage = false;
                    } else {
                        if ($nextVerified - $at > self::MAX_ACTION_SAMPLE_AGE) $actionCoverage = false;
                        $nextVerified = $at;
                    }
                }
                $proof = $row['node_sync'] ?? null;
                $confirmedUsers = [];
                if ($failureAt !== null && ($row['verified_source'] ?? false) === true && is_array($proof)
                    && MachineRiskNodeSync::validReceipt($proof, $at)
                    && $proof['sampled_at'] >= $failureAt - $failureWindow && $proof['sampled_at'] < $failureAt) {
                    $confirmedUsers = array_fill_keys((array) ($proof['users'] ?? []), true);
                    unset($proof['users']);
                }
                if ($failureAt !== null && in_array($row['sampling'] ?? null, ['online_bitmap_v2', 'online_bitmap_v3', 'online_bitmap_v4'], true)
                    && (!$confirmedUsers || array_diff_key($row['users'], $confirmedUsers))) $actionCoverage = false;
                foreach ((array) ($row['users'] ?? []) as $id => $count) {
                    if (!isset($users[$id]) && count($users) >= MachineRiskNodeSync::MAX_ONLINE_USERS) { $capped = true; continue; }
                    $old = $users[$id] ?? ['first_at' => $at, 'last_at' => $at, 'samples' => 0, 'network_endpoint_peak' => 0, 'node_ids' => []];
                    $old['first_at'] = min($old['first_at'], $at); $old['last_at'] = max($old['last_at'], $at);
                    $old['samples']++; $old['network_endpoint_peak'] = max($old['network_endpoint_peak'], (int) $count);
                    $old['node_ids'][] = (int) $node->id; $old['node_ids'] = array_values(array_unique($old['node_ids']));
                    if ($failureAt !== null) $old['failure_window_by_node'][(int) $node->id] ??= [
                        'at' => $at, 'node_sync' => isset($confirmedUsers[$id]) ? $proof : null,
                    ];
                    $users[$id] = $old;
                }
            }
            if ($nextVerified === $failureAt || $nextVerified - $from > self::MAX_ACTION_SAMPLE_AGE) $actionCoverage = false;
        }
        return ['source' => 'existing_online_report_samples', 'exact_connection_times' => false,
            'requested_from' => $from, 'requested_until' => $until,
            'first_sample_at' => $times === [] ? null : min($times), 'last_sample_at' => $times === [] ? null : max($times),
            'sample_count' => $samples, 'capped' => $capped, 'action_coverage' => $actionCoverage && !$capped,
            'sampling_methods' => array_keys($methods), 'representative_sample' => false, 'users' => $users,
            'nodes' => $nodes->take(32)->mapWithKeys(fn ($node) => [(int) $node->id => array_map('strval', (array) $node->group_ids)])->all()];
    }
}
