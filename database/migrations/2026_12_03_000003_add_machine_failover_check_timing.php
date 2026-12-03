<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_machine_failover_service_auto', function (Blueprint $table) {
            // Existing preferences (and old services without preferences) retain their original cadence.
            $table->unsignedInteger('check_interval_seconds')->default(5);
            $table->unsignedInteger('last_checked_at')->nullable();
            $table->unsignedInteger('scan_due_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_machine_failover_service_auto', function (Blueprint $table) {
            $table->dropColumn(['check_interval_seconds', 'last_checked_at', 'scan_due_at']);
        });
    }
};
