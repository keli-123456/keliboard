<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use App\Models\MachineCloudResource;
use App\Models\MachineCloudTask;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Models\MachineOwnedInstance as Instance;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Services\ServerMachine\MachineEntryProbe;
use App\Services\ServerMachine\MachineFailoverSourceReports;
use Illuminate\Support\Facades\DB;

/** Reuse the normal first-instance queue, but promote into the existing member and its own DNS slots. */
final class MachineTemplateRebind
{
    // Older deployments can reserve one installation for a private reporting channel.
    public static function dedicatedChannel(int $machine): ?object
    {
        if (!class_exists(MachineFailoverSourceReports::class) && !app()->bound(MachineFailoverSourceReports::class)) return null;
        $reports = app(MachineFailoverSourceReports::class);
        return $reports->targetsMachine($machine) ? $reports : null;
    }

    public static function legacySource(Policy $policy): bool
    {
        return $policy->account_id && !$policy->credential_group_id
            && !$policy->dns_scope && !$policy->dns_credential_id && !$policy->dns_hostname;
    }

    // A standalone first build has no DNS writer. Bind the exception to the
    // signed, detached source; never interpret an absent binding as permission.
    private static function reviewStandalone(Service $service, array $entry, Policy $next, Instance $prior, array $snapshot): void
    {
        $peers = self::pendingPeers($service);
        if (count($service->pending_members ?? []) !== 1 + count($peers) || !isset($entry['rebind']['plan_hash'])
            || $entry['dns'] !== null || Member::where('service_id',$service->id)->count() !== 1
            || \App\Models\MachineFailoverHandoverGrant::where('service_id',$service->id)->whereNotNull('writer_slot')->exists())
            throw new CloudException('handover_not_authorized');
        $inventory = $entry['rebind']['inventory_only'] ?? null;
        if ($inventory !== null || isset($snapshot['dns_sets'])) {
            $managed = app(MachineFailoverManagedDns::class);
            $set = $managed->oneA($snapshot, $entry['rebind']['member']);
            if ($inventory !== MachineFailoverHandoverEvidence::hash($set) || $managed->find($service->id)
                || MachineFailoverManagedDns::memberAllowance($service->id) !== null)
                throw new CloudException('handover_not_authorized');
            if (!\App\Models\MachineDnsCredential::whereKey($set['credential_id'])->where('revision',$set['credential_revision'])
                ->where('provider',$set['provider'])->exists()) throw new CloudException('dns_credential_changed');
        }
        foreach ($peers as $peer) {
            if (!self::templateOnly($peer) || ($peer['policy']['machine_id'] ?? null) !== $next->machine_id)
                throw new CloudException('initial_source_scope_changed');
        }
        $old = Policy::findOrFail($prior->policy_id);
        if (!self::legacySource($old) || $old->machine_id === $next->machine_id
            || !$next->credential_group_id || $next->account_id || $next->dns_scope || $next->dns_credential_id || $next->dns_hostname)
            throw new CloudException('initial_source_scope_changed');
    }

    // Rebind reservations already have a member. Only ordinary templates count as additional members.
    public static function pendingPeers(Service $service): array
    {
        return array_values(array_filter($service->pending_members ?? [], static fn ($row) => !isset($row['rebind'])));
    }

    private static function templateOnly(array $row): bool
    {
        return isset($row['id'], $row['revision'], $row['policy']) && !array_diff(array_keys($row), ['id','revision','policy'])
            && empty($row['policy']['dns_hostname']) && empty($row['policy']['dns_credential_id']);
    }

    public static function entry(Service $service): ?array
    {
        // The anchor must be verified before a peer can check the primary A record.
        $first = null;
        foreach ($service->pending_members ?? [] as $entry) {
            if (!isset($entry['rebind'])) continue;
            if ($entry['dns']['anchor'] ?? false) return $entry;
            $first ??= $entry;
        }
        return $first;
    }

