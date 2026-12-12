<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\RiskCenter\Ipv4Observation as Watch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ObservationController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->is_admin,403);
        $in = $request->validate(['round'=>'sometimes|integer|min:1','page'=>'sometimes|integer|min:1',
            'view'=>'sometimes|in:monitor,rounds,integrity,accounts,roster']);
        if (!Watch::auditReady()) return $this->success(['available'=>false]);
        $view = $in['view'] ?? 'rounds';
        $data = ['available'=>true];
        $delivery = 'COALESCE(d.renewed_at,d.first_at)';
        $verified = '(CASE WHEN d.renewed_at IS NULL THEN d.online_at ELSE d.renewed_online_at END)';
        $inWindow = "$delivery >= r.ready_at AND (r.fault_at IS NULL OR $delivery < r.fault_at)";
        $online = "$inWindow AND $verified > $delivery AND (r.fault_at IS NULL OR $verified < r.fault_at)";
        $valid = "r.evidence_issue IS NULL AND $inWindow";
        $fault = "$valid AND r.sealed_at IS NOT NULL AND r.fault_at IS NOT NULL";
        $normal = "$valid AND r.fault_at IS NULL AND r.healthy_through >= $delivery + ".Watch::NORMAL_SECONDS;
        if ($view === 'monitor' || $view === 'rounds') {
            $data['bindings'] = DB::table(Watch::B.' as b')->useWritePdo()->leftJoin(Watch::R.' as r','r.id','=','b.round_id')
                ->orderBy('b.id')->get(['b.node_id','b.member_id','b.service_id','b.enabled','b.state','b.valid_until',
                    'b.last_check','b.first_failure','b.failures','r.ip','r.control_since','r.ready_at','r.evidence_issue']);
            $data['choices'] = Watch::candidates()->useWritePdo()->orderBy('s.id')->orderBy('m.id')->orderBy('n.id')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(Watch::B.' as used')
                    ->whereColumn('used.node_id','n.id')->orWhereColumn('used.member_id','m.id')->orWhereColumn('used.policy_id','p.id'))
                ->get(['n.id as node_id','n.name as node_name','m.id as member_id','m.name as member_name','s.name as service_name']);
            if ($view === 'monitor') return $this->success($data + ['rows'=>[],'more'=>false]);
        }
        if ($view === 'roster') {
            $round = DB::table(Watch::R)->useWritePdo()->find($in['round'] ?? 0);
            abort_unless($round,404);
            $data['issue'] = $round->evidence_issue;
            $q = DB::table(Watch::D.' as d')->useWritePdo()->join(Watch::R.' as r','r.id','=','d.round_id')
                ->where('r.id',$round->id)->where(fn ($w) => $w->whereNull('r.fault_at')->orWhereColumn('d.first_at','<','r.fault_at'))
                ->orderBy('d.user_id')->selectRaw("d.user_id, d.first_at, d.renewed_at, CASE WHEN $online THEN $verified END AS online_at,
                    CASE WHEN $fault THEN 'fault' WHEN $normal THEN 'normal' ELSE 'unknown' END AS outcome");
        } elseif ($view === 'accounts') {
            $q = DB::table(Watch::D.' as d')->useWritePdo()->join(Watch::R.' as r','r.id','=','d.round_id')
                ->selectRaw("d.user_id, COUNT(*) AS exposed,
                    SUM(CASE WHEN $normal THEN 1 ELSE 0 END) AS normal_rounds,
                    SUM(CASE WHEN $fault THEN 1 ELSE 0 END) AS hits,
                    SUM(CASE WHEN $fault AND $online THEN 1 ELSE 0 END) AS online_hits,
                    MAX(CASE WHEN $fault THEN r.fault_at END) AS last_hit")
                ->groupBy('d.user_id')->orderByDesc('hits')->orderBy('d.user_id');
        } else {
            $q = DB::table(Watch::R.' as r')->useWritePdo()->join(Watch::B.' as b','b.id','=','r.observer_id')
                ->select('r.id','b.node_id','b.member_id','r.ip','r.opened_at','r.fault_at','r.sealed_at','r.recovered_at','r.ended_at',
                    'r.control_since','r.ready_at','r.healthy_through','r.evidence_issue')
                ->selectSub(fn($q) => $q->from(Watch::G.' as g')->selectRaw('COUNT(*)')->whereColumn('g.round_id','r.id')
                    ->whereNotNull('g.resumed_at'), 'resumptions')
                ->selectSub(fn($q) => $q->from(Watch::D.' as d')->selectRaw('COUNT(*)')->whereColumn('d.round_id','r.id')
                    ->where(fn($w) => $w->whereNull('r.fault_at')->orWhereColumn('d.first_at','<','r.fault_at')), 'accounts')
                ->selectSub(fn($q) => $q->from(Watch::D.' as d')->selectRaw('COUNT(*)')->whereColumn('d.round_id','r.id')
                    ->whereRaw($online), 'verified_online')
                ->selectSub(fn($q) => $q->from(Watch::D.' as d')->selectRaw('COUNT(*)')->whereColumn('d.round_id','r.id')
                    ->whereRaw($normal), 'normal_accounts')
                ->orderByDesc('r.id');
        }
        $rows = $q->simplePaginate(30,['*'],'page',$in['page'] ?? 1);
        return $this->success($data + ['rows'=>$rows->items(),'more'=>$rows->hasMorePages()]);
    }

    public function configure(Request $request)
    {
        abort_unless($request->user()?->is_admin,403);
        abort_unless(Watch::auditReady(),409);
        $in = $request->validate(['node_id'=>'required|integer|min:1','member_id'=>'required|integer|min:1','enabled'=>'required|boolean']);
        Watch::configure((int)$in['node_id'],(int)$in['member_id'],(bool)$in['enabled']);
        return $this->success(['saved'=>true]);
    }
}
