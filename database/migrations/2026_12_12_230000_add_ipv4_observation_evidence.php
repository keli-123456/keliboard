<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_risk_observer', function (Blueprint $t) {
            $t->unsignedInteger('enabled_at')->nullable();
        });
        Schema::table('v2_risk_observer_round', function (Blueprint $t) {
            $t->unsignedInteger('control_since')->nullable();
            $t->unsignedInteger('ready_at')->nullable();
            $t->unsignedInteger('healthy_through')->nullable();
            $t->string('evidence_issue', 32)->nullable();
        });
        // Existing rounds have no verifiable blank period. Keep their history, never infer one.
        DB::table('v2_risk_observer_round')->update(['evidence_issue'=>'legacy']);
        DB::table('v2_risk_observer_round')->whereNull('ended_at')->whereIn('observer_id',
            DB::table('v2_risk_observer')->select('id')->where('enabled',false))->update(['ended_at'=>now()->timestamp]);
        Schema::create('v2_risk_observer_gap', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('round_id');
            $t->string('reason', 32);
            $t->unsignedInteger('started_at');
            $t->unsignedInteger('resumed_at')->nullable();
            $t->index(['round_id','reason','started_at'], 'observer_gap_start');
        });
        Schema::table('v2_risk_observer_delivery', function (Blueprint $t) {
            $t->unsignedInteger('online_at')->nullable();
            $t->unsignedInteger('renewed_at')->nullable();
            $t->unsignedInteger('renewed_online_at')->nullable();
            $t->index(['round_id','first_at'], 'observer_first_delivery');
        });
    }

    public function down(): void
    {
        Schema::table('v2_risk_observer_delivery', function (Blueprint $t) {
            $t->dropIndex('observer_first_delivery');
            $t->dropColumn(['online_at','renewed_at','renewed_online_at']);
        });
        Schema::dropIfExists('v2_risk_observer_gap');
        Schema::table('v2_risk_observer_round', fn (Blueprint $t) =>
            $t->dropColumn(['control_since','ready_at','healthy_through','evidence_issue']));
        Schema::table('v2_risk_observer', fn (Blueprint $t) => $t->dropColumn('enabled_at'));
    }
};
