<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverObservation as Observation;
use App\Models\MachineFailoverPolicy as Policy;
use App\Models\MachineFailoverService as Service;
use App\Services\Node\NodeMachineBinding;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MachineFailoverAttention
{
    public function __construct(private MachineFailoverServiceRegistry $services, private MachineFailoverServiceActivity $activity,
        private MachineFailoverObserver $observer) {}

    public function report(int $admin): array
    {
        $this->services->actor($admin);
        $now = now()->getTimestamp();
        $result = ['available' => $this->services->available(), 'checked_at' => $now, 'collection_unconfirmed' => false, 'items' => []];
        if (!$result['available']) return $result;
        $services = Service::query()->orderBy('id')->limit(50)->get(['id', 'name']);
        $members = Member::query()->whereIn('service_id', $services->modelKeys())->get(['id', 'service_id', 'machine_id', 'policy_id', 'policy_revision', 'enabled']);
        $policies = Policy::query()->whereIn('id', $members->where('enabled', true)->pluck('policy_id'))->get()->keyBy('id');
        $runs = $this->activity->overview($services->modelKeys());
        $nodes = $this->enabledMachines($members->where('enabled', true)->pluck('machine_id')->unique());
        $dns = Schema::hasTable('v2_machine_failover_dns_set') && Schema::hasTable('v2_machine_failover_dns_slot')
            ? DB::table('v2_machine_failover_dns_set as dns')->leftJoin('v2_machine_failover_dns_slot as slot', 'dns.id', '=', 'slot.set_id')
                ->whereIn('dns.service_id', $services->modelKeys())->select('dns.service_id', 'slot.member_id')->distinct()->get()
                ->groupBy('service_id')->map(fn ($slots) => $slots->pluck('member_id')->filter()->flip())
            : collect();
        $observations = $this->staleObservations($policies, $now);
        $byService = $members->groupBy('service_id');
        foreach ($services as $service) {
            $rows = $byService->get($service->id, collect());
            $enabled = $rows->where('enabled', true);
            $issues = $rows->isEmpty() ? ['members_missing'] : ($enabled->isEmpty() ? ['members_disabled'] : []);
            $run = $runs[$service->id] ?? null;
            $running = ($run['mode'] ?? null) === 'native' && in_array($run['status'], ['running', 'stopping'], true)
                ? $run['status'] : null;
            $interrupted = false;
            foreach ($enabled as $member) {
                $policy = $policies->get($member->policy_id);
                if (!$policy || $policy->revision !== $member->policy_revision || $policy->machine_id !== $member->machine_id) {
                    $issues[] = 'policy_changed';
                    continue;
                }
                $slots = $dns->get($service->id);
                $agentOnly = $slots?->has($member->id) && MachineFailoverWorkflow::configured() === MachineFailoverWorkflow::READINESS
                    && $nodes !== null && !$nodes->has($member->machine_id) && MachineFailoverAgentOnly::unbound($member->machine_id);
                if ($nodes !== null && !$nodes->has($member->machine_id) && !$agentOnly) $issues[] = 'nodes_missing';
                if ($slots !== null ? !$slots->has($member->id) : (!$policy->dns_hostname || !$policy->dns_credential_id))
                    $issues[] = 'dns_missing';
                $last = $observations->get($policy->id . ':' . $policy->revision);
                if (!$last) continue;
                try {
                    $read = fn () => MachineFailoverAcceptedReports::forMonitoring($policy->id, fn () => $this->observer->summary($policy, $now));
                    $summary = class_exists(MachineFailoverDomainState::class) ? MachineFailoverDomainState::withEvidence($read) : $read();
                    $probe = $summary['probe'] ?? [];
                    if (!($summary['collecting'] ?? false)) continue;
                    if (!($summary['available'] ?? false) || !in_array($probe['state'] ?? null, ['healthy', 'failed'], true)
                        || ($probe['valid_until'] ?? 0) <= $now || !is_int($probe['checked_at'] ?? null) || $probe['checked_at'] > $now
                        || !$last->installation_id || ($probe['context_key'] ?? null) !== $last->context_key
                        || ($probe['installation_id'] ?? null) !== $last->installation_id) {
                        $result['collection_unconfirmed'] = true;
                        continue;
                    }
                    // Allow normal lag between receiving a probe and persisting its observation.
                    $grace = max(60, $last->valid_until - $last->checked_at);
                    if (!($summary['evidence_current'] ?? false) && $probe['checked_at'] > $last->checked_at && $now - $last->observed_at >= $grace)
                        $interrupted = true;
                } catch (\Throwable) {
                    $result['collection_unconfirmed'] = true;
                }
            }
            if ($running || $interrupted || $issues) $result['items'][] = ['id' => $service->id, 'name' => $service->name,
                'running' => $running, 'collection_interrupted' => $interrupted, 'configuration' => array_values(array_unique($issues))];
        }
        return $result;
    }

    private function enabledMachines(Collection $ids): ?Collection
    {
        if (!Schema::hasTable('v2_server')) return null;
        $direct = DB::table('v2_server')->where('enabled', true)->whereIn('machine_id', $ids)->distinct()->pluck('machine_id');
        if (NodeMachineBinding::available()) {
            $direct = $direct->merge(DB::table('v2_server_machine_binding as binding')->join('v2_server as node', 'binding.server_id', '=', 'node.id')
                ->where('node.enabled', true)->whereIn('binding.machine_id', $ids)->distinct()->pluck('binding.machine_id'));
        }
        return $direct->flip();
    }

    private function staleObservations(Collection $policies, int $now): Collection
    {
        if ($policies->isEmpty() || !Schema::hasTable('v2_machine_failover_observation')) return collect();
        $latest = Observation::query()->whereIn('policy_id', $policies->keys())->groupBy('policy_id', 'policy_revision')->selectRaw('MAX(id)');
        return Observation::query()->whereIn('id', $latest)->whereIn('state', ['healthy', 'failed'])->where('valid_until', '<', $now)
            ->where('observed_at', '<=', $now - 60)->get(['policy_id', 'policy_revision', 'installation_id', 'context_key', 'checked_at', 'valid_until', 'observed_at'])
            ->keyBy(fn ($row) => $row->policy_id . ':' . $row->policy_revision);
    }
}
