"""Assemble shared report ingress while preserving private Redis readers and ACLs."""

from hashlib import sha256
from pathlib import Path


def _public_guard() -> str:
    guard = Path(__file__).resolve().parents[2] / "app/Services/ServerMachine/MachineIdentityGuard.php"
    return guard.read_text(encoding="utf-8")


def once(source: str, original: str, updated: str) -> str:
    if source.count(original) != 1:
        raise ValueError("private-state baseline changed")
    return source.replace(original, updated, 1)


def patch_guard(source: str) -> str:
    start = r"""        $multiple = Cache::lock($key . ':lock', 5)->block(3, function () use ($key, $id): bool {
            $rows = $this->fresh((array) Cache::get($key, []));
            if (isset($rows[$id]) || count($rows) < 8) $rows[$id] = time();
            Cache::put($key, $rows, $this->ttl());
            return count($rows) > 1;
        });
        $conflicted = $multiple || Cache::has('machine_report_overlap:' . $machineId);
        if ($conflicted) MachineFailoverDomainState::conflict($machineId);
        return $conflicted;"""
    end = r"""        return Cache::lock($key . ':lock', 5)->block(3, function () use ($key, $id, $machineId): bool {
            $rows = $this->fresh((array) Cache::get($key, []));
            if (isset($rows[$id]) || count($rows) < 8) $rows[$id] = time();
            Cache::put($key, $rows, $this->ttl());
            $legacy = Cache::has('machine_report_overlap:' . $machineId);
            $conflicted = count($rows) > 1 || $legacy;
            if ($conflicted) MachineFailoverDomainState::conflict($machineId, $legacy ? [] : array_keys($rows));
            return $conflicted;
        });"""
    return patch_source_presence(once(source, start, end))


def patch_source_presence(source: str) -> str:
    """Upgrade the pre-presence baseline, keeping the private evidence readers."""
    begin = "    public function observe(int $machineId, Request $request): bool\n"
    end = "    public function observeInstallation("
    public = _public_guard().split(begin, 1)[1].split(end, 1)[0]
    original = "    {\n        return $this->observeInstallation($machineId, $request->header('X-Keli-Instance-Id'));\n    }\n"
    return patch_node_overlap(once(source, begin + original + end, begin + public + end))


def patch_node_overlap(source: str) -> str:
    """Use the same identity writers for public and privately assembled Web."""
    begin = "    public function observeInstallation("
    end = "    public function conflicted("
    old = source[source.index(begin):source.index(end)]
    if sha256(old.encode()).hexdigest() != "459b470cb67cc394933c4bc3ad5ee7df1aa3bfc2a716f341d2def268377c6b81":
        raise ValueError("private overlap writer changed")
    public = _public_guard()
    return once(source, old, public[public.index(begin):public.index(end)])


def patch_domain(source: str) -> str:
    source = once(source, 'public static function conflict(int $machine): void',
                  'public static function conflict(int $machine, array $installations = []): void')
    source = once(source, r"""            MachineFailoverOperatorRedis::connection(MachineFailoverOperatorRedis::PRODUCER)
                ->setex('state:conflict:' . $machine, self::TTL, '1');""",
                  r"""            $redis = MachineFailoverOperatorRedis::connection(MachineFailoverOperatorRedis::PRODUCER);
            MachineFailoverReportConflict::observe($redis, $machine, self::TTL, $installations);""")
    source = once(source, r"""        if (self::conflicted((int) $machine->id)) return [];
        return array_filter(self::read(self::machineKey($machine)), fn ($r) => self::fresh($r['at'] ?? null, time()));""",
                  r"""        $filter = fn ($r) => self::fresh($r['at'] ?? null, time());
        if (!self::conflicted((int) $machine->id)) return array_filter(self::read(self::machineKey($machine)), $filter);
        return MachineFailoverReportConflict::workerReports(MachineFailoverOperatorRedis::connection(), $machine,
            fn () => array_filter(self::read(self::machineKey($machine)), $filter));""")
    source = once(source, r"""            if (!$machine->is_active || !self::includes((int) $machine->id) || self::conflicted((int) $machine->id)) return;
            self::update(self::machineKey($machine), fn ($rows) => $merge($rows, time()));""",
                  r"""            if (!$machine->is_active || !self::includes((int) $machine->id)) return;
            self::update(self::machineKey($machine), function (array $rows) use ($machine, $merge): array {
                if (!self::conflicted((int) $machine->id)) return $merge($rows, time());
                return MachineFailoverReportConflict::mergeReports(MachineFailoverOperatorRedis::connection(), $machine, $rows, $merge);
            });""")
    return source


def patch_pair_controller(source: str) -> str:
    # Only the authenticated shared-report branches opt in, never an omitted argument.
    full = "->record($machine, $installation, $ip, $now, $runtime, $probeReport, $payload['net'] ?? null, exclusive: !$shared"
    source = once(source, full + ");", full + ", plannedOverlap: $shared);")
    fast = "$input['status']['net'] ?? null, array_intersect_key($input, ['session' => true, 'sequence' => true])"
    return once(source, fast + ");", fast + ", plannedOverlap: true);")


