<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudResource;
use App\Models\MachineFailoverMember;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read scope for a first instance after acceptance. Never an operator/dispatch permit. */
final class MachineFailoverAcceptedReports
{
    private static ?int $reading = null;
    private static bool $dnsRead = false;

    public static function forDnsObservation(int $policy, callable $read): mixed
    {
        return self::forObservation($policy, static function () use ($read) {
            self::$dnsRead = true;
            try { return $read(); } finally { self::$dnsRead = false; }
        });
    }

    public static function forObservation(int $policy, callable $read): mixed
    {
        if (!app()->runningInConsole() || self::reading() !== null) throw new CloudException('observation_scope_changed');
        self::$reading = $policy;
        try { return $read(); } finally { self::$reading = null; }
    }

    // Octane reuses processes. Keep panel reads on the request container, never in a static worker permit.
    private const MONITOR = 'machine.failover.monitor-policy';

    public static function forMonitoring(int $policy, callable $read): mixed
    {
        $current = self::reading();
        if ($policy < 1 || ($current !== null && $current !== $policy)) throw new CloudException('observation_scope_changed');
        if ($current !== null) return $read();
        $app = app();
        $app->instance(self::MONITOR, $policy);
        try { return $read(); } finally { $app->forgetInstance(self::MONITOR); }
    }

    public static function reading(): ?int
    {
        return self::$reading ?? (app()->bound(self::MONITOR) ? app(self::MONITOR) : null);
    }

    /** Recognize a shared machine only if every observed installation has an independent owner or a bound intent. */
    public static function recognized(ServerMachine $machine, array $ids): bool
    {
        return self::roster($machine,$ids) !== null;
    }

