<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverExecution as Run;
use App\Models\MachineFailoverExecutionMember as Step;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverRuntime as Runtime;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** A planned child uses the ordinary writer slot, but never the anchor's provisioning or DNS target. */
final class MachineManualChildReplacement
{
    private const MODE = 'manual_child_v1';

    public function __construct(private MachineFailoverServiceRegistry $registry, private MachineFailoverHandover $handover) {}

    public static function is(array $pin): bool { return ($pin['operation'] ?? null) === self::MODE; }

    public function inspect(array $snapshot, int $id, int $admin): array
    {
        $service = $snapshot['service']['id'];
        $revision = $snapshot['service']['revision'];
        if (!Schema::hasColumn('v2_machine_failover_member','auto_joined_at')) throw new CloudException('member_missing');
        $child = Member::query()->useWritePdo()->where('service_id',$service)->where('enabled',true)->whereNotNull('auto_joined_at')->find($id);
        if (!$child) throw new CloudException('member_missing');
        if ($child->auto_task_id || Run::query()->where('service_id',$service)->where('status','running')->exists()) throw new CloudException('run_active');
        $p = Policy::query()->findOrFail($child->policy_id);
        $i = Instance::query()->where('active_policy_id',$p->id)->where('status','active')->first();
        $t = $i ? Task::query()->find($i->task_id) : null;
        $identity = $t?->payload['pending_source'] ?? [];
        $rebound = $i && $t && MachineFailoverSourceAdmission::rebound($child,$i,$t);
        if ($rebound) $identity = ['service'=>$service,'member'=>$id,'id'=>$t->id];
        if (!$i || !$t || $t->status !== 'accepted' || !$i->resource_id || $i->policy_id !== $p->id
            || $p->revision !== $child->policy_revision || $i->policy_revision !== $p->revision || $child->machine_id !== $p->machine_id
            || !$p->isolation_confirmed || !$p->credential_group_id || ($identity['service'] ?? null) !== $service || empty($identity['id'])
            || ($identity['member'] ?? $id) !== $id || $p->slot !== MachineFailoverPendingSource::slot($identity)
            || $i->installation_id !== $t->installation_id || (!$rebound && ($t->bootstrap_state !== 'succeeded'
            || ($t->evidence['first_resource_id'] ?? null) !== $i->resource_id
            || !MachineFailoverMemberDns::accepted($t->evidence ?? [],(int)$t->dispatched_at,(int)$t->finished_at)))
            || !MachineMemberDnsExecutionScope::allowsChild($snapshot,$child)) throw new CloudException('source_ownership_unverified');
        app(MachineNativeDnsAdmission::class)->sourcePin($p,$i);
        app(MachineInstanceOwnership::class)->assertExclusive($p);
        $context = $this->registry->fingerprint($snapshot);
        $pin = ['operation'=>self::MODE,'service'=>$service,'service_revision'=>$revision,'admin'=>$admin,
            'member'=>$id,'name'=>$child->name,'policy'=>$p->id,'revision'=>$p->revision,'joined'=>$child->auto_joined_at,
            'id'=>$identity['id'],'source'=>$i->id,'context'=>$context,'generation'=>0,
            'attempt_limit'=>min($snapshot['service']['attempt_limit'],$child->attempt_limit ?? $snapshot['service']['attempt_limit'])];
        $scope = ['planned'=>['member_id'=>$id,'policy_id'=>$p->id,'policy_revision'=>$p->revision],
            'child'=>$pin,'context'=>$context];
        if (!$snapshot['dns_sets']) {
            [$grant,$release,$expiry] = app(MachineFailoverOperator::class)->grant($service,$revision,$admin,$context);
            if (isset($grant->stop_receipt['manual_usdo1']) || isset($grant->stop_receipt['managed_record_id']))
                throw new CloudException('handover_scope_changed');
            return $scope + ['grant_id'=>$grant->id,'release_id'=>$release,'until'=>$expiry];
        }
        $managed = app(MachineFailoverManagedDns::class);
        $binding = $managed->find($service);
        $anchor = $binding?->payload['pin'] ?? [];
        if (!$binding || $anchor['member_id'] === $id || count($snapshot['dns_sets']) !== 1
            || !MachineIntentJson::same(MachineFailoverManagedDns::memberAllowance($service) ?? [], MachineFailoverMemberDns::scope($anchor)))
            throw new CloudException('managed_dns_scope_changed');
        $managed->assertCurrent($binding,$snapshot,$admin,$anchor['member_id'],initiating:true,settingsOnly:true);
        $this->checkDnsReceipts($snapshot['member_dns_scope']['saved_set'] ?? $snapshot['dns_sets'][0],$service,$id,$anchor['ttl']);
        $this->handover->assertSettledForManaged($service);
        if (MachineFailoverPool::conflicts($service, $anchor['hostname'])) throw new CloudException('handover_slot_held');
        return $scope + ['managed_record'=>$binding->id];
    }

