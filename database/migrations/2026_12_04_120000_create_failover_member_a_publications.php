<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_failover_member_a', function (Blueprint $t) {
            $t->unsignedBigInteger('member_id')->primary();
            $t->unsignedBigInteger('service_id')->index();
            $t->char('scope_hash', 64);
            $t->string('record_id', 40)->nullable();
            $t->string('published_ip', 15)->nullable();
            $t->string('desired_ip', 15);
            $t->string('task_id', 64);
            $t->unsignedBigInteger('verified_at')->nullable();
            $t->unique(['scope_hash', 'record_id'], 'failover_member_a_record');
        });
    }

    public function down(): void
    {
        if (DB::table('v2_failover_member_a')->exists()) throw new RuntimeException('Retain member DNS ownership and pending writes.');
        Schema::dropIfExists('v2_failover_member_a');
    }
};