    private static function roster(ServerMachine $machine, array $ids): ?array
    {
        if (!MachineFailoverOperatorPermit::enabled() || !$machine->is_active || count($ids) < 2 || count($ids) > 8
            || count(array_unique($ids)) !== count($ids) || !Schema::hasColumn('v2_machine_failover_member','auto_task_id')) return null;
        $members = MachineFailoverMember::query()->useWritePdo()->where('machine_id', $machine->id)->get();
        $shared = $members->contains(fn ($m) => $m->enabled && $m->auto_joined_at !== null);
        if ($members->pluck('service_id')->unique()->count() !== 1) return null;
        $service = $members->first()->service_id;
        $manualMember = null;
        $automatic = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $service)->where('enabled', true)->exists();
        try {
            $known = app(MachineInstanceOwnership::class)->siblings($machine, null, $service);
        } catch (CloudException) { return null; }
        if (MachineCloudResource::query()->useWritePdo()->where('machine_id', $machine->id)
            ->whereNotIn('id', $known->pluck('resource_id')->filter())->exists()) return null;
        if (!$shared && $known->whereIn('status',['detached','unbound','dns_pending'])->isEmpty()) return null;
        $allowed = $known->filter(fn ($i) => $i->resource_id && in_array($i->status,['active','retained','detached','unbound','dns_pending'],true))->pluck('installation_id');
        $tasks = MachineProvisionTask::query()->useWritePdo()->whereIn('id',$members->pluck('auto_task_id')->filter())
            ->whereNotNull('dispatched_at')->get();
        foreach ($tasks as $task) {
            $member = $members->firstWhere('auto_task_id',$task->id);
            $pin = $task->payload['pending_source'] ?? [];
            if (!$member || !MachineFailoverChildReplacement::is($pin) || ($pin['member'] ?? null) !== $member->id
                || ($pin['service'] ?? null) !== $service || $task->machine_id !== $machine->id
                || !hash_equals($task->machine_authority,hash('sha256',(string)$machine->token))) return null;
            $allowed->push($task->installation_id);
        }
        // A newly issued first instance can overlap two or more already accepted siblings.
        $pending = \App\Models\MachineFailoverService::query()->useWritePdo()->find($service)?->pending_members ?? [];
        foreach ($pending as $entry) {
            if (!isset($entry['first_task_id']) || $entry['policy']['machine_id'] !== $machine->id) continue;
            $task = MachineProvisionTask::query()->useWritePdo()->find($entry['first_task_id']);
            if ($task && $task->dispatched_at && $task->machine_id === $machine->id && $task->slot === MachineFailoverPendingSource::slot($entry)
                && ($task->payload['pending_source']['service'] ?? null) === $service
                && hash_equals($task->machine_authority,hash('sha256',(string)$machine->token))) $allowed->push($task->installation_id);
        }
        $extra = array_values(array_diff($ids, $allowed->all()));
        if ($allowed->unique()->count() !== $allowed->count()) return null;
        $pair = ($extra || !$automatic) ? MachineFailoverReportPair::shared($machine, $service, $known) : null;
        // After a short cooldown the conflict cache can still contain retired
        // reporters. A proven deletion never grants that installation read/write access.
        if ($automatic && (count($extra) > 1 || ($pair && $extra && $extra[0] !== $pair->reporter()))) {
            $cleanup = app(MachineCandidateRetry::class);
            $extra = array_values(array_filter($extra, fn ($id) => $id === $pair?->reporter()
                || !$cleanup->recentlyCleaned($machine, $service, $id)));
        }
        if (count($extra) > 1) return null;
        if ($extra && $extra[0] !== $pair?->reporter()) {
            if ($pair || !$automatic) return null;
            if (!MachineFailoverReportPair::inactiveReporter($machine, $service, $known, $extra[0])
                && !app(MachineCandidateRetry::class)->recentlyCleaned($machine, $service, $extra[0])) return null;
        }
        if (!$automatic && !$pair) {
            if (!Schema::hasTable('v2_machine_failover_execution')) return null;
            $run = \App\Models\MachineFailoverExecution::query()->useWritePdo()->where('service_id',$service)
                ->where('status','running')->where('deadline_at','>',time())->first();
            $pin = $run?->payload['manual_child'] ?? [];
            if (!MachineManualChildReplacement::is($pin)) return null;
            try { app(MachineManualChildReplacement::class)->authorized($pin); } catch (CloudException) { return null; }
            $manualMember = $pin['member'];
        }
        return [$members,$known,$tasks,$service,$manualMember,$extra ? $pair : null];
    }

    /** Return only the named reporter, never a sibling's last good receipt. */
    public static function verified(ServerMachine $machine, array $ids, ?string $publisher, callable $read): array
    {
        $roster = self::roster($machine,$ids);
        if (!$roster) return [];
        [$members,$known,$tasks,$service,$manualMember,$pair] = $roster;
        $policy = self::reading();
        if ($pair && ($publisher === $pair->reporter() || ($publisher === null && $policy === null && $pair->allowsWorker()))) {
            return $pair->candidateReports($publisher, $read);
        }
        foreach ($tasks as $t) {
            $pin = $t->payload['pending_source'];
            if ($manualMember !== null && (!MachineManualChildReplacement::is($pin) || $pin['member'] !== $manualMember)) continue;
            try { $pin = app(MachineFailoverPendingSource::class)->reportPin($t); }
            catch (CloudException) { continue; }
            if ($publisher === null ? ($policy !== null || MachineFailoverOperatorPermit::current()?->allowsPending($pin) !== true)
                : $publisher !== $t->installation_id) continue;
            if (!in_array($t->installation_id,$ids,true) || !$t->external_id || !$t->provider_created_at || $t->deadline_at <= time()
                || $t->bootstrap_state !== 'succeeded' || $t->bootstrap_at < $t->dispatched_at || in_array($t->status,['failed','cancelled','needs_review','accepted'],true)) return [];
            try { app(MachineFailoverChildReplacement::class)->assertTask($t,$pin,false,false); } catch (CloudException) { return []; }
            $ips = array_values(array_filter($t->public_ips ?? [],fn ($ip) => \App\Services\ServerMachine\MachineEntryProbe::publicIp($ip) === $ip && !str_contains($ip,':')));
            if (count($ips) !== 1 || $known->contains('ip',$ips[0])) return [];
            return MachineFailoverPendingReportPair::candidateReport($t,$ips[0],$read());
        }
        if ($publisher === null && $policy === null) return [];
        $owned = $known->filter(fn ($i) => $i->resource_id && (
            ($i->status === 'active' && $i->active_policy_id === $i->policy_id)
            || ($i->status === 'dns_pending' && $i->active_policy_id === null && isset($i->verification['binding_dns']['rebind']))
        ));
        if ($owned->pluck('ip')->unique()->count() !== $owned->count()) return [];
        $i = $publisher !== null ? $owned->firstWhere('installation_id', $publisher) : $owned->firstWhere('policy_id', $policy);
        if (!$i instanceof MachineOwnedInstance || !in_array($i->installation_id,$ids,true)) return [];
        $member = $members->firstWhere('policy_id', $i->policy_id);
        if (!$member || !$member->enabled || $member->policy_revision !== $i->policy_revision
            || ($manualMember !== null && $manualMember !== $member->id)) return [];
        $task = MachineProvisionTask::query()->useWritePdo()->find($i->task_id);
        $pin = $task?->payload['pending_source'] ?? [];
        if (!$task || $task->status !== 'accepted') return [];
        $rebound = MachineFailoverSourceAdmission::rebound($member,$i,$task);
        if (!$rebound && ($task->evidence['ipv4_probe'] ?? null) !== 'reachable') return [];
        $since = $member->auto_joined_at;
        $binding = $i->verification['binding_dns'] ?? [];
        if (isset($binding['rebind'])) {
            // A template rebind is neither an adopted instance nor a native
            // replacement. Its signed first-instance receipt pins this reporter.
            if ($i->status === 'dns_pending' && $publisher === null && !self::$dnsRead) return [];
            $since = MachineTemplateRebind::reportSince($member,$i,$task);
            if (!$since) return [];
        } elseif ($rebound) {
            $since = $task->finished_at;
            if (!$since) return [];
        } elseif (!$since && !isset($task->payload['pending_source'])) {
            if ($publisher === null && !self::$dnsRead && !app()->bound(self::MONITOR)) return [];
            $since = app(MachineNativeDnsAdmission::class)->acceptedReportSince($member,$i,$task);
            if (!$since) return [];
        } else {
            if (($pin['service'] ?? null) !== $service || !is_string($pin['id'] ?? null)
                || $task->slot !== MachineFailoverPendingSource::slot($pin) || ($task->evidence['first_resource_id'] ?? null) !== $i->resource_id) return [];
            if (!MachineFailoverChildReplacement::is($pin)) $since = MachineTemplateRebind::firstReportSince($member,$i,$task);
            if (!$since) return [];
        }
        $id = $i->installation_id; $row = $read()[$id] ?? [];
        if (($row['installation_id'] ?? null) !== $id || !is_int($row['at'] ?? null) || $row['at'] < $since
            || $row['at'] > time() + 3 || ($row['runtime']['version'] ?? null) !== $i->version
            || !$i->binary_sha256 || !$i->version || ($row['runtime']['binary_sha256'] ?? null) !== $i->binary_sha256
            || !in_array($i->ip, array_column(array_filter($row['ips'] ?? [], fn ($ip) => ($ip['observed'] ?? null) === false), 'ip'), true)) return [];
        return [$id => $row];
    }
}
