<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use App\Models\MachineCloudResource;
use App\Models\MachineFailoverPolicy;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Independent control-plane corroboration. The worker may GET one original instance per service tick. */
final class MachineFailoverPowerRead
{
    public function refresh(object $auto): void
    {
        MachineFailoverOperatorPermit::requireEnabled();
        if (empty($auto->enabled) || !isset($auto->service_id,$auto->generation)) return;
        $table = (new MachineOwnedInstance)->getTable();
        if (!Schema::hasColumn($table, 'power_read_receipt')) return;
        $now = now()->timestamp;
        $interval = max(30, (int)($auto->check_interval_seconds ?? MachineFailoverServiceAuto::LEGACY_INTERVAL));
        $dueSources = DB::table($table.' as i')->useWritePdo()
            ->join('v2_machine_failover_member as m','m.policy_id','=','i.active_policy_id')
            ->join('v2_machine_failover_policy as p','p.id','=','m.policy_id')
            ->join(MachineFailoverServiceAuto::TABLE.' as a','a.service_id','=','m.service_id')
            ->join('v2_machine_failover_observation as o','o.policy_id','=','p.id')
            ->where('a.service_id',$auto->service_id)->where('a.generation',$auto->generation)
            ->where('a.enabled',true)->where('m.enabled',true)->where('i.status','active')->whereColumn('i.policy_id','p.id')
            ->whereColumn('m.machine_id','p.machine_id')
            ->whereColumn('m.policy_revision','p.revision')->whereColumn('i.policy_revision','p.revision')
            ->whereColumn('o.policy_revision','p.revision')->whereColumn('o.installation_id','i.installation_id')
            ->whereColumn('o.observed_at','>=','a.changed_at')
            ->where('o.id', function ($q) {
                $q->from('v2_machine_failover_observation as latest')->select('latest.id')
                    ->whereColumn('latest.policy_id','p.id')->whereColumn('latest.policy_revision','p.revision')->orderByDesc('latest.id')->limit(1);
            })
            ->whereIn('o.reason',[MachineFailoverOffline::POWER_PENDING,MachineFailoverOffline::FAILED])
            ->whereNotExists(function ($q) use ($table,$now) {
                $q->from($table.' as peer')->selectRaw('1')->where('peer.status','active')->whereNotNull('peer.active_policy_id')
                    ->whereColumn('peer.installation_id','!=','i.installation_id')->whereBetween('peer.agent_seen_at',[$now-90,$now]);
            })
            ->where(fn ($q) => $q->whereNull('i.power_read_due_at')->orWhere('i.power_read_due_at','<=',$now))
            ->orderByRaw('COALESCE(i.power_read_due_at, 0)')->orderBy('i.id')
            ->select(['i.id','i.task_id','i.resource_id','i.installation_id','i.agent_seen_at','i.ip','i.power_read_due_at',
                'i.power_read_receipt','m.policy_id','m.machine_id','p.revision','p.stale_after_seconds','o.context_key']);
        // Finish a recent confirmation sequence before starting another. Otherwise a wide roster could
        // keep every member waiting for a second read. Failed reads back off and lose priority.
        $row = (clone $dueSources)->where('o.threshold_reached',false)->where('i.power_read_receipt->count','>',0)
            ->where('i.power_read_receipt->at','>=',$now-$interval*2-10)->first() ?? $dueSources->first();
        if (!$row) return;
        $where = DB::table($table)->where('id',$row->id)->where('active_policy_id',$row->policy_id)
            ->where('status','active')->where('policy_revision',$row->revision)->where('task_id',$row->task_id)
            ->where('installation_id',$row->installation_id)->where('agent_seen_at',$row->agent_seen_at);
        $due = $now + $interval;
        if (!(clone $where)->where('power_read_due_at',$row->power_read_due_at)->update(['power_read_due_at'=>$due])) return;
        $prior = json_decode((string)$row->power_read_receipt,true) ?: [];
        $count = 0;
        $backoff = 0;
        try {
            if ($row->agent_seen_at && $now-(int)$row->agent_seen_at <= max(300,(int)$row->stale_after_seconds)+9) return;
            $task = MachineProvisionTask::query()->useWritePdo()->find($row->task_id);
            $resource = MachineCloudResource::inventoryQuery()->useWritePdo()->find($row->resource_id);
            $policy = MachineFailoverPolicy::query()->useWritePdo()->find($row->policy_id);
            $account = $task ? MachineCloudAccount::query()->useWritePdo()->find($task->account_id) : null;
            if (!$policy || !$task || !$resource || !$account || $task->status !== 'accepted'
                || $resource->machine_id !== $policy->machine_id || $task->machine_id !== $policy->machine_id
                || $task->machine_authority !== $policy->machine_authority || $task->slot !== $policy->slot
                || $resource->machine_authority !== $task->machine_authority
                || !app(MachineFailoverCredentials::class)->owns($policy,$task)
                || $task->installation_id !== $row->installation_id || $resource->installation_id !== $row->installation_id
                || $resource->provider !== $account->provider || $resource->account_id !== $account->id
                || !$task->provider_created_at || $resource->provider_created_at !== $task->provider_created_at
                || !$task->external_id || $resource->external_id !== $task->external_id
                || !MachineProvisionProviders::validInstanceId($account->provider,$task->external_id)) return;
            $reply = app(MachineCloudService::class)->provider($account)->instance($account,$task->external_id);
            if (($reply['status'] ?? null) !== 'offline' || ($reply['external_id'] ?? null) !== $task->external_id
                || ($reply['provider_created_at'] ?? null) !== $task->provider_created_at
                || !in_array($row->ip,$reply['public_ips'] ?? [],true)) return;
            $gap = $now - (int)($prior['at'] ?? 0);
            $count = ($prior['context'] ?? null) === $row->context_key && ($prior['count'] ?? 0) > 0
                && $gap >= $interval && $gap <= $interval*2+10 ? 2 : 1;
        } catch (CloudRequestFailure $error) {
            $backoff = (int)($error->decision['cooldown_seconds'] ?? 0);
        } catch (CloudException) {
            // A rejected, missing or ambiguous read invalidates earlier evidence; it never authorizes a write.
        } finally {
            $receipt = ['context'=>$row->context_key,'count'=>$count,'at'=>$now,'expires'=>$now+min(90,$interval+20)];
            (clone $where)->where('power_read_due_at',$due)->update(['power_read_receipt'=>json_encode($receipt, JSON_THROW_ON_ERROR),
                'power_read_due_at'=>$now+max($interval,$backoff)]);
        }
    }
}
