<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_machine_failover_policy', function (Blueprint $t) { $t->boolean('create_ipv6')->nullable(); });
        Schema::create('v2_failover_ipv6_sync', function (Blueprint $t) {
            $t->unsignedBigInteger('set_id')->primary();
            $t->char('scope_hash', 64);
            $t->boolean('enabled');
            $t->unsignedInteger('generation');
            $t->unsignedBigInteger('admin_id');
            $t->unsignedInteger('next_check')->default(0);
            $t->unsignedBigInteger('cursor')->default(0);
            $t->string('blocker', 64)->nullable();
            $t->index(['next_check','set_id']);
        });
        Schema::create('v2_failover_member_aaaa', function (Blueprint $t) {
            $t->unsignedBigInteger('set_id');
            $t->unsignedBigInteger('member_id');
            $t->primary(['set_id','member_id']);
            $t->string('record_id', 40)->nullable();
            $t->unique(['set_id','record_id']);
            $t->string('address', 45);
            $t->string('state', 16);
        });
    }

    public function down(): void
    {
        if (DB::table('v2_failover_member_aaaa')->exists() || DB::table('v2_failover_ipv6_sync')->where('enabled',true)->exists())
            throw new \RuntimeException('managed_ipv6_records_remain');
        Schema::drop('v2_failover_member_aaaa');
        Schema::drop('v2_failover_ipv6_sync');
        Schema::table('v2_machine_failover_policy', function (Blueprint $t) { $t->dropColumn('create_ipv6'); });
    }
};
