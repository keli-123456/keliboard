<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_node_entry_domain', function (Blueprint $t) {
            $t->unsignedBigInteger('node_id')->primary();
            $t->unsignedBigInteger('set_id')->index();
            $t->string('hostname',253);
            $t->unsignedBigInteger('admin_id');
            $t->foreign('node_id','entry_node_fk')->references('id')->on('v2_server')->cascadeOnDelete();
            $t->foreign('set_id','entry_set_fk')->references('id')->on('v2_machine_failover_dns_set')->restrictOnDelete();
        });
        Schema::create('v2_failover_entry_change', function (Blueprint $t) {
            $t->bigIncrements('sequence');
            $t->uuid('id')->unique();
            $t->unsignedBigInteger('set_id')->index();
            $t->unsignedBigInteger('pending_set')->nullable()->unique();
            $t->char('pending_host',64)->nullable()->unique();
            $t->unsignedBigInteger('service_id')->index();
            $t->unsignedBigInteger('admin_id');
            $t->string('state',24);
            $t->longText('manifest');
            $t->unsignedBigInteger('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('v2_node_entry_domain')->exists() || DB::table('v2_failover_entry_change')->exists())
            throw new RuntimeException('entry_domain_receipts_remain');
        Schema::drop('v2_failover_entry_change');
        Schema::drop('v2_node_entry_domain');
    }
};
