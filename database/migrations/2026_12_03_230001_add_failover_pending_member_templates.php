<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_machine_failover_service', fn (Blueprint $t) => $t->json('pending_members')->nullable());
    }

    public function down(): void
    {
        if (DB::table('v2_machine_failover_service')->whereNotNull('pending_members')->exists()) {
            throw new RuntimeException('Pending member templates must be removed before rollback.');
        }
        Schema::table('v2_machine_failover_service', fn (Blueprint $t) => $t->dropColumn('pending_members'));
    }
};
