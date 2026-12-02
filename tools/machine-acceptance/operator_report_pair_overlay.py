"""Adapt the existing private-state overlay without changing its Redis ACL or public identity guard."""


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
    return once(source, start, end)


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
