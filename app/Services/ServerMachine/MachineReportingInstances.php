<?php

namespace App\Services\ServerMachine;

use App\Models\Server;
use App\Services\Node\NodeInstanceRegistry;
use App\Services\Node\NodeMachineBinding;
use App\Services\UserOnlineService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MachineReportingInstances
{
    public function __construct(private NodeInstanceRegistry $registry) {}

    public function listOverview(array $machineIds): array
    {
        if (!$machineIds) return ['reporters' => [], 'nodes' => [], 'activity' => []];
        $replicas = NodeMachineBinding::available() ? DB::table('v2_server_machine_binding')->whereIn('machine_id', $machineIds)
            ->get(['server_id', 'machine_id'])->groupBy('server_id') : collect();
        $nodes = Server::query()->whereIn('machine_id', $machineIds)->orWhereIn('id', $replicas->keys())->orderBy('id')->get(['id', 'machine_id', 'name']);
        $reporters = $bound = $activity = [];
        $scope = array_fill_keys($machineIds, true);
        $ttl = UserOnlineService::nodeDataExpirySeconds();
        foreach ($nodes->chunk(200) as $chunk) {
            $snapshots = Cache::many($chunk->map(fn ($node) => $this->registry->key($node->id))->all());
            foreach ($chunk as $node) {
                $allowed = array_intersect_key(array_fill_keys($replicas->get($node->id, collect())->pluck('machine_id')
                    ->push($node->machine_id)->map(fn ($id) => (int) $id)->all(), true), $scope);
                foreach ($allowed as $machineId => $_) {
                    $bound[$machineId][] = ['id' => (int) $node->id, 'name' => $node->name];
                }
                foreach ($this->registry->snapshotRows((array) ($snapshots[$this->registry->key($node->id)] ?? [])) as $row) {
                    if (isset($allowed[$row['machine_id'] ?? 0])) {
                        $id = (int) $row['machine_id'];
                        $at = (int) ($row['last_online_at'] ?? 0);
                        // One attributable report, not a sum of overlapping users across nodes or instances.
                        if ($at > ($activity[$id]['reported_at'] ?? 0)) {
                            $activity[$id] = [
                                'node_id' => (int) $node->id, 'node_name' => $node->name,
                                'instance' => $row['installation_id'] ? substr($row['installation_id'], 0, 8) : null,
                                'count' => isset($row['online_users']) ? (int) $row['online_users'] : null,
                                'reported_at' => $at, 'valid_until' => $at + $ttl,
                            ];
                        }
                        $previous = $reporters[$row['machine_id']][$row['key']] ?? [];
                        $latest = $row['last_seen_at'] >= ($previous['last_seen_at'] ?? 0) ? $row : $previous;
                        $latest['node_ids'] = [...($previous['node_ids'] ?? []), $node->id];
                        $reporters[$row['machine_id']][$row['key']] = $latest;
                    }
                }
            }
        }
        return ['reporters' => array_map('array_values', $reporters), 'nodes' => $bound, 'activity' => $activity];
    }

    public function listSources(array $groupsByMachine, array $summaries): array
    {
        $sources = [];
        $ttl = UserOnlineService::nodeDataExpirySeconds();
        foreach ($groupsByMachine as $machineId => $groups) {
            $reporters = array_column($summaries[$machineId] ?? [], null, 'installation_id');
            foreach ($groups as $group) {
                $id = $group['installation_id'];
                $reporter = $reporters[$id ?? ''] ?? null;
                $source = ['installation_id' => $id, 'ips' => $group['ips'],
                    'seen_until' => ($seen = max($reporter['last_seen_at'] ?? 0, $group['last_seen_at'] ?? 0)) ? $seen + $ttl : null];
                if ($id !== null && $reporter) {
                    if ($reporter['status_fresh']) $source['runtime'] = [
                        'cpu' => $reporter['cpu'] ?? null, 'memory_used' => $reporter['memory_used'] ?? null,
                        'memory_total' => $reporter['memory_total'] ?? null,
                        'valid_until' => $reporter['last_status_at'] + $ttl,
                    ];
                }
                if (isset($group['runtime']['valid_until']) && $group['runtime']['valid_until'] >= ($source['runtime']['valid_until'] ?? 0)) {
                    $source['runtime'] = $group['runtime'];
                } elseif ($id !== null && ($group['runtime']['valid_until'] ?? 0) > time()) {
                    // A newer node sample only carries CPU load and memory, not the full Agent status.
                    $source['runtime'] += array_intersect_key($group['runtime'], array_flip([
                        'version', 'cpu_cores', 'disk_used', 'disk_total',
                    ]));
                    $source['runtime']['details_valid_until'] = $group['runtime']['valid_until'];
                }
                $ips = array_column($group['ips'], 'ip');
                foreach (array_reverse($group['changes']) as $change) {
                    if (!in_array($change['to'], $ips, true)) continue;
                    $source['change'] = array_intersect_key($change, array_flip(['from', 'to', 'at']));
                    break;
                }
                $sources[$machineId][] = $source;
            }
        }
        return $sources;
    }


    public function details(array $sourcesByNode): array
    {
        $instances = [];
        foreach ($sourcesByNode as $nodeId => $sources) foreach ($sources as $row) {
            $key = $row['key'];
            $instance = $instances[$key] ?? ['key' => $key, 'installation_id' => $row['installation_id'], 'last_seen_at' => 0, 'nodes' => []];
            if ($row['last_seen_at'] >= $instance['last_seen_at']) {
                $instance = array_replace($instance, array_intersect_key($row, array_flip(['reported_ip', 'last_seen_at', 'online'])));
            }
            $instance['nodes'][] = [
                'id' => $nodeId, 'name' => $row['node_name'] ?? null, 'reported_ip' => $row['reported_ip'],
                'online_users' => $row['online_users'] ?? null,
                'cpu' => $row['status_fresh'] && $row['installation_id'] ? ($row['cpu'] ?? null) : null,
                'memory_used' => $row['status_fresh'] && $row['installation_id'] ? ($row['memory_used'] ?? null) : null,
                'ip_changes' => $row['ip_changes'] ?? [],
            ];
            $instances[$key] = $instance;
        }
        uasort($instances, fn ($a, $b) => $b['last_seen_at'] <=> $a['last_seen_at'] ?: strcmp($a['key'], $b['key']));
        return array_values($instances);
    }
}
