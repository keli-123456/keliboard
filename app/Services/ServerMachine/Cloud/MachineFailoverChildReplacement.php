<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverObservation as Observation;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Machine-only rotation. Never opens a DNS grant or invokes a DNS provider. */
final class MachineFailoverChildReplacement
{
    public const MODE = 'inherited_no_dns_v1';

    public static function is(array $pin): bool { return ($pin['operation'] ?? null) === self::MODE || MachineManualChildReplacement::is($pin); }

    public function advance(Member $member, object $auto, array $sample): void
    {
        $task = null;
        if ($member->auto_task_id) {
            $task = Task::query()->useWritePdo()->findOrFail($member->auto_task_id);
            $pin = $task->payload['pending_source'] ?? [];
            if (MachineManualChildReplacement::is($pin)) return; // Only the confirmed manual run may advance this task.
            if (!self::is($pin) || ($pin['member'] ?? null) !== $member->id) throw new CloudException('ownership_mismatch');
            $retry = MachineManualCredentialRetry::proven($task);
            if ($retry && ($sample['state'] ?? null) === 'healthy') {
                $this->closeRecoveredRefusal($pin,$task,$sample);
                return;
            }
            if (!$task->dispatched_at && ($pin['generation'] !== (int)$auto->generation || ($sample['state'] ?? null) === 'healthy'
                || (!$retry && in_array($task->status,['failed','cancelled'],true)))) {
                $this->releaseUndispatched($member,$task);
                return;
            }
            if (!$retry && in_array($task->status, ['needs_review','failed','cancelled'], true)) throw new CloudException($task->reason ?: 'candidate_not_ready');
        } else {
            if (($sample['state'] ?? null) !== 'failed' || empty($sample['threshold_reached'])) return;
            $policy = Policy::query()->findOrFail($member->policy_id);
            $source = Instance::query()->where('active_policy_id', $policy->id)->firstOrFail();
            $observation = Observation::query()->where('policy_id', $policy->id)->latest('id')->first();
            if (!$observation || $observation->id !== ($sample['id'] ?? null)) throw new CloudException('replacement_evidence_changed');
            $pin = ['operation' => self::MODE, 'service' => $member->service_id, 'service_revision' => (int) $auto->service_revision,
                'generation' => (int) $auto->generation, 'admin' => (int) $auto->admin_id, 'member' => $member->id,
                'policy' => $policy->id, 'revision' => $policy->revision, 'source' => $source->id,
                'id' => substr($policy->slot, strlen(MachineFailoverPendingSource::SLOT_PREFIX)), 'context' => $observation->context_key,
                'first_failure' => $observation->first_failure_at, 'joined' => $member->auto_joined_at];
        }
        MachineFailoverOperatorPermit::pending($pin, function () use ($pin, $task) {
            if (!$task || MachineManualCredentialRetry::proven($task)) {
                [$policy, $member, $source, $auto] = $this->scope($pin);
                $this->requireFailure($policy, $member, $source, $auto, $pin);
                $plan = ($task ? $this->retryChoice($pin,$task) : app(MachineFailoverCredentials::class)->selection($policy))
                    + $policy->only(['machine_id','slot','region','size','image','monthly_limit_usd'])
                    + ['panel_origin' => app(ProvisionBootstrap::class)->configuredOrigin(), 'authorized_keys' => []];
                $id = app(MachineProvisionService::class)->queuePendingSource($plan, $pin, $task?->id)['id'];
                $task = Task::query()->findOrFail($id);
            }
            app(MachineFailoverPendingSource::class)->progress($task, $pin);
        });
    }

