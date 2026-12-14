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
            if ($retry && $pin['generation'] !== (int)$auto->generation) {
                // A proven refusal has no instance to resume. Never reuse old failure evidence for a new POST.
                $this->releaseUndispatched($member,$task);
                return;
            }
            if ($retry && ($sample['state'] ?? null) === 'healthy') {
                $this->closeRecoveredRefusal($pin,$task,$sample);
                return;
            }
            if (MachineManualCredentialRetry::refusedPreflight($task) && $pin['generation'] === (int)$auto->generation
                && ($sample['state'] ?? null) !== 'healthy' && Schema::hasColumn('v2_machine_failover_member','credential_wait_task_id')) {
                MachineFailoverOperatorPermit::pending($pin, fn () => $this->park($pin,$task));
                throw new CloudException('waiting_for_credential');
            }
            if (!$task->dispatched_at && ($pin['generation'] !== (int)$auto->generation || ($sample['state'] ?? null) === 'healthy'
                || (!$retry && in_array($task->status,['failed','cancelled'],true)))) {
                $this->releaseUndispatched($member,$task);
                return;
            }
            if (!$retry && in_array($task->status, ['needs_review','failed','cancelled'], true)) throw new CloudException($task->reason ?: 'candidate_not_ready');
            if ($task->dispatched_at) $pin = app(MachineFailoverPendingSource::class)->currentPin($pin,$auto);
        } else {
            if ($member->credential_wait_task_id && ($sample['state'] ?? null) === 'healthy') {
                $old = Task::query()->useWritePdo()->find($member->credential_wait_task_id) ?? throw new CloudException('original_intent_only');
                $prior = $old->payload['pending_source'] ?? [];
                if (($prior['operation'] ?? null) !== self::MODE || ($prior['member'] ?? null) !== $member->id)
                    throw new CloudException('ownership_mismatch');
                $this->closeRecoveredRefusal($prior,$old,$sample,$auto);
                return;
            }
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
            if ($member->credential_wait_task_id) $pin['credential_resume_after'] = $member->credential_wait_task_id;
        }
        MachineFailoverOperatorPermit::pending($pin, function () use ($pin, $task) {
            if (!$task || MachineManualCredentialRetry::proven($task)) {
                [$policy, $member, $source, $auto] = $this->scope($pin);
                $this->requireFailure($policy, $member, $source, $auto, $pin);
                // Older workers released the slot after a preflight refusal, leaving
                // the original idempotency key occupied. Reattach only that exact receipt.
                if (!$task && !$member->credential_wait_task_id && Schema::hasColumn('v2_machine_failover_member','credential_wait_task_id')) {
                    $key = hash('sha256', $pin['admin'].':'.MachineProvisionService::pendingRequestId($pin));
                    $old = Task::query()->useWritePdo()->where('request_key',$key)->whereNull('dispatched_at')->where('status','failed')->first();
                    if ($old && MachineManualCredentialRetry::refusedPreflight($old)) {
                        $this->park($pin,$old,released:true);
                        throw new CloudException('waiting_for_credential');
                    }
                }
                try {
                    $choice = $task ? $this->retryChoice($pin,$task) : $this->newChoice($policy,$member,$pin);
                } catch (CloudException $error) {
                    if ($task && in_array($error->getMessage(), ['credential_group_exhausted','credential_group_changed','credential_group_empty','credentials_required'], true)
                        && $this->mayPark($task) && Schema::hasColumn('v2_machine_failover_member','credential_wait_task_id')) {
                        $this->park($pin,$task);
                        throw new CloudException('waiting_for_credential');
                    }
                    throw $error;
                }
                $plan = $choice
                    + $policy->only(['machine_id','slot','region','size','image','monthly_limit_usd'])
                    + ['panel_origin' => app(ProvisionBootstrap::class)->configuredOrigin(), 'authorized_keys' => []];
                $id = app(MachineProvisionService::class)->queuePendingSource($plan, $pin, $task?->id)['id'];
                $task = Task::query()->findOrFail($id);
            }
            app(MachineFailoverPendingSource::class)->progress($task, $pin);
        });
    }

    private function mayPark(Task $task): bool
    {
        return MachineManualCredentialRetry::refusedPreflight($task) || (MachineManualCredentialRetry::proven($task)
            && in_array($task->evidence['credential_failure']['kind'], ['auth_invalid','permission_denied'], true));
    }

    public function endWait(Member $member, Policy $policy, Instance $source, string $expected, int $admin): void
    {
        if (DB::transactionLevel() < 1 || !$expected || $member->credential_wait_task_id !== $expected || $member->auto_task_id)
            throw new CloudException('config_changed');
        $task = Task::query()->lockForUpdate()->find($expected);
        $pin = $task?->payload['pending_source'] ?? [];
        if (!$task || !$this->mayPark($task) || $task->machine_id !== $member->machine_id || $task->slot !== $policy->slot
            || ($pin['operation'] ?? null) !== self::MODE || ($pin['service'] ?? null) !== $member->service_id
            || ($pin['member'] ?? null) !== $member->id || ($pin['policy'] ?? null) !== $policy->id
            || ($pin['source'] ?? null) !== $source->id || $source->active_policy_id !== $policy->id
            || $source->status !== 'active' || isset($task->evidence['wait_ended']))
            throw new CloudException('original_intent_only');
        $task->fill(['evidence' => $task->evidence + ['wait_ended' => ['admin_id' => $admin, 'at' => time()]]])->save();
        $member->credential_wait_task_id = null;
        $member->save();
    }

    private function rejectedKey(Task $task): string
    {
        $key = $task->payload['credential_fingerprint'] ?? '';
        if (is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key)) return $key;
        // Older receipts did not fingerprint the token: only read it from the exact original revision.
        $account = \App\Models\MachineCloudAccount::query()->find($task->account_id);
        if (!$account || $account->revision !== $task->account_revision) throw new CloudException('original_intent_only');
        return app(MachineCloudCredentialHealth::class)->credentialKey($account);
    }

    private function park(array $pin, Task $task, bool $released = false): void
    {
        DB::transaction(function () use ($pin,$task,$released) {
            [$policy,$member] = $this->scope($pin,true);
            $old = Task::query()->lockForUpdate()->findOrFail($task->id);
            if ($member->auto_task_id !== ($released ? null : $old->id) || $member->credential_wait_task_id || !$this->mayPark($old)
                || ($released && !MachineManualCredentialRetry::refusedPreflight($old))
                || $old->machine_id !== $policy->machine_id || $old->slot !== $policy->slot || $old->admin_id !== $pin['admin']
                || !MachineIntentJson::same($pin,$old->payload['pending_source'] ?? [])
                || !app(MachineFailoverCredentials::class)->owns($policy,$old)) throw new CloudException('original_intent_only');
            if (!isset($old->payload['credential_fingerprint'])) {
                $old->payload = $old->payload + ['credential_fingerprint'=>$this->rejectedKey($old)];
                $old->save();
            }
            $member->auto_task_id = null;
            $member->credential_wait_task_id = $old->id;
            $member->save();
        });
    }

    private function newChoice(Policy $policy, Member $member, array $pin): array
    {
        $credentials = app(MachineFailoverCredentials::class);
        $key = $this->resumeKey($policy,$member,$pin);
        try {
            return $credentials->selection($policy, excludeCredential: $key, describeCredentialWait: true);
        } catch (CloudException $error) {
            if ($error->getMessage() === 'credential_group_empty')
                throw new CloudException('waiting_for_credential');
            throw $error;
        }
    }

    private function resumeKey(Policy $policy, Member $member, array $pin): ?string
    {
        $parent = $pin['credential_resume_after'] ?? null;
        if ($parent !== $member->credential_wait_task_id) throw new CloudException('original_intent_only');
        if (!$parent) return null;
        $old = Task::query()->useWritePdo()->find($parent) ?? throw new CloudException('original_intent_only');
        $prior = $old->payload['pending_source'] ?? [];
        if (!$this->mayPark($old) || !app(MachineFailoverCredentials::class)->owns($policy,$old)
            || ($prior['operation'] ?? null) !== self::MODE || ($prior['member'] ?? null) !== $member->id
            || ($prior['source'] ?? null) !== $pin['source'] || ($prior['policy'] ?? null) !== $policy->id
            || ($prior['service'] ?? null) !== $member->service_id) throw new CloudException('original_intent_only');
        return $this->rejectedKey($old);
    }

    private function closeRecoveredRefusal(array $pin, Task $task, array $sample, ?object $parkedAuto = null): void
    {
        DB::transaction(function () use ($pin,$task,$sample,$parkedAuto) {
            $current = $parkedAuto ? array_replace($pin, ['admin'=>(int)$parkedAuto->admin_id,'generation'=>(int)$parkedAuto->generation,
                'service_revision'=>(int)$parkedAuto->service_revision]) : $pin;
            [$policy,$member,$source] = $this->scope($current,true);
            $old = Task::query()->lockForUpdate()->findOrFail($task->id);
            $obs = Observation::query()->where('policy_id',$policy->id)->where('policy_revision',$policy->revision)->latest('id')->first();
            if (($parkedAuto ? ($member->auto_task_id !== null || $member->credential_wait_task_id !== $old->id) : $member->auto_task_id !== $old->id)
                || !MachineIntentJson::same($old->payload['pending_source'] ?? [],$pin)
                || !($parkedAuto ? $this->mayPark($old) : MachineManualCredentialRetry::proven($old))
                || !$obs || $obs->id !== ($sample['id'] ?? null)
                || $obs->state !== 'healthy' || $obs->valid_until < now()->timestamp || $obs->context_key !== $pin['context']
                || $obs->installation_id !== $source->installation_id || $obs->checked_at <= $pin['first_failure']) return;
            if ($parkedAuto) $member->credential_wait_task_id = null;
            else $member->auto_task_id = null;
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
                || $current->auto_task_id !== $row->id || ($row->dispatched_at && ($stoppedPin !== null || !MachineManualCredentialRetry::proven($row))) || $row->external_id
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
        $stored = $task->payload['pending_source'] ?? [];
        $originalAdmin = $stored['admin'] ?? null;
        // Only a task already sent to the provider can continue under a fresh switch
        // generation. Keep the original encrypted intent, source, service revision and audit actor.
        if (!$bind && $task->dispatched_at && ($stored['operation'] ?? null) === self::MODE
            && $stored['generation'] < $pin['generation']) {
            $stored = array_replace($stored, ['generation'=>$pin['generation'], 'admin'=>$pin['admin']]);
        }
        if (!MachineIntentJson::same($stored, $pin) || $task->slot !== $policy->slot
            || $task->machine_id !== $policy->machine_id || $task->admin_id !== $originalAdmin || !$task->installation_id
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
            if ($bind && !$manual && !isset($task->payload['auto_child_previous'])
                && ($member->credential_wait_task_id || isset($pin['credential_resume_after']))) {
                $key = $this->resumeKey($policy,$member,$pin);
                $account = app(MachineFailoverCredentials::class)->assertPlan($plan);
                if ($key === null || hash_equals($key,app(MachineCloudCredentialHealth::class)->credentialKey($account)))
                    throw new CloudException('credential_group_changed');
            }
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
            $pending = MachineFailoverPendingSource::occupied($svc);
            if ($others + $pending >= $svc->max_parallel || (Schema::hasTable('v2_machine_failover_execution')
                && MachineFailoverExecution::query()->where('service_id',$svc->id)->where('status','running')
                    ->when($manual, fn ($q) => $q->where('id','!=',$pin['execution']))->lockForUpdate()->first(['id']))) throw new CloudException('task_active');
        }
        if ($bind) {
            if (MachineManualChildReplacement::is($pin)) app(MachineManualChildReplacement::class)->bindTask($pin,$task);
            if ($member->credential_wait_task_id) $member->credential_wait_task_id = null;
            $member->auto_task_id = $task->id; $member->save();
        }
    }
}
