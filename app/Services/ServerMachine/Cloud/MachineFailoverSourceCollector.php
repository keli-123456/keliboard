<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as RunMember;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverObservation as Observation;
use App\Models\MachineFailoverPolicy as Policy;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use App\Services\RiskCenter\Ipv4Observation;

/** No queue, execution ticket, heartbeat or provider call participates in the sampling clock. */
final class MachineFailoverSourceCollector
{
    private const SAMPLE_STATES = ['healthy', 'failed'];

    private array $next = [];
    private array $retry = [];
    private bool $reviewOnly = false;

    public function __construct(private MachineFailoverObserver $observer, private MachineFailoverServiceRegistry $registry) {}

    public function databaseGuard(string $tablePrefix): \Closure
    {
        $prefix = preg_quote($tablePrefix, '/');
        return function (string $sql) use ($prefix): void {
            if (preg_match('/^\s*(?:select|show)\b/i', $sql)) return;
            if (!$this->reviewOnly && preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+\x60' . $prefix
                . 'v2_machine_failover_(?:observation|plan)\x60(?:\s|\()/i', $sql)) return;
            // Only the explicit review sample may advance a round. No binding creation,
            // delivery changes, deletes, credentials, or automated failover writes.
            if ($this->reviewOnly && !str_contains($sql, ';')) {
                if (preg_match('/^\s*insert\s+into\s+\x60'.$prefix.'v2_risk_observer_(round|gap)\x60\s*\(/i', $sql)) return;
                if (preg_match('/^\s*update\s+\x60'.$prefix.'v2_risk_observer(_round|_gap)?\x60\s+set\s+(.+?)\s+where\s+\x60(id|round_id)\x60\s*=\s*\?/i', $sql, $m)) {
                    $fields = match ($m[1]) {
                        '_round' => 'ended_at|control_since|healthy_through|ready_at|evidence_issue|recovered_at|fault_at|sealed_at',
                        '_gap' => 'resumed_at',
                        default => 'state|last_sample|valid_until|first_failure|failures|baseline|last_check|context|round_id',
                    };
                    $pair = '\x60(?:'.$fields.')\x60\s*=\s*\?';
                    if (preg_match('/^'.$pair.'(?:,\s*'.$pair.')*$/D', $m[2])) return;
                }
            }
            throw new \LogicException('collector_database_scope_rejected');
        };
    }

    /** @return array{bool|string, string|null} */
    private static function policyRead(\Illuminate\Database\Connection $db): array
    {
        if ($db->getDriverName() === 'pgsql') return ['for update nowait', null];
        if (!$db instanceof \Illuminate\Database\MySqlConnection) return [true, null];
        $version = $db->getServerVersion();
        $maria = $db->isMaria();
        if (version_compare($version, $maria ? '10.3.0' : '8.0.1', '>=')) return ['for update nowait', null];
        // MySQL 5.7's InnoDB lock timeout has whole-second granularity. Limit
        // just this indexed SELECT, not the subsequent evidence or plan writes.
        return [true, !$maria && version_compare($version, '5.7.8', '>=') ? '/*+ MAX_EXECUTION_TIME(75) */ *' : null];
    }

    public function tick(): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $next = $errors = $retry = $deferred = [];
        $checked = 0;
        $collect = function ($key, $member, $service, $run, $probeInterval) use (&$next, &$errors, &$retry, &$checked) {
            try {
                $next[$key] = $this->sample($member, $service, $run, $probeInterval);
                $checked++;
            } catch (\Throwable $e) {
                $errors["member:$member->id"] = $e::class;
                $retry[$key] = hrtime(true);
            }
        };
        $probeInterval = null;
        $services = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()
            ->where('enabled', true)->orWhereIn('service_id', Execution::query()->select('service_id')->where('status', 'running'))
            ->orderBy('service_id')->get();
        foreach ($services as $service) {
            $id = (int) $service->service_id;
            try {
                $members = Member::query()->useWritePdo()->where('service_id', $id)->where('enabled', true);
                $admin = (int) $service->admin_id;
                $run = null;
                if (!$service->enabled) {
                    // Disabling new admissions must not strand an already committed automatic run.
                    $run = Execution::query()->useWritePdo()->where('service_id', $id)->where('status', 'running')->first();
                    if (!isset($run->payload['automatic_generation'])) continue;
                    $admin = $run->admin_id;
                    $members->whereIn('id', RunMember::query()->select('member_id')->where('execution_id', $run->id));
                }
                $this->registry->actor($admin);
                $interval = (int) ($service->check_interval_seconds ?? MachineFailoverServiceAuto::LEGACY_INTERVAL);
                if ($interval < MachineFailoverServiceAuto::LEGACY_INTERVAL || $interval > 86400)
                    throw new CloudException('invalid_check_interval');
                $probeInterval ??= app(MachineEntryProbe::class)->configuration()['interval_seconds'];
                $roster = $members->orderBy('id')->get();
            } catch (\Throwable $e) {
                $errors["service:$id"] = $e::class;
                continue;
            }
            foreach ($roster as $member) {
                $key = implode(':', [$id, $service->generation, $member->id, $member->policy_id, $member->policy_revision, $interval, $probeInterval]);
                $now = now()->timestamp;
                if (($this->next[$key] ?? 0) > $now) {
                    $next[$key] = $this->next[$key];
                    continue;
                }
                $args = [$key, $member, $service, $run, $probeInterval];
                if (isset($this->retry[$key])) $deferred[$key] = $args;
                else $collect(...$args);
            }
        }
        // Review-only readers also run for explicitly selected members whose service automation is off.
        // They do not enter collectLocked(), which can make a failover plan.
        try {
            if (Ipv4Observation::supported()) {
                foreach (DB::table(Ipv4Observation::B)->useWritePdo()->where('enabled',true)->pluck('policy_id') as $id) {
                    $key = "observer:$id"; $now = now()->timestamp;
                    if (($this->next[$key] ?? 0) > $now) { $next[$key] = $this->next[$key]; continue; }
                    try {
                        $policy = Policy::query()->useWritePdo()->findOrFail($id);
                        $sample = $this->observer->observationNodeSample($policy,$now);
                        $this->reviewOnly = true;
                        try { Ipv4Observation::sample((int)$id,(int)$policy->revision,$now,(int)$policy->failure_threshold,$sample); }
                        finally { $this->reviewOnly = false; }
                        $next[$key] = max($now+1, min($now+(int)$sample['interval'], (int)($sample['checked_at'] ?? 0)+(int)$sample['interval']));
                    } catch (\Throwable $e) { $errors[$key] = $e::class; }
                }
            }
        } catch (\Throwable $e) { $errors['observer:roster'] = $e::class; }
        // Slow legacy engines may spend a full second on one lock. Put retries
        // after healthy members and review samples, oldest attempt first.
        $until = hrtime(true) + 250_000_000;
        asort($this->retry);
        foreach (array_intersect_key($this->retry, $deferred) as $key => $attempted) {
            if (hrtime(true) < $until) $collect(...$deferred[$key]);
            else $retry[$key] = $attempted;
        }
        $this->retry = $retry;
        $this->next = $next;
        return ['checked' => $checked, 'errors' => $errors];
    }

    private function sample(Member $member, object $service, ?Execution $run, int $probeInterval): int
    {
        return DB::transaction(function () use ($member, $service, $run, $probeInterval) {
            [$lock, $select] = self::policyRead(DB::connection());
            $query = Policy::query()->whereKey($member->policy_id)->lock($lock);
            if ($select !== null) $query->selectRaw($select);
            $policy = $query->firstOrFail();
            $current = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $member->service_id)
                ->where('generation', $service->generation)->where('enabled', $service->enabled)->first();
            if (!$current || $current->admin_id !== $service->admin_id
                || ($current->check_interval_seconds ?? null) !== ($service->check_interval_seconds ?? null)
                || ($run && !Execution::query()->whereKey($run->id)->where('status', 'running')->exists())
                || $policy->revision !== $member->policy_revision || $policy->machine_id !== $member->machine_id
                || !Member::query()->whereKey($member->id)->where('enabled', true)->where($member->only([
                    'policy_id', 'policy_revision', 'service_id', 'machine_id',
                ]))->exists()) throw new CloudException('config_changed');

            // Recheck after serialization, including on restart or overlapping collector processes.
            $last = Observation::query()->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)
                ->latest('id')->first(['id', 'observed_at', 'checked_at', 'valid_until', 'state', 'reason']);
            $now = now()->timestamp;
            // Probe time, not the database write or the next automatic scan, anchors the next sample.
            $serviceInterval = $service->check_interval_seconds ?? MachineFailoverServiceAuto::LEGACY_INTERVAL;
            $due = static fn (array $row): int => $row['reason'] === MachineFailoverOffline::FAILED
                ? $row['observed_at'] + min($serviceInterval, $probeInterval)
                : min($row['checked_at'] + $probeInterval, $row['valid_until'] + 1);
            if ($last && in_array($last->state, self::SAMPLE_STATES, true)) {
                $at = $due($last->toArray());
                if ($at > $now) return $at;
            }
            $read = fn () => $this->observer->collectLocked($policy);
            $observe = fn () => $member->auto_joined_at !== null
                ? MachineFailoverAcceptedReports::forObservation($policy->id, $read) : $read();
            $row = class_exists(MachineFailoverDomainState::class)
                ? MachineFailoverDomainState::withEvidence($observe) : $observe();
            // Look for recovery at probe cadence without advancing the service's missing-report clock.
            if (($row['reason'] ?? null) === MachineFailoverOffline::FAILED && $row['id'] === $last?->id)
                return max($now + 1, min($now + $probeInterval, $row['observed_at'] + $serviceInterval));
            // A deduplicated report or a diagnostic row must not consume another full interval.
            if (!in_array($row['state'] ?? null, self::SAMPLE_STATES, true) || $row['id'] === $last?->id) return $now + 1;
            return max($now + 1, $due($row));
        });
    }
}
