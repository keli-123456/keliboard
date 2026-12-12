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
            'view'=>'sometimes|in:rounds,accounts,roster']);
        if (!Watch::supported()) return $this->success(['available'=>false]);
        $view = $in['view'] ?? 'rounds';
        $data = ['available'=>true];
        if ($view === 'roster') {
            $round = DB::table(Watch::R)->useWritePdo()->find($in['round'] ?? 0);
            abort_unless($round,404);
            $q = DB::table(Watch::D)->useWritePdo()->where('round_id',$round->id)
                ->when($round->fault_at,fn($q,$at) => $q->where('first_at','<',$at))->orderBy('user_id')
                ->select('user_id','first_at');
        } elseif ($view === 'accounts') {
            $q = DB::table(Watch::D.' as d')->useWritePdo()->join(Watch::R.' as r','r.id','=','d.round_id')
                ->selectRaw('d.user_id, COUNT(*) AS exposed, SUM(CASE WHEN d.first_at < r.fault_at THEN 1 ELSE 0 END) AS hits')
                ->groupBy('d.user_id')->orderByDesc('hits')->orderBy('d.user_id');
        } else {
            $data['bindings'] = DB::table(Watch::B)->useWritePdo()->orderBy('id')->get(['node_id','member_id','service_id','enabled','state','valid_until']);
            $data['choices'] = Watch::candidates()->useWritePdo()->orderBy('s.id')->orderBy('m.id')->orderBy('n.id')
                ->get(['n.id as node_id','n.name as node_name','m.id as member_id','m.name as member_name','s.name as service_name']);
            $q = DB::table(Watch::R.' as r')->useWritePdo()->join(Watch::B.' as b','b.id','=','r.observer_id')
                ->select('r.id','b.node_id','b.member_id','r.ip','r.opened_at','r.fault_at','r.sealed_at','r.recovered_at','r.ended_at')
                ->selectSub(fn($q) => $q->from(Watch::D.' as d')->selectRaw('COUNT(*)')->whereColumn('d.round_id','r.id')
                    ->where(fn($w) => $w->whereNull('r.fault_at')->orWhereColumn('d.first_at','<','r.fault_at')), 'accounts')
                ->orderByDesc('r.id');
        }
        $rows = $q->simplePaginate(30,['*'],'page',$in['page'] ?? 1);
        return $this->success($data + ['rows'=>$rows->items(),'more'=>$rows->hasMorePages()]);
    }

    public function configure(Request $request)
    {
        abort_unless($request->user()?->is_admin,403);
        abort_unless(Watch::supported(),409);
        $in = $request->validate(['node_id'=>'required|integer|min:1','member_id'=>'required|integer|min:1','enabled'=>'required|boolean']);
        Watch::configure((int)$in['node_id'],(int)$in['member_id'],(bool)$in['enabled']);
        return $this->success(['saved'=>true]);
    }
}