    private function checkDnsReceipts(array $set, int $service, int $member, int $originalTtl): void
    {
        if (!Schema::hasTable(MachineFailoverMemberDns::TABLE) || !Schema::hasTable(MachineMemberIpv6Sync::SETTINGS))
            throw new CloudException('runtime_migration_required');
        MachineManagedDnsTtl::assertSettled($set['id']);
        $a = DB::table(MachineFailoverMemberDns::TABLE)->useWritePdo()->where('service_id',$service)->where('member_id',$member)->first();
        if ($a && (!$a->record_id || $a->desired_ip !== $a->published_ip || !$a->verified_at))
            throw new CloudException('member_dns_unconfirmed');
        if ($a && (int)($a->publication_ttl ?? $originalTtl) !== $set['ttl']) throw new CloudException('dns_ttl_readback_unconfirmed');
        if (!DB::table(MachineMemberIpv6Sync::SETTINGS)->useWritePdo()->where('set_id',$set['id'])->where('enabled',true)->exists()) return;
        if (!Schema::hasTable(MachineMemberIpv6Sync::RECORDS)) throw new CloudException('runtime_migration_required');
        $aaaa = DB::table(MachineMemberIpv6Sync::RECORDS)->useWritePdo()->where('set_id',$set['id'])->where('member_id',$member)->first();
        if ($aaaa && (!$aaaa->record_id || $aaaa->state !== 'verified')) throw new CloudException('ipv6_readback_unconfirmed');
        if ($aaaa && (int)($aaaa->publication_ttl ?? $set['ttl']) !== $set['ttl']) throw new CloudException('dns_ttl_readback_unconfirmed');
    }

    public function start(array $scope,int $admin,string $request,int $expiry, ?array $retry = null): array
    {
        $pin = $scope['child'];
        $key = hash('sha256',json_encode([$admin,$request],JSON_THROW_ON_ERROR));
        $managed = app(MachineFailoverManagedDns::class);
        $snapshot = $this->registry->snapshot($pin['service'],$pin['service_revision']);
        $binding = isset($scope['managed_record']) ? $managed->find($pin['service']) : null;
        $review = $binding ? $managed->reviewSettingsChange($binding,$snapshot,$admin,$binding->payload['pin']['member_id']) : null;
        $run = $this->registry->lockedStart($expiry, fn () => DB::transaction(function () use ($scope,$pin,$admin,$key,$expiry,$binding,$review,$request,$retry) {
            if ($old = Run::query()->where('service_id',$pin['service'])->where('admin_id',$admin)->where('request_key',$key)->first()) return $old;
            $snapshot = $this->registry->snapshot($pin['service'],$pin['service_revision']);
            if ($expiry <= time() || $this->inspect($snapshot,$pin['member'],$admin) !== $scope) throw new CloudException('operator_scope_changed');
            $grant = $binding ? $this->handover->openManaged($binding,$snapshot,$admin,$binding->payload['pin']['member_id'],$request,$review)
                : Grant::query()->lockForUpdate()->findOrFail($scope['grant_id']);
            $id = (string) Str::uuid();
            $pin += ['execution'=>$id,'grant'=>$grant->id];
            $episode = MachineFailoverHandoverEvidence::hash($pin);
            $grant->fill(['stop_receipt'=>array_merge($grant->stop_receipt,['manual_child_hash'=>$episode])])->save();
            $plan = Plan::query()->create(['policy_id'=>$pin['policy'],'policy_revision'=>$pin['revision'],'observation_id'=>0,
                'decision_key'=>$episode,'status'=>self::MODE,'created_at'=>time(),'blockers'=>[],'evidence'=>['mode'=>self::MODE,'pin'=>$pin]]);
            MachineFailoverOperatorRequests::register($key);
            $run = Run::query()->create(['id'=>$id,'service_id'=>$pin['service'],'service_revision'=>$pin['service_revision'],'admin_id'=>$admin,
                'request_key'=>$key,'intent_hash'=>$episode,'context_hash'=>$pin['context'],'deadline_at'=>min(time()+1200,$grant->expires_at),
                'payload'=>['launch_mode'=>MachineFailoverOperatorPermit::MODE,'workflow'=>MachineFailoverWorkflow::READINESS,
                    'snapshot'=>$snapshot,'release'=>$grant->release,'handover_grant_id'=>$grant->id,'manual_child'=>$pin]]);
            Step::query()->create(['execution_id'=>$id,'member_id'=>$pin['member'],'policy_id'=>$pin['policy'],'policy_revision'=>$pin['revision'],
                'plan_id'=>$plan->id,'episode_key'=>$episode,'payload'=>['priority'=>1,'planned'=>true,'source_instance_id'=>$pin['source']]]);
            $this->handover->bindExecution($grant->id,$id);
            if ($retry) MachinePlannedRetry::attach($id, $retry);
            Runtime::query()->firstOrCreate(['execution_id'=>$id]);
            return $run->refresh();
        }));
        app(MachineFailoverRunner::class)->enroll($run->id,true);
        return ['id'=>$run->id,'status'=>$run->status];
    }

