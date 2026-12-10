<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverObservation as Observation;
use App\Models\MachineCloudResource;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Services\Node\NodeReportSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverOffline
{
    public const FAILED = 'agent_report_missing';
    public const POWER_PENDING = 'source_power_unconfirmed';
    private const WAIT = 'agent_report_grace';
    private const TABLE = 'v2_machine_owned_instance';
    private const TOUCH_INTERVAL = 10;
    private static ?\WeakMap $ready = null;

    private static function available(): bool
    {
        $pdo = DB::connection()->getPdo();
        self::$ready ??= new \WeakMap();
        if ((self::$ready[$pdo] ?? 0) > time()) return true;
        if (!Schema::hasColumn(self::TABLE, 'agent_seen_at')) return false;
        self::$ready[$pdo] = time() + 30;
        return true;
    }

    /** Authenticated machine HTTP traffic is a veto, not authority to replace or claim a source. */
    public static function heard(int $machine, mixed $installation, int $now): void
    {
        $id = NodeReportSource::installation($installation);
        if (!$id || !self::available()) return;
        $q = DB::table(self::TABLE)->where('installation_id', $id)->where('status', 'active')
            ->whereIn('active_policy_id', DB::table('v2_machine_failover_policy')->select('id')->where('machine_id', $machine));
        $q->where(fn ($v) => $v->whereNull('agent_seen_at')->orWhere('agent_seen_at', '<=', $now-self::TOUCH_INTERVAL));
        if ((clone $q)->useWritePdo()->exists()) $q->update(['agent_seen_at' => $now]);
    }

    private static function identitiesClear(int $machine, string $owner): bool
    {
        if (class_exists(MachineFailoverDomainState::class) && MachineFailoverDomainState::enabled()) {
            $redis = MachineFailoverOperatorRedis::connection();
            if (!MachineFailoverReportConflict::unambiguous($redis, $machine)) return false;
            if (!MachineFailoverDomainState::conflicted($machine)) return true;
            $ids = MachineFailoverReportConflict::pair($redis, $machine);
            if (!$ids) return false;
        } else {
            if (Cache::has('machine_report_overlap:'.$machine)) return false;
            $cutoff = time() - max(180, (int)admin_setting('server_push_interval', 60) * 3);
            $ids = array_keys(array_filter((array)Cache::get('machine_installations:'.$machine, []),
                static fn ($at) => is_numeric($at) && $at >= $cutoff));
        }
        $ids = array_values(array_unique([...$ids,$owner]));
        if (count($ids) === 1) return true;
        $host = ServerMachine::query()->useWritePdo()->find($machine);
        return $host && MachineFailoverAcceptedReports::recognized($host, $ids);
    }

    /** Only the collector may stamp a check. Readers revalidate its original timestamp. */
    public static function sample(Policy $p, array $raw, ?Observation $last, int $now, bool $collect): array
    {
        if (empty($raw['offline_watchable']) || !in_array($raw['reason'], ['agent_stale','initialization_required'], true)
            || !self::available()) return $raw;
        $owner = Instance::query()->useWritePdo()->where('active_policy_id', $p->id)->where('status','active')->first();
        if (!$owner || $owner->policy_id !== $p->id || $owner->policy_revision !== $p->revision || !$owner->resource_id || !$owner->installation_id) return $raw;
        $seen = max((int)$owner->agent_seen_at, (int)($raw['last_report_at'] ?? 0));
        $grace = max(300, $p->stale_after_seconds);
        // A report inside the coalescing interval might not have advanced the journal.
        $lastPossible = max((int)($raw['last_report_at'] ?? 0),
            $owner->agent_seen_at ? (int)$owner->agent_seen_at+self::TOUCH_INTERVAL-1 : 0);
        if ($lastPossible && $now-$lastPossible <= $grace) return $raw;
        $task = Task::query()->useWritePdo()->find($owner->task_id);
        if (!$task || $task->status !== 'accepted' || $task->machine_id !== $p->machine_id || $task->slot !== $p->slot
            || $task->installation_id !== $owner->installation_id || $task->machine_authority !== $p->machine_authority
            || !in_array($owner->ip, $task->public_ips ?? [], true)) return $raw;
        $resource = MachineCloudResource::inventoryQuery()->useWritePdo()->find($owner->resource_id);
        if (!$resource || !$task->external_id || $resource->external_id !== $task->external_id
            || $resource->account_id !== $task->account_id || $resource->installation_id !== $owner->installation_id
            || !in_array($owner->ip, $resource->public_ips ?? [], true)) return $raw;
        $auto = DB::table('v2_machine_failover_member as m')->useWritePdo()
            ->join(MachineFailoverServiceAuto::TABLE.' as a','a.service_id','=','m.service_id')
            ->where('m.policy_id',$p->id)->where('m.policy_revision',$p->revision)->where('m.machine_id',$p->machine_id)
            ->where('m.enabled',true)->where('a.enabled',true)->first(['a.service_id','a.generation','a.changed_at','a.check_interval_seconds']);
        $interval = (int)($auto->check_interval_seconds ?? MachineFailoverServiceAuto::LEGACY_INTERVAL);
        if (!$auto || $interval < MachineFailoverServiceAuto::LEGACY_INTERVAL || $interval > 86400) return $raw;
        if (!self::identitiesClear($p->machine_id, $owner->installation_id)) return $raw;

        $context = hash('sha256',json_encode([self::FAILED,$raw['context_key'],$p->id,$owner->id,$owner->installation_id,
            $auto->service_id,$auto->generation,$interval,$owner->agent_seen_at,$task->id,$resource->id,
            $resource->provider,$resource->account_id,$resource->external_id,$resource->provider_created_at],JSON_THROW_ON_ERROR));
        $same = $last && $last->context_key === $context && $last->installation_id === $owner->installation_id;
        $start = $same ? ($last->baseline_at ?? $last->observed_at) : $now;
        // An installation predating this release may never have written the new heartbeat column.
        // Arm it prospectively; do not turn historical empty rows into missed checks.
        if (!$owner->agent_seen_at && $now < $start+$grace) {
            return $collect ? array_replace($raw,['reason'=>self::WAIT,'context_key'=>$context,
                'installation_id'=>$owner->installation_id]) : $raw;
        }
        $otherReports = DB::table(self::TABLE)->useWritePdo()->where('status','active')->whereNotNull('active_policy_id')
            ->where('installation_id','!=',$owner->installation_id)->whereBetween('agent_seen_at',[$now-90,$now])->exists();
        $receipt = $owner->power_read_receipt ?? [];
        $stopped = ($receipt['context'] ?? null) === $context && ($receipt['count'] ?? 0) === 2
            && ($receipt['at'] ?? PHP_INT_MAX) <= $now;
        if (!$otherReports && (!$stopped || ($receipt['expires'] ?? 0) < $now)) {
            return $collect ? array_replace($raw, ['reason'=>self::POWER_PENDING, 'context_key'=>$context,
                'installation_id'=>$owner->installation_id, 'offline_since'=>$start,
                'awaiting_power_read'=>$stopped && $same && $last->reason === self::FAILED
                    && $last->checked_at+$interval+min(10,$interval-1) >= $now]) : $raw;
        }
        if (!$collect && (!$same || $last->reason !== self::FAILED || $last->checked_at > $now || $last->valid_until < $now)) return $raw;
        $at = $collect ? $now : $last->checked_at;
        if ($seen) $raw['diagnostic_trace']['reported_at'] = $seen;
        return array_replace($raw,['state'=>'failed','reason'=>self::FAILED,'context_key'=>$context,
            'installation_id'=>$owner->installation_id,'ipv4'=>[$owner->ip],'interval'=>$interval,
            'checked_at'=>$at,'valid_until'=>min($at+min(90,$interval+10), $otherReports ? PHP_INT_MAX : $receipt['expires']),
            'offline_since'=>$start]);
    }
}
