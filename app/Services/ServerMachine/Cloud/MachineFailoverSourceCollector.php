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

    public function __construct(private MachineFailoverObserver $observer, private MachineFailoverServiceRegistry $registry) {}

    public function tick(): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $next = $errors = [];
        $checked = 0;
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
                try {
                    $next[$key] = $this->sample($member, $service, $run, $probeInterval);
                    $checked++;
                } catch (\Throwable $e) {
                    // Do not consume this member's interval or delay its siblings on a busy lock.
                    $errors["member:$member->id"] = $e::class;
                }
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
                        Ipv4Observation::sample((int)$id,(int)$policy->revision,$now,(int)$policy->failure_threshold,$sample);
                        $next[$key] = max($now+1, min($now+(int)$sample['interval'], (int)($sample['checked_at'] ?? 0)+(int)$sample['interval']));
                    } catch (\Throwable $e) { $errors[$key] = $e::class; }
                }
            }
        } catch (\Throwable $e) { $errors['observer:roster'] = $e::class; }
        $this->next = $next;
        return ['checked' => $checked, 'errors' => $errors];
    }

    private function sample(Member $member, object $service, ?Execution $run, int $probeInterval): int
    {
        return DB::transaction(function () use ($member, $service, $run, $probeInterval) {
            // MySQL 5.7 lacks NOWAIT. The collector CLI bounds its own session's row waits.
            $lock = DB::getDriverName() === 'pgsql' ? 'for update nowait' : true;
            $policy = Policy::query()->whereKey($member->policy_id)->lock($lock)->firstOrFail();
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
