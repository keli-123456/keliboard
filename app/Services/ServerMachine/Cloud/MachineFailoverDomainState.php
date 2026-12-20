<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverMember;
use App\Models\ServerMachine;
use App\Models\Setting;
use App\Services\Node\NodeReportSource;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Cache\RedisLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/** Private evidence and lock namespace shared by all participating machine-domain writers. */
final class MachineFailoverDomainState
{
    private const READ_SCOPE = 'machine.failover.private-evidence';
    private const TTL = 180;
    private const MAX_ROWS = 8;
    private const MAX_BYTES = 131072;
    private const TIMESTAMPS = ['last_status_at', 'last_online_at', 'last_traffic_at'];

    public static function enabled(): bool
    {
        return config('machine_failover.operator_private_state') === true;
    }

    public static function reading(): bool
    {
        return self::enabled() && (app()->bound(self::READ_SCOPE) || MachineFailoverOperatorPermit::current() !== null
            || config('database.redis.failover_operator.username') === MachineFailoverOperatorRedis::WORKER);
    }

    public static function withEvidence(callable $work): mixed
    {
        if (!self::enabled() || app()->bound(self::READ_SCOPE)) return $work();
        app()->instance(self::READ_SCOPE, true);
        try { return $work(); }
        finally { app()->forgetInstance(self::READ_SCOPE); }
    }

    public static function lock(string $name, int $seconds): Lock
    {
        if (!self::enabled()) return Cache::lock($name, $seconds);
        if (!preg_match('/^machine-(cloud|dns|failover|native|provision|operation-notice):[a-zA-Z0-9_:-]{1,200}$/D', $name)
            || $seconds < 1 || $seconds > 300) throw new CloudException('operator_domain_lock_invalid');
        return new RedisLock(MachineFailoverOperatorRedis::connection(), self::lockKey($name), $seconds);
    }

    public static function lockKey(string $name): string
    {
        return 'state:lock:' . hash('sha256', $name);
    }

    public static function setting(string $name, mixed $default): mixed
    {
        if (!self::reading()) return admin_setting($name, $default);
        if (!in_array($name, ['server_entry_probe_targets','server_entry_probe_enable','server_entry_probe_interval',
            'server_push_interval','server_pull_interval','node_api_base_url','app_url'], true)) {
            throw new CloudException('operator_setting_not_scoped');
        }
        // Read the same persisted settings without resolving the shared settings cache.
        return Setting::query()->useWritePdo()->where('name', $name)->first()?->value ?? config('v2board.' . $name) ?? $default;
    }

    public static function full(ServerMachine $machine, array $row, ?array $probe = null): void
    {
        self::publishMachine($machine, $row['installation_id'] ?? '', static fn (array $rows, int $now): array =>
            self::mergeFull($rows, $row, $probe, $now));
    }