    public function authorized(array $pin): Run
    {
        $run = Run::query()->useWritePdo()->find($pin['execution'] ?? '');
        if (!self::is($pin) || !$run || !MachineFailoverOperatorPermit::matches($run) || $run->status !== 'running'
            || !MachineIntentJson::same($run->payload['manual_child'] ?? [],$pin)
            || $run->admin_id !== $pin['admin'] || $run->service_id !== $pin['service']
            || $run->payload['handover_grant_id'] !== $pin['grant']) throw new CloudException('operator_scope_changed');
        app(MachineFailoverRunner::class)->guard($run->id,false);
        return $run;
    }

    public function bindTask(array $pin, Task $task): void
    {
        app(MachineFailoverRunner::class)->guard($pin['execution']);
        $step = Step::query()->where('execution_id',$pin['execution'])->where('member_id',$pin['member'])->lockForUpdate()->sole();
        $previous = isset($task->payload['manual_child_previous']) ? Task::query()->lockForUpdate()->findOrFail($task->payload['manual_child_previous']) : null;
        $prior = $step->attempt_id ? Attempt::query()->lockForUpdate()->findOrFail($step->attempt_id) : null;
        if ($step->policy_id !== $pin['policy'] || $prior?->task_id !== $previous?->id
            || ($previous && (!$prior || $prior->execution_member_id !== $step->id || !MachineManualCredentialRetry::proven($previous)
                || !MachineIntentJson::same($previous->payload['pending_source'] ?? [],$pin)))) throw new CloudException('task_active');
        if ($prior) { $prior->status = 'rejected'; $prior->save(); }
        $key = 'manual-child:'.$pin['execution'].($previous ? ':after:'.$previous->id : '');
        $attempt = Attempt::query()->create(['id'=>(string)Str::uuid(),'execution_member_id'=>$step->id,'ordinal'=>($prior?->ordinal ?? 0)+1,
            'request_id'=>substr(hash('sha256',$key),0,32),'account_id'=>$task->account_id,
            'account_revision'=>$task->account_revision,'task_id'=>$task->id,'reserved_cents'=>0,'status'=>'creating',
            'payload'=>$previous ? ['previous_attempt_id'=>$prior->id,'no_create'=>$previous->evidence['manual_no_create']] : []]);
        $step->fill(['attempt_id'=>$attempt->id,'phase'=>'creating'])->save();
    }

    public function retryChoice(array $pin, Task $old): array
    {
        $run = $this->authorized($pin);
        $this->handover->assertNewWork($run->id);
        [$policy,$member] = app(MachineFailoverChildReplacement::class)->scope($pin);
        $step = Step::query()->where('execution_id',$run->id)->where('member_id',$member->id)->sole();
        $prior = Attempt::query()->findOrFail($step->attempt_id);
        if ($member->auto_task_id !== $old->id || $prior->execution_member_id !== $step->id || $prior->task_id !== $old->id
            || $prior->account_id !== $old->account_id || $prior->account_revision !== $old->account_revision
            || !MachineIntentJson::same($old->payload['pending_source'] ?? [],$pin) || !MachineManualCredentialRetry::proven($old))
            throw new CloudException('original_intent_only');
        $snapshot = $run->payload['snapshot'];
        $limit = min($snapshot['service']['attempt_limit'],$member->attempt_limit ?? $snapshot['service']['attempt_limit']);
        if (($pin['attempt_limit'] ?? null) !== $limit || $prior->ordinal >= $limit)
            throw new CloudException('member_attempt_limit');
        $credentials = app(MachineFailoverCredentials::class);
        $credentials->assertPlan($old->payload['plan']);
        $tried = Attempt::query()->where('execution_member_id',$step->id)->orderBy('ordinal')->pluck('account_id')->all();
        $next = $credentials->rotationPlan($policy,$old,$old->evidence['credential_failure'],$tried,true);
        if ($next['action'] !== 'rotate') throw new CloudException('credential_group_exhausted');
        $pool = $old->payload['plan']['credential_pool']; $pool['account_revision'] = $next['next_account_revision'];
        return ['account_id'=>$next['next_account_id'],'provider'=>$policy->provider,'credential_pool'=>$pool]
            + array_intersect_key($old->payload['plan'],['create_ipv6'=>true]);
    }

