<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_machine_failover_service_auto', function (Blueprint $table) {
            // A historical scan timestamp does not prove that the roster was evaluated.
            $table->unsignedInteger('last_decision_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_machine_failover_service_auto', function (Blueprint $table) {
            $table->dropColumn('last_decision_at');
        });
    }
};
