<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** First instance for a saved child. This scope cannot replace a sibling or write DNS. */
final class MachineFailoverPendingSource
{
    public const STEP = 'pending_member_first_instance';
    public const SLOT_PREFIX = 'adopted-operator:first:';

    public function advance(object $auto): ?string
    {
        $service = Service::query()->useWritePdo()->findOrFail($auto->service_id);
        $reason = null;
        $first = MachineTemplateRebind::entry($service);
        // The signed anchor owns the shared DNS transition. Ordinary templates,
        // however, should never queue ahead of a readback or starve an untried peer.
        $rows = $first ? [$first] : ($service->pending_members ?? []);
        $rank = static fn ($row) => isset($row['first_task_id']) ? 0 : (isset($row['retry_after_task']) ? 2 : 1);
        usort($rows, static fn ($a,$b) => $rank($a) <=> $rank($b));
        foreach ($rows as $row) {
            if ($reason === 'candidate_cleanup_unconfirmed' && !isset($row['first_task_id'])) break;
            $pin = ['service' => $service->id, 'service_revision' => $service->revision, 'generation' => (int) $auto->generation,
                'admin' => (int) $auto->admin_id, 'id' => $row['id'], 'revision' => $row['revision'],
                'template' => hash('sha256', MachineIntentJson::encode($row['policy']))];
            if (isset($row['retry_after_task'])) $pin['retry_after_task'] = $row['retry_after_task'];
            try {
                MachineFailoverOperatorPermit::pending($pin, function () use ($row, $pin) {
                    $task = isset($row['first_task_id']) ? Task::query()->useWritePdo()->findOrFail($row['first_task_id']) : null;
                    if ($task && self::reviewActive($task, $pin)) {
                        $this->assertTask($task, $pin);
                        $this->ready($task, $pin, true);
                        return;
                    }
                    if ($task && in_array($task->status, ['failed','cancelled'], true) &&
                        ((!$task->dispatched_at && MachineManualCredentialRetry::emptyIdentity($task)) || MachineManualCredentialRetry::proven($task))) {
                        DB::transaction(function () use ($task, $pin) {
                            $this->assertTask($task,$pin,lock:true);
                            $this->releaseFirst($task->fresh());
                        });
                        return;
                    }
                    if ($task && in_array($task->status, Task::TERMINAL, true) && $task->status !== 'awaiting_acceptance')
                        throw new CloudException($task->reason ?: 'candidate_not_ready');
                    if (!$task) {
                        $this->entry($pin);
                        $this->assertRetry($pin, $row);
                        if (!Schema::hasTable('v2_machine_owned_instance') || !Schema::hasColumn('v2_server_machine_release', 'binary_sha256'))
                            throw new CloudException('release_unavailable');
                        MachineFailoverAgentRelease::current();
                        $policy = new Policy($row['policy'] + ['slot' => self::slot($pin)]);
                        $choice = app(MachineFailoverCredentials::class)->selection($policy, describeCredentialWait:true);
                        $catalog = app(MachineCloudCatalog::class);
                        $fresh = $catalog->read($policy->credential_group_id, $policy->provider);
                        $catalog->validate($row['policy'] + ['catalog_fingerprint' => $fresh['fingerprint']]);
                        $task = $this->reserveCandidate($policy, $pin, $choice);
                    }
                    $this->progress($task, $pin);
                });
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                $reason ??= 'task_active';
            } catch (CloudException $error) {
                $reason ??= preg_match('/^[a-z0-9_]{1,64}$/D', $error->getMessage()) ? $error->getMessage() : 'automatic_check_failed';
                if ($error->getMessage() === 'candidate_cleanup_unconfirmed') $reason = 'candidate_cleanup_unconfirmed';
            }
        }
        return $reason;
    }

    // The pending slot has no policy ID yet. Retain the previous task ID for both
    // the cooldown proof and the next deterministic request key.
    public function releaseFirst(Task $task): void
    {
        $pin = $task->payload['pending_source'];
        $svc = Service::query()->lockForUpdate()->findOrFail($pin['service']);
        $rows = $svc->pending_members;
        foreach ($rows as $i => $row) {
            if ($row['id'] !== $pin['id'] || ($row['first_task_id'] ?? null) !== $task->id) continue;
            $this->retryAt($task,$row,$svc->id);
            unset($rows[$i]['first_task_id']);
            $rows[$i]['retry_after_task'] = $task->id;
            $svc->pending_members = $rows;
            $svc->saveOrFail();
            return;
        }
        throw new CloudException('candidate_cleanup_scope_changed');
    }

