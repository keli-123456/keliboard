<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use App\Models\MachineCloudResource;
use App\Models\MachineCloudTask;
use App\Models\MachineFailoverExecution;
use App\Models\MachineFailoverHandoverGrant;
use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverPolicy;
use App\Models\MachineFailoverRun;
use App\Models\MachineFailoverService;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Service-scoped source registration. DNS publication requires a separate explicit confirmation. */
final class MachineFailoverSourceAdmission
{
    private const SLOT = 'adopted-operator:';

    public function __construct(private MachineFailoverServiceRegistry $registry, private MachineFailoverExistingSource $sources) {}

    public static function managed(MachineFailoverPolicy $policy): bool
    {
        return str_starts_with((string) $policy->slot, self::SLOT);
    }

    public static function sourceReleaseMatches(MachineOwnedInstance $instance, MachineProvisionTask $task, ?ServerMachineRelease $release): bool
    {
        if ($release) return $release->component === 'kelinode-rs' && $release->binary_sha256 === $instance->binary_sha256
            && $release->version === $instance->version;
        $seal = $task->evidence['operator_source_artifact'] ?? null;
        return $instance->release_id === 0 && str_starts_with((string) $task->slot, self::SLOT)
            && $task->reason === MachineProvisionTask::EXISTING_SOURCE_ADOPTED && $task->dispatched_at === null
            && is_string($seal) && hash_equals($seal, self::seal($task, $instance->resource_id, $instance->version, $instance->binary_sha256));
    }

    private static function seal(MachineProvisionTask $task, int $resource, string $version, string $binary): string
    {
        $key = config('app.key');
        if (!is_string($key) || strlen($key) < 32) throw new CloudException('source_release_unverified');
        $identity = [$task->id, $task->machine_id, $task->installation_id, $task->account_id, $task->external_id,
            $task->provider_created_at, $resource, $version, $binary];
        return hash_hmac('sha256', 'operator-source-only:' . MachineIntentJson::encode($identity), $key);
    }

    public function review(array $scope): array
    {
        [$identity, $member, $policy, , , , $ip] = $this->context($scope);
        $remote = $this->sources->inspect($policy->machine_id, $policy->id, $ip);
        if (!hash_equals($identity['source_proof'], $remote['proof'])) throw new CloudException('source_identity_changed');
        return ['service_id' => $member->service_id, 'service_revision' => $scope['service_revision'],
            'member_id' => $member->id, 'machine_id' => $member->machine_id, 'provider' => $remote['provider'],
            'scope_sha256' => MachineFailoverHandoverEvidence::hash($identity)];
    }

    public function admit(array $scope, string $expected): array
    {
        $checked = $this->review($scope);
        if (!hash_equals($checked['scope_sha256'], $expected)) throw new CloudException('source_identity_changed');
        return $this->admitReviewed($scope, $expected);
    }

    public function admitConfigured(array $scope): array
    {
        return $this->admitReviewed($scope, $this->review($scope)['scope_sha256']);
    }

    public function rebind(array $input, int $admin): array
    {
        $keys = ['service_id', 'expected_revision', 'member_id', 'policy_id', 'policy_revision', 'machine_id', 'generation'];
        foreach ($keys as $key) {
            if (!is_int($input[$key] ?? null) || $input[$key] < ($key === 'generation' ? 0 : 1))
                throw new CloudException('invalid_members');
        }
        $proof = $input['existing_source_proof'] ?? null;
        if (array_diff(array_keys($input), [...$keys, 'mode', 'existing_source_proof'])
            || !is_string($proof) || !preg_match('/^[a-f0-9]{64}$/D', $proof)) throw new CloudException('source_identity_unverified');
        $scope = ['service_id' => $input['service_id'], 'service_revision' => $input['expected_revision'],
            'admin_id' => $admin, 'member_id' => $input['member_id'], 'machine_id' => $input['machine_id']];
        $this->registry->actor($admin);
        $this->rebindTarget($input, false);
        // Never hold the writer lock over the provider read. Recheck the proof and both revisions under lock.
        $this->sources->verifyRebind($input['machine_id'], $input['service_id'], $proof);
        return $this->admitReviewed($scope, $proof, $input);
    }