    private function closeRecoveredRefusal(array $pin, Task $task, array $sample): void
    {
        DB::transaction(function () use ($pin,$task,$sample) {
            [$policy,$member,$source] = $this->scope($pin,true);
            $old = Task::query()->lockForUpdate()->findOrFail($task->id);
            $obs = Observation::query()->where('policy_id',$policy->id)->where('policy_revision',$policy->revision)->latest('id')->first();
            if ($member->auto_task_id !== $old->id || !MachineIntentJson::same($old->payload['pending_source'] ?? [],$pin)
                || !MachineManualCredentialRetry::proven($old) || !$obs || $obs->id !== ($sample['id'] ?? null)
                || $obs->state !== 'healthy' || $obs->valid_until < now()->timestamp || $obs->context_key !== $pin['context']
                || $obs->installation_id !== $source->installation_id || $obs->checked_at <= $pin['first_failure']) return;
            $member->auto_task_id = null;
            $member->save();
        });
    }

    public function retryChoice(array $pin, Task $old): array
    {
        [$policy,$member] = $this->scope($pin);
        $credentials = app(MachineFailoverCredentials::class);
        if ($member->auto_task_id !== $old->id || MachineManualChildReplacement::is($pin)
            || MachineFailoverOperatorPermit::current()?->allowsPending($pin) !== true) throw new CloudException('original_intent_only');
        $tried = $this->rejectedChain($policy,$pin,$old);
        $choice=$credentials->rotationPlan($policy,$old,$old->evidence['credential_failure'],$tried);
        if ($choice['action'] !== 'rotate') throw new CloudException('credential_group_exhausted');
        $plan=$credentials->context($policy,$old);
        $plan['account_id']=$choice['next_account_id'];
        $plan['credential_pool']['account_revision']=$choice['next_account_revision'];
        return $plan;
    }

    private function rejectedChain(Policy $policy, array $pin, Task $old): array
    {
        $credentials = app(MachineFailoverCredentials::class);
        $tried = [];
        for ($row=$old; ; $row=Task::query()->findOrFail($parent)) {
            if (count($tried)>=20 || in_array($row->account_id,$tried,true) || !MachineManualCredentialRetry::proven($row)
                || !MachineIntentJson::same($row->payload['pending_source'] ?? [],$pin) || !$credentials->owns($policy,$row))
                throw new CloudException('original_intent_only');
            $credentials->assertPlan($row->payload['plan']);
            $tried[]=$row->account_id;
            if (!($parent=$row->payload['auto_child_previous'] ?? null)) break;
        }
        return $tried;
    }

    public function releaseStoppedManual(array $pin, Task $task): void
    {
        if (!MachineManualChildReplacement::is($pin) || !MachineIntentJson::same($task->payload['pending_source'] ?? [],$pin)
            || !\App\Models\MachineFailoverRuntime::query()->whereKey($pin['execution'])->whereNotNull('stop_requested_at')->exists())
            throw new CloudException('ownership_mismatch');
        $member = Member::query()->where('service_id',$pin['service'])->where('policy_id',$pin['policy'])->find($pin['member']);
        if (!$member) throw new CloudException('ownership_mismatch');
        $this->releaseUndispatched($member,$task,$pin);
    }

    private function releaseUndispatched(Member $member, Task $task, ?array $stoppedPin = null): void
    {
        DB::transaction(function () use ($member,$task,$stoppedPin) {
            Service::query()->whereKey($member->service_id)->lockForUpdate()->firstOrFail();
            $current = Member::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
            $row = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (($stoppedPin !== null && !MachineIntentJson::same($row->payload['pending_source'] ?? [],$stoppedPin))
                || $current->auto_task_id !== $row->id || $row->dispatched_at || $row->external_id
                || !in_array($row->status,['queued','failed','cancelled'],true)) throw new CloudException('task_active');
            if ($row->status === 'queued') {
                $reason = $stoppedPin === null ? 'source_changed' : 'native_stop_requested';
                $row->fill(['status'=>'cancelled','reason'=>$reason,'finished_at'=>time()])->save();
                DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id'=>$row->id,'state'=>'cancelled','reason'=>$reason,'created_at'=>time()]);
            }
            $current->auto_task_id = null; $current->save();
        });
    }

