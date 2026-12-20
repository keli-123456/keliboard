<?php

namespace App\Services\ServerMachine;

use App\Services\Node\NodeReportSource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class MachineIdentityGuard
{
    public function observe(int $machineId, Request $request): bool
    {
        $id = $request->header('X-Keli-Instance-Id');
        $conflict = $this->observeInstallation($machineId, $id);
        try {
            \App\Services\ServerMachine\Cloud\MachineFailoverOffline::heard($machineId, $id, now()->timestamp);
        } catch (\Throwable $error) {
            report($error);
        }
        return $conflict;
    }
    public function observeInstallation(int $machineId, mixed $installation): bool
    {
        $id = NodeReportSource::installation($installation);
        if ($id === null) return $this->conflicted($machineId);
        return $this->rememberInstallations($machineId, [$id => time()]);
    }

    // Machine and node endpoints can report in either order. Never let a narrower
    // node snapshot replace a still-fresh installation seen on another endpoint.
    private function rememberInstallations(int $machineId, array $seen, bool $ambiguous = false): bool
    {
        $key = 'machine_installations:' . $machineId;
        return Cache::lock($key . ':lock', 5)->block(3, function () use ($key, $machineId, $seen, $ambiguous): bool {
            $rows = $this->fresh((array) Cache::get($key, []));
            foreach ($seen as $id => $at) {
                if (!isset($rows[$id]) && count($rows) >= 8) {
                    $ambiguous = true;
                    break;
                }
                $rows[$id] = max($rows[$id] ?? 0, $at);
            }
            $overlap = 'machine_report_overlap:' . $machineId;
            if ($ambiguous) Cache::put($overlap, true, $this->ttl());
            $unknown = $ambiguous || Cache::has($overlap);
            Cache::put($key, $rows, $this->ttl());
            $conflict = count($rows) > 1 || $unknown;
            if ($conflict && class_exists(Cloud\MachineFailoverDomainState::class)) {
                Cloud\MachineFailoverDomainState::conflict($machineId, $unknown ? [] : array_keys($rows));
            }
            return $conflict;
        });
    }

    public function observeNodeOverlap(int $machineId, array $rows): void
    {
        $fresh = array_filter($rows, fn ($row) => ($row['machine_id'] ?? null) === $machineId
            && ($row['last_seen_at'] ?? 0) >= time() - $this->ttl());
        $legacyIp = $fresh['machine:' . $machineId]['reported_ip'] ?? null;
        $stable = array_filter($fresh, fn ($row) => !empty($row['installation_id']));
        // IP is only corroboration of overlapping legacy reports, never an installation identifier.
        $mixed = $legacyIp && array_filter($stable, fn ($row) => !empty($row['reported_ip']) && $row['reported_ip'] !== $legacyIp);
        if (count($stable) < 2 && !$mixed) return;
        $seen = [];
        $ambiguous = count($stable) !== count($fresh);
        foreach ($stable as $key => $row) {
            $id = NodeReportSource::installation($row['installation_id']);
            if (!$id || $key !== "machine:$machineId:$id" || !is_int($row['last_seen_at']) || $row['last_seen_at'] > time()) {
                $ambiguous = true;
                continue;
            }
            $seen[$id] = $row['last_seen_at'];
        }
        $this->rememberInstallations($machineId, $seen, $ambiguous);
    }

    public function conflicted(int $machineId): bool
    {
        if (Cloud\MachineFailoverDomainState::reading()) return Cloud\MachineFailoverDomainState::conflicted($machineId);
        return count($this->fresh((array) Cache::get('machine_installations:' . $machineId, []))) > 1
            || Cache::has('machine_report_overlap:' . $machineId);
    }

    /** A known set of distinct installations is not the same as an ambiguous overlap. */
    public function knownInstallations(int $machineId): ?array
    {
        $key = 'machine_installations:' . $machineId;
        $overlap = 'machine_report_overlap:' . $machineId;
        $cache = Cache::many([$key, $overlap]);
        if (isset($cache[$overlap])) return null;
        $rows = $this->fresh((array) ($cache[$key] ?? []));
        foreach ($rows as $id => $at) {
            if (!NodeReportSource::installation($id) || !is_int($at) || $at > time()) return null;
        }
        return array_keys($rows);
    }

    public function conflicts(array $machineIds): array
    {
        if (!$machineIds) return [];
        if (Cloud\MachineFailoverDomainState::reading()) {
            return array_combine($machineIds, array_map($this->conflicted(...), $machineIds));
        }
        $keys = [];
        foreach ($machineIds as $id) array_push($keys, 'machine_installations:' . $id, 'machine_report_overlap:' . $id);
        $cache = Cache::many($keys);
        $result = [];
        foreach ($machineIds as $id) {
            $result[$id] = !empty($cache['machine_report_overlap:' . $id])
                || count($this->fresh((array) ($cache['machine_installations:' . $id] ?? []))) > 1;
        }
        return $result;
    }
    private function fresh(array $rows): array { return array_filter($rows, fn ($at) => is_numeric($at) && $at >= time() - $this->ttl()); }
    private function ttl(): int { return max(180, (int) admin_setting('server_push_interval', 60) * 3); }
}
