<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_subscription_risk_policy', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('is_enabled');
            $table->boolean('ai_gate_enabled');
            $table->longText('config');
            $table->char('import_digest', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // A release rollback must not discard the only durable copy of the rules.
        if (\Illuminate\Support\Facades\DB::table('v2_subscription_risk_policy')->exists()) {
            throw new \RuntimeException('subscription_risk_policy_in_use');
        }
        Schema::dropIfExists('v2_subscription_risk_policy');
    }
};
