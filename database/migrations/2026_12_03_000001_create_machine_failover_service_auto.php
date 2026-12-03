<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_machine_failover_service_auto', function (Blueprint $table) {
            $table->unsignedBigInteger('service_id')->primary();
            $table->foreign('service_id', 'machine_auto_service_fk')->references('id')->on('v2_machine_failover_service')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('generation');
            $table->unsignedInteger('service_revision');
            $table->unsignedBigInteger('admin_id');
            $table->char('context_hash', 64)->nullable();
            $table->uuid('binding_id')->nullable();
            $table->unsignedInteger('changed_at');
            $table->unsignedInteger('next_check_at')->default(0);
            $table->char('scan_ticket', 32)->nullable();
            $table->string('blocker', 64)->nullable();
            $table->index(['enabled', 'next_check_at'], 'machine_auto_due');
        });
    }

    public function down(): void
    {
        if (DB::table('v2_machine_failover_service_auto')->where('enabled', true)->exists())
            throw new RuntimeException('Disable service automation before removing its configuration.');
        Schema::dropIfExists('v2_machine_failover_service_auto');
    }
};