    /** All writes lock service -> switch -> member; no credential/template from another member. */
    public function scope(array $pin, bool $lock = false): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $svc = Service::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($pin['service']);
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $svc->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $member = Member::query()->where('service_id', $svc->id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($pin['member']);
        $policy = Policy::query()->findOrFail($member->policy_id);
        $source = Instance::query()->where('active_policy_id', $policy->id)->first();
        $manual = MachineManualChildReplacement::is($pin);
        if ($manual) {
            app(MachineManualChildReplacement::class)->authorized($pin);
            if ($lock) app(MachineFailoverRunner::class)->guard($pin['execution']);
        }
        if (!self::is($pin) || (!$manual && (!$auto || !$auto->enabled || (int) $auto->generation !== $pin['generation']
            || (int) $auto->admin_id !== $pin['admin'] || (int) $auto->service_revision !== $pin['service_revision']))
            || $svc->revision !== $pin['service_revision'] || !$member->enabled || !$member->auto_joined_at || $member->auto_joined_at !== $pin['joined']
            || $member->machine_id !== $policy->machine_id || $policy->id !== $pin['policy'] || $member->policy_revision !== $policy->revision
            || $policy->revision !== $pin['revision'] || $policy->slot !== MachineFailoverPendingSource::slot($pin)
            || !$policy->isolation_confirmed || !$policy->credential_group_id || !$source || $source->id !== $pin['source']
            || !$source->resource_id || $source->status !== 'active' || $source->policy_id !== $policy->id || $source->policy_revision !== $policy->revision
            || $policy->dns_credential_id || $policy->dns_credential_revision || $policy->dns_hostname || $policy->dns_scope || !$policy->failure_threshold
            || !MachineProvisionProviders::validTemplateIds($policy->provider, $policy->region, $policy->size, $policy->image)
            || (Schema::hasTable('v2_machine_owned_dns') && DB::table('v2_machine_owned_dns')->where('policy_id',$policy->id)->exists()))
            throw new CloudException('initial_source_scope_changed');
        $registry = app(MachineFailoverServiceRegistry::class);
        $registry->actor($pin['admin']);
        $snapshot = $registry->snapshot($svc->id, $svc->revision);
        if (!MachineMemberDnsExecutionScope::allowsChild($snapshot,$member)) throw new CloudException('initial_source_scope_changed');
        if (!hash_equals($manual ? $pin['context'] : (string) $auto->context_hash, $registry->fingerprint($snapshot)))
            throw new CloudException('config_changed');
        return [$policy, $member, $source, $auto, $svc];
    }

    private function requireFailure(Policy $policy, Member $member, Instance $source, object $auto, array $pin): void
    {
        $now = now()->timestamp;
        $prior = app(MachineCandidateRetry::class)->lastAutomatic($policy);
        if ($prior && (app(MachineCandidateRetry::class)->cooling($prior) || $pin['first_failure'] <= $prior['confirmed_at']))
            throw new CloudException('replacement_cooldown');
        $current = MachineFailoverAcceptedReports::forObservation($policy->id,
            fn () => app(MachineFailoverObserver::class)->summary($policy, $now));
        $obs = Observation::query()->where('policy_id', $policy->id)->where('policy_revision', $policy->revision)->latest('id')->first();
        if (!$obs || empty($current['evidence_current']) || empty($current['threshold_reached'])
            || ($current['probe']['context_key'] ?? null) !== $pin['context'] || ($current['probe']['checked_at'] ?? null) !== $obs->checked_at
            || $obs->state !== 'failed' || $obs->context_key !== $pin['context'] || $obs->installation_id !== $source->installation_id
            || $obs->valid_until < $now || $obs->first_failure_at !== $pin['first_failure'] || !$obs->threshold_reached
            || !$obs->first_failure_at || $obs->first_failure_at <= $member->auto_joined_at
            || $obs->consecutive_failures < $policy->failure_threshold
            || Observation::query()->where('policy_id',$policy->id)->where('policy_revision',$policy->revision)
                ->where('context_key',$obs->context_key)->where('installation_id',$source->installation_id)->where('state','failed')
                ->where('first_failure_at',$obs->first_failure_at)->whereBetween('checked_at',[$obs->first_failure_at,$obs->checked_at])
                ->where('checked_at','>',(int)$auto->changed_at)
                ->distinct()->count('checked_at') < $policy->failure_threshold) throw new CloudException('replacement_evidence_changed');
    }