    public static function assertPeerEditAllowed(Service $service, int $admin): void
    {
        $entry = self::entry($service);
        if (!$entry) return;
        $binding = app(MachineFailoverManagedDns::class)->find($service->id);
        $proof = $entry['rebind'];
        if (empty($proof['standalone_first']) || $binding || !\App\Models\MachineFailoverDnsSet::where('service_id',$service->id)->exists()) {
            self::idleBatch($service, $admin, $binding?->id);
            return;
        }

        // A DNS set added after staging invalidates execution, not the storage of a separate, inert template.
        // Verify the original reservation without refreshing its signature or granting DNS authority.
        $auto = DB::table('v2_machine_failover_service_auto')->where('service_id',$service->id)->lockForUpdate()->first();
        if (!empty($auto->enabled) || isset($auto->scan_ticket) || isset($entry['first_task_id']) || isset($entry['retry_after_task'])
            || Task::where('slot',MachineFailoverPendingSource::slot($entry))->exists()
            || \App\Models\MachineFailoverHandoverGrant::where('service_id',$service->id)->whereNotNull('writer_slot')->exists())
            throw new CloudException('task_active');
        self::verify($proof, $admin, $proof['context'], null);
        $peers = self::pendingPeers($service);
        if ($entry['id'] !== $proof['id'] || $entry['dns'] !== null || count($service->pending_members) !== count($peers)+1
            || !hash_equals($proof['plan_hash'] ?? '', MachineFailoverHandoverEvidence::hash([null,$entry['policy']]))
            || !Member::where('service_id',$service->id)->whereKey($proof['member'])->where('policy_id',$proof['policy'])
                ->where('policy_revision',$entry['revision'])->where('machine_id',$entry['policy']['machine_id'])->where('enabled',true)->exists())
            throw new CloudException('config_changed');
        foreach ($peers as $peer) if (!self::templateOnly($peer)) throw new CloudException('task_active');
    }

    /** Capture only untouched, verified reservations before changing the service fingerprint or DNS receipt. */
    public static function idleBatch(Service $service, int $admin, ?string $binding): array
    {
        $batch = [];
        foreach ($service->pending_members ?? [] as $entry) {
            if (isset($entry['first_task_id']) || isset($entry['retry_after_task'])) throw new CloudException('task_active');
            if (self::templateOnly($entry)) continue;
            if (!isset($entry['rebind'])) throw new CloudException('initial_source_scope_changed');
            [$member,$policy,$prior] = self::review($service,$entry,$admin,$binding);
            if (isset($batch[$member->id])) throw new CloudException('config_changed');
            if (Task::where('slot',$policy->slot)->exists()) throw new CloudException('task_active');
            $batch[$member->id] = [$entry['id'],$member,$policy,$prior,$entry['dns'],$entry['rebind']['inventory_only'] ?? null];
        }
        return $batch;
    }

    public static function restage(Service $service,array $batch,string $context,int $admin): void
    {
        if (DB::transactionLevel() < 1 || !$batch) throw new CloudException('config_changed');
        $entries = [];
        foreach ($batch as $item) {
            [$id,$member,$policy,$prior,$dns] = $item;
            $entry = self::stage($id,$member,$policy,$prior,$dns,$context,$admin);
            if (isset($item[5]) && !empty($entry['rebind']['standalone_first'])) {
                $snapshot = app(MachineFailoverServiceRegistry::class)->snapshot($service->id,$service->revision);
                $entry = self::withInventory($entry,$snapshot,$item[5]);
            }
            $entries[] = $entry;
        }
        // Never re-sign a peer template as a rebind or lose it when advancing the anchor's DNS receipt.
        $service->pending_members = [...$entries, ...self::pendingPeers($service)];
        $service->save();
    }

