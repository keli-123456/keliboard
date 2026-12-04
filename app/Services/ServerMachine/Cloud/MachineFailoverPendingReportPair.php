<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverService;
use App\Models\MachineProvisionTask as Task;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\Schema;

/** Evidence for one bound first instance, never authority over the existing sibling. */
final class MachineFailoverPendingReportPair
{
    private function __construct(private Task $task, private array $ids, private string $ip, private array $pin) {}

    public static function current(ServerMachine $machine, array $ids): ?self
    {
        if (count($ids) < 2 || !MachineFailoverOperatorPermit::enabled() || !$machine->is_active
            || !Schema::hasColumn('v2_machine_failover_service', 'pending_members')) return null;
        $services = MachineFailoverMember::query()->useWritePdo()->where('machine_id', $machine->id)->distinct()->pluck('service_id');
        if ($services->count() !== 1) return null;
        $service = MachineFailoverService::query()->useWritePdo()->find($services->first());
        $bound = array_column($service?->pending_members ?? [], 'first_task_id');
        if (!$bound) return null;
        $tasks = Task::query()->useWritePdo()->whereIn('id', $bound)->where('machine_id', $machine->id)->whereIn('installation_id', $ids)->limit(2)->get();
        if ($tasks->count() !== 1) return null;
        $t = $tasks->first(); $pin = $t->payload['pending_source'] ?? [];
        if (($pin['service'] ?? null) !== $service->id || !$t->external_id || !$t->provider_created_at || !$t->dispatched_at
            || $t->bootstrap_state !== 'succeeded' || $t->bootstrap_at < $t->dispatched_at
            || !hash_equals(hash('sha256', (string) $machine->token), (string) $t->machine_authority)
            || !(($t->deadline_at > time() && in_array($t->status, ['waiting_provider','waiting_initialization','waiting_agent',
                'waiting_node_reports','waiting_ipv4_probe','awaiting_acceptance'], true)) || MachineFailoverPendingSource::reviewActive($t, $pin))) return null;
        try {
            app(MachineFailoverPendingSource::class)->assertTask($t, $pin);
            $peer = app(MachineInstanceOwnership::class)->siblings($machine, null, $service->id)->filter(fn ($i) =>
                (($i->status === 'active' && $i->active_policy_id === $i->policy_id) || $i->status === 'retained') && $i->resource_id
                && $i->installation_id !== $t->installation_id && in_array($i->installation_id, $ids, true));
        } catch (CloudException) { return null; }
        $ips = array_values(array_filter($t->public_ips ?? [], fn ($ip) => MachineEntryProbe::publicIp($ip) === $ip && !str_contains($ip, ':')));
        if ($peer->count() !== count($ids)-1 || array_diff($ids, [$t->installation_id], $peer->pluck('installation_id')->all())
            || $peer->pluck('ip')->unique()->count() !== $peer->count() || count($ips) !== 1 || $peer->contains('ip',$ips[0])) return null;
        return new self($t, $ids, $ips[0], $pin);
    }

    public function matches(array $ids): bool
    {
        return count($ids) === count($this->ids) && !array_diff($this->ids, $ids);
    }

    public function allowsWorker(): bool
    {
        return MachineFailoverOperatorPermit::current()?->allowsPending($this->pin) === true;
    }

    public function reporter(): string { return $this->task->installation_id; }

    public function sameTask(self $other): bool
    {
        return $this->task->id === $other->task->id && $this->reporter() === $other->reporter()
            && $this->task->external_id === $other->task->external_id && $this->ip === $other->ip && $this->pin === $other->pin;
    }

    public function reports(array $rows): array
    {
        return self::candidateReport($this->task,$this->ip,$rows);
    }

    public static function candidateReport(Task $task, string $ip, array $rows): array
    {
        $id = $task->installation_id; $r = $rows[$id] ?? []; $v = $r['runtime'] ?? [];
        if (($r['installation_id'] ?? null) !== $id || ($r['at'] ?? 0) <= $task->dispatched_at || $r['at'] > time() + 3
            || !in_array($ip, array_column(array_filter($r['ips'] ?? [], fn ($i) => ($i['observed'] ?? null) === false), 'ip'), true)
            || !preg_match('/^[a-f0-9]{64}$/D', $v['binary_sha256'] ?? '') || !is_string($v['version'] ?? null)) return [];
        $release = ServerMachineRelease::query()->useWritePdo()->where('status', ServerMachineRelease::STATUS_ACTIVE)->where('component','kelinode-rs')
            ->where('platform','linux-x86_64')->where('binary_sha256',$v['binary_sha256'])->where('version',$v['version'])->exists();
        return $release ? [$id => $r] : [];
    }
}
