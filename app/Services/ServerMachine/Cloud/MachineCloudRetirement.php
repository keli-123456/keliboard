<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Models\MachineCloudTask;
use App\Models\MachineDnsBinding;
use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverAttempt;
use App\Models\MachineFailoverDnsRun;
use App\Models\MachineFailoverDnsSet;
use App\Models\MachineFailoverHandoverGrant;
use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverPolicy;
use App\Models\MachineOwnedDns;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use App\Services\Node\NodeAddressSource;
use App\Services\Node\NodeMachineBinding;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetExecution;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class MachineCloudRetirement
{
    private static function addresses(array $ips): array
    {
        $sorted = [];
        foreach ($ips as $ip) {
            $value = MachineEntryProbe::publicIp($ip);
            if (!$value) throw new CloudException('identity_changed');
            $sorted[] = inet_ntop(inet_pton($value));
        }
        if (!$sorted) throw new CloudException('identity_changed');
        sort($sorted);
        return $sorted;
    }

    public static function pin(Resource $r, Account $a): string
    {
        return hash('sha256', json_encode([$a->id, $a->revision, $r->revision, $r->provider, $r->external_id, $r->provider_created_at,
            $r->label, $r->region, $r->size, self::addresses($r->public_ips ?? [])], JSON_THROW_ON_ERROR));
    }

    // A retained row or DNS hold alone never authorizes retirement.
    public function switchedSource(Resource $r, Account $a): ?array
    {
        $old = MachineOwnedInstance::query()->where('resource_id', $r->id)->whereNull('active_policy_id')->where('status','retained')->first();
        if (!$old || !$r->machine_id || !$r->dns_hold || $r->active_task_id || $r->armed || $r->auto_boot
            || $r->cleanup_state || $r->cleanup_archived_at || $r->cleanup_meta) return null;
        $policy = MachineFailoverPolicy::query()->find($old->policy_id);
        $new = MachineOwnedInstance::query()->where('active_policy_id', $old->policy_id)->where('status','active')->first();
        if (!$policy || $policy->machine_id !== $r->machine_id || !$new || $new->policy_id !== $policy->id
            || $new->id === $old->id || !is_string($new->installation_id) || $old->installation_id === $new->installation_id) return null;
        $task = MachineProvisionTask::query()->find($new->task_id);
        if (!$task || $new->resource_id === $r->id || $task->external_id === $r->external_id
            || $task->machine_id !== $r->machine_id || $task->installation_id !== $new->installation_id) return null;
        $child = MachineFailoverChildReplacement::is($task->payload['pending_source'] ?? []);
        if ($child) {
            $receipt = MachineChildRetirement::currentPublication($task, $new);
            if (!$receipt) return null;
        } else {
            $attempt = MachineFailoverAttempt::query()->where('task_id', $new->task_id)->where('status','completed')->first();
            $receipt = $attempt?->payload['native_completion'] ?? [];
            if (!$attempt || !app(MachineNativeDnsAdmission::class)->completionCurrent($attempt, $task)) return null;
        }
        $retired = $this->retirementFor($old, $new, $receipt, $child);
        if (!$retired) return null;
        $pin = $child ? $retired['source'] : $retired['retired_source'];
        if ($child && $retired['pin'] !== self::pin($r, $a)) return null;
        $ips = self::addresses($r->public_ips ?? []);
        $oldTask = MachineProvisionTask::query()->find($old->task_id);
        if (!$oldTask || $old->only(array_keys($pin['instance'])) !== $pin['instance']
            || $oldTask->only(array_keys($pin['task'])) !== $pin['task'] || $old->installation_id !== $r->installation_id
            || ($pin['instance']['id'] ?? null) !== $old->id || ($pin['instance']['resource_id'] ?? null) !== $r->id
            || ($pin['instance']['task_id'] ?? null) !== $oldTask->id || ($pin['instance']['installation_id'] ?? null) !== $r->installation_id
            || ($pin['task']['machine_id'] ?? null) !== $r->machine_id || ($pin['task']['machine_authority'] ?? null) !== $r->machine_authority
            || ($pin['task']['external_id'] ?? null) !== $r->external_id || ($pin['task']['account_id'] ?? null) !== $a->id
            || ($pin['task']['account_revision'] ?? null) !== $a->revision || ($pin['provider'] ?? null) !== $r->provider
            || ($pin['task']['provider_created_at'] ?? null) !== $r->provider_created_at || self::addresses($oldTask->public_ips ?? []) !== $ips
            || array_intersect($ips, self::addresses($task->public_ips ?? [])) || MachineOwnedDns::query()->where('active_instance_id', $old->id)->exists()) return null;
        if (Schema::hasTable(NodeAddressSource::TABLE) && DB::table(NodeAddressSource::TABLE)->useWritePdo()
            ->where('machine_id', $policy->machine_id)->where('installation_id', $old->installation_id)->exists()) return null;
        $summary = function () use ($policy, $new, $receipt, $child) {
            if (!MachineFailoverAgentOnly::unbound($policy->machine_id)) {
                $sets = $child ? [$receipt['scope']['set']] : array_keys($receipt['runs']);
                if (!$this->boundSuccessor($policy, $new, $sets)) return null;
            }
            return app(MachineFailoverObserver::class)->summary($policy, now()->timestamp);
        };
        $read = fn () => MachineFailoverAcceptedReports::forMonitoring($policy->id, $summary);
        $health = class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::withEvidence($read) : $read();
        if (!$health) return null;
        if (!$health['evidence_current'] || ($health['probe']['state'] ?? '') !== 'healthy'
            || ($health['probe']['installation_id'] ?? null) !== $new->installation_id || ($health['probe']['valid_until'] ?? 0) <= now()->timestamp) return null;
        $resourcePin = self::pin($r, $a);
        return ['pin' => $resourcePin, 'owner_seal' => self::ownerSeal($old, $resourcePin), 'completed_at' => $retired['completed_at'],
            'published_at' => $receipt['completed_at'], 'policy_id' => $old->policy_id]
            + ($child ? ['child' => $receipt] : ['runs' => $receipt['runs']]);
    }

    // Rechecked immediately before deletion. A healthy sibling on the same panel
    // machine is not evidence that the successor serves the bound nodes.
    private function boundSuccessor(MachineFailoverPolicy $policy, MachineOwnedInstance $new, array $sets): bool
    {
        $nodes = NodeMachineBinding::query($policy->machine_id)->orderBy('id')->get();
        if ($nodes->isEmpty() || !$sets) return false;
        $hosts = MachineFailoverDnsSet::query()->whereIn('id', $sets)->pluck('hostname', 'id');
        if ($hosts->count() !== count($sets)) return false;
        $entries = MachineEntryDomainNodes::hostnames($nodes->modelKeys());
        foreach ($nodes as $node) {
            if (!$node->enabled || NodeMachineBinding::machineIds($node) !== [$policy->machine_id]) return false;
            $source = NodeAddressSource::current($node->id);
            if ($source['mode'] === 'service' && $hosts->has($source['set_id'])
                && ($entries[$node->id] ?? null) === $hosts[$source['set_id']]) continue;
            if ($source['mode'] !== 'custom' || !$hosts->containsStrict(strtolower(rtrim((string)$node->host, '.')))) return false;
        }
        try {
            $evidence = app(MachineAcceptanceEvidence::class)->capture($new, $policy);
        } catch (CloudException) {
            return false;
        }
        return array_column($evidence['nodes'], 'id') === $nodes->modelKeys();
    }

    // Each handover owns a separate grace period. Follow authenticated links back from
    // the healthy head, never infer succession from timestamps or a retained row alone.
    private function retirementFor(MachineOwnedInstance $old, MachineOwnedInstance $head, array $receipt, bool $child): ?array
    {
        $seen = [$head->id => true];
        $until = now()->timestamp + 3;
        while (true) {
            $pin = $receipt[$child ? 'source' : 'retired_source'] ?? [];
            $id = $pin['instance']['id'] ?? null;
            $at = $receipt['completed_at'] ?? null;
            if (!$id || isset($seen[$id]) || !is_int($at) || $at <= 0 || $at > $until
                || ($pin['instance']['policy_id'] ?? null) !== $old->policy_id || empty($pin['task']['id'])) return null;
            if ($id === $old->id) {
                if ($child) {
                    if ($at + $receipt['scope']['ttl'] > now()->timestamp && count($seen) > 1) return null;
                } elseif (count($seen) > 1) {
                    foreach ($receipt['runs'] as $link) {
                        $run = MachineFailoverDnsRun::query()->findOrFail($link['id']);
                        foreach ($run->payload['plan']['actions'] as $action)
                            if ($at + (int)($action['before']['ttl'] ?? 0) > now()->timestamp) return null;
                    }
                }
                return $receipt;
            }
            $seen[$id] = true;
            $until = $at;
            $previous = MachineOwnedInstance::query()->whereNull('active_policy_id')->whereIn('status',['retained','absent'])->find($id);
            $task = $previous ? MachineProvisionTask::query()->find($previous->task_id) : null;
            if (!$task || $previous->only(array_keys($pin['instance'])) !== $pin['instance']
                || $task->only(array_keys($pin['task'])) !== $pin['task']) return null;
            // An absent middle link must have been closed by retirement, not manually detached.
            if ($previous->status === 'absent' && !$this->closedLink($previous, $task, $at)) return null;
            if ($child) {
                $receipt = MachineChildRetirement::completedLink($task, $pin, $receipt['scope']);
                if (!$receipt) return null;
            } else {
                $attempt = MachineFailoverAttempt::query()->where('task_id', $task->id)->where('status','completed')->first();
                if (!$attempt || !app(MachineNativeDnsAdmission::class)->completedLink($attempt, $task, $pin)) return null;
                $receipt = $attempt->payload['native_completion'];
            }
        }
    }

    private function closedLink(MachineOwnedInstance $instance, MachineProvisionTask $task, int $published): bool
    {
        $resource = Resource::query()->find($instance->resource_id);
        $meta = $resource?->cleanup_meta ?? [];
        $proof = $meta['retirement_receipt'] ?? [];
        return $resource?->cleanup_state === 'missing' && $resource->dns_hold
            && $resource->installation_id === $instance->installation_id && $resource->external_id === $task->external_id
            && $resource->account_id === $task->account_id && $resource->provider_created_at === $task->provider_created_at
            && ($proof['owner_id'] ?? null) === $instance->id && ($proof['task_id'] ?? null) === $task->id
            && ($proof['account_revision'] ?? null) === $task->account_revision
            && ($meta['missing_revision'] ?? null) === $task->account_revision
            && is_int($proof['sent_at'] ?? null) && $proof['sent_at'] === ($meta['sent_at'] ?? null)
            && is_int($proof['first_absence'] ?? null) && $proof['first_absence'] === ($meta['missing_at'] ?? null)
            && is_int($proof['second_absence'] ?? null) && $proof['sent_at'] >= $published
            && $proof['first_absence'] >= $proof['sent_at'] && $proof['second_absence'] >= $proof['first_absence'] + 3600
            && $proof['second_absence'] <= now()->timestamp;
    }

    private static function ownerSeal(MachineOwnedInstance $old, string $resourcePin): string
    {
        return MachineFailoverHandoverEvidence::hash([$resourcePin, $old->only([
            'id', 'revision', 'resource_id', 'task_id', 'installation_id', 'policy_id', 'policy_revision', 'ip',
        ])]);
    }

    // Called inside the absence transaction, never to authorize a cloud write.
    public function confirmedOwner(Resource $r, Account $a): ?MachineOwnedInstance
    {
        $m = $r->cleanup_meta;
        if (!is_int($m['sent_at'] ?? null) || !$r->dns_hold || $r->armed || $r->auto_boot || $r->active_task_id || !empty($m['keep'])
            || isset($m['retired_at']) || $r->account_id !== $a->id || $r->provider !== $a->provider) return null;
        $owners = MachineOwnedInstance::where('resource_id', $r->id)->lockForUpdate()->limit(2)->get();
        $old = $owners->first();
        if ($owners->count() !== 1 || $old->status !== 'retained' || $old->active_policy_id !== null
            || !$old->installation_id || $old->installation_id !== $r->installation_id
            || MachineOwnedDns::where('active_instance_id', $old->id)->exists()) return null;
        $original = MachineProvisionTask::query()->lockForUpdate()->find($old->task_id);
        if (!$original || $original->status !== 'accepted' || $original->account_id !== $a->id
            || $original->account_revision !== $a->revision || $original->external_id !== $r->external_id
            || !$original->provider_created_at || $original->provider_created_at !== $r->provider_created_at
            || $original->installation_id !== $old->installation_id || $original->machine_id !== $r->machine_id
            || !$original->machine_authority || $original->machine_authority !== $r->machine_authority
            || self::addresses($original->public_ips ?? []) !== self::addresses($r->public_ips ?? [])) return null;
        if (Schema::hasTable(NodeAddressSource::TABLE) && DB::table(NodeAddressSource::TABLE)
            ->where('machine_id', $r->machine_id)->where('installation_id', $old->installation_id)->exists()) return null;
        $beforeIntent = clone $r;
        $beforeIntent->revision = $r->revision - 1;
        $pin = self::pin($beforeIntent, $a);
        if (array_key_exists('owner_seal', $m)) {
            return $m['owner_seal'] === self::ownerSeal($old, $pin) ? $old : null;
        }

        // Older intents did not seal the owner. Require the exact predecessor in
        // the successor's completed handover; a retained row alone is not proof.
        $next = MachineOwnedInstance::where('active_policy_id', $old->policy_id)->where('status', 'active')->first();
        $task = $next ? MachineProvisionTask::find($next->task_id) : null;
        if (!$task || $task->status !== 'accepted' || $next->resource_id === $r->id) return null;
        if (MachineFailoverChildReplacement::is($task->payload['pending_source'] ?? [])) {
            $receipt = MachineChildRetirement::currentPublication($task, $next);
            if (($receipt['pin'] ?? null) !== $pin || ($receipt['task'] ?? null) !== $task->id
                || ($receipt['published']['target']['instance']['id'] ?? null) !== $next->id
                || ($task->evidence['replaced_source_id'] ?? null) !== $old->id) return null;
            $source = $receipt['source'] ?? [];
        } else {
            $attempt = MachineFailoverAttempt::where('task_id', $task->id)->where('status', 'completed')->first();
            if (!$attempt || !app(MachineNativeDnsAdmission::class)->completionCurrent($attempt, $task)) return null;
            $receipt = $attempt->payload['native_completion'];
            $source = $receipt['retired_source'] ?? [];
        }
        if (!is_int($receipt['completed_at'] ?? null) || $receipt['completed_at'] <= 0 || $receipt['completed_at'] > $m['sent_at']
            || ($source['provider'] ?? null) !== $r->provider
            || !MachineIntentJson::same(array_intersect_key($source, ['instance' => true, 'task' => true]),
                MachineNativeDnsAdmission::sourceIdentity($old, $original))) return null;
        return $old;
    }

    public function dispatch(Account $a, Resource $r, string $pin, ?array $native, callable $commitIntent): void
    {
        $id = $r->external_id;
        if ($a->provider === 'vultr' ? !Str::isUuid($id) : !preg_match('/^[1-9][0-9]{0,15}$/D', $id)) throw new CloudException('invalid_resource');
        if ($r->provider !== $a->provider || $r->account_id !== $a->id || $r->auto_boot || $r->armed || $r->active_task_id
            || !$pin || !hash_equals($pin, self::pin($r, $a))) throw new CloudException('identity_changed');
        $url = match ($a->provider) {
            'linode' => 'https://api.linode.com/v4/linode/instances/',
            'digitalocean' => 'https://api.digitalocean.com/v2/droplets/',
            'vultr' => 'https://api.vultr.com/v2/instances/',
            default => throw new CloudException('unsupported_provider'),
        };
        $this->checkWriters($r, $native);
        $deadline = microtime(true) + 10;
        $inventory = $this->dnsInventory();
        $this->checkDns(self::addresses($r->public_ips), $native, $inventory, $deadline);
        $exact = app(MachineCloudService::class)->provider($a)->instance($a, $id);
        $observed = clone $r; $observed->fill($exact);
        if (!hash_equals($pin, self::pin($observed, $a))) throw new CloudException('identity_changed');
        // Only local checks and the irreversible intent run under the registry
        // lock. withResource still serializes the provider identity until DELETE returns.
        app(MachineFailoverServiceRegistry::class)->tryRetirementCommit(function () use ($r, $native, $inventory, $deadline, $commitIntent) {
            $this->checkWriters($r, $native);
            if ($inventory !== $this->dnsInventory() || microtime(true) >= $deadline)
                throw new CloudException('dns_inventory_incomplete');
            $commitIntent();
        });
        // An unknown outcome is not retryable. Subsequent sweeps only read the exact identity.
        $response = app(CloudEgressTransport::class)->account($a, 'DELETE', $url . $id);
        if (!$response->successful()) throw new CloudException('cleanup_outcome_unknown');
    }

    private function checkWriters(Resource $r, ?array $native): void
    {
        $grants = MachineFailoverHandoverGrant::query()->whereNotNull('writer_slot');
        $runs = DB::table('v2_machine_failover_execution')->where('status','running');
        $writes = DB::table('v2_machine_failover_dns_run')->whereNotIn('status',['completed','cancelled','stopped','failed']);
        $transitions = DB::table('v2_machine_dns_transition')->whereNotIn('state',['verified','recovered','cancelled']);
        // Unbound/manual retirements have no proven scope: keep the global fence.
        if (isset($native['policy_id'])) {
            $services = MachineFailoverMember::query()->where('machine_id', $r->machine_id)
                ->orWhere('policy_id', $native['policy_id'])->pluck('service_id');
            if ($services->isEmpty()) throw new CloudException('identity_changed');
            $hosts = MachineFailoverDnsSet::query()->whereIn('service_id', $services)->pluck('hostname');
            $related = $services->merge(MachineFailoverDnsSet::query()->whereIn('hostname', $hosts)->pluck('service_id'));
            $members = MachineFailoverMember::query()->whereIn('service_id',$related)->get(['machine_id','policy_id']);
            // A legacy exclusive grant or an unverifiable scope is never "unrelated".
            foreach ((clone $grants)->get() as $grant) {
                if (!MachineFailoverPool::valid($grant) || $grant->writer_slot === 1
                    || $hosts->contains(strtolower(rtrim($grant->stop_receipt['pool']['hostname'], '.'))))
                    throw new CloudException('task_active');
            }
            foreach ([$grants, $runs, $writes] as $query)
                $query->where(fn ($q) => $q->whereIn('service_id', $related)->orWhereNull('service_id'));
            $transitions->where(function ($q) use ($members,$hosts,$r) {
                $instances = MachineOwnedInstance::query()->where('resource_id',$r->id)->select('id');
                $q->whereIn('from_instance_id',$instances)->orWhereIn('to_instance_id',$instances)
                    ->orWhereNotIn('dns_id', MachineOwnedDns::query()->whereNotIn('policy_id',$members->pluck('policy_id'))
                        ->whereNotIn('hostname',$hosts)->whereNotIn('ip',$r->public_ips)->select('id'));
            });
        }
        if ($grants->exists() || $runs->exists() || $writes->exists() || $transitions->exists()
            || MachineCloudTask::query()->where('resource_id', $r->id)->whereNotIn('status',MachineCloudTask::TERMINAL)->exists())
            throw new CloudException('task_active');
        foreach (MachineProvisionTask::query()->where('account_id', $r->account_id)->where(fn ($q) => $q
            ->whereNotIn('status',['accepted','failed','cancelled'])
            ->orWhere(fn ($q) => $q->whereNotNull('dispatched_at')->whereNull('external_id')))->cursor() as $task) {
            if (MachineManualCredentialRetry::proven($task)) continue;
            if (isset($members) && $task->machine_id && !$members->contains('machine_id',$task->machine_id) && $task->external_id
                && $task->external_id !== $r->external_id && $task->public_ips
                && !array_intersect(self::addresses($task->public_ips),self::addresses($r->public_ips))) continue;
            throw new CloudException('task_active');
        }
    }

    private function dnsInventory(): array
    {
        $columns = ['id', 'revision', 'credential_id', 'zone', 'hostname'];
        return [
            'sets' => MachineFailoverDnsSet::query()->useWritePdo()->orderBy('id')->get()->map->getAttributes()->all(),
            'bindings' => MachineDnsBinding::query()->useWritePdo()->orderBy('id')->get([...$columns, 'last_ip'])->toArray(),
            'owned' => MachineOwnedDns::query()->useWritePdo()->orderBy('id')->get([...$columns, 'credential_revision', 'ip'])->toArray(),
            'credentials' => MachineDnsCredential::query()->useWritePdo()->orderBy('id')->pluck('revision', 'id')->all(),
            'entries' => app(MachineEntryDomainChange::class)->retirementScopes(),
        ];
    }

    private function checkDns(array $ips, ?array $native, array $snapshot, float $deadline): void
    {
        $pending = $native['runs'] ?? [];
        $child = $native['child'] ?? null;
        $inventory = [];
        $read = function (array $scope) use ($ips, $snapshot, $deadline, &$inventory) {
            if (microtime(true) >= $deadline) throw new CloudException('dns_inventory_incomplete');
            $c = MachineDnsCredential::query()->useWritePdo()->findOrFail($scope['credential_id']);
            if (($snapshot['credentials'][$c->id] ?? null) !== $c->revision) throw new CloudException('dns_credential_changed');
            $key = MachineIntentJson::encode([$c->id,$c->revision,$scope['credential_revision'] ?? $c->revision,
                $scope['provider'] ?? $c->provider,$scope['zone'],$scope['hostname']]);
            if (isset($inventory[$key])) return $inventory[$key];
            $records = app(DnsProviderClient::class)->inspectRecordSet($c, $scope + ['provider' => $c->provider,
                'credential_revision' => $c->revision, 'ttl' => 600], $deadline);
            foreach ($records as $record) {
                $value = $record['content'];
                if (filter_var($value, FILTER_VALIDATE_IP)) $value = inet_ntop(inet_pton($value));
                if (in_array($value, $ips, true)) throw new CloudException('resource_in_use');
            }
            return $inventory[$key] = $records;
        };
        foreach ($snapshot['sets'] as $attributes) {
            $set = (new MachineFailoverDnsSet())->newFromBuilder($attributes);
            $records = $read($set->toArray());
            if ($child && $set->id === $child['scope']['set']) {
                if ($child['completed_at'] + $child['scope']['ttl'] > now()->timestamp) throw new CloudException('dns_propagation_pending');
                MachineChildRetirement::verifyDns($child, $set, $records);
                $child = null;
            }
            if (!isset($pending[$set->id])) continue;
            $run = MachineFailoverDnsRun::query()->findOrFail($pending[$set->id]['id']);
            if ($run->set_id !== $set->id || $run->service_id !== $set->service_id) throw new CloudException('config_changed');
            foreach ($run->payload['plan']['actions'] as $action) {
                if ($native['published_at'] + (int) ($action['before']['ttl'] ?? 0) > now()->timestamp)
                    throw new CloudException('dns_propagation_pending');
            }
            $this->verifyPublication($run,$set,$records);
            unset($pending[$set->id]);
        }
        if ($pending || $child) throw new CloudException('dns_inventory_incomplete');
        foreach ($snapshot['bindings'] as $binding) $read($binding);
        foreach ($snapshot['owned'] as $dns) $read($dns);
        foreach ($snapshot['entries'] as $entry) {
            $read($entry['wire']);
            if (isset($entry['target'])) $read($entry['target']);
        }
    }

    // The full inventory has already been checked for old addresses. A managed
    // receipt was sealed against the registered slot, not the provider remark.
    private function verifyPublication(MachineFailoverDnsRun $run, MachineFailoverDnsSet $set, array $records): void
    {
        $managed = app(MachineFailoverManagedDns::class);
        $binding = $managed->forRun($run->id);
        if ($binding) {
            $now = app(MachineFailoverDnsRegistry::class)->snapshot($set->id,$run->service_revision,$run->set_revision,native:true);
            $saved = $run->payload['snapshot'];
            if ($managed->find($set->service_id)?->id !== $binding->id
                || !MachineIntentJson::same($saved['set'],$now['set']) || !MachineIntentJson::same($saved['slots'],$now['slots'])
                || !MachineIntentJson::same($saved['service_context']['member_dns_scope'] ?? [],$now['service_context']['member_dns_scope'] ?? []))
                throw new CloudException('config_changed');
            MachineFailoverMemberDns::assertAnchorReady($now['service_context'],$binding->payload['pin']);
            $records = $managed->applyIdentity($binding,$now['set'],$records);
        } elseif ($run->set_revision !== $set->revision || isset($run->payload['snapshot']['service_context']['member_dns_scope'])) {
            throw new CloudException('config_changed');
        }
        app(MachineDnsRecordSetExecution::class)->verifyReadback($run, $records);
    }
}