    public static function checkTarget(Policy $policy, Member $member): void
    {
        $machine = ServerMachine::query()->lockForUpdate()->findOrFail($policy->machine_id);
        $ownership = app(MachineInstanceOwnership::class);
        $peers = $ownership->siblings($machine,$policy->id,$member->service_id);
        if (!$machine->is_active || !$machine->token || (!$peers->count() && $machine->last_seen_at >= time()-300))
            throw new CloudException('target_not_empty');
        $resources = MachineCloudResource::where('machine_id',$machine->id)
            ->whereNotIn('id',$peers->pluck('resource_id')->filter())->lockForUpdate()->get();
        foreach ($resources as $resource) {
            // Only the existing cleanup reconciler can establish two separate provider misses.
            $meta = $resource->cleanup_meta ?? [];
            $account = MachineCloudAccount::lockForUpdate()->find($resource->account_id);
            if (!$account || $account->provider !== $resource->provider || $resource->cleanup_state !== 'missing'
                || ($meta['missing_revision'] ?? null) !== $account->revision || empty($meta['missing_at'])
                || $meta['missing_at'] > time()-3600 || isset($meta['sent_at']) || $resource->armed || $resource->auto_boot
                || !empty($meta['keep']) || $resource->active_task_id || $resource->dns_hold || !$resource->manual_hold
                || $resource->machine_authority !== $policy->machine_authority
                || Instance::where('resource_id',$resource->id)->exists()
                || MachineCloudTask::where('resource_id',$resource->id)->whereNotIn('status',MachineCloudTask::TERMINAL)->exists()
                || Task::where('account_id',$resource->account_id)->where('external_id',$resource->external_id)
                    ->whereNotIn('status',['failed','cancelled'])->exists()
                || MachineCloudCleanup::addressReferenced($resource)) throw new CloudException('target_resource_unconfirmed');
            $resource->forceFill(['machine_id'=>null,'installation_id'=>null,'machine_authority'=>null,
                'cleanup_meta'=>['former_machine'=>$machine->id,'former_installation'=>$resource->installation_id]+$meta,
                'cleanup_state'=>'archived','cleanup_archived_at'=>time(),'revision'=>$resource->revision+1])->save();
        }
        $ownership->assertExclusive($policy);
    }

    private static function template(Policy $policy): array
    {
        return $policy->only(['name','machine_id','credential_group_id','provider','region','size','image','create_ipv6',
            'monthly_limit_usd','failure_threshold','stale_after_seconds','cooldown_seconds','daily_limit']);
    }

    public static function stage(string $id, Member $member, Policy $policy, Instance $prior, ?array $dns, string $context, int $admin): array
    {
        $proof = ['member'=>$member->id,'policy'=>$policy->id,'previous'=>$prior->id,
            'admin'=>$admin,'context'=>$context,'id'=>$id,'binding'=>$dns['binding'] ?? null,'digest'=>$dns['digest'] ?? null,
            'plan_hash'=>MachineFailoverHandoverEvidence::hash([$dns,self::template($policy)])];
        if ($dns === null && self::legacySource(Policy::findOrFail($prior->policy_id)))
            $proof['standalone_first'] = true;
        $proof['seal'] = self::seal($proof);
        return ['id'=>$id,'revision'=>$policy->revision,'policy'=>self::template($policy),'rebind'=>$proof,'dns'=>$dns];
    }

    private static function seal(array $proof): string
    {
        $key = config('app.key');
        if (!is_string($key) || strlen($key)<32) throw new CloudException('source_identity_unverified');
        return hash_hmac('sha256','template-rebind:'.MachineIntentJson::encode($proof),$key);
    }

    public static function verify(array $proof,int $admin,string $context,?string $binding): void
    {
        $seal = $proof['seal'] ?? '';
        unset($proof['seal']);
        if (!is_string($seal) || !hash_equals(self::seal($proof),$seal) || $admin !== $proof['admin']
            || $context !== $proof['context'] || $proof['binding'] !== $binding) throw new CloudException('config_changed');
    }

