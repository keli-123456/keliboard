<?php

declare(strict_types=1);

namespace App\Services\ServerMachine;

use App\Services\Node\NodeReportSource;
use Symfony\Component\HttpFoundation\IpUtils;

/** Operator-defined outbound ICMP policy, not an independent censorship diagnosis. */
class MachineEntryProbe
{
    public static function publicIp(mixed $value): ?string
    {
        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
        $blocked = ['0.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24',
            '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
            '::ffff:0:0/96', '64:ff9b::/96', '2001::/23', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8'];
        if (IpUtils::checkIp($value, $blocked)) return null;
        if (str_contains($value, ':') && !IpUtils::checkIp($value, '2000::/3')) return null;
        return inet_ntop(inet_pton($value)) ?: null;
    }

    public function configuration(bool $active = true): array
    {
        $raw = Cloud\MachineFailoverDomainState::setting('server_entry_probe_targets', []);
        $targets = [];
        $valid = is_array($raw) && count($raw) <= 8;
        foreach (is_array($raw) ? array_slice($raw, 0, 8) : [] as $value) {
            $ip = self::publicIp($value);
            if ($ip === null) { $valid = false; break; }
            if (str_contains($ip, ':')) continue;
            $targets[$ip] = ['id' => substr(hash('sha256', $ip), 0, 16), 'ip' => $ip];
        }
        $config = ['schema' => 1, 'enabled' => $active && $valid && $targets !== [] && in_array(Cloud\MachineFailoverDomainState::setting('server_entry_probe_enable', false), [true, 1, '1'], true),
            'interval_seconds' => max(5, min(600, (int) Cloud\MachineFailoverDomainState::setting('server_entry_probe_interval', 120))),
            'timeout_seconds' => 2, 'targets' => $valid ? array_values($targets) : []];
        $config['revision'] = hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
        return $config;
    }

    public function normalizeReport(mixed $report): ?array
    {
        if (!is_array($report) || ($report['schema'] ?? null) !== 1 || !is_string($report['revision'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $report['revision']) || !is_int($report['checked_at'] ?? null)
            || !in_array($report['state'] ?? null, ['ready', 'pending', 'expired', 'error'], true)
            || !is_array($report['targets'] ?? null) || count($report['targets']) > 8) return null;
        $rows = []; $ids = []; $sources = [];
        foreach ($report['targets'] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !preg_match('/^[a-f0-9]{16}$/D', $row['id'])
                || isset($ids[$row['id']]) || !in_array($row['status'] ?? null, ['reachable', 'unreachable', 'error'], true)) return null;
            $ids[$row['id']] = true;
            $result = ['id' => $row['id'], 'status' => $row['status']];
            if (array_key_exists('source_ip', $row)) {
                $source = self::publicIp($row['source_ip']);
                if ($source === null || str_contains($source, ':')) return null;
                $result['source_ip'] = $source;
                $sources[$source] = true;
            }
            $rows[] = $result;
        }
        if (array_key_exists('consecutive_failures', $report)
            && (!is_int($report['consecutive_failures']) || $report['consecutive_failures'] < 0 || $report['consecutive_failures'] > 2)) return null;
        $failures = $report['source_failures'] ?? [];
        if (!is_array($failures) || count($failures) > 8) return null;
        $sourceFailures = [];
        foreach ($failures as $source => $count) {
            $ip = self::publicIp($source);
            if ($ip === null || !isset($sources[$ip]) || isset($sourceFailures[$ip]) || !is_int($count) || $count < 1 || $count > 2) return null;
            $sourceFailures[$ip] = $count;
        }
        $candidate = [];
        if (is_string($report['candidate_session'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $report['candidate_session'])
            && is_int($report['candidate_elapsed_seconds'] ?? null) && $report['candidate_elapsed_seconds'] >= 0) {
            $candidate['candidate_session'] = $report['candidate_session'];
            $candidate['candidate_elapsed_seconds'] = $report['candidate_elapsed_seconds'];
            if (($report['failed_target_attempts'] ?? null) === 3) $candidate['failed_target_attempts'] = 3;
        }
        return $candidate + ($sourceFailures ? ['source_failures' => $sourceFailures] : [])
            + (array_key_exists('consecutive_failures', $report) ? ['consecutive_failures' => $report['consecutive_failures']] : [])
            + ['schema' => 1, 'revision' => $report['revision'], 'checked_at' => $report['checked_at'],
            'state' => $report['state'], 'targets' => $rows];
    }

    public function snapshot(array $status, int $now, bool $includeToolError = false): array
    {
        $config = $this->configuration(data_get($status, 'machine.is_active', true) !== false);
        $result = ['source' => 'agent_outbound_icmp', 'criterion' => 'any_target_success', 'observed_at' => $now,
            'status' => $config['enabled'] ? 'unknown' : ($config['targets'] === [] ? 'unconfigured' : 'disabled'),
            'blocked_by_policy' => null, 'checked_at' => null, 'configured_targets' => count($config['targets']),
            'reachable_targets' => 0, 'unreachable_targets' => 0, 'unknown_targets' => count($config['targets']),
            'valid_until' => null, 'consecutive_failures' => null, 'results' => array_map(fn ($target) => $target + ['status' => 'unknown'], $config['targets']),
            'independent_vantages' => 0];
        if (!$config['enabled']) return $result;
        $report = $this->normalizeReport($status['entry_probe'] ?? null);
        $at = $status['entry_probe_updated_at'] ?? $status['updated_at'] ?? null;
        if (!$report || $report['revision'] !== $config['revision'] || ($report['state'] !== 'ready' && !($includeToolError && $report['state'] === 'error'))
            || !is_int($at) || $at > $now + 30 || $at < $now - 300
            || $report['checked_at'] < $now - min(900, $config['interval_seconds'] * 2 + 30)
            || $report['checked_at'] > $now + 30) return $result;
        $expected = array_column($config['targets'], 'id');
        $reachable = $unreachable = 0;
        foreach ($report['targets'] as $row) {
            if (!in_array($row['id'], $expected, true)) return $result;
            if ($row['status'] === 'reachable') $reachable++;
            if ($row['status'] === 'unreachable') $unreachable++;
        }
        $result['checked_at'] = $report['checked_at'];
        $result['valid_until'] = min($at + 300, $report['checked_at'] + min(900, $config['interval_seconds'] * 2 + 30));
        if ($report['state'] === 'error') return $result;
        $byId = array_column($report['targets'], 'status', 'id');
        $result['results'] = array_map(fn ($target) => $target + ['status' => $byId[$target['id']] ?? 'unknown'], $config['targets']);
        $result['consecutive_failures'] = $report['consecutive_failures'] ?? null;
        $result['reachable_targets'] = $reachable;
        $result['unreachable_targets'] = $unreachable;
        $result['unknown_targets'] = count($expected) - $reachable - $unreachable;
        $installation = NodeReportSource::installation($status['entry_probe_installation_id'] ?? null);
        if ($installation !== null && ($addresses = $this->addressResults($report, count($expected)))) {
            $result['address_installation_id'] = $installation;
            $result['addresses'] = $addresses;
        }
        if ($reachable > 0) {
            $result['status'] = 'reachable'; $result['blocked_by_policy'] = false;
        } elseif ($unreachable === count($expected) && ($report['consecutive_failures'] ?? 2) >= 2) {
            $result['status'] = 'suspected_blocked'; $result['blocked_by_policy'] = true;
        }
        return $result;
    }

    private function addressResults(array $report, int $total): array
    {
        $grouped = [];
        foreach ($report['targets'] as $row) {
            $ip = $row['source_ip'] ?? null;
            if (!$ip) continue;
            $grouped[$ip][$row['status']] = ($grouped[$ip][$row['status']] ?? 0) + 1;
        }
        $results = [];
        foreach ($grouped as $ip => $counts) {
            $reachable = $counts['reachable'] ?? 0;
            $failed = $counts['unreachable'] ?? 0;
            $rounds = $failed === $total ? ($report['source_failures'][$ip] ?? 0) : 0;
            $results[$ip] = ['status' => $reachable ? 'reachable' : ($rounds >= 2 ? 'suspected_blocked' : 'unknown'),
                'reachable_targets' => $reachable, 'configured_targets' => $total, 'consecutive_failures' => $rounds];
        }
        return $results;
    }
}
