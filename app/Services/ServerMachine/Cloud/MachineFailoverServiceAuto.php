<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Jobs\MachineFailoverServiceAutoCheckJob;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverObservation;
use App\Models\MachineFailoverPlan;
use App\Models\MachineFailoverService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverServiceAuto
{
    public const TABLE = 'v2_machine_failover_service_auto';
    public const NEW_INTERVAL = 60;
    public const LEGACY_INTERVAL = 5;

    public function __construct(private MachineFailoverServiceRegistry $registry) {}

    public function available(): bool { return Schema::hasTable(self::TABLE); }

    public function timingAvailable(): bool { return Schema::hasColumn(self::TABLE, 'last_checked_at'); }

    public static function present(?object $row, bool $timing = false): array
    {
        return ['enabled' => (bool) ($row->enabled ?? false), 'generation' => (int) ($row->generation ?? 0),
            'blocker' => $row->blocker ?? null] + (!$timing ? [] : [
                'interval_seconds' => (int) ($row->check_interval_seconds ?? self::LEGACY_INTERVAL),
                'last_checked_at' => isset($row->last_checked_at) ? (int) $row->last_checked_at : null,
                'next_check_at' => empty($row->enabled) ? null : (int) ($row->scan_due_at ?? $row->next_check_at),
            ]);
    }

    public function initialize(int $id, int $revision, int $admin, int $interval = self::NEW_INTERVAL): void
    {
        DB::table(self::TABLE)->insert(['service_id' => $id, 'enabled' => false, 'generation' => 0,
            'service_revision' => $revision, 'admin_id' => $admin, 'changed_at' => now()->timestamp, 'check_interval_seconds' => $interval]);
    }

    public function interval(int $service, int $revision, int $generation, int $expected, int $seconds, int $admin): array
    {
        $this->registry->actor($admin);
        if (!$this->timingAvailable()) throw new CloudException('migration_required');
        if ($seconds < self::NEW_INTERVAL || $seconds > 86400) throw new CloudException('invalid_check_interval');
        return $this->registry->locked(fn () => DB::transaction(function () use ($service, $revision, $generation, $expected, $seconds, $admin) {
            $this->registry->actor($admin);
            $current = MachineFailoverService::query()->lockForUpdate()->findOrFail($service);
            $query = DB::table(self::TABLE)->where('service_id', $service);
            $row = (clone $query)->lockForUpdate()->first();
            if ($current->revision !== $revision || (int) ($row->generation ?? 0) !== $generation ||
                (int) ($row->check_interval_seconds ?? self::LEGACY_INTERVAL) !== $expected) throw new CloudException('config_changed');
            if (!$row) $this->initialize($service, $revision, $admin, $seconds);
            else {
                $update = ['check_interval_seconds' => $seconds];
                // A claimed ticket owns next_check_at until it finishes or its lease expires.
                if ($row->enabled && $row->last_checked_at && $row->scan_due_at === null && $row->scan_ticket === null)
                    $update['next_check_at'] = $row->last_checked_at + $seconds;
                $query->update($update);
            }
            return self::present($query->first(), true);
        }));
    }

    public function configure(int $service, int $revision, int $generation, bool $enabled, int $admin): array
    {
        $this->registry->actor($admin);
        if (!$this->available()) throw new CloudException('migration_required');
        return $this->registry->locked(fn () => DB::transaction(function () use ($service, $revision, $generation, $enabled, $admin) {
            $this->registry->actor($admin);
            $current = MachineFailoverService::query()->lockForUpdate()->findOrFail($service);
            $query = DB::table(self::TABLE)->where('service_id', $service);
            $row = $query->lockForUpdate()->first();
            if ($current->revision !== $revision || (int) ($row->generation ?? 0) !== $generation)
                throw new CloudException('config_changed');
            $timing = $this->timingAvailable();
            if ((bool) ($row->enabled ?? false) === $enabled) return self::present($row, $timing);
            $hash = $binding = null;
            if ($enabled) {
                MachineFailoverOperatorPermit::requireEnabled();
                MachineFailoverOperatorPermit::requireConsumer();
                $snapshot = $this->registry->snapshot($service, $revision);
                $hash = $this->registry->fingerprint($snapshot);
                $binding = app(MachineFailoverManagedDns::class)->find($service);
                if ($binding) app(MachineFailoverManagedDns::class)->assertCurrent($binding, $snapshot, $admin,
                    $binding->payload['pin']['member_id'], initiating: true);
                else app(MachineFailoverOperator::class)->grant($service, $revision, $admin, $hash);
            }
            DB::table(self::TABLE)->updateOrInsert(['service_id' => $service], ['enabled' => $enabled, 'admin_id' => $admin,
                'service_revision' => $revision, 'generation' => $generation + 1, 'context_hash' => $hash, 'binding_id' => $binding?->id,
                'changed_at' => now()->timestamp, 'next_check_at' => 0, 'scan_ticket' => null, 'blocker' => null]
                + ($timing ? ['scan_due_at' => null] + ($enabled ? ['last_checked_at' => null] : []) : []));
            return self::present($query->first(), $timing);
        }));
    }

    // Keep provider work out of the worker heartbeat. A lost scan becomes due again without replaying a creation.
    public function schedule(): void
    {
        if (!$this->available()) return;
        $now = now()->timestamp;
        $due = DB::table(self::TABLE)->useWritePdo()->where('enabled', true)->where('next_check_at', '<=', $now);
        foreach ($due->orderBy('next_check_at')->orderBy('service_id')->limit(10)->get() as $row) {
            $ticket = bin2hex(random_bytes(16));
            if (!DB::table(self::TABLE)->where('service_id', $row->service_id)->where('generation', $row->generation)
                ->where('enabled', true)->where('next_check_at', $row->next_check_at)
                ->where('next_check_at', '<=', $now)->update(['next_check_at' => $now + 180, 'scan_ticket' => $ticket]
                    + (property_exists($row, 'scan_due_at') ? ['scan_due_at' => $row->scan_due_at ?? $row->next_check_at] : []))) continue;
            MachineFailoverServiceAutoCheckJob::dispatch((int) $row->service_id, (int) $row->generation, $ticket);
        }
    }

    public function check(int $service, int $generation, string $ticket): void
    {
        $row = DB::table(self::TABLE)->useWritePdo()->where('service_id', $service)->first();
        if (!$row || !$row->enabled || (int) $row->generation !== $generation || $row->next_check_at <= now()->timestamp) return;
        $scope = DB::table(self::TABLE)->where('service_id', $row->service_id)->where('enabled', true)->where('generation', $row->generation);
        if (!(clone $scope)->where('scan_ticket', $ticket)->update(['scan_ticket' => null])) return;
        $reason = null; $scopeVerified = false;
        try {
            MachineFailoverOperatorPermit::requireEnabled();
            $this->registry->actor((int) $row->admin_id);
            $snapshot = $this->registry->snapshot((int) $row->service_id, (int) $row->service_revision);
            if (!hash_equals($row->context_hash, $this->registry->fingerprint($snapshot))) throw new CloudException('config_changed');
            $scopeVerified = true;
            $observer = app(MachineFailoverObserver::class);
            $qualified = [];
            if (Schema::hasColumn('v2_machine_failover_member', 'auto_joined_at')) {
                try { app(MachineFailoverPendingSource::class)->enrollUntouched($row); }
                catch (CloudException) { $reason = 'member_enrollment_unverified'; }
                $inherited = MachineFailoverMember::query()->useWritePdo()->where('service_id', $service)
                    ->where('enabled', true)->whereNotNull('auto_joined_at')->orderBy('id')->get();
                foreach ($inherited as $child) {
                    try {
                        $sample = MachineFailoverAcceptedReports::forObservation($child->policy_id,
                            fn () => $observer->observeRegistered($child->policy_id));
                        app(MachineFailoverChildReplacement::class)->advance($child, $row, $sample);
                    } catch (CloudException $error) {
                        $reason ??= preg_match('/^[a-z0-9_]{1,64}$/D', $error->getMessage()) ? $error->getMessage() : 'automatic_check_failed';
                    }
                    try { app(MachineFailoverMemberDns::class)->sync($child, $row); }
                    catch (CloudException|\App\Services\ServerMachine\Dns\DnsException $error) {
                        $reason ??= preg_match('/^[a-z0-9_]{1,64}$/D', $error->getMessage()) ? $error->getMessage() : 'member_dns_unconfirmed';
                    } catch (\Illuminate\Contracts\Cache\LockTimeoutException) { $reason ??= 'dns_writer_busy'; }
                    catch (\Exception) {
                        // Do not leak provider/DB details or skip the remaining members' observations.
                        $reason ??= 'member_dns_unconfirmed';
                    }
                }
            }
            foreach ($snapshot['members'] as $member) {
                try { $sample = $observer->observeRegistered($member['policy_id']); }
                catch (CloudException $error) {
                    if ($error->getMessage() !== 'source_admission_not_pending') throw $error;
                    $reason = 'source_admission_not_pending';
                    continue;
                }
                if (($sample['state'] ?? null) !== 'failed' || empty($sample['threshold_reached'])) continue;
                $qualified[] = $member['policy_id'];
            }
            if ($qualified && !(Schema::hasColumn('v2_machine_failover_member','auto_task_id')
                && MachineFailoverMember::query()->where('service_id',$service)->whereNotNull('auto_task_id')->exists())
                && !MachineFailoverExecution::query()->where('service_id', $row->service_id)->where('status', 'running')->exists()) {
                $report = app(MachineFailoverShadow::class)->report($service, (int) $row->service_revision, (int) $row->admin_id);
                foreach ($report['members'] as $member) {
                    if (!in_array($member['policy_id'], $qualified, true)) continue;
                    if ($member['decision'] !== 'would_replace') { $reason ??= $member['blockers'][0] ?? null; continue; }
                    $plan = app(MachineFailoverTriggerPreview::class)->qualifiedPlan($member);
                    if (!$plan || !$this->freshEpisode($plan, $row, $member['source']['required_failures'])) continue;
                    app(MachineFailoverNativeBridge::class)->startAutomatic($service, $generation, $plan->id);
                    $reason = null;
                    break;
                }
            }
        } catch (CloudException $error) {
            $reason = preg_match('/^[a-z0-9_]{1,64}$/D', $error->getMessage()) ? $error->getMessage() : 'automatic_check_failed';
        }
        // A missing/failing probe belongs to that source, not to an unprovisioned sibling.
        if ($scopeVerified && Schema::hasColumn('v2_machine_failover_service', 'pending_members')) {
            $firstIssue = app(MachineFailoverPendingSource::class)->advance($row);
            $reason ??= $firstIssue;
        }
        $completed = now()->timestamp;
        $scope->where('next_check_at', $row->next_check_at)->whereNull('scan_ticket')
            ->update(['blocker' => $reason] + (property_exists($row, 'check_interval_seconds')
                ? ['last_checked_at' => $completed, 'scan_due_at' => null, 'next_check_at' => DB::raw($completed . ' + check_interval_seconds')]
                : ['next_check_at' => $completed + self::LEGACY_INTERVAL]));
    }

    public function freshEpisode(MachineFailoverPlan $plan, object $row, int $threshold): bool
    {
        $sample = MachineFailoverObservation::query()->find($plan->observation_id);
        if (!$sample || !$sample->first_failure_at || $threshold < 1) return false;
        return MachineFailoverObservation::query()->where('policy_id', $plan->policy_id)->where('policy_revision', $plan->policy_revision)
            ->where('context_key', $sample->context_key)->where('first_failure_at', $sample->first_failure_at)->where('state', 'failed')
            ->where('checked_at', '>', $row->changed_at)->distinct()->count('checked_at') >= $threshold;
    }
}