    private static function withInventory(array $entry, array $snapshot, string $inventory): array
    {
        $registry = app(MachineFailoverServiceRegistry::class);
        $set = app(MachineFailoverManagedDns::class)->oneA($snapshot,$entry['rebind']['member']);
        if (!hash_equals($inventory,MachineFailoverHandoverEvidence::hash($set))) throw new CloudException('config_changed');
        unset($entry['rebind']['seal']);
        $entry['rebind']['context'] = $registry->fingerprint($snapshot);
        unset($snapshot['dns_sets']);
        $entry['rebind']['inventory_origin'] = ['set'=>$set['id'],'revision'=>$set['revision'],
            'service_revision'=>$snapshot['service']['revision'],'context'=>$registry->fingerprint($snapshot)];
        $entry['rebind']['inventory_only'] = $inventory;
        $entry['rebind']['seal'] = self::seal($entry['rebind']);
        return $entry;
    }

    // Saving a set increments both revisions together. Reconstruct the signed service
    // before those edits, never accept an unrelated edit or infer DNS write access.
    public static function prepareFirstInventory(Service $service, array $snapshot, int $admin): array
    {
        $entry = self::entry($service);
        $proof = $entry['rebind'] ?? [];
        if (DB::transactionLevel() < 1 || empty($proof['standalone_first'])
            || isset($snapshot['member_dns_scope']) || $service->revision < 2)
            throw new CloudException('config_changed');
        $set = app(MachineFailoverManagedDns::class)->oneA($snapshot,$proof['member']);
        if (!is_int($set['revision']) || $set['revision'] < 1 || $set['revision'] >= $service->revision)
            throw new CloudException('config_changed');
        $registry = app(MachineFailoverServiceRegistry::class);
        $before = $snapshot;
        unset($before['dns_sets']);
        if (isset($proof['inventory_only'])) {
            self::verify($proof,$admin,$proof['context'],null);
            $origin = $proof['inventory_origin'] ?? null;
            if (!$origin || $origin['set'] !== $set['id'] || $origin['revision'] >= $set['revision']
                || $service->revision - $origin['service_revision'] !== $set['revision'] - $origin['revision'])
                throw new CloudException('config_changed');
            $before['service']['revision'] = $origin['service_revision'];
            if (!hash_equals($origin['context'],$registry->fingerprint($before))) throw new CloudException('config_changed');
        } else {
            $before['service']['revision'] -= $set['revision'];
            self::verify($proof,$admin,$registry->fingerprint($before),null);
        }
        self::assertPeerEditAllowed($service,$admin);
        $hash = $registry->fingerprint($snapshot);
        $checked = self::withInventory($entry,$snapshot,MachineFailoverHandoverEvidence::hash($set));
        [$member,$policy] = self::review($service,$checked,$admin,null,$hash);
        app(MachineMemberBindingDns::class)->assertIdle($member);
        app(MachineInstanceOwnership::class)->assertExclusive($policy);
        if ($member->auto_task_id || $member->credential_wait_task_id || MachineFailoverOperatorRequests::pendingForService($service->id,true)
            || DB::table('v2_machine_failover_dns_run')->where('service_id',$service->id)->where('status','running')->exists()
            || DB::table('v2_machine_failover_execution')->where('service_id',$service->id)->where('status','running')->exists()
            || Task::where('machine_id',$policy->machine_id)->whereNotIn('status',['accepted','failed','cancelled'])->exists())
            throw new CloudException('task_active');
        return [$checked,...self::pendingPeers($service)];
    }