    public function assertTask(Task $task, array $pin, bool $bind, bool $lock): void
    {
        [$policy, $member, $source, $auto, $svc] = $this->scope($pin, $bind || $lock);
        $plan = $task->payload['plan'];
        if (!MachineIntentJson::same($task->payload['pending_source'] ?? [], $pin) || $task->slot !== $policy->slot
            || $task->machine_id !== $policy->machine_id || $task->admin_id !== $pin['admin'] || !$task->installation_id
            || $task->installation_id === $source->installation_id || ($bind ? $member->auto_task_id !== ($task->payload['manual_child_previous'] ?? $task->payload['auto_child_previous'] ?? null) : $member->auto_task_id !== $task->id)
            || (isset($task->payload['manual_child_previous']) && !MachineManualChildReplacement::is($pin))
            || (isset($task->payload['auto_child_previous']) && MachineManualChildReplacement::is($pin))
            || !app(MachineFailoverCredentials::class)->owns($policy,$task) || $plan['authorized_keys'] !== [] || $plan['source_ref'] !== []
            || ($plan['create_ipv6'] ?? true) !== ($policy->create_ipv6 ?? true)
            || $plan['machine_id'] !== $policy->machine_id || $plan['slot'] !== $policy->slot
            || !MachineIntentJson::same(array_intersect_key($plan, $policy->only(['provider','region','size','image'])), $policy->only(['provider','region','size','image'])))
            throw new CloudException('initial_source_scope_changed');
        if ($bind || ($lock && !$task->dispatched_at)) {
            app(MachineCandidateRetry::class)->assertCleanupClear($svc->id);
            $manual = MachineManualChildReplacement::is($pin);
            if ($parent = $task->payload['auto_child_previous'] ?? null) {
                $tried=$this->rejectedChain($policy,$pin,Task::query()->lockForUpdate()->findOrFail($parent));
                if (in_array($task->account_id,$tried,true)) throw new CloudException('original_intent_only');
            }
            if (!$manual) $this->requireFailure($policy,$member,$source,$auto,$pin);
            $ownership = app(MachineInstanceOwnership::class);
            $ownership->assertExclusive($policy);
            if (!$manual && app(MachineProvisionLimits::class)->memberDailyLimitBlocksReplacement($policy,$task->id)) throw new CloudException('daily_budget_reached');
            $accounts = app(MachineCloudCredentialHealth::class)->sameAccountIds(\App\Models\MachineCloudAccount::query()->findOrFail($task->account_id));
            $last = Task::query()->whereIn('account_id',$accounts)->where('id','!=',$task->id)
                ->whereNotIn('id',array_keys(MachinePlannedRetry::cooled($policy, $manual)))
                ->whereNotIn('id',app(MachineProvisionLimits::class)->absentInEpisode($policy))->max('dispatched_at');
            if ($last && $last + $policy->cooldown_seconds > time()) throw new CloudException('cooldown_active');
            // Current reads after taking the service lock, even under MySQL REPEATABLE READ.
            $others = Member::query()->where('service_id',$svc->id)->where('id','!=',$member->id)
                ->whereNotNull('auto_task_id')->lockForUpdate()->get(['id'])->count();
            $pending = array_column($svc->pending_members ?? [], 'first_task_id');
            if ($others + count($pending) >= $svc->max_parallel || (Schema::hasTable('v2_machine_failover_execution')
                && MachineFailoverExecution::query()->where('service_id',$svc->id)->where('status','running')
                    ->when($manual, fn ($q) => $q->where('id','!=',$pin['execution']))->lockForUpdate()->first(['id']))) throw new CloudException('task_active');
        }
        if ($bind) {
            if (MachineManualChildReplacement::is($pin)) app(MachineManualChildReplacement::class)->bindTask($pin,$task);
            $member->auto_task_id = $task->id; $member->save();
        }
    }
}