    public function assertDnsWriter(Run $run, Member $member, int $set): void
    {
        $pin = $run->payload['manual_child'] ?? [];
        $this->authorized($pin);
        app(MachineFailoverRunner::class)->guard($run->id);
        if ($pin['execution'] !== $run->id || $pin['member'] !== $member->id || $pin['service'] !== $member->service_id
            || $pin['policy'] !== $member->policy_id || $pin['revision'] !== $member->policy_revision
            || ($run->payload['snapshot']['dns_sets'][0]['id'] ?? null) !== $set
            || Run::query()->where('service_id',$member->service_id)->where('id','!=',$run->id)->where('status','running')->exists()
            || !Grant::query()->whereKey($pin['grant'])->where('execution_id',$run->id)->whereNotNull('writer_slot')->exists())
            throw new CloudException('managed_dns_scope_changed');
        $active = Instance::query()->where('active_policy_id',$member->policy_id)->where('status','active')->first();
        $task = $active ? Task::query()->find($active->task_id) : null;
        if (!$task || $task->status !== 'accepted' || !MachineIntentJson::same($task->payload['pending_source'] ?? [],$pin)
            || ($task->evidence['replaced_source_id'] ?? null) !== $pin['source'])
            throw new CloudException('member_dns_acceptance_unverified');
    }

    public function advance(Run $run): void
    {
        $pin = $run->payload['manual_child'];
        $this->authorized($pin);
        app(MachineFailoverRunner::class)->guard($run->id);
        $step = Step::query()->where('execution_id',$run->id)->where('member_id',$pin['member'])->sole();
        $attempt = $step->attempt_id ? Attempt::query()->findOrFail($step->attempt_id) : null;
        $task = $attempt ? Task::query()->findOrFail($attempt->task_id) : null;
        if ($task && !MachineIntentJson::same($task->payload['pending_source'] ?? [],$pin)) throw new CloudException('ownership_mismatch');
        if (!$task || $task->status !== 'accepted') {
            MachinePlannedRetry::duringContinuation($step->payload['planned_retry'] ?? null,
                fn () => MachineFailoverOperatorPermit::pending($pin,function () use ($pin,$task,$step,$run) {
                if (!$task || MachineManualCredentialRetry::proven($task)) {
                    [$p] = app(MachineFailoverChildReplacement::class)->scope($pin);
                    $plan = ($task ? $this->retryChoice($pin,$task) : app(MachineFailoverCredentials::class)->selection($p,manualPreview:true))
                        + $p->only(['machine_id','slot','region','size','image','monthly_limit_usd'])
                        + ['panel_origin'=>app(ProvisionBootstrap::class)->configuredOrigin(),'authorized_keys'=>[]];
                    $task = Task::query()->findOrFail(app(MachineProvisionService::class)->queuePendingSource($plan,$pin,$task?->id)['id']);
                }
                if (in_array($task->status,['failed','cancelled','needs_review'],true)) throw new CloudException('candidate_not_ready');
                app(MachineFailoverPendingSource::class)->progress($task,$pin);
                if (isset($step->payload['planned_retry']) && $task->refresh()->status === 'waiting_ipv4_probe') {
                    app(MachineCandidateRetry::class)->advancePlannedChild($task, $step->fresh(), $run);
                }
            }));
            return;
        }
        $child = Member::query()->where('service_id',$run->service_id)->where('enabled',true)->findOrFail($pin['member']);
        if ($child->policy_id !== $pin['policy'] || $child->policy_revision !== $pin['revision']
            || ($task->evidence['replaced_source_id'] ?? null) !== $pin['source']
            || !Instance::query()->where('active_policy_id',$child->policy_id)->where('status','active')->where('task_id',$task->id)->exists())
            throw new CloudException('ownership_mismatch');
        if ($set = $run->payload['snapshot']['dns_sets'][0] ?? null) {
            app(MachineFailoverMemberDns::class)->sync($child,null,$run);
            app(MachineMemberIpv6Sync::class)->syncPlannedChild($set['id'],$run,$child);
        }
        DB::transaction(function () use ($run,$step,$attempt,$task) {
            app(MachineFailoverRunner::class)->guard($run->id);
            $attempt->fill(['status'=>'completed','payload'=>['verified_child_task'=>$task->id]+($attempt->payload ?? [])])->save();
            $step->fill(['phase'=>'completed','reason'=>null])->save();
            $run->fill(['status'=>'completed'])->save();
        });
    }
}