    // One explicit decision for all as-yet unissued builds. Recovery of an existing
    // task must keep its original identity, never synthesize another create.
    public static function confirmBuilds(Service $service, array $snapshot, int $generation, int $admin,
        ?string $binding, ?string $confirmation): ?array
    {
        $rows = array_values(array_filter($service->pending_members ?? [],
            static fn ($row) => !isset($row['first_task_id']) && !isset($row['retry_after_task'])));
        if (!$rows) {
            if ($confirmation !== null) throw new CloudException('config_changed');
            return null;
        }
        $expires = $confirmation === null ? now()->timestamp + 120 : (int) explode('.', $confirmation, 2)[0];
        $token = $expires.'.'.self::seal(['purpose'=>'pending_builds','service'=>$service->id,'admin'=>$admin,
            'generation'=>$generation,'binding'=>$binding,'expires'=>$expires,'pending'=>$service->pending_members,
            'context'=>app(MachineFailoverServiceRegistry::class)->fingerprint($snapshot)]);
        if ($confirmation === null) {
            $set = $snapshot['member_dns_scope']['saved_set'] ?? $snapshot['dns_sets'][0] ?? null;
            return ['confirmation'=>$token,'hostname'=>$set['hostname'] ?? null,'ttl'=>$set['ttl'] ?? null,
                'dns_mode'=>$binding ? 'managed' : ($set ? 'inventory' : 'none'),
                'machine_id'=>$rows[0]['policy']['machine_id'],
                'templates'=>array_map(static fn ($row) => array_intersect_key($row['policy'],
                    array_flip(['name','machine_id','provider','region','size','image','credential_group_id'])), $rows)];
        }
        if ($expires <= now()->timestamp || !hash_equals($token,$confirmation)) throw new CloudException('first_review_expired');
        return null;
    }

    public static function resolve(Service $service, array $entry,object $auto): array
    {
        if ((self::entry($service)['id'] ?? null) !== $entry['id'] || self::pendingDns($service->id))
            throw new CloudException('binding_incomplete');
        [$member,$policy] = self::review($service,$entry,(int)$auto->admin_id,$auto->binding_id,(string)$auto->context_hash);
        if ($auto->binding_id && app()->runningInConsole()) {
            app(MachineFailoverManagedDns::class)->assertAutomaticRebind($service->id,$entry['rebind'],$auto);
        }
        return [$member,$policy];
    }

    /** Verify the frozen scope without requiring (or granting) a running worker. */
    public static function review(Service $service, array $entry, int $admin, ?string $bindingId, ?string $autoHash = null): array
    {
        $proof = $entry['rebind'];
        $registry = app(MachineFailoverServiceRegistry::class);
        $snapshot = $registry->snapshot($service->id,$service->revision);
        $hash = $registry->fingerprint($snapshot);
        self::verify($proof,$admin,$hash,$bindingId);
        // Single reservations saved before batch support have the original signed scope only.
        if (isset($proof['plan_hash']) && !hash_equals($proof['plan_hash'],
            MachineFailoverHandoverEvidence::hash([$entry['dns'],$entry['policy']]))) throw new CloudException('config_changed');
        $member = Member::where('service_id',$service->id)->where('enabled',true)->findOrFail($proof['member']);
        $policy = Policy::findOrFail($proof['policy']);
        $machine = ServerMachine::findOrFail($policy->machine_id);
        $prior = Instance::findOrFail($proof['previous']);
        $receipt = $prior->verification['rebind'] ?? [];
        if (($autoHash !== null && $autoHash !== $hash) || $entry['id'] !== $proof['id'] || $policy->slot !== MachineFailoverPendingSource::slot($entry)
            || $member->machine_id !== $policy->machine_id || $member->policy_id !== $policy->id
            || $member->policy_revision !== $entry['revision'] || $policy->revision !== $entry['revision']
            || $prior->status !== 'detached' || $prior->active_policy_id || ($receipt['to_policy_id'] ?? null) !== $policy->id
            || ($receipt['service_id'] ?? null) !== $service->id || ($receipt['member_id'] ?? null) !== $member->id
            || !$machine->is_active || !$machine->token || !hash_equals($policy->machine_authority,hash('sha256',$machine->token))
            || !MachineIntentJson::same(self::template($policy),$entry['policy']) || Instance::where('policy_id',$policy->id)->exists()
            || ($entry['dns']['digest'] ?? null) !== $proof['digest']) throw new CloudException('initial_source_scope_changed');
        if ($proof['standalone_first'] ?? false) {
            self::reviewStandalone($service,$entry,$policy,$prior,$snapshot);
            if (self::dedicatedChannel($machine->id)) throw new CloudException('machine_in_use');
            if (!isset($entry['first_task_id']) && $machine->last_seen_at >= time()-300)
                throw new CloudException('target_not_empty');
        }
        if ($proof['binding']) {
            $managed = app(MachineFailoverManagedDns::class);
            // HTTP callbacks can verify an existing receipt; only the worker can initiate a write.
            $binding = $managed->find($service->id);
            if (!$binding || $binding->id !== $proof['binding'] || $binding->admin_id !== $proof['admin']
                || MachineFailoverManagedDns::bindingDigest($binding) !== $proof['digest']) throw new CloudException('managed_dns_scope_changed');
        }
        return [$member,$policy,$prior];
    }

