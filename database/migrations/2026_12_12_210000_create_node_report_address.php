<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_node_report_address', function (Blueprint $t) {
            $t->unsignedBigInteger('node_id')->primary();
            $t->unsignedBigInteger('machine_id');
            $t->char('installation_id', 32);
            $t->string('family', 4);
            $t->foreign('node_id','node_report_address_fk')->references('id')->on('v2_server')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('v2_node_report_address')->exists()) throw new RuntimeException('node_report_addresses_in_use');
        Schema::drop('v2_node_report_address');
    }
};
