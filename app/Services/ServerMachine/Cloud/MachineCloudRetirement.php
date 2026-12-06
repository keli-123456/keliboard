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
use App\Models\MachineFailoverPolicy;
use App\Models\MachineOwnedDns;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use App\Services\ServerMachine\Dns\MachineDnsRecordSetExecution;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        if (!$old || !$r->machine_id || !MachineFailoverAgentOnly::unbound($r->machine_id)) return null;
        $policy = MachineFailoverPolicy::query()->find($old->policy_id);
        $new = MachineOwnedInstance::query()->where('active_policy_id', $old->policy_id)->where('status','active')->first();
        if (!$policy || !$new || $new->id === $old->id || !is_string($new->installation_id) || $old->installation_id === $new->installation_id) return null;
        $task = MachineProvisionTask::query()->find($new->task_id);
        if (!$task) return null;
        $child = MachineFailoverChildReplacement::is($task->payload['pending_source'] ?? []);
        if ($child) {
            $receipt = MachineChildRetirement::current($task, $new, $old, $r, $a);
            if (!$receipt) return null;
            $pin = $receipt['source'];
        } else {
            $attempt = MachineFailoverAttempt::query()->where('task_id', $new->task_id)->where('status','completed')->first();
            $receipt = $attempt?->payload['native_completion'] ?? [];
            $pin = $receipt['retired_source'] ?? [];
            if (!$pin || !app(MachineNativeDnsAdmission::class)->completionCurrent($attempt, $task)) return null;
        }
        $ips = self::addresses($r->public_ips ?? []);
        $oldTask = MachineProvisionTask::query()->find($old->task_id);
        if (!$oldTask || ($pin['instance']['id'] ?? null) !== $old->id || ($pin['instance']['resource_id'] ?? null) !== $r->id
            || ($pin['instance']['task_id'] ?? null) !== $oldTask->id || ($pin['instance']['installation_id'] ?? null) !== $r->installation_id
            || ($pin['task']['machine_id'] ?? null) !== $r->machine_id || ($pin['task']['machine_authority'] ?? null) !== $r->machine_authority
            || ($pin['task']['external_id'] ?? null) !== $r->external_id || ($pin['task']['account_id'] ?? null) !== $a->id
            || ($pin['task']['account_revision'] ?? null) !== $a->revision || ($pin['provider'] ?? null) !== $r->provider
            || ($pin['task']['provider_created_at'] ?? null) !== $r->provider_created_at || self::addresses($oldTask->public_ips ?? []) !== $ips
            || array_intersect($ips, self::addresses($task->public_ips ?? [])) || MachineOwnedDns::query()->where('active_instance_id', $old->id)->exists()) return null;
        $summary = fn () => app(MachineFailoverObserver::class)->summary($policy, now()->timestamp);
        if ($child) {
            $read = fn () => MachineFailoverAcceptedReports::forMonitoring($policy->id, $summary);
            $health = class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::withEvidence($read) : $read();
        } else $health = $summary();
        if (!$health['evidence_current'] || ($health['probe']['state'] ?? '') !== 'healthy'
            || ($health['probe']['installation_id'] ?? null) !== $new->installation_id || ($health['probe']['valid_until'] ?? 0) <= now()->timestamp) return null;
        return ['pin' => self::pin($r, $a), 'completed_at' => $receipt['completed_at']]
            + ($child ? ['child' => $receipt] : ['runs' => $receipt['runs']]);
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
        $this->checkWriters($r);
        $this->checkDns(self::addresses($r->public_ips), $native);
        $exact = app(MachineCloudService::class)->provider($a)->instance($a, $id);
        $observed = clone $r; $observed->fill($exact);
        if (!hash_equals($pin, self::pin($observed, $a))) throw new CloudException('identity_changed');
        $this->checkWriters($r);
        $commitIntent();
        // An unknown outcome is not retryable. Subsequent sweeps only read the exact identity.
        $response = Http::withToken($a->credentials['api_token'])->acceptJson()->withoutRedirecting()
            ->connectTimeout(3)->timeout(5)->delete($url . $id);
        if (!$response->successful()) throw new CloudException('cleanup_outcome_unknown');
    }

    private function checkWriters(Resource $r): void
    {
        if (MachineFailoverHandoverGrant::query()->whereNotNull('writer_slot')->exists()
            || DB::table('v2_machine_failover_execution')->where('status','running')->exists()
            || MachineCloudTask::query()->where('resource_id', $r->id)->whereNotIn('status',MachineCloudTask::TERMINAL)->exists()
            || MachineProvisionTask::query()->where('account_id', $r->account_id)->where(fn ($q) => $q
                ->whereNotIn('status',['accepted','failed','cancelled'])
                ->orWhere(fn ($q) => $q->whereNotNull('dispatched_at')->whereNull('external_id')))->exists()
            || DB::table('v2_machine_dns_transition')->whereNotIn('state',['verified','recovered','cancelled'])->exists()
            || DB::table('v2_machine_failover_dns_run')->whereNotIn('status',['completed','cancelled','stopped','failed'])->exists())
            throw new CloudException('task_active');
    }

    private function checkDns(array $ips, ?array $native): void
    {
        $deadline = microtime(true) + 10;
        $sets = MachineFailoverDnsSet::query()->cursor();
        $pending = $native['runs'] ?? [];
        $child = $native['child'] ?? null;
        $read = function (array $scope) use ($ips, $deadline) {
            if (microtime(true) >= $deadline) throw new CloudException('dns_inventory_incomplete');
            $c = MachineDnsCredential::query()->findOrFail($scope['credential_id']);
            $records = app(DnsProviderClient::class)->inspectRecordSet($c, $scope + ['provider' => $c->provider,
                'credential_revision' => $c->revision, 'ttl' => 600], $deadline);
            foreach ($records as $record) {
                $value = $record['content'];
                if (filter_var($value, FILTER_VALIDATE_IP)) $value = inet_ntop(inet_pton($value));
                if (in_array($value, $ips, true)) throw new CloudException('resource_in_use');
            }
            return $records;
        };
        foreach ($sets as $set) {
            $records = $read($set->toArray());
            if ($child && $set->id === $child['scope']['set']) {
                if ($child['completed_at'] + $child['scope']['ttl'] > now()->timestamp) throw new CloudException('dns_propagation_pending');
                MachineChildRetirement::verifyDns($child, $set, $records);
                $child = null;
            }
            if (!isset($pending[$set->id])) continue;
            $run = MachineFailoverDnsRun::query()->findOrFail($pending[$set->id]['id']);
            if ($run->set_id !== $set->id || $run->set_revision !== $set->revision) throw new CloudException('config_changed');
            foreach ($run->payload['plan']['actions'] as $action) {
                if ($native['completed_at'] + (int) ($action['before']['ttl'] ?? 0) > now()->timestamp)
                    throw new CloudException('dns_propagation_pending');
            }
            app(MachineDnsRecordSetExecution::class)->verifyReadback($run, $records);
            unset($pending[$set->id]);
        }
        if ($pending || $child) throw new CloudException('dns_inventory_incomplete');
        foreach (MachineDnsBinding::query()->cursor() as $binding) $read($binding->only(['credential_id','zone','hostname']));
        foreach (MachineOwnedDns::query()->cursor() as $dns) $read($dns->only(['credential_id','credential_revision','zone','hostname']));
    }
}