    public static function ready(Member $member,Instance $owner,Task $task,array $proof): bool
    {
        return $proof['member'] === $member->id && $proof['policy'] === $owner->policy_id
            && ($task->payload['pending_source']['id'] ?? null) === $proof['id']
            && self::acceptedFirst($member,$owner,$task);
    }

    private static function acceptedFirst(Member $member, Instance $owner, Task $task): bool
    {
        $pin = $task->payload['pending_source'] ?? [];
        return $owner->task_id === $task->id && is_string($pin['id'] ?? null) && $pin['id'] !== ''
            && ($pin['service'] ?? null) === $member->service_id
            && $task->slot === MachineFailoverPendingSource::slot($pin) && $task->machine_id === $member->machine_id
            && $task->installation_id === $owner->installation_id && $task->status === 'accepted' && $task->dispatched_at
            && $task->bootstrap_state === 'succeeded' && $owner->resource_id === ($task->evidence['first_resource_id'] ?? null)
            && MachineFailoverMemberDns::accepted($task->evidence ?? [],(int)$task->dispatched_at,(int)$task->finished_at);
    }

    /** A first build may be a new member or the original member moving to an empty machine. */
    public static function firstReportSince(Member $member, Instance $owner, Task $task): ?int
    {
        $pin = $task->payload['pending_source'] ?? [];
        if (array_key_exists('binding_dns',$owner->verification ?? []) || !is_array($pin)
            || array_key_exists('operation',$pin) || array_key_exists('member',$pin)) return null;
        // A missing managed receipt must not fall through to ordinary auto-enrollment.
        $prior = Instance::query()->useWritePdo()->where('status','detached')->whereNull('active_policy_id')
            ->where('verification->rebind->to_policy_id',$member->policy_id)->limit(2)->get(['policy_id','verification']);
        if ($prior->isEmpty()) return $member->auto_joined_at;
        if ($prior->count() !== 1 || !$member->enabled || $member->auto_joined_at !== null || $owner->status !== 'active'
            || $owner->active_policy_id !== $member->policy_id || $owner->policy_id !== $member->policy_id
            || $owner->policy_revision !== $member->policy_revision || !$owner->resource_id
            || ($pin['revision'] ?? null) !== $owner->policy_revision
            || !self::acceptedFirst($member,$owner,$task) || $task->bootstrap_at < $task->dispatched_at
            || $task->bootstrap_at > $task->finished_at) return null;

        $ipv4 = array_filter($task->public_ips ?? [], static fn ($ip) =>
            is_string($ip) && !str_contains($ip,':') && MachineEntryProbe::publicIp($ip) === $ip);
        if (array_values($ipv4) !== [$owner->ip]) return null;

        $policy = Policy::query()->useWritePdo()->find($member->policy_id);
        if (!$policy || $policy->machine_id !== $member->machine_id || $policy->revision !== $member->policy_revision
            || $policy->slot !== $task->slot || $policy->machine_authority !== $task->machine_authority
            || !$policy->credential_group_id || $policy->account_id || $policy->dns_scope || $policy->dns_credential_id || $policy->dns_hostname
            || ($pin['template'] ?? null) !== hash('sha256', MachineIntentJson::encode(self::template($policy)))) return null;

        // Verify the exact switch, without needing the former machine to still exist.
        $receipt = $prior->first()->verification['rebind'] ?? [];
        if (($receipt['to_policy_id'] ?? null) !== $policy->id || ($receipt['service_id'] ?? null) !== $member->service_id
            || ($receipt['member_id'] ?? null) !== $member->id) return null;
        $old = Policy::query()->useWritePdo()->find($prior->first()->policy_id);
        return $old && $old->machine_id !== $policy->machine_id && self::legacySource($old) ? $task->finished_at : null;
    }