def patch_pair_inventory(source: str) -> str:
    source = once(source, "bool $exclusive = false): void", "bool $exclusive = false, bool $plannedOverlap = false): void")
    source = once(source, "if ($exclusive && MachineFailoverDomainState::enabled())",
                  "if (($exclusive || $plannedOverlap) && MachineFailoverDomainState::enabled())")
    full = "MachineFailoverDomainState::full($machine, $this->group($installation, $status, $now, []) + ['runtime' => $runtime]"
    source = once(source, full + ");", full + ", $plannedOverlap);")
    return once(source, "MachineFailoverDomainState::fast($machine, $installation, $probe, $tick['session'] ?? null);",
                "MachineFailoverDomainState::fast($machine, $installation, $probe, $tick['session'] ?? null, $plannedOverlap);")


def patch_pair_publisher(source: str) -> str:
    """Apply to the already pair-aware private publisher; leave unrelated single-reporter writes alone."""
    source = once(source, "function full(ServerMachine $machine, array $row):",
                  "function full(ServerMachine $machine, array $row, bool $pairedOnly = false):")
    source = once(source, "self::mergeFull($rows, $row, $now));",
                  "self::mergeFull($rows, $row, $now),\n            $pairedOnly ? (string) ($row['installation_id'] ?? '') : null);")
    source = once(source, "function fast(ServerMachine $machine, string $id, array $probe, mixed $session):",
                  "function fast(ServerMachine $machine, string $id, array $probe, mixed $session, bool $pairedOnly = false):")
    source = once(source, "'fast_session' => $session]);\n            return $rows;\n        });",
                  "'fast_session' => $session]);\n            return $rows;\n        }, $pairedOnly ? $id : null);")
    source = once(source, "function publishMachine(ServerMachine $machine, callable $merge):",
                  "function publishMachine(ServerMachine $machine, callable $merge, ?string $requiredReporter = null):")
    source = once(source, "use ($machine, $merge): array {\n                if (!self::conflicted((int) $machine->id))",
                  "use ($machine, $merge, $requiredReporter): array {\n                if ($requiredReporter === null && !self::conflicted((int) $machine->id))")
    source = once(source, "MachineFailoverOperatorRedis::connection(), $machine, $rows, $merge);",
                  "MachineFailoverOperatorRedis::connection(), $machine, $rows, $merge, $requiredReporter);")
    return patch_shared_report_lock(patch_sampling_diagnostics(patch_candidate_window(source)))


def patch_shared_report_lock(source: str) -> str:
    """Retry only lock acquisition for shared full/fast packets, never a write."""
    source = once(source, "$merge, $requiredReporter);\n            });",
                  "$merge, $requiredReporter);\n            }, $requiredReporter !== null);")
    source = once(source, "function update(string $key, callable $merge): void",
                  "function update(string $key, callable $merge, bool $shared = false): void")
    source = once(source, """        (new RedisLock($redis, self::lockKey($key), 4))->get(function () use ($redis, $key, $merge) {
            $before = self::read($key);""", """        $lock = new RedisLock($redis, self::lockKey($key), 4);
        $deadline = hrtime(true) + 200_000_000;
        $sleep = 5_000;
        while (!$lock->acquire()) {
            if (!$shared || hrtime(true) + $sleep * 1000 >= $deadline) return;
            usleep($sleep);
            if (hrtime(true) >= $deadline) return;
            $sleep = min(40_000, $sleep * 2);
        }
        try {
            // Read after acquisition: a sibling may have published while we waited.
            $before = self::read($key);""")
    return once(source, """throw new CloudException('operator_evidence_write_failed');
        });""", """throw new CloudException('operator_evidence_write_failed');
        } finally {
            $lock->release();
        }""")


def patch_sampling_diagnostics(source: str) -> str:
    """Keep the bounded trace inside the existing, identity-checked Redis row."""
    source = once(source, "'fast_session','candidate_failure_break_at']",
                  "'fast_session','candidate_failure_break_at','sampling_reported_at','sampling_trace']")
    anchor = "        $next['runtime']['observation_uptime'] ="
    source = once(source, anchor, """        if (isset($next['sampling_trace']['times'])) {
            $next['sampling_trace']['times'] = MachineSamplingDiagnostics::recent($next['sampling_trace'], $now);
        }
""" + anchor)
    anchor = "            if (($prior['checked_at'] ?? 0) >= $checked) return $rows;"
    source = once(source, anchor, anchor + "\n            $row['sampling_reported_at'] = $now;")
    return once(source, "'fast_session' => $session]);",
                "'fast_session' => $session, 'sampling_trace' => MachineSamplingDiagnostics::append($row, $probe, $now)]);")


def patch_candidate_window(source: str) -> str:
    """Keep the per-installation interruption watermark in the private worker evidence as well."""
    source = once(source, "['entry_probe','entry_probe_updated_at','fast_session']",
                  "['entry_probe','entry_probe_updated_at','fast_session','candidate_failure_break_at']")
    source = once(source, "|| ($probe['schema'] ?? null) !== 1 || ($probe['state'] ?? null) !== 'ready')",
                  "|| ($probe['schema'] ?? null) !== 1)")
    anchor = "            if (($prior['checked_at'] ?? 0) >= $checked) return $rows;"
    return once(source, anchor, anchor + """
            $row = MachineCandidateProbe::failureBoundary($row, $probe) + $row;
            if (($probe['state'] ?? null) !== 'ready') {
                $rows[$id] = $row;
                return $rows;
            }""")
