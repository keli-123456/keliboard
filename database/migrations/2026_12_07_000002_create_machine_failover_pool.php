<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_machine_failover_pool', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedTinyInteger('parallelism');
            $table->unsignedInteger('revision');
            $table->text('pending_tasks')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->unsignedBigInteger('changed_at')->nullable();
        });
        DB::table('v2_machine_failover_pool')->insert(['id'=>1, 'parallelism'=>5, 'revision'=>1]);
    }

    public function down(): void
    {
        DB::transaction(fn () => \App\Services\ServerMachine\Cloud\MachineFailoverPool::assertExclusive());
        Schema::dropIfExists('v2_machine_failover_pool');
    }
};
