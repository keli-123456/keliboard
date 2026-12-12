<?php

namespace App\Services\RiskCenter;

use App\Models\User;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Ipv4Observation
{
    public const B = 'v2_risk_observer', R = 'v2_risk_observer_round', D = 'v2_risk_observer_delivery';
    public const G = 'v2_risk_observer_gap';
    public const CONTROL_SECONDS = 60, NORMAL_SECONDS = 86400;
    // The pinned collector reads these tables without loading the Web-only node editors.
    private const CF_ENTRIES = 'v2_node_cf_entry', REPORT_ADDRESSES = 'v2_node_report_address';

    public static function supported(): bool { return Schema::hasTable(self::B); }

    public static function auditReady(): bool
    {
        return Schema::hasColumn(self::D,'renewed_online_at') && Schema::hasColumn(self::R,'ready_at')
            && Schema::hasColumn(self::B,'enabled_at');
    }

    public static function reviewOnlyEpisode(int $machine, ?string $ref, int $at): bool
    {
        if (!self::supported()) return false;
        $bindings = DB::table(self::B)->useWritePdo()->where('machine_id',$machine);
        if (!(clone $bindings)->exists()) return false;
        $audit = self::auditReady();
        $history = DB::table(self::R.' as r')->useWritePdo()->whereIn('observer_id',(clone $bindings)->select('id'))
            ->where('opened_at','<=',$at)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at','>',$at))
            ->when($audit, fn ($q) => $q->whereNotExists(fn ($g) => $g->selectRaw('1')->from(self::G.' as g')
                ->whereColumn('g.round_id','r.id')->where('g.reason','pause')->where('g.started_at','<=',$at)
                ->where(fn ($w) => $w->whereNull('g.resumed_at')->orWhere('g.resumed_at','>',$at))))
            ->pluck('installation_id');
        if ($audit) $bindings->where(fn ($q) => $q->whereNull('enabled_at')->orWhere('enabled_at','<=',$at));
        $active = DB::table('v2_machine_owned_instance')->useWritePdo()->whereIn('active_policy_id',
            $bindings->where('enabled',true)->select('policy_id'))->where('status','active')->pluck('installation_id');
        foreach ($history->merge($active)->unique() as $install) {
            if (!$ref || hash_equals(\App\Services\ServerMachine\MachineRiskActivity::installationRef($machine,$install),$ref)) return true;
        }
        return false;
    }

    // Both assignment and receipts are scoped to a round; changing credentials does not change the cohort.
    public static function selected(string $seed, int $user): bool
    {
        return (ord(hash_hmac('sha256', (string) $user, $seed, true)[0]) & 1) === 0;
    }

    public static function candidates()
    {
        return DB::table('v2_machine_failover_member as m')
            ->join('v2_machine_failover_policy as p','p.id','=','m.policy_id')
            ->join('v2_machine_failover_service as s','s.id','=','m.service_id')
            ->join('v2_server as n','n.machine_id','=','m.machine_id')
            ->whereColumn('p.machine_id','m.machine_id')->whereColumn('p.revision','m.policy_revision')
            ->where('m.enabled',true)->where('n.enabled',true)->where('n.show',false)
            ->whereNull('p.dns_credential_id')
            ->when(Schema::hasTable(self::CF_ENTRIES), fn ($q) =>
                $q->whereNotExists(fn ($bound) => $bound->selectRaw('1')->from(self::CF_ENTRIES.' as cf')->whereColumn('cf.node_id','n.id')))
            ->when(Schema::hasTable(self::REPORT_ADDRESSES), fn ($q) =>
                $q->whereNotExists(fn ($bound) => $bound->selectRaw('1')->from(self::REPORT_ADDRESSES.' as ra')->whereColumn('ra.node_id','n.id')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_machine_failover_dns_set as ds')->whereColumn('ds.service_id','s.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_node_entry_domain as ed')->whereColumn('ed.node_id','n.id'));
    }

    public static function configure(int $node, int $member, bool $enabled): void
    {
        DB::transaction(function () use ($node,$member,$enabled) {
            $binding = DB::table(self::B)->where('node_id',$node)->lockForUpdate()->first();
            abort_if($binding && (int)$binding->member_id !== $member,409,'该节点已关联其他成员');
            if ($enabled) {
                $pair = self::candidates()->where('m.id',$member)->where('n.id',$node)
                    ->lockForUpdate()->first(['m.service_id','m.policy_id','m.machine_id']);
                abort_unless($pair,422,'需要同机隐藏节点和无 DNS 的有效服务成员');
                if (!$binding) {
                    abort_if(DB::table(self::B)->where('member_id',$member)->exists(),409,'成员已被指定');
                    DB::table(self::B)->insert((array)$pair + ['node_id'=>$node,'member_id'=>$member,'enabled'=>true,'enabled_at'=>now()->timestamp]);
                    return;
                }
                abort_unless((int)$pair->policy_id === (int)$binding->policy_id && (int)$pair->service_id === (int)$binding->service_id
                    && (int)$pair->machine_id === (int)$binding->machine_id,409,'成员归属已变化');
            }
            if (!$binding || (bool)$binding->enabled === $enabled) return;
            $now = now()->timestamp;
            if (!$enabled && $binding->round_id) {
                DB::table(self::G)->insert(['round_id'=>$binding->round_id,'reason'=>'pause','started_at'=>$now]);
            }
            DB::table(self::R)->where('observer_id',$binding->id)->whereNull('ended_at')->update(['ended_at'=>$now]);
            DB::table(self::B)->where('id',$binding->id)->update([
                'enabled'=>$enabled,'enabled_at'=>$enabled ? $now : null,'round_id'=>null,'context'=>null,'last_check'=>null,
                'state'=>'waiting','baseline'=>null,'first_failure'=>null,'failures'=>0,'valid_until'=>null]);
        });
    }

    private static function active($q)
    {
        return $q->join('v2_machine_owned_instance as i','i.active_policy_id','=','p.id')
            ->join('v2_machine_provision_task as task','task.id','=','i.task_id')
            ->whereColumn('i.policy_id','p.id')->whereColumn('task.machine_id','p.machine_id')
            ->whereColumn('task.installation_id','i.installation_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_server as public_node')->where('public_node.show',true)->whereColumn('public_node.host','i.ip'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_machine_owned_instance as other_source')
                ->whereNotNull('other_source.active_policy_id')->whereColumn('other_source.ip','i.ip')->whereColumn('other_source.id','<>','i.id'))
            ->where('i.status','active')->where('task.status','accepted');
    }

    public static function offers(User $user): array
    {
        if (!$user->id || $user->banned || !DB::table(self::B)->useWritePdo()->where('enabled',true)->exists() || !self::auditReady()) return [];
        $rows = self::active(self::candidates())->useWritePdo()
            ->join(self::B.' as b','b.node_id','=','n.id')
            ->join(self::R.' as r','r.id','=','b.round_id')
            ->whereColumn('r.observer_id','b.id')->whereColumn('b.member_id','m.id')->whereColumn('b.policy_id','p.id')
            ->whereColumn('b.machine_id','n.machine_id')->whereColumn('b.service_id','s.id')
            ->whereColumn('r.instance_id','i.id')->whereColumn('r.installation_id','i.installation_id')->whereColumn('r.ip','i.ip')
            ->whereJsonContains('n.group_ids',(string)$user->group_id)
            ->where('b.enabled',true)->where('b.state','healthy')->where('b.valid_until','>=',now()->timestamp)
            ->whereNotNull('r.ready_at')->whereNull('r.sealed_at')->whereNull('r.evidence_issue')
            ->whereNull('r.ended_at')->get(['n.id as node_id','r.id','r.ip','r.seed','r.ready_at']);
        $out = [];
        foreach ($rows as $r) if (self::selected($r->seed,(int)$user->id)) {
            $out[(int)$r->node_id] = ['id'=>(int)$r->id,'ip'=>$r->ip,'ready_at'=>(int)$r->ready_at];
        }
        return $out;
    }

    /** Only an explicitly paused, never distributed address may resume its original round. */
    private static function startControl(object $binding, object $instance, int $at, int $now): ?int
    {
        $previous = DB::table(self::R)->where('ip',$instance->ip)->lockForUpdate()->first();
        $control = ['control_since'=>$now,'healthy_through'=>$at,'ready_at'=>null,'ended_at'=>null];
        if (!$previous) {
            return DB::table(self::R)->insertGetId($control + ['observer_id'=>$binding->id,'instance_id'=>$instance->id,
                'installation_id'=>$instance->installation_id,'ip'=>$instance->ip,'seed'=>bin2hex(random_bytes(32)),'opened_at'=>$now]);
        }
        if ((int)$previous->observer_id !== (int)$binding->id || (int)$previous->instance_id !== (int)$instance->id
            || $previous->installation_id !== $instance->installation_id || !$previous->ended_at
            || $previous->sealed_at || $previous->evidence_issue || $previous->ended_at > $binding->enabled_at
            || DB::table(self::D)->where('round_id',$previous->id)->exists()) return null;
        $paused = DB::table(self::G)->where('round_id',$previous->id)->where('reason','pause')
            ->where('started_at',$previous->ended_at)->whereNull('resumed_at')->update(['resumed_at'=>$binding->enabled_at]);
        if (!$paused) return null;
        DB::table(self::R)->where('id',$previous->id)->update($control);
        return (int)$previous->id;
    }

    private static function recoverable(?string $issue): bool
    {
        return $issue === 'probe_gap' || $issue === 'context_changed';
    }

    /** Close the evidence window, not the IP round. Repeated missing samples are one interruption. */
    private static function interrupt(?object $round, string $reason): void
    {
        if (!$round || $round->sealed_at || ($round->evidence_issue && !self::recoverable($round->evidence_issue))) return;
        if (!$round->control_since && !$round->ready_at) return;
        $changes = ['control_since'=>null,'ready_at'=>null];
        if ($round->ready_at && DB::table(self::D)->where('round_id',$round->id)->exists()) {
            DB::table(self::G)->insert(['round_id'=>$round->id,'reason'=>$reason,'started_at'=>now()->timestamp]);
            $changes['evidence_issue'] = $reason;
        }
        DB::table(self::R)->where('id',$round->id)->update($changes);
        foreach ($changes as $field=>$value) $round->$field = $value;
    }

    public static function sample(int $policy, int $revision, int $sequence, int $threshold, array $sample): void
    {
        if (!self::auditReady()) return;
        DB::transaction(function () use ($policy,$revision,$sequence,$threshold,$sample) {
            $b = DB::table(self::B)->where('policy_id',$policy)->where('enabled',true)->lockForUpdate()->first();
            if (!$b || $sequence <= $b->last_sample) return;
            $q = DB::table(self::B)->where('id',$b->id);
            $wait = ['state'=>'waiting','last_sample'=>$sequence,'valid_until'=>null,'first_failure'=>null,'failures'=>0,'baseline'=>null];
            $i = self::active(self::candidates())->where('m.id',$b->member_id)->where('n.id',$b->node_id)
                ->where('s.id',$b->service_id)->where('p.id',$policy)->where('p.machine_id',$b->machine_id)
                ->where('p.revision',$revision)->first(['i.id','i.ip','i.installation_id']);
            if ($i && isset($sample['installation_id']) && $i->installation_id !== $sample['installation_id']) return;
            $round = $b->round_id ? DB::table(self::R)->where('observer_id',$b->id)->whereNull('ended_at')
                ->where('id',$b->round_id)->lockForUpdate()->first() : null;
            $now = now()->timestamp;
            $at = $sample['checked_at'] ?? null;
            $ctx = $sample['context_key'] ?? null;
            $same = $round && $i && $round->ip === $i->ip && (int)$round->instance_id === (int)$i->id
                && $round->installation_id === $i->installation_id;
            $interval = (int)($sample['interval'] ?? 0);
            $until = $sample['valid_until'] ?? null;
            $targets = [];
            foreach ((array)($sample['targets'] ?? []) as $target) {
                if ($i && ($target['source_ip'] ?? null) === $i->ip) $targets[] = $target['status'] ?? 'unknown';
            }
            $healthy = ($sample['reason'] ?? '') === 'ipv4_reachable' && in_array('reachable',$targets,true);
            $failed = ($sample['reason'] ?? '') === 'ipv4_all_failed' && $targets && !array_diff($targets,['unreachable']);
            if (!$i || !is_string($i->ip) || MachineEntryProbe::publicIp($i->ip) !== $i->ip || str_contains($i->ip,':')
                || !$i->installation_id || $i->installation_id !== ($sample['installation_id'] ?? null)
                || (!$healthy && !$failed) || !is_int($at) || $at < (int)$b->enabled_at || $at > $now
                || !is_int($until) || $until < $now || $interval < 1
                || !is_string($ctx) || !preg_match('/^[a-f0-9]{64}$/D',$ctx)) {
                self::interrupt($round,'probe_gap');
                $q->update($wait);
                return;
            }
            if ($same && $at <= (int)$b->last_check) return;
            $advance = ['last_check'=>$at,'context'=>$ctx,'last_sample'=>$sequence,'valid_until'=>$until];
            if (!$same) {
                if ($round) DB::table(self::R)->where('id',$round->id)->update(['ended_at'=>$now]);
                $wait['round_id'] = null;
                if (!$healthy) { $q->update($wait); return; }
                $id = self::startControl($b,$i,$at,$now);
                if (!$id) { $q->update(['state'=>'reused_ip'] + $wait); return; }
                $q->update($advance + ['round_id'=>$id,'baseline'=>$at,'state'=>'control'] + $wait);
                return;
            }

            // Count at most one failure per probe period. An early success still breaks a streak.
            $elapsed = $at - (int)$b->last_check;
            if ($failed && $b->failures && $ctx === $b->context && $elapsed < $interval && $at <= (int)$b->valid_until) {
                $q->update(['last_sample'=>$sequence]);
                return;
            }
            // Allow one second of timestamp jitter, never bridge a full missing period.
            $continuous = $ctx === $b->context && $b->baseline && $at <= (int)$b->valid_until
                && $elapsed <= $interval + min(1,$interval-1);
            $r = DB::table(self::R)->where('id',$round->id);
            if (!$continuous) {
                self::interrupt($round,$ctx === $b->context ? 'probe_gap' : 'context_changed');
                if (!$healthy) { $q->update($advance + $wait); return; }
            }
            if ($healthy) {
                if ($round->sealed_at) {
                    if (!$round->recovered_at) $r->update(['recovered_at'=>$at]);
                    $state = 'recovered';
                } elseif ($round->evidence_issue && !self::recoverable($round->evidence_issue)) {
                    $state = 'incomplete';
                } elseif ($round->ready_at) {
                    $r->update(['healthy_through'=>$at]);
                    $state = 'healthy';
                } else {
                    $start = $continuous && !$b->failures && $round->control_since ? (int)$round->control_since : $now;
                    $ready = $at >= $start + self::CONTROL_SECONDS;
                    if ($ready && $round->evidence_issue) {
                        DB::table(self::G)->where('round_id',$round->id)->where('reason',$round->evidence_issue)
                            ->whereNull('resumed_at')->update(['resumed_at'=>$now]);
                    }
                    $r->update(['control_since'=>$start,'healthy_through'=>$at,'ready_at'=>$ready ? $now : null,
                        'evidence_issue'=>$ready ? null : $round->evidence_issue]);
                    $state = $ready ? 'healthy' : 'control';
                }
                $q->update($advance + ['baseline'=>$at,'state'=>$state,'failures'=>0,'first_failure'=>null]);
                return;
            }
            $n = min(1000000,(int)$b->failures + 1);
            $first = $b->first_failure ?? $at;
            $state = 'checking';
            if ($n >= max(2,$threshold)) {
                if (!$round->sealed_at) {
                    $delivered = $round->ready_at && DB::table(self::D)->where('round_id',$round->id)
                        ->whereRaw('COALESCE(renewed_at, first_at) >= ? AND COALESCE(renewed_at, first_at) < ?',[$round->ready_at,$first])->exists();
                    $round->evidence_issue ??= $delivered ? null : 'before_delivery';
                    $r->update(['fault_at'=>$first,'sealed_at'=>$at,'evidence_issue'=>$round->evidence_issue]);
                }
                $state = $round->recovered_at ? 'repeat_fault' : ($round->evidence_issue ? 'excluded' : 'sealed');
            }
            $q->update($advance + ['first_failure'=>$first,'failures'=>$n,'state'=>$state]);
        },3);
    }
}