    public static function reportSince(Member $member, Instance $owner, Task $task): ?int
    {
        $plan = $owner->verification['binding_dns'] ?? [];
        $proof = $plan['rebind'] ?? null;
        if (!is_array($proof) || !is_int($plan['admin'] ?? null) || !is_string($plan['context'] ?? null)
            || !is_string($plan['binding'] ?? null) || !is_string($plan['digest'] ?? null)
            || ($proof['digest'] ?? null) !== $plan['digest'] || !$task->finished_at) return null;
        try {
            self::verify($proof, $plan['admin'], $plan['context'], $plan['binding']);
        } catch (CloudException) { return null; }
        if (!self::ready($member, $owner, $task, $proof)) return null;
        if ($owner->status === 'dns_pending') return $task->finished_at;
        $verified = $plan['verified_at'] ?? null;
        return is_int($verified) && $verified >= $task->finished_at ? $verified : null;
    }

    public static function pendingDns(int $service): ?Instance
    {
        return Instance::where('status','dns_pending')->whereIn('policy_id',Member::where('service_id',$service)->select('policy_id'))->first();
    }

    public static function publish(Instance $owner,object $auto): void
    {
        $plan = $owner->verification['binding_dns'];
        $proof = $plan['rebind'] ?? throw new CloudException('binding_incomplete');
        $check = function () use ($owner,$auto,$proof) {
            $service = Service::lockForUpdate()->findOrFail($auto->service_id);
            $current = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service->id)->lockForUpdate()->first();
            if (!$current?->enabled || $current->generation !== $auto->generation || $current->service_revision !== $service->revision
                || $current->binding_id !== $auto->binding_id || $current->admin_id !== $auto->admin_id
                || $current->context_hash !== $auto->context_hash) throw new CloudException('config_changed');
            app(MachineFailoverServiceRegistry::class)->actor((int)$auto->admin_id);
            $member = Member::where('service_id',$service->id)->where('enabled',true)->lockForUpdate()->findOrFail($proof['member']);
            $policy = Policy::lockForUpdate()->findOrFail($member->policy_id);
            $currentOwner = Instance::where('policy_id',$policy->id)->lockForUpdate()->findOrFail($owner->id);
            if ($currentOwner->policy_revision !== $policy->revision || $member->policy_revision !== $policy->revision
                || $member->machine_id !== $policy->machine_id || $member->auto_task_id || $member->credential_wait_task_id
                || ($currentOwner->verification['binding_dns']['rebind'] ?? null) !== $proof) throw new CloudException('config_changed');
            return [$member,$policy,$currentOwner];
        };
        app(MachineMemberBindingDns::class)->sync(['service_id'=>(int)$auto->service_id,
            'expected_revision'=>(int)$auto->service_revision,'confirmation'=>$plan['preview']['confirmation']],(int)$auto->admin_id,$check,$auto);
    }
}
