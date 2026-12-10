<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_machine_failover_member', fn (Blueprint $t) => $t->uuid('credential_wait_task_id')->nullable());
    }

    public function down(): void
    {
        if (DB::table('v2_machine_failover_member')->whereNotNull('credential_wait_task_id')->exists())
            throw new RuntimeException('Resolve parked credential waits before removing their audit pointers.');
        Schema::table('v2_machine_failover_member', fn (Blueprint $t) => $t->dropColumn('credential_wait_task_id'));
    }
};