    private static function mergeFull(array $rows, array $row, ?array $probe, int $now): array
    {
        $id = NodeReportSource::installation($row['installation_id'] ?? null);
        $runtime = $row['runtime'] ?? [];
        $at = $row['at'] ?? null;
        if (!$id || !self::fresh($at, $now) || !is_string($runtime['binary_sha256'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $runtime['binary_sha256'])
            || !is_string($runtime['observation_session'] ?? null)
            || !preg_match('/^[a-f0-9]{32}$/D', $runtime['observation_session'])) return $rows;
        $previous = $rows[$id] ?? [];
        if (($previous['at'] ?? 0) >= $at) return $rows;
        $next = array_intersect_key($row, array_flip(['installation_id','at','ips','reported_public','ip_observation','runtime']));
        $next['runtime'] = array_intersect_key($runtime, array_flip(['version','binary_sha256','observation_session','configured_nodes']));
        if (array_intersect_key($previous['runtime'] ?? [], $next['runtime']) === $next['runtime']
            && ($previous['reported_public'] ?? []) === ($next['reported_public'] ?? [])) {
            $next += array_intersect_key($previous, array_flip(['entry_probe','entry_probe_updated_at','fast_session',
                'candidate_failure_break_at','sampling_reported_at','sampling_trace']));
        }
        $next['runtime']['observation_uptime'] = $runtime['observation_uptime'] ?? null;
        // History retains the last known IP even when this particular packet omitted it.
        $next['report_streak'] = MachineAddressInventory::reportStreak($previous['report_streak'] ?? [],
            $next['reported_public'] ?? [], $runtime, $at);
        $next['sampling_reported_at'] = max($next['sampling_reported_at'] ?? 0, $at);
        $rows[$id] = self::withProbe($next, $probe, $at);
        return $rows;
    }

    private static function withProbe(array $row, ?array $probe, int $now): array
    {
        $at = $probe['checked_at'] ?? null;
        if (!self::fresh($at, $now) || ($row['entry_probe']['checked_at'] ?? 0) >= $at) return $row;
        $row = MachineCandidateProbe::failureBoundary($row, $probe) + $row;
        $row['entry_probe'] = $probe;
        $row['entry_probe_updated_at'] = $now;
        $row['sampling_reported_at'] = max($row['sampling_reported_at'] ?? 0, $now);
        $row['sampling_trace'] = MachineSamplingDiagnostics::append($row, $probe, $now);
        return $row;
    }

    public static function fast(ServerMachine $machine, string $id, array $probe, mixed $session): void
    {
        self::publishMachine($machine, $id, static function (array $rows, int $now) use ($id, $probe, $session): array {
            $row = $rows[$id] ?? [];
            $started = self::sessionStarted($session);
            $checked = $probe['checked_at'] ?? null;
            if (!self::fresh($row['at'] ?? null, $now) || $started === null
                || $started > $now || $row['at'] < $started - 3 || !self::fresh($checked, $now)
                || $checked < $started - 3 || ($probe['schema'] ?? null) !== 1 || ($probe['state'] ?? null) !== 'ready') {
                return $rows;
            }
            $prior = $row['entry_probe'] ?? [];
            if (($prior['checked_at'] ?? 0) >= $checked) return $rows;
            $rows[$id] = self::withProbe($row, $probe, $now);
            $rows[$id]['fast_session'] = $session;
            return $rows;
        });
    }

    public static function conflict(int $machine, array $installations = []): void
    {
        if (!self::enabled()) return;
        try {
            if (!self::includes($machine)) return;
            $redis = MachineFailoverOperatorRedis::connection(MachineFailoverOperatorRedis::PRODUCER);
            MachineFailoverReportConflict::observe($redis, $machine, self::TTL, $installations);
        } catch (\Throwable) { /* Never interrupt the normal Agent response. */ }
    }

    public static function conflicted(int $machine): bool
    {
        return MachineFailoverOperatorRedis::connection()->get('state:conflict:' . $machine) === '1';
    }

    public static function machine(ServerMachine $machine): array
    {
        $filter = fn ($r) => self::fresh($r['at'] ?? null, time());
        if (!self::conflicted((int) $machine->id)) {
            $rows = array_filter(self::read(self::machineKey($machine)), $filter);
            // A missing conflict marker must not turn multiple reporters into a single trusted source.
            return count($rows) <= 1 ? $rows : [];
        }
        return MachineFailoverReportConflict::workerReports(MachineFailoverOperatorRedis::connection(), $machine,
            fn () => array_filter(self::read(self::machineKey($machine)), $filter));
    }

    public static function node(int $node, array $source, array $fields, int $now): void
    {
        if (!self::enabled() || $node < 1) return;
        try {
            $machine = $source['machine_id'] ?? null;
            $id = NodeReportSource::installation($source['installation_id'] ?? null);
            $events = array_filter(array_intersect_key($fields, array_flip(self::TIMESTAMPS)), fn ($t) => self::fresh($t, $now));
            if (!is_int($machine) || !$id || !$events || !self::includes($machine)) return;
            self::update('state:node:' . $node, static function (array $rows) use ($machine, $id, $events, $now): array {
                $key = $machine . ':' . $id;
                $previous = $rows[$key] ?? [];
                $row = ['machine_id'=>$machine, 'installation_id'=>$id, 'last_seen_at'=>max($previous['last_seen_at'] ?? 0, $now)];
                foreach (self::TIMESTAMPS as $f) if (isset($events[$f]) || isset($previous[$f])) $row[$f] = max($events[$f] ?? 0, $previous[$f] ?? 0);
                $rows[$key] = $row;
                return $rows;
            });
        } catch (\Throwable) { /* The normal reporting path stays independent. */ }
    }

    public static function nodeReports(int $id): array
    {
        return array_values(array_filter(self::read('state:node:' . $id), fn ($r) => self::fresh($r['last_seen_at'] ?? null, time())));
    }

    private static function publishMachine(ServerMachine $machine, string $reporter, callable $merge): void
    {
        if (!self::enabled()) return;
        try {
            if (!$machine->is_active || !NodeReportSource::installation($reporter) || !self::includes((int) $machine->id)) return;
            self::update(self::machineKey($machine), function (array $rows) use ($machine, $merge, $reporter): array {
                if (!self::conflicted((int) $machine->id)) return $merge($rows, time());
                return MachineFailoverReportConflict::mergeReports(MachineFailoverOperatorRedis::connection(), $machine, $rows, $merge, $reporter);
            });
        } catch (\Throwable) { /* A private-store failure must not break normal reporting. */ }
    }

    private static function includes(int $machine): bool
    {
        return $machine > 0 && MachineFailoverMember::query()->useWritePdo()->where('machine_id', $machine)->where('enabled', true)->exists();
    }

    private static function machineKey(ServerMachine $machine): string
    {
        return 'state:machine:' . (int) $machine->id . ':' . hash('sha256', (string) $machine->token);
    }

    private static function sessionStarted(mixed $session): ?int
    {
        return is_string($session) && preg_match('/^[1-9][0-9]{0,9}-([0-9]{10,20})$/D', $session, $match)
            ? (int) substr($match[1], 0, -9) : null;
    }

    private static function fresh(mixed $at, int $now): bool
    {
        return is_int($at) && $at <= $now && $at >= $now - self::TTL;
    }

    private static function read(string $key): array
    {
        $raw = MachineFailoverOperatorRedis::connection()->get($key);
        if ($raw === false || $raw === null) return [];
        if (!is_string($raw) || strlen($raw) > self::MAX_BYTES) throw new CloudException('operator_evidence_invalid');
        $data = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($data) || count($data) > self::MAX_ROWS) throw new CloudException('operator_evidence_invalid');
        return $data;
    }

    private static function update(string $key, callable $merge): void
    {
        $redis = MachineFailoverOperatorRedis::connection(MachineFailoverOperatorRedis::PRODUCER);
        (new RedisLock($redis, self::lockKey($key), 4))->betweenBlockedAttemptsSleepFor(10)->block(0.1, function () use ($redis, $key, $merge) {
            $before = self::read($key);
            $now = time();
            $rows = $merge(array_filter($before, static fn ($row) => self::fresh($row['at'] ?? $row['last_seen_at'] ?? null, $now)));
            if ($rows === $before) return;
            uasort($rows, static fn ($a, $b) => ($b['at'] ?? $b['last_seen_at'] ?? 0) <=> ($a['at'] ?? $a['last_seen_at'] ?? 0));
            $raw = json_encode(array_slice($rows, 0, self::MAX_ROWS, true), JSON_THROW_ON_ERROR);
            if (strlen($raw) > self::MAX_BYTES || !$redis->setex($key, self::TTL, $raw)) throw new CloudException('operator_evidence_write_failed');
        });
    }
}