    public function bindTemplate(array $input, int $admin): array
    {
        $keys = ['service_id','expected_revision','generation','member_id','policy_id','policy_revision','machine_id'];
        foreach ($keys as $key) {
            if (!is_int($input[$key] ?? null) || $input[$key] < ($key === 'generation' ? 0 : 1)) throw new CloudException('invalid_members');
        }
        $edit = $input['mode'] === 'edit_rebind_template';
        $template = $input['template'] ?? null;
        if (($input['confirmed'] ?? null) !== true || (!$edit && !in_array($input['mode'],['rebind_template','switch_template'],true))
            || array_diff(array_keys($input), [...$keys,'mode','confirmed','template'])) throw new CloudException('invalid_members');
        if ($edit || array_key_exists('template',$input)) {
            if (!is_array($template) || !is_int($template['credential_group_id'] ?? null)
                || array_diff(array_keys($template),['credential_group_id','provider','region','size','image','create_ipv6','catalog_fingerprint']))
                throw new CloudException('invalid_policy');
        }
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $save = fn () => DB::transaction(function () use ($input,$admin,$edit,$template) {
            $this->registry->actor($admin);
            [$member,$old] = $this->rebindTarget($input,true);
            $service = MachineFailoverService::findOrFail($member->service_id);
            $legacy = MachineTemplateRebind::legacySource($old);
            if ($legacy && (!$template || $input['mode'] !== 'switch_template' || $service->pending_members
                || MachineFailoverMember::where('service_id',$service->id)->count() !== 1
                || !Schema::hasTable('v2_machine_failover_dns_set')
                || \App\Models\MachineFailoverDnsSet::where('service_id',$service->id)->exists()
                || MachineFailoverMember::where('machine_id',$input['machine_id'])->exists()))
                throw new CloudException('initial_source_scope_changed');
            if ((!$legacy && !$old->credential_group_id) || $old->dns_scope || $old->dns_credential_id || $old->dns_hostname)
                throw new CloudException('initial_source_scope_changed');
            $managed = app(MachineFailoverManagedDns::class);
            $binding = $managed->find($service->id);
            if ($legacy && $binding) throw new CloudException('rebind_dns_bound');
            // An unowned A may have been saved since the machine was selected.
            // Validate it in memory before editing; activation still needs a new review.
            $first = MachineTemplateRebind::entry($service);
            if ($edit && !$binding && !empty($first['rebind']['standalone_first'])) {
                $snapshot = $this->registry->snapshot($service->id,$service->revision);
                if (isset($snapshot['dns_sets']) && $this->registry->fingerprint($snapshot) !== $first['rebind']['context'])
                    $service->pending_members = MachineTemplateRebind::prepareFirstInventory($service,$snapshot,$admin);
            }
            $batch = MachineTemplateRebind::idleBatch($service,$admin,$binding?->id);
            if ($batch && $binding) $managed->submissionProof($service->id,$binding->id,$admin);
            if ($edit) {
                if (!isset($batch[$member->id])) throw new CloudException('config_changed');
                [$entryId,,,$prior,$dns] = $batch[$member->id];
                app(MachineMemberBindingDns::class)->assertIdle($member);
                app(MachineInstanceOwnership::class)->assertExclusive($old);
                $next = $old;
            } else {
                $direct = $input['mode'] === 'switch_template';
                if ($direct && !$batch && !$legacy) throw new CloudException('config_changed');
                $prior = MachineOwnedInstance::where('policy_id',$old->id)->where('status',$direct ? 'active' : 'unbound')->lockForUpdate()->first();
                if (!$prior || isset($batch[$member->id])) throw new CloudException('binding_incomplete');
                $entryId = (string) Str::uuid();
                $dns = $this->stageRebind($input,$admin,$entryId);
                $member->refresh();
                $next = MachineFailoverPolicy::findOrFail($member->policy_id);
                MachineTemplateRebind::checkTarget($next,$member);
            }
            if ($template !== null) {
                $values = app(MachineFailoverPolicyService::class)->validatedTemplate($template + $next->only([
                    'name','machine_id','monthly_limit_usd','failure_threshold','stale_after_seconds','cooldown_seconds','daily_limit',
                ]) + ['isolation_confirmed'=>false]);
                if ($next->provider !== $values['provider'] && !array_key_exists('create_ipv6',$template) && $next->create_ipv6 !== null)
                    $next->create_ipv6 = null;
                $next->fill(array_intersect_key($values,$template) + ['catalog_checked_at'=>$values['catalog_checked_at'],
                    'account_id'=>null,'account_revision'=>null,'updated_by'=>$admin,'revision'=>$next->revision + (int)$edit]);
                $next->save();
                $member->fill(['policy_revision'=>$next->revision])->save();
            }
            $service->fill(['revision'=>$service->revision+1,'updated_by'=>$admin])->save();
            $snapshot = $this->registry->snapshot($service->id,$service->revision);
            $batch[$member->id] = [$entryId,$member,$next,$prior,$dns,$batch[$member->id][5] ?? null];
            MachineTemplateRebind::restage($service,$batch,$this->registry->fingerprint($snapshot),$admin);
            return $this->registry->present($service);
        });
        return $this->registry->locked(fn () => $template === null ? $save()
            : app(MachineCloudGroupService::class)->withGroup($template['credential_group_id'],$save));
    }

