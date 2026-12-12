<?php

namespace App\Services\RiskCenter;

use App\Models\User;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Ipv4Observation
{
    public const B = 'v2_risk_observer', R = 'v2_risk_observer_round', D = 'v2_risk_observer_delivery';

    public static function supported(): bool { return Schema::hasTable(self::B); }

    public static function reviewOnlyEpisode(int $machine, ?string $ref, int $at): bool
    {
        if (!self::supported()) return false;
        $bindings = DB::table(self::B)->useWritePdo()->where('machine_id',$machine);
        if (!(clone $bindings)->exists()) return false;
        $history = DB::table(self::R)->useWritePdo()->whereIn('observer_id',(clone $bindings)->select('id'))
            ->where('opened_at','<=',$at)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at','>=',$at))
            ->pluck('installation_id');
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
            ->when(Schema::hasTable(\App\Services\Node\NodeCloudflare::TABLE), fn ($q) =>
                $q->whereNotExists(fn ($bound) => $bound->selectRaw('1')->from(\App\Services\Node\NodeCloudflare::TABLE.' as cf')->whereColumn('cf.node_id','n.id')))
            ->when(Schema::hasTable(\App\Services\Node\NodeAddressSource::TABLE), fn ($q) =>
                $q->whereNotExists(fn ($bound) => $bound->selectRaw('1')->from(\App\Services\Node\NodeAddressSource::TABLE.' as ra')->whereColumn('ra.node_id','n.id')))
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
                    DB::table(self::B)->insert((array)$pair + ['node_id'=>$node,'member_id'=>$member,'enabled'=>true]);
                    return;
                }
                abort_unless((int)$pair->policy_id === (int)$binding->policy_id && (int)$pair->service_id === (int)$binding->service_id
                    && (int)$pair->machine_id === (int)$binding->machine_id,409,'成员归属已变化');
            }
            if ($binding && (bool)$binding->enabled !== $enabled) DB::table(self::B)->where('id',$binding->id)->update([
                'enabled'=>$enabled,'state'=>'waiting','baseline'=>null,'first_failure'=>null,'failures'=>0,'valid_until'=>null]);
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
        if (!$user->id || $user->banned || !DB::table(self::B)->useWritePdo()->where('enabled',true)->exists()) return [];
        $rows = self::active(self::candidates())->useWritePdo()
            ->join(self::B.' as b','b.node_id','=','n.id')
            ->join(self::R.' as r','r.id','=','b.round_id')
            ->whereColumn('r.observer_id','b.id')->whereColumn('b.member_id','m.id')->whereColumn('b.policy_id','p.id')
            ->whereColumn('b.machine_id','n.machine_id')->whereColumn('b.service_id','s.id')
            ->whereColumn('r.instance_id','i.id')->whereColumn('r.installation_id','i.installation_id')->whereColumn('r.ip','i.ip')
            ->whereJsonContains('n.group_ids',(string)$user->group_id)
            ->where('b.enabled',true)->whereIn('b.state',['healthy','recovered'])->where('b.valid_until','>=',now()->timestamp)
            ->whereNull('r.ended_at')->get(['n.id as node_id','r.id','r.ip','r.seed']);
        $out = [];
        foreach ($rows as $r) if (self::selected($r->seed,(int)$user->id)) $out[(int)$r->node_id] = ['id'=>(int)$r->id,'ip'=>$r->ip];
        return $out;
    }

    public static function sample(int $policy, int $revision, int $sequence, int $threshold, array $sample): void
    {
        DB::transaction(function () use ($policy,$revision,$sequence,$threshold,$sample) {
            $b = DB::table(self::B)->where('policy_id',$policy)->where('enabled',true)->lockForUpdate()->first();
            if (!$b || $sequence <= $b->last_sample) return;
            $q = DB::table(self::B)->where('id',$b->id);
            $wait = ['state'=>'waiting','last_sample'=>$sequence,'valid_until'=>null,'first_failure'=>null,'failures'=>0];
            $i = self::active(self::candidates())->where('m.id',$b->member_id)->where('n.id',$b->node_id)
                ->where('s.id',$b->service_id)->where('p.id',$policy)->where('p.machine_id',$b->machine_id)
                ->where('p.revision',$revision)->first(['i.id','i.ip','i.installation_id']);
            $at = $sample['checked_at'] ?? null;
            $ctx = $sample['context_key'] ?? null;
            if ($i && isset($sample['installation_id']) && $i->installation_id !== $sample['installation_id']) return;
            if (!$i || !is_string($i->ip) || MachineEntryProbe::publicIp($i->ip) !== $i->ip || str_contains($i->ip,':')
                || !is_string($i->installation_id) || !$i->installation_id || $i->installation_id !== ($sample['installation_id'] ?? null)
                || !in_array($sample['reason'] ?? '', ['ipv4_reachable','ipv4_all_failed'],true)
                || !is_int($at) || $at > now()->timestamp || ($sample['valid_until'] ?? 0) < now()->timestamp
                || !is_string($ctx) || !preg_match('/^[a-f0-9]{64}$/D',$ctx)) { $q->update($wait); return; }
            $targets = array_column(array_filter($sample['targets'],fn ($r) => $r['source_ip'] === $i->ip),'status');
            $healthy = in_array('reachable',$targets,true);
            if (!$healthy && ($sample['reason'] !== 'ipv4_all_failed' || !$targets || array_diff($targets,['unreachable']))) { $q->update($wait); return; }
            $round = $b->round_id ? DB::table(self::R)->where('id',$b->round_id)->first() : null;
            $same = $round && $round->ip === $i->ip && (int)$round->instance_id === (int)$i->id && $round->installation_id === $i->installation_id;
            if ($same && $at <= (int)$b->last_check) return;
            if (!$same) {
                if (!$healthy) { $q->update($wait); return; }
                // A previously used address is never evidence for a new independent group.
                if (DB::table(self::R)->where('ip',$i->ip)->exists()) { $q->update(['state'=>'reused_ip'] + $wait); return; }
                if ($round) DB::table(self::R)->where('id',$round->id)->update(['ended_at'=>$at]);
                $id = DB::table(self::R)->insertGetId(['observer_id'=>$b->id,'instance_id'=>$i->id,'installation_id'=>$i->installation_id,
                    'ip'=>$i->ip,'seed'=>bin2hex(random_bytes(32)),'opened_at'=>$at]);
                $q->update(['round_id'=>$id,'context'=>$ctx,'baseline'=>$at,'last_check'=>$at,'state'=>'healthy',
                    'valid_until'=>$sample['valid_until']] + $wait);
                return;
            }
            $advance = ['last_check'=>$at,'context'=>$ctx,'last_sample'=>$sequence,'valid_until'=>$sample['valid_until']];
            if ($healthy) {
                if ($round->sealed_at && !$round->recovered_at) DB::table(self::R)->where('id',$round->id)->update(['recovered_at'=>$at]);
                $q->update($advance + ['baseline'=>$at,'state'=>$round->sealed_at ? 'recovered' : 'healthy','failures'=>0,'first_failure'=>null]);
                return;
            }
            if ($ctx !== $b->context || !$b->baseline) { $q->update($advance + ['baseline'=>null] + $wait); return; }
            $continues = $b->first_failure && $at - $b->last_check <= 2 * max(1,(int)$sample['interval']) + 10;
            $n = $continues ? (int)$b->failures + 1 : 1;
            $first = $continues ? $b->first_failure : $at;
            $seal = $n >= max(2,$threshold);
            if ($seal && !$round->sealed_at) DB::table(self::R)->where('id',$round->id)->update(['fault_at'=>$first,'sealed_at'=>$at]);
            $q->update($advance + ['first_failure'=>$first,'failures'=>min(1000000,$n),'state'=>$seal ? 'sealed' : 'checking']);
        },3);
    }
}
