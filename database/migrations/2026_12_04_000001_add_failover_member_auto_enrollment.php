<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_machine_failover_member', function (Blueprint $t) {
            $t->unsignedBigInteger('auto_joined_at')->nullable();
            $t->uuid('auto_task_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (DB::table('v2_machine_failover_member')->whereNotNull('auto_joined_at')->exists())
            throw new RuntimeException('Withdraw inherited members before removing their enrollment boundary.');
        Schema::table('v2_machine_failover_member', fn (Blueprint $t) => $t->dropUnique(['auto_task_id']));
        Schema::table('v2_machine_failover_member', fn (Blueprint $t) => $t->dropColumn(['auto_joined_at','auto_task_id']));
    }
};