    private function retryAt(Task $task, array $row, int $service): int
    {
        $pin = $task->payload['pending_source'] ?? [];
        if (isset($pin['operation']) || ($pin['service'] ?? null) !== $service || $pin['id'] !== $row['id']
            || $pin['revision'] !== $row['revision'] || $task->slot !== self::slot($pin)
            || $pin['template'] !== hash('sha256', MachineIntentJson::encode($row['policy'])))
            throw new CloudException('initial_source_scope_changed');
        if (isset($task->payload['auto_candidate_cleanup']['delete_dispatched_at']))
            return app(MachineCandidateRetry::class)->confirmedChild($task)['retry_at'];
        if (MachineManualCredentialRetry::proven($task) || MachineManualCredentialRetry::refusedPreflight($task)) return 0;
        if (!$task->dispatched_at && MachineManualCredentialRetry::emptyIdentity($task) && $task->finished_at
            && in_array($task->status,['failed','cancelled'],true))
            return $task->finished_at + max(5, (int)$row['policy']['cooldown_seconds']);
        throw new CloudException('candidate_cleanup_unconfirmed');
    }

    private function assertRetry(array $pin, array $row): void
    {
        if (($pin['retry_after_task'] ?? null) !== ($row['retry_after_task'] ?? null))
            throw new CloudException('initial_source_scope_changed');
        if (isset($pin['retry_after_task'])) {
            $at = $this->retryAt(Task::query()->useWritePdo()->findOrFail($pin['retry_after_task']), $row,$pin['service']);
            if (app(MachineCandidateRetry::class)->cooling(['retry_at'=>$at])) throw new CloudException('replacement_cooldown');
        }
    }

    public function firstPolicy(Task $task, array $pin): Policy
    {
        $this->assertTask($task,$pin);
        [, $row] = $this->entry($pin);
        return new Policy($row['policy'] + ['slot'=>$task->slot, 'revision'=>$pin['revision']]);
    }

