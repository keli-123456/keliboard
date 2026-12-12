<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_risk_observer', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('node_id')->unique(); $t->unsignedBigInteger('member_id')->unique();
            $t->unsignedBigInteger('policy_id')->unique(); $t->unsignedBigInteger('service_id');
            $t->unsignedBigInteger('machine_id'); $t->boolean('enabled'); $t->unsignedBigInteger('round_id')->nullable();
            $t->string('state', 24)->default('waiting'); $t->unsignedBigInteger('last_sample')->default(0);
            $t->char('context', 64)->nullable(); $t->unsignedInteger('baseline')->nullable();
            $t->unsignedInteger('last_check')->nullable(); $t->unsignedInteger('first_failure')->nullable();
            $t->unsignedInteger('failures')->default(0); $t->unsignedInteger('valid_until')->nullable();
        });
        Schema::create('v2_risk_observer_round', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('observer_id')->index(); $t->string('ip', 15)->unique();
            $t->char('seed', 64); $t->unsignedBigInteger('instance_id'); $t->string('installation_id', 100);
            $t->unsignedInteger('opened_at'); $t->unsignedInteger('fault_at')->nullable();
            $t->unsignedInteger('sealed_at')->nullable(); $t->unsignedInteger('recovered_at')->nullable();
            $t->unsignedInteger('ended_at')->nullable();
        });
        Schema::create('v2_risk_observer_delivery', function (Blueprint $t) {
            $t->unsignedBigInteger('round_id'); $t->unsignedBigInteger('user_id'); $t->unsignedInteger('first_at');
            $t->primary(['round_id','user_id']); $t->index(['user_id','round_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_risk_observer_delivery');
        Schema::dropIfExists('v2_risk_observer_round');
        Schema::dropIfExists('v2_risk_observer');
    }
};