    public function bindingAction(array $input, int $admin): array
    {
        $mode = $input['mode'];
        $keys = ['service_id','expected_revision','generation','member_id','policy_id','policy_revision','machine_id'];
        foreach ($keys as $key) {
            if (!is_int($input[$key] ?? null) || $input[$key] < ($key === 'generation' ? 0 : 1)) throw new CloudException('invalid_members');
        }
        if ($mode === 'end_wait') $keys[] = 'wait_id';
        if ($mode === 'sync_binding_dns') $keys[] = 'confirmation';
        if (($input['confirmed'] ?? null) !== true || array_diff(array_keys($input), [...$keys,'mode','confirmed']))
            throw new CloudException('invalid_members');
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $this->registry->actor($admin);
        $check = function () use ($admin,$input) {
            $this->registry->actor($admin);
            [$member,$policy] = $this->rebindTarget($input, true);
            $owners = MachineOwnedInstance::query()->where('policy_id',$policy->id)->where('status','!=','absent')->lockForUpdate()->get();
            $owner = $owners->first();
            if ($owners->count() !== 1 || !$owner->resource_id || $owner->policy_revision !== $policy->revision)
                throw new CloudException('source_ownership_unverified');
            return [$member,$policy,$owner];
        };
        if ($mode === 'sync_binding_dns') {
            if (!is_string($input['confirmation'] ?? null)) throw new CloudException('config_changed');
            return app(MachineMemberBindingDns::class)->sync($input, $admin, $check);
        }
        return $this->registry->locked(fn () => DB::transaction(function () use ($input,$mode,$admin,$check) {
            [$member,$policy,$owner] = $check();
            $service = MachineFailoverService::findOrFail($member->service_id);
            if ($mode === 'end_wait') {
                if (!is_string($input['wait_id'] ?? null)) throw new CloudException('config_changed');
                app(MachineFailoverChildReplacement::class)->endWait($member,$policy,$owner,$input['wait_id'],$admin);
            } elseif ($mode === 'unbind' && $owner->status === 'active' && $owner->active_policy_id === $policy->id) {
                if ($policy->dns_scope || $policy->dns_credential_id || $policy->dns_hostname) throw new CloudException('rebind_dns_bound');
                app(MachineInstanceOwnership::class)->assertExclusive($policy);
                app(MachineMemberBindingDns::class)->assertIdle($member);
                $owner->fill(['status'=>'unbound','active_policy_id'=>null]);
            } elseif ($mode === 'restore_binding' && $owner->status === 'unbound' && $owner->active_policy_id === null) {
                $this->restoreOwner($owner,$member);
                app(MachineInstanceOwnership::class)->assertExclusive($policy);
            } else throw new CloudException('config_changed');
            // Generation fences old edits without invalidating the service's enrolled DNS fingerprint.
            if ($mode !== 'end_wait') {
                $history = $owner->verification ?? [];
                $history['binding_changes'][] = ['action'=>$mode,'member_id'=>$member->id,'service_id'=>$service->id,
                    'admin_id'=>$admin,'at'=>time()];
                $owner->fill(['verification'=>$history])->save();
                $auto = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service->id);
                if (!$auto->exists()) app(MachineFailoverServiceAuto::class)->initialize($service->id,$service->revision,$admin);
                if ($auto->where('enabled',false)->where('generation',$input['generation'])->increment('generation') !== 1)
                    throw new CloudException('config_changed');
            }
            return $this->registry->present($service);
        }));
    }

    private function restoreOwner(MachineOwnedInstance $owner, MachineFailoverMember $member): void
    {
        $last = collect($owner->verification['binding_changes'] ?? [])->last();
        if (DB::transactionLevel() < 1 || ($last['action'] ?? null) !== 'unbind' || $last['member_id'] !== $member->id
            || $last['service_id'] !== $member->service_id || $owner->active_policy_id !== null)
            throw new CloudException('config_changed');
        $owner->fill(['status'=>'active','active_policy_id'=>$member->policy_id])->save();
    }

    private function rebindTarget(array $input, bool $lock): array
    {
        $id = $input['service_id'];
        $changing = in_array($input['mode'],['rebind','rebind_template','switch_template'],true);
        $service = MachineFailoverService::query()->useWritePdo()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        $auto = DB::table(MachineFailoverServiceAuto::TABLE)->useWritePdo()->where('service_id', $id);
        $state = ($lock ? $auto->lockForUpdate() : $auto)->first();
        if ($state?->enabled) throw new CloudException('rebind_auto_enabled');
        if ($service->revision !== $input['expected_revision'] || (int) ($state->generation ?? 0) !== $input['generation'])
            throw new CloudException('config_changed');
        $members = MachineFailoverMember::query()->useWritePdo()->where('service_id', $id);
        $member = ($lock ? $members->lockForUpdate() : $members)->find($input['member_id']);
        $policies = MachineFailoverPolicy::query()->useWritePdo();
        $old = ($lock ? $policies->lockForUpdate() : $policies)->find($input['policy_id']);
        if (!$member?->enabled || !$old || $member->policy_id !== $old->id || $member->policy_revision !== $old->revision
            || $old->revision !== $input['policy_revision'] || $member->machine_id !== $old->machine_id
            || ($member->machine_id === $input['machine_id']) === $changing) throw new CloudException('member_policy_changed');
        if (MachineTemplateRebind::dedicatedChannel($input['machine_id'])) throw new CloudException('machine_in_use');
        if ($reports = MachineTemplateRebind::dedicatedChannel($old->machine_id)) {
            // Detach only a verified source. Never transfer its reporting identity.
            if (!$lock || $input['mode'] !== 'switch_template' || !MachineTemplateRebind::legacySource($old)
                || !defined($reports::class.'::SERVICE') || $reports::SERVICE !== $id
                || !is_callable([$reports,'installation']) || !is_callable([$reports,'eligible']))
                throw new CloudException('machine_in_use');
        }
        $first = array_column($service->pending_members ?? [], 'first_task_id');
        if ($state?->scan_ticket !== null || $member->auto_task_id !== null
            || ($input['mode'] !== 'end_wait' && $member->credential_wait_task_id !== null)
            || MachineFailoverOperatorRequests::pendingForService($id, $lock)
            || ($first && MachineProvisionTask::query()->whereIn('id', $first)->whereNull('dispatched_at')
                ->whereIn('status', ['failed','cancelled'])->count() !== count($first))
            || MachineFailoverRun::query()->where('service_id', $id)->where('status', 'running')->exists()
            || MachineFailoverHandoverGrant::query()->where('service_id', $id)->whereNotNull('writer_slot')->exists()
            || MachineProvisionTask::query()->whereIn('machine_id', [$old->machine_id, $input['machine_id']])
                ->whereNotIn('status', ['accepted', 'failed', 'cancelled'])->exists()
            || (Schema::hasTable('v2_machine_failover_dns_run') && DB::table('v2_machine_failover_dns_run')
                ->where('service_id', $id)->where('status', 'running')->exists())) throw new CloudException('task_active');
        if (MachineFailoverExecution::query()->where('service_id', $id)->exists())
            app(MachineFailoverHandover::class)->assertSettledForManaged($id);
        if (!$changing) return [$member,$old];
        if ($input['mode'] === 'rebind' && MachineTemplateRebind::entry($service))
            throw new CloudException('binding_incomplete');
        if (MachineOwnedInstance::whereIn('status',['unbound','dns_pending'])->whereIn('policy_id',
            MachineFailoverMember::where('service_id',$id)->whereKeyNot($member->id)->select('policy_id'))->exists())
            throw new CloudException('binding_incomplete');
        $unbound = MachineOwnedInstance::query()->where('policy_id',$old->id)->where('status','unbound')->exists();
        if (!$unbound && $input['mode'] !== 'switch_template' && ($old->dns_scope || $old->dns_credential_id || app(MachineFailoverManagedDns::class)->find($id)
            || (Schema::hasTable('v2_machine_failover_dns_slot') && DB::table('v2_machine_failover_dns_slot')
                ->where('member_id', $member->id)->exists()))) throw new CloudException('rebind_dns_bound');
        if (MachineFailoverMember::query()->where('machine_id', $input['machine_id'])->where('service_id', '!=', $id)->exists())
            throw new CloudException('member_in_use');
        if (MachineFailoverMember::query()->where('machine_id', $input['machine_id'])->where('name', $member->name)->exists()
            || collect($service->pending_members ?? [])->contains(fn ($row) => $row['policy']['machine_id'] === $input['machine_id']
                && $row['policy']['name'] === $member->name)) throw new CloudException('duplicate_member');
        if (collect($service->pending_members ?? [])->contains(fn ($row) => $row['policy']['machine_id'] === $old->machine_id)
            && !MachineFailoverMember::query()->where('machine_id', $old->machine_id)->where('id', '!=', $member->id)->exists())
            throw new CloudException('rebind_pending_peer');
        return [$member, $old];
    }

    // A retired dedicated machine can have a signed registration but no panel row.
    // This verifies the old receipt for detachment only, never for a cloud write.
    private function assertPreviousOwner(MachineFailoverPolicy $policy, MachineOwnedInstance $owner, bool $direct): void
    {
        $id = $policy->machine_id;
        $channel = MachineTemplateRebind::dedicatedChannel($id);
        $machine = ServerMachine::lockForUpdate()->find($id);
        if ($machine || !$channel || !$direct) {
            if ($channel && (!$machine || !$channel->eligible($machine)
                || !$owner->installation_id || $owner->installation_id !== $channel->installation($machine)
                || !hash_equals($policy->machine_authority,hash('sha256',(string)$machine->token))))
                throw new CloudException('source_ownership_unverified');
            app(MachineInstanceOwnership::class)->assertExclusive($policy);
            return;
        }
        $task = MachineProvisionTask::lockForUpdate()->find($owner->task_id);
        $resource = MachineCloudResource::lockForUpdate()->find($owner->resource_id);
        $account = MachineCloudAccount::lockForUpdate()->find($policy->account_id);
        $meta = $resource?->cleanup_meta ?? [];
        if (!MachineTemplateRebind::legacySource($policy) || !self::managed($policy) || !$task || !$resource || !$account
            || !$policy->machine_authority || $policy->machine_authority !== config('machine_failover_source.token_sha256')
            || !$owner->installation_id || $owner->installation_id !== config('machine_failover_source.installation_id')
            || $owner->release_id !== 0 || !self::sourceReleaseMatches($owner,$task,null)
            || $task->status !== 'accepted' || $task->machine_id !== $id || $task->slot !== $policy->slot
            || $task->installation_id !== $owner->installation_id || $task->machine_authority !== $policy->machine_authority
            || $task->account_id !== $account->id || $task->account_revision !== $account->revision
            || !app(MachineFailoverCredentials::class)->owns($policy,$task)
            || $resource->machine_id !== $id || $resource->installation_id !== $owner->installation_id
            || $resource->machine_authority !== $policy->machine_authority || $resource->account_id !== $account->id
            || $resource->provider !== $account->provider || !$task->external_id || $resource->external_id !== $task->external_id
            || !$task->provider_created_at || $resource->provider_created_at !== $task->provider_created_at
            || $resource->cleanup_state !== 'missing' || ($meta['missing_revision'] ?? null) !== $account->revision
            || empty($meta['missing_at']) || $meta['missing_at'] > time()-3600 || isset($meta['sent_at']) || !empty($meta['keep'])
            || $resource->active_task_id || $resource->armed || $resource->auto_boot || $resource->dns_hold || !$resource->manual_hold)
            throw new CloudException('source_ownership_unverified');
        if (MachineFailoverMember::where('machine_id',$id)->count() !== 1 || MachineFailoverPolicy::where('machine_id',$id)->count() !== 1
            || MachineCloudResource::where('machine_id',$id)->count() !== 1 || MachineProvisionTask::where('machine_id',$id)->count() !== 1
            || MachineOwnedInstance::where('resource_id',$resource->id)->count() !== 1
            || MachineCloudTask::where('resource_id',$resource->id)->whereNotIn('status',MachineCloudTask::TERMINAL)->exists()
            || MachineCloudCleanup::addressReferenced($resource)) throw new CloudException('machine_in_use');
        foreach (['v2_server','v2_server_machine_binding','v2_machine_dns_binding'] as $table)
            if (DB::table($table)->where('machine_id',$id)->exists()) throw new CloudException('machine_in_use');
    }

    private function stageRebind(array $input, int $admin, ?string $firstId = null): ?array
    {
        [$member, $old] = $this->rebindTarget($input, true);
        $machine = ServerMachine::query()->lockForUpdate()->findOrFail($input['machine_id']);
        $instances = MachineOwnedInstance::query()->where('policy_id', $old->id)->lockForUpdate()->get();
        $active = $instances->where('status', 'active')->first();
        $dns = null;
        if ($input['mode'] === 'switch_template') {
            if (!$firstId || !$active || $active->active_policy_id !== $old->id) throw new CloudException('binding_incomplete');
            $dns = app(MachineMemberBindingDns::class)->prior($member,$active,$input['expected_revision'],$admin);
        } elseif (!$active && ($active = $instances->firstWhere('status','unbound'))) {
            // Reconstitute the original source only inside this transaction to validate its exact existing DNS scope.
            $this->restoreOwner($active,$member);
            $dns = app(MachineMemberBindingDns::class)->prior($member,$active,$input['expected_revision'],$admin);
        }
        if ($instances->isEmpty() && MachineFailoverExistingSource::isDraft($old)) {
            $next = $old;
        } else {
            if (!$active || $active->active_policy_id !== $old->id || $active->policy_revision !== $old->revision
                || !$active->resource_id || $instances->where('status', '!=', 'absent')->count() !== 1)
                throw new CloudException('source_ownership_unverified');
            $this->assertPreviousOwner($old,$active,$firstId !== null && $input['mode'] === 'switch_template');
            // A new policy keeps old task IDs, observations and ownership receipts scoped to the original installation.
            $next = $old->replicate();
        }
        $next->fill(['revision' => $next->exists ? $old->revision + 1 : 1, 'machine_id' => $machine->id,
            'machine_authority' => hash('sha256', (string) $machine->token), 'isolation_confirmed' => $firstId !== null,
            'slot' => $firstId ? MachineFailoverPendingSource::slot(['id'=>$firstId]) : MachineFailoverExistingSource::slot($input['existing_source_proof']),
            'updated_by' => $admin])->save();
        if ($active) {
            $receipt = ['service_id' => $member->service_id, 'member_id' => $member->id, 'to_policy_id' => $next->id,
                'admin_id' => $admin, 'at' => time()];
            $active->fill(['status' => 'detached', 'active_policy_id' => null, 'revision' => $active->revision + 1,
                'verification' => array_merge($active->verification ?? [], ['rebind' => $receipt])])->save();
        }
        if ($member->auto_joined_at !== null) $member->auto_joined_at = time();
        $member->fill(['machine_id' => $machine->id, 'policy_id' => $next->id, 'policy_revision' => $next->revision])->save();
        return $dns;
    }

    private function admitReviewed(array $scope, string $expected, ?array $change = null): array
    {
        return $this->registry->locked(function () use ($scope, $expected, $change) {
            return DB::transaction(function () use ($scope, $expected, $change) {
                MachineFailoverService::query()->whereKey($scope['service_id'])->lockForUpdate()->firstOrFail();
                $dns = $change ? $this->stageRebind($change, $scope['admin_id']) : null;
                [$identity, $member, $policy, $resource, $account, $release, $ip, $plan, $ips] = $this->context($scope, true, $change !== null);
                $hash = MachineFailoverHandoverEvidence::hash($identity);
                if (!hash_equals($change ? $identity['source_proof'] : $hash, $expected))
                    throw new CloudException('source_identity_changed');
                $expected = $hash;
                $id = (string) Str::uuid();
                $slot = ($member->auto_joined_at ? MachineFailoverPendingSource::SLOT_PREFIX : self::SLOT) . $id;
                $policy->fill(['slot' => $slot, 'revision' => $policy->revision + 1,
                    'updated_by' => $scope['admin_id'], 'isolation_confirmed' => true])->save();
                $member->fill(['policy_revision' => $policy->revision])->save();
                $service = MachineFailoverService::query()->findOrFail($member->service_id);
                $service->fill(['revision' => $service->revision + 1, 'updated_by' => $scope['admin_id']])->save();
                $plan += ['machine_id' => $policy->machine_id, 'slot' => $slot, 'region' => $resource->region,
                    'size' => $resource->size, 'image' => $policy->image];
                $task = MachineProvisionTask::query()->create(['id' => $id, 'request_key' => $expected, 'admin_id' => $scope['admin_id'],
                    'account_id' => $account->id, 'account_revision' => $account->revision, 'machine_id' => $policy->machine_id,
                    'machine_authority' => $policy->machine_authority, 'slot' => $slot, 'installation_id' => $resource->installation_id,
                    'callback_hash' => hash('sha256', random_bytes(32)), 'marker' => $slot,
                    'plan_hash' => MachineFailoverHandoverEvidence::hash($plan), 'payload' => ['plan' => $plan],
                    'external_id' => $resource->external_id, 'provider_created_at' => $resource->provider_created_at, 'public_ips' => $change ? $ips : [$ip],
                    'status' => 'accepted', 'reason' => MachineProvisionTask::EXISTING_SOURCE_ADOPTED,
                    'deadline_at' => time(), 'finished_at' => time(), 'evidence' => ['operator_source_scope' => $expected, 'retained_source' => true]]);
                if ($release['id'] === 0) {
                    $task->fill(['evidence' => $task->evidence + ['operator_source_artifact' =>
                        self::seal($task, $resource->id, $release['version'], $release['binary_sha256'])]])->save();
                }
                // A private source artifact is identity evidence, never an installable release.
                $owner = MachineOwnedInstance::query()->create(['policy_id' => $policy->id, 'policy_revision' => $policy->revision,
                    'task_id' => $task->id, 'installation_id' => $resource->installation_id, 'resource_id' => $resource->id,
                    'release_id' => $release['id'], 'binary_sha256' => $release['binary_sha256'], 'version' => $release['version'],
                    'ip' => $ip, 'active_policy_id' => $policy->id, 'status' => 'active']);
                app(MachineInstanceOwnership::class)->assertExclusive($policy);
                if ($change) {
                    $task->fill(['evidence'=>$task->evidence + ['rebound_member'=>self::memberSeal($member,$owner,$task)]])->save();
                    if ($dns) app(MachineMemberBindingDns::class)->hold($dns,$member,$owner,$service);
                }
                if ($change) return $this->registry->present($service);
                return ['service_id' => $service->id, 'service_revision' => $service->revision, 'member_id' => $member->id,
                    'machine_id' => $policy->machine_id, 'admitted' => true, 'dispatched' => false];
            });
        });
    }

    private function context(array $scope, bool $lock = false, bool $rebinding = false): array
    {
        MachineFailoverOperatorPermit::requireLegacyClosed();
        $this->registry->actor($scope['admin_id']);
        $snapshot = $this->registry->snapshot($scope['service_id'], $scope['service_revision']);
        $member = MachineFailoverMember::query()->where('service_id', $scope['service_id'])->where('enabled', true)->find($scope['member_id']);
        if (!$member || $member->machine_id !== $scope['machine_id']
            || MachineFailoverRun::query()->where('service_id', $scope['service_id'])->where('status', 'running')->exists()
            || MachineFailoverHandoverGrant::query()->whereNotNull('writer_slot')->exists())
            throw new CloudException('operator_scope_changed');
        // A rebind already checked settlement under this transaction before moving the member.
        if (!$rebinding && MachineFailoverExecution::query()->where('service_id', $scope['service_id'])->exists()) {
            if (!MachineFailoverMember::query()->where('service_id', $member->service_id)->where('machine_id', $member->machine_id)
                ->where('id', '!=', $member->id)->exists()) throw new CloudException('operator_scope_changed');
            app(MachineFailoverHandover::class)->assertSettledForManaged($member->service_id);
        }
        $policy = MachineFailoverPolicy::query()->findOrFail($member->policy_id);
        if (!MachineFailoverExistingSource::isDraft($policy) || MachineOwnedInstance::query()->where('policy_id', $policy->id)->exists())
            throw new CloudException('source_admission_not_pending');
        [$resource, $account, $proof, $ips, $runtime] = $this->sources->admissionEvidence($policy, $lock);
        $addresses = array_values(array_filter($ips, fn ($ip) => !str_contains($ip, ':')));
        if (count($addresses) !== 1 || MachineProvisionTask::query()->where('installation_id', $resource->installation_id)->exists())
            throw new CloudException('source_identity_unverified');
        $binary = $runtime['binary_sha256'] ?? null; $version = $runtime['version'] ?? null;
        $session = $runtime['observation_session'] ?? null;
        if (!is_string($version) || !is_string($binary) || !preg_match('/^[a-f0-9]{64}$/D', $binary)
            || !is_string($session) || !preg_match('/^[a-f0-9]{32}$/D', $session))
            throw new CloudException('source_release_unverified');
        $release = ServerMachineRelease::query()->where('component', 'kelinode-rs')->where('platform', 'linux-x86_64')
            ->where('status', ServerMachineRelease::STATUS_ACTIVE)->where('version', $version)->where('binary_sha256', $binary)->first();
        $trusted = $scope['source_binary_sha256'] ?? null;
        if ($trusted !== null && !hash_equals($trusted, $binary) || !$release && $trusted === null)
            throw new CloudException('source_release_unverified');
        $artifact = $release?->only(['id', 'sha256', 'binary_sha256', 'version']) ?? ['id' => 0, 'version' => $version, 'binary_sha256' => $binary];
        $credentials = app(MachineFailoverCredentials::class);
        $plan = ['account_id' => $account->id, 'provider' => $account->provider];
        if ($credentials->grouped($policy)) {
            $pool = $credentials->pool($policy->credential_group_id, $policy->provider);
            if (!$pool['accounts']->contains('id', $account->id)) throw new CloudException('ownership_mismatch');
            $plan['credential_pool'] = ['group_id' => $pool['id'], 'provider' => $account->provider,
                'fingerprint' => $pool['fingerprint'], 'account_revision' => $account->revision];
        } elseif ($policy->account_id !== $account->id || $policy->account_revision !== $account->revision) {
            throw new CloudException('ownership_mismatch');
        }
        $identity = ['scope' => $scope, 'service' => $this->registry->fingerprint($snapshot), 'source_proof' => $proof,
            'source_release' => $artifact, 'session' => $session, 'plan' => $plan];
        return [$identity, $member, $policy, $resource, $account, $artifact, $addresses[0], $plan, $ips];
    }

    private static function memberSeal(MachineFailoverMember $member, MachineOwnedInstance $owner, MachineProvisionTask $task): string
    {
        $key = config('app.key');
        if (!is_string($key) || strlen($key) < 32) throw new CloudException('source_identity_unverified');
        return hash_hmac('sha256','verified-rebind:'.MachineIntentJson::encode([$member->service_id,$member->id,
            $member->policy_id,$member->auto_joined_at,$member->machine_id,$owner->id,$owner->installation_id,$owner->resource_id,
            $owner->ip,$task->id,$task->slot,$task->external_id,$task->account_id,$task->public_ips]),$key);
    }

    public static function rebound(MachineFailoverMember $member, MachineOwnedInstance $owner, MachineProvisionTask $task): bool
    {
        return $task->reason === MachineProvisionTask::EXISTING_SOURCE_ADOPTED && $task->status === 'accepted'
            && !$task->dispatched_at && $owner->task_id === $task->id && $task->installation_id === $owner->installation_id
            && $task->machine_id === $member->machine_id && $owner->policy_id === $member->policy_id
            && isset($task->evidence['rebound_member']) && hash_equals(self::memberSeal($member,$owner,$task),$task->evidence['rebound_member']);
    }
}