    public function resume(string $id, bool $confirmationOnly = false): void
    {
        $task = Task::query()->useWritePdo()->find($id);
        $pin = $task?->payload['pending_source'] ?? null;
        if (MachineManualChildReplacement::is($pin ?? [])) return; // Dedicated operator ticket owns the lease.
        if (!$pin || !$task->dispatched_at || (in_array($task->status, Task::TERMINAL, true) && $task->status !== 'awaiting_acceptance')) return;
        if (app(MachineCandidateRetry::class)->pendingChild($task)) {
            app(MachineCandidateRetry::class)->confirmAutomatic($task);
            return;
        }
        if ($confirmationOnly) return;
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $pin['service'])->first();
        if (!$auto || !$auto->enabled) return;
        // A stale queue ticket may finish an existing DELETE, but only a fresh
        // service scan can advance a replacement after a change of authorization.
        if (MachineFailoverChildReplacement::is($pin) && $pin['generation'] !== (int)$auto->generation) return;
        $pin = $this->currentPin($pin, $auto);
        MachineFailoverOperatorPermit::pending($pin, fn () => $this->progress($task, $pin));
    }

    // Authorization, failure evidence and credential selection belong to the caller.
    // Never mint a fresh request key for an ambiguous provider response.
    public function reserveCandidate(Policy $policy, array $pin, array $choice, ?Task $prior = null): Task
    {
        if (MachineFailoverOperatorPermit::current()?->allowsPending($pin) !== true)
            throw new CloudException('initial_source_not_authorized');
        if ($prior && (!MachineFailoverChildReplacement::is($pin) || !MachineManualCredentialRetry::proven($prior)
            || !MachineIntentJson::same($prior->payload['pending_source'] ?? [], $pin)))
            throw new CloudException('original_intent_only');
        $plan = $choice + $policy->only(['machine_id','slot','region','size','image','monthly_limit_usd'])
            + ['panel_origin'=>app(ProvisionBootstrap::class)->configuredOrigin(),'authorized_keys'=>[]];
        $id = app(MachineProvisionService::class)->queuePendingSource($plan,$pin,$prior?->id)['id'];
        return Task::query()->useWritePdo()->findOrFail($id);
    }

    public function progress(Task $task, array $pin): void
    {
        if (MachineFailoverOperatorPermit::current()?->allowsPending($pin) !== true) throw new CloudException('initial_source_not_authorized');
        $retry = app(MachineCandidateRetry::class);
        if ($retry->pendingChild($task) && !MachineManualChildReplacement::is($pin)) {
            $retry->confirmAutomatic($task);
            return;
        }
        $this->assertTask($task, $pin);
        app(MachineProvisionService::class)->process($task->id);
        $task->refresh();
        if ($task->status === 'awaiting_acceptance') $this->ready($task, $pin);
        elseif ($task->status === 'waiting_ipv4_probe' && !MachineManualChildReplacement::is($pin)) {
            $retry->advanceChild($task, $pin);
        }
    }

    public static function slot(array $pin): string { return self::SLOT_PREFIX . $pin['id']; }

    /** Enroll one already accepted first instance. No scan, cloud, queue or DNS side effects. */
    public function enrollUntouched(object $auto): void
    {
        $incomplete = false;
        $rows = MachineFailoverMember::query()->where('service_id',$auto->service_id)->where('enabled',false)
            ->whereNull('auto_joined_at')->whereColumn('updated_at','created_at')->where('policy_revision',1)
            ->whereIn('policy_id',Policy::query()->select('id')->where('slot','like',self::SLOT_PREFIX.'%'))->get();
        foreach ($rows as $member) {
            $instance = MachineOwnedInstance::query()->where('active_policy_id',$member->policy_id)->where('status','active')->first();
            $task = $instance ? Task::query()->find($instance->task_id) : null;
            if (!$task || !$task->external_id || ($task->payload['pending_source']['service_revision'] ?? null) !== (int)$auto->service_revision) continue;
            try {
                $this->joinAccepted($member->service_id,$member->id,$task->id,$task->external_id,(int)$auto->generation,true);
            } catch (CloudException|\Illuminate\Contracts\Cache\LockTimeoutException) {
                $incomplete = true;
            }
        }
        if ($incomplete) throw new CloudException('member_enrollment_unverified');
    }

    public function joinAccepted(int $service, int $memberId, string $taskId, string $external, int $generation, bool $naturalScan = false): void
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $registry = app(MachineFailoverServiceRegistry::class);
        $registry->locked(fn () => DB::transaction(function () use ($service, $memberId, $taskId, $external, $generation, $registry, $naturalScan) {
            $svc = Service::query()->lockForUpdate()->findOrFail($service);
            $auto = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $service)->lockForUpdate()->first();
            if (!$auto || !$auto->enabled || (int) $auto->generation !== $generation || (int) $auto->service_revision !== $svc->revision
                || !hash_equals((string) $auto->context_hash, $registry->fingerprint($registry->snapshot($service, $svc->revision))))
                throw new CloudException('config_changed');
            $registry->actor((int) $auto->admin_id);
            $member = MachineFailoverMember::query()->where('service_id', $service)->lockForUpdate()->findOrFail($memberId);
            $policy = Policy::query()->lockForUpdate()->findOrFail($member->policy_id);
            $task = Task::query()->lockForUpdate()->findOrFail($taskId);
            $pin = $task->payload['pending_source'] ?? [];
            $machine = ServerMachine::query()->findOrFail($member->machine_id);
            if (!$machine->is_active || $task->status !== 'accepted' || $task->external_id !== $external
                || !$external || ($pin['service'] ?? null) !== $service || !is_string($pin['id'] ?? null)
                || $task->machine_id !== $member->machine_id || $policy->machine_id !== $member->machine_id
                || $policy->slot !== self::slot($pin) || $task->slot !== $policy->slot || $member->policy_revision !== $policy->revision
                || $policy->revision !== 1 || $policy->dns_credential_id || $policy->dns_hostname
                || $task->bootstrap_state !== 'succeeded' || ($task->evidence['ipv4_probe'] ?? null) !== 'reachable'
                || count(array_unique($task->evidence['first_report_times'] ?? [])) < 3)
                throw new CloudException('initial_source_scope_changed');
            $active = app(MachineInstanceOwnership::class)->siblings($machine, null, $service)
                ->first(fn ($i) => $i->active_policy_id === $policy->id && $i->status === 'active' && $i->task_id === $taskId);
            if (!$active || $active->policy_revision !== $policy->revision || !$active->resource_id
                || ($task->evidence['first_resource_id'] ?? null) !== $active->resource_id) throw new CloudException('ownership_mismatch');
            if ($member->auto_joined_at !== null && $member->enabled) return;
            if ($member->auto_joined_at !== null || $member->enabled || $member->getRawOriginal('updated_at') !== $member->getRawOriginal('created_at'))
                throw new CloudException('member_configuration_changed');
            if ($naturalScan) {
                // This enrolls monitoring only. No pre-enrollment failures may authorize a replacement.
                $times = $task->evidence['first_report_times'];
                if ($pin['service_revision'] !== $svc->revision || count($times) !== 3 || !array_is_list($times)
                    || !($task->dispatched_at < $times[0] && $times[0] < $times[1] && $times[1] < $times[2]
                        && $times[2] <= $task->finished_at && $task->evidence['first_ipv4_checked_at'] > $task->dispatched_at
                        && $task->evidence['first_ipv4_checked_at'] <= $task->finished_at)) throw new CloudException('reports_not_ready');
            } else app(MachineAcceptanceEvidence::class)->capture($active, $policy);
            $member->auto_joined_at = time();
            $member->enabled = true;
            $member->save();
        }));
    }

    /** Recheck under the service row lock at both intent creation and the durable POST boundary. */
    private function entry(array $pin, bool $lock = false): array
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $svc = Service::query()->useWritePdo()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($pin['service']);
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $svc->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $row = collect($svc->pending_members ?? [])->firstWhere('id', $pin['id']);
        if (!$auto || !$auto->enabled || (int) $auto->generation !== $pin['generation'] || (int) $auto->admin_id !== $pin['admin']
            || (int) $auto->service_revision !== $pin['service_revision'] || $svc->revision !== $pin['service_revision'] || !$row
            || $row['revision'] !== $pin['revision'] || !hash_equals($pin['template'], hash('sha256', MachineIntentJson::encode($row['policy']))))
            throw new CloudException('config_changed');
        $template = $row['policy'];
        if (!empty($template['dns_hostname']) || !empty($template['dns_credential_id']) || empty($template['credential_group_id'])
            || !MachineProvisionProviders::validTemplateIds($template['provider'], $template['region'], $template['size'], $template['image'])
            || !MachineFailoverMember::query()->where('service_id', $svc->id)->where('machine_id', $template['machine_id'])->exists()
            || MachineFailoverMember::query()->where('machine_id', $template['machine_id'])->where('service_id', '!=', $svc->id)->exists())
            throw new CloudException('initial_source_scope_changed');
        app(MachineFailoverServiceRegistry::class)->actor($pin['admin']);
        if (isset($row['rebind'])) {
            [, $target] = MachineTemplateRebind::resolve($svc,$row,$auto);
            if (!isset($row['first_task_id'])) app(MachineInstanceOwnership::class)->assertExclusive($target);
        } elseif (MachineTemplateRebind::entry($svc) || MachineTemplateRebind::pendingDns($svc->id)) {
            // A saved peer may not jump ahead of a rebind, even via an old task or a delayed callback.
            throw new CloudException('binding_incomplete');
        }
        return [$svc, $row];
    }

    public static function occupied(Service $svc, ?string $except = null): int
    {
        $ids = array_diff(array_column($svc->pending_members ?? [],'first_task_id'), [$except]);
        $free = Task::query()->whereIn('id',$ids)->whereIn('status',['failed','cancelled'])->lockForUpdate()->get()
            ->filter(fn ($row) => (!$row->dispatched_at && MachineManualCredentialRetry::emptyIdentity($row))
                || MachineManualCredentialRetry::proven($row))->count();
        return count($ids) - $free;
    }

    // Reserve and dispatch both run under the service row lock. Read current rows
    // even under REPEATABLE READ and exclude only this already-bound candidate.
    public static function assertCapacity(Service $svc, Task $task, array $pin): void
    {
        app(MachineCandidateRetry::class)->assertCleanupClear($svc->id);
        $member = MachineFailoverChildReplacement::is($pin) ? $pin['member'] : null;
        $run = MachineManualChildReplacement::is($pin) ? $pin['execution'] : null;
        $pending = self::occupied($svc,$member === null ? $task->id : null);
        $rotations = Schema::hasColumn('v2_machine_failover_member','auto_task_id')
            ? MachineFailoverMember::query()->where('service_id',$svc->id)->whereNotNull('auto_task_id')
                ->when($member,fn ($q) => $q->where('id','!=',$member))->lockForUpdate()->get(['id'])->count() : 0;
        if ($pending + $rotations >= $svc->max_parallel || (Schema::hasTable('v2_machine_failover_execution')
            && MachineFailoverExecution::query()->where('service_id',$svc->id)->where('status','running')
                ->when($run,fn ($q) => $q->where('id','!=',$run))->lockForUpdate()->first(['id'])))
            throw new CloudException('task_active');
    }

    public function assertTask(Task $task, array $pin, bool $bind = false, bool $lock = false): void
    {
        if (MachineFailoverChildReplacement::is($pin)) {
            app(MachineFailoverChildReplacement::class)->assertTask($task,$pin,$bind,$lock);
            return;
        }
        [$svc, $row] = $this->entry($pin, $bind || $lock);
        $template = $row['policy']; $plan = $task->payload['plan'];
        $stored = $task->payload['pending_source'] ?? [];
        // A fresh scan may resume the same bound task across a disable/enable; its template and identity cannot change.
        if (!$bind) $stored = array_replace($stored, array_intersect_key($pin, array_flip(['admin','generation','service_revision'])));
        if (!MachineIntentJson::same($pin, $stored) || $task->slot !== self::slot($pin)
            || $task->machine_id !== $template['machine_id'] || (!$task->dispatched_at && $task->admin_id !== $pin['admin'])
            || ($bind ? isset($row['first_task_id']) : ($row['first_task_id'] ?? null) !== $task->id)
            || ($plan['credential_pool']['group_id'] ?? null) !== $template['credential_group_id']
            || $plan['account_id'] !== $task->account_id || $plan['machine_id'] !== $task->machine_id || $plan['slot'] !== $task->slot
            || ($plan['create_ipv6'] ?? true) !== ($template['create_ipv6'] ?? true)
            || $plan['authorized_keys'] !== [] || $plan['source_ref'] !== []) throw new CloudException('initial_source_scope_changed');
        foreach (['provider','region','size','image'] as $key)
            if ($plan[$key] !== $template[$key]) throw new CloudException('initial_source_scope_changed');
        if ($bind || ($lock && !$task->dispatched_at)) {
            if (isset($row['rebind'])) {
                $policy = Policy::findOrFail($row['rebind']['policy']);
                if ($task->machine_authority !== $policy->machine_authority) throw new CloudException('source_identity_changed');
                app(MachineInstanceOwnership::class)->assertExclusive($policy);
            }
            $this->assertRetry($pin,$row);
            self::assertCapacity($svc,$task,$pin);
        }
        if ($bind) {
            $rows = $svc->pending_members;
            foreach ($rows as &$item) if ($item['id'] === $row['id']) $item['first_task_id'] = $task->id;
            $svc->pending_members = $rows;
            $svc->save();
        }
    }

    // Readback and a late, authenticated bootstrap receipt may only touch this
    // already-dispatched task. They never issue a permit for provisioning or promotion.
    public function boundReceipt(Task $task): ?MachineFailoverMember
    {
        MachineFailoverOperatorPermit::requireEnabled();
        $pin = $task->payload['pending_source'] ?? [];
        if (!$pin || !$task->dispatched_at || $task->slot !== self::slot($pin)
            || (isset($pin['operation']) && $pin['operation'] !== MachineFailoverChildReplacement::MODE))
            throw new CloudException('candidate_cleanup_scope_changed');
        $svc = Service::query()->useWritePdo()->lockForUpdate()->findOrFail($pin['service']);
        if (isset($pin['operation'])) {
            $member = MachineFailoverMember::query()->where('service_id',$svc->id)->where('policy_id',$pin['policy'])
                ->where('auto_task_id',$task->id)->where('machine_id',$task->machine_id)->lockForUpdate()->find($pin['member']);
            if (!$member || $member->policy_revision !== $pin['revision'] || $member->auto_joined_at !== $pin['joined']
                || !MachineOwnedInstance::query()->where('active_policy_id',$pin['policy'])->whereKey($pin['source'])->exists())
                throw new CloudException('candidate_cleanup_scope_changed');
            return $member;
        }
        $row = collect($svc->pending_members ?? [])->firstWhere('id',$pin['id']);
        if (($row['first_task_id'] ?? null) !== $task->id || $row['revision'] !== $pin['revision']
            || $row['policy']['machine_id'] !== $task->machine_id
            || hash('sha256',MachineIntentJson::encode($row['policy'])) !== $pin['template'])
            throw new CloudException('candidate_cleanup_scope_changed');
        return null;
    }

    public function assertCallback(Task $task): bool
    {
        $pin = $task->payload['pending_source'];
        if (MachineManualChildReplacement::is($pin)) {
            if (!$task->dispatched_at) throw new CloudException('invalid_callback');
            $this->assertTask($task,$pin);
            return true;
        }
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $pin['service'])->first();
        if (!$task->dispatched_at || !$auto) throw new CloudException('invalid_callback');
        if (!$auto->enabled) {
            $machine = ServerMachine::query()->useWritePdo()->find($task->machine_id);
            if ((int)$auto->generation <= $pin['generation'] || !$machine?->is_active
                || !hash_equals($task->machine_authority,hash('sha256',(string)$machine->token))
                || $task->admin_id !== $pin['admin'] || isset($task->payload['auto_candidate_cleanup']['delete_dispatched_at']))
                throw new CloudException('invalid_callback');
            $this->boundReceipt($task);
            return false;
        }
        $this->assertTask($task, $this->currentPin($pin, $auto));
        return true;
    }

    public function reportPin(Task $task): array
    {
        $pin = $task->payload['pending_source'];
        if (MachineManualChildReplacement::is($pin)) return $pin;
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id',$pin['service'])->first();
        if (!$task->dispatched_at || !$auto || !$auto->enabled) throw new CloudException('initial_source_scope_changed');
        return $this->currentPin($pin,$auto);
    }

    public function currentPin(array $pin, object $auto): array
    {
        if (MachineFailoverChildReplacement::is($pin)) {
            if ($pin['service_revision'] !== (int)$auto->service_revision || $pin['generation'] > (int)$auto->generation)
                throw new CloudException('initial_source_scope_changed');
        }
        return array_replace($pin, ['admin' => (int) $auto->admin_id, 'generation' => (int) $auto->generation,
            'service_revision' => (int) $auto->service_revision]);
    }

    // The operator may grant one evidence-only review of the original timed-out task.
    // Its terminal state and provisioning deadline remain intact; process() is never called.
    public function openReceiptReview(string $taskId, string $externalId, int $serviceId, string $child, int $admin): void
    {
        if (!app()->runningInConsole()) throw new CloudException('initial_source_not_authorized');
        DB::transaction(function () use ($taskId, $externalId, $serviceId, $child, $admin) {
            Service::query()->lockForUpdate()->findOrFail($serviceId);
            $task = Task::query()->lockForUpdate()->findOrFail($taskId);
            $pin = $task->payload['pending_source'] ?? [];
            if (MachineFailoverChildReplacement::is($pin) || ($pin['service'] ?? null) !== $serviceId || ($pin['id'] ?? null) !== $child || ($pin['admin'] ?? null) !== $admin
                || $externalId === '' || $task->external_id !== $externalId || !self::timedOut($task)
                || isset($task->evidence['first_receipt_review'])) throw new CloudException('initial_source_scope_changed');
            $this->assertTask($task, $pin, lock: true);
            $task->evidence = ($task->evidence ?? []) + ['first_receipt_review' => ['task' => $task->id, 'external' => $externalId,
                'installation' => $task->installation_id, 'pin' => hash('sha256', MachineIntentJson::encode($pin)),
                'old_reason' => $task->reason, 'old_finished_at' => $task->finished_at, 'opened_at' => time(), 'until' => time() + 600]];
            $task->save();
        });
    }

    private static function timedOut(Task $task): bool
    {
        return $task->status === 'needs_review' && $task->reason === 'reports_timeout' && $task->deadline_at <= time()
            && $task->finished_at && $task->dispatched_at && $task->external_id && $task->provider_created_at
            && $task->bootstrap_state === 'succeeded' && $task->bootstrap_at >= $task->dispatched_at
            && $task->bootstrap_at <= $task->deadline_at && $task->deadline_at <= $task->finished_at;
    }

    public static function reviewActive(Task $task, array $pin): bool
    {
        $grant = $task->evidence['first_receipt_review'] ?? [];
        return !MachineFailoverChildReplacement::is($pin) && self::timedOut($task) && ($grant['task'] ?? null) === $task->id && ($grant['external'] ?? null) === $task->external_id
            && ($grant['installation'] ?? null) === $task->installation_id && ($grant['opened_at'] ?? PHP_INT_MAX) <= time()
            && ($grant['until'] ?? 0) > time() && $grant['until'] <= $grant['opened_at'] + 600
            && hash_equals(hash('sha256', MachineIntentJson::encode($pin)), $grant['pin'] ?? '');
    }

    private function ready(Task $task, array $pin, bool $review = false): void
    {
        if ($review) {
            if (!self::reviewActive($task, $pin)) throw new CloudException('deadline');
            $machine = ServerMachine::query()->findOrFail($task->machine_id);
            $row = app(MachineAddressInventory::class)->snapshots([$machine], true)[$machine->id][$task->installation_id] ?? [];
            if (!MachineFailoverAgentOnly::consecutive($row, $task->dispatched_at, time(), $task->public_ips ?? [], MachineFailoverAgentOnly::forTask($task)))
                throw new CloudException('reports_not_ready');
        } elseif ($task->deadline_at <= time()) {
            Task::query()->whereKey($task->id)->where('status', 'awaiting_acceptance')
                ->update(['status' => 'needs_review', 'reason' => 'deadline', 'finished_at' => time()]);
            throw new CloudException('deadline');
        }
        $account = app(MachineFailoverCredentials::class)->assertPlan($task->payload['plan']);
        $snapshot = app(MachineProvisionProviders::class)->client($account)->reconcile($account, $task->payload['request'], $task->dispatched_at);
        if (!$snapshot || $snapshot['external_id'] !== $task->external_id || $snapshot['provider_created_at'] !== $task->provider_created_at
            || $snapshot['status'] !== 'running' || !$task->public_ips || array_diff($snapshot['public_ips'], $task->public_ips)
            || array_diff($task->public_ips, $snapshot['public_ips'])) throw new CloudException('identity_changed');
        $promote = fn () => DB::transaction(function () use ($task, $pin, $review) {
            Service::query()->whereKey($pin['service'])->lockForUpdate()->firstOrFail();
            $row = Task::query()->lockForUpdate()->findOrFail($task->id);
            if ($row->status === 'accepted') return;
            $this->assertTask($row, $pin, lock: true);
            if (($review ? !self::reviewActive($row, $pin) : ($row->status !== 'awaiting_acceptance' || time() >= $row->deadline_at)) || $row->bootstrap_state !== 'succeeded')
                throw new CloudException('candidate_not_ready');
            if ($row->external_id !== $task->external_id || $row->provider_created_at !== $task->provider_created_at
                || $row->account_id !== $task->account_id || $row->account_revision !== $task->account_revision
                || $row->installation_id !== $task->installation_id || $row->public_ips !== $task->public_ips)
                throw new CloudException('identity_changed');
            $rotation = MachineFailoverChildReplacement::is($pin);
            if ($rotation) [$policy, $member, $source] = app(MachineFailoverChildReplacement::class)->scope($pin, true);
            else [$svc, $entry] = $this->entry($pin);
            $machine = ServerMachine::query()->findOrFail($row->machine_id);
            $report = app(MachineAddressInventory::class)->snapshots([$machine], true)[$machine->id][$row->installation_id] ?? [];
            $runtime = $report['runtime'] ?? [];
            $release = MachineFailoverAgentRelease::reported($row->payload, $runtime);
            $ips = array_values(array_filter($row->public_ips, fn ($ip) => MachineEntryProbe::publicIp($ip) === $ip && !str_contains($ip, ':')));
            if (!$release || count($ips) !== 1) throw new CloudException('source_identity_unverified');
            $rebind = !$rotation && isset($entry['rebind']);
            if ($rebind) {
                $auto = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$svc->id)->lockForUpdate()->first();
                [$member,$policy] = MachineTemplateRebind::resolve($svc,$entry,$auto);
                if ($row->machine_authority !== $policy->machine_authority) throw new CloudException('source_identity_changed');
            } elseif (!$rotation) {
                $policy = new Policy($entry['policy'] + ['slot' => $row->slot, 'machine_authority' => $row->machine_authority,
                    'updated_by' => $pin['admin'], 'revision' => 1, 'monthly_limit_usd' => 0]);
                $policy->isolation_confirmed = true;
            }
            $instance = new MachineOwnedInstance(['task_id' => $row->id, 'installation_id' => $row->installation_id, 'policy_revision' => $policy->revision,
                'release_id' => $release->id, 'binary_sha256' => $release->binary_sha256, 'version' => $release->version, 'ip' => $ips[0]]);
            $acceptance = app(MachineAcceptanceEvidence::class)->capture($instance, $policy);
            if ($review ? !self::reviewActive($row, $pin) : time() >= $row->deadline_at) throw new CloudException('deadline');
            $ownership = app(MachineInstanceOwnership::class);
            if ($rotation) {
                $ownership->assertExclusive($policy,$instance->installation_id);
                $known = $ownership->siblings($machine,null,$pin['service']);
                if ($known->contains('installation_id',$instance->installation_id) || $known->contains('ip',$instance->ip)
                    || \App\Models\MachineCloudResource::query()->whereIn('id',$known->pluck('resource_id'))->where('provider',$policy->provider)
                        ->where('external_id',$row->external_id)->exists())
                    throw new CloudException('ownership_mismatch');
                MachineChildRetirement::stage($member, $policy, $source, $row);
                if (MachineOwnedInstance::query()->whereKey($source->id)->where('active_policy_id',$policy->id)->where('status','active')
                    ->update(['active_policy_id' => null, 'status' => 'retained']) !== 1) throw new CloudException('source_changed');
                $member->auto_task_id = null;
                $member->save();
            } elseif (!$rebind) {
                $policy->save();
                // Inherit service checks, not a sibling's DNS or handover grant.
                $inherit = Schema::hasColumn('v2_machine_failover_member', 'auto_joined_at');
                $member = new MachineFailoverMember(['service_id' => $svc->id, 'policy_id' => $policy->id, 'policy_revision' => 1,
                    'machine_id' => $machine->id, 'name' => $policy->name, 'enabled' => $inherit,
                    'priority' => min(100, 1 + (int) MachineFailoverMember::query()->where('service_id', $svc->id)->max('priority'))]);
                if ($inherit) $member->auto_joined_at = time();
                $member->save();
            }
            if (!$rotation) {
                $svc->pending_members = array_values(array_filter($svc->pending_members, fn ($item) => $item['id'] !== $pin['id'])) ?: null;
                $svc->save();
            }
            $resource = $ownership->register($policy, $instance, $row);
            $instance->fill(['resource_id' => $resource->id, 'policy_id' => $policy->id, 'active_policy_id' => $policy->id, 'status' => 'active'])->save();
            $ownership->assertExclusive($policy);
            $row->fill(['status' => 'accepted', 'reason' => null, 'finished_at' => time(), 'evidence' => array_replace($row->evidence ?? [],
                ($rotation ? ['replaced_source_id' => $source->id] : []) +
                ['first_resource_id' => $resource->id, 'ipv4_probe' => 'reachable', 'first_report_times' => $acceptance['first_report_times'],
                    'first_ipv4_checked_at' => $acceptance['first_ipv4_checked_at'],
                    'reports' => ['ready' => true, 'agent' => 'fresh', 'nodes' => ($acceptance['mode'] ?? null) === 'agent_only' ? 'not_bound' : 'fresh']])])->save();
            if ($rebind) {
                if (!MachineTemplateRebind::ready($member,$instance,$row,$entry['rebind'])) throw new CloudException('candidate_not_ready');
                if ($entry['dns']) app(MachineMemberBindingDns::class)->hold($entry['dns']+['rebind'=>$entry['rebind']],$member,$instance,$svc);
            }
            DB::table('v2_machine_provision_step')->insertOrIgnore(['task_id' => $row->id, 'state' => 'accepted', 'reason' => '', 'created_at' => time()]);
        });
        // Do not change the active instance under an in-flight child DNS publication.
        if (isset(config('machine_failover.member_a_sets')[$pin['service']])) {
            try { app(MachineFailoverServiceRegistry::class)->locked($promote); }
            catch (\Illuminate\Contracts\Cache\LockTimeoutException) { throw new CloudException('dns_writer_busy'); }
        } else $promote();
    }

    // Only ignore installations issued to another child of this very service, never arbitrary traffic on this machine.
    public static function siblingInstallations(Policy $policy, ServerMachine $machine): array
    {
        $service = Service::query()->whereIn('id', MachineFailoverMember::query()->select('service_id')->where('policy_id', $policy->id))
            ->whereNotNull('pending_members')->first(['id','pending_members']);
        $pending = array_filter($service?->pending_members ?? [], fn ($child) =>
            isset($child['first_task_id']) && $child['policy']['machine_id'] === $machine->id);
        if (!$pending) return [];
        $tasks = Task::query()->where('machine_id', $machine->id)->whereNotNull('external_id')->whereNotNull('dispatched_at')
            ->whereIn('id', array_column($pending, 'first_task_id'))->get()->keyBy('id');
        $ids = [];
        foreach ($pending as $child) {
            $task = $tasks->get($child['first_task_id']);
            if ($task && ($task->payload['pending_source']['id'] ?? null) === $child['id']
                && ($task->payload['pending_source']['service'] ?? null) === $service->id
                && $task->slot === self::slot($child) && hash_equals($task->machine_authority, hash('sha256', (string) $machine->token)))
                $ids[] = $task->installation_id;
        }
        return $ids;
    }
}
