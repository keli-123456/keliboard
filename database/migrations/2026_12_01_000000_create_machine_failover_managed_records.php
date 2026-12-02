<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_machine_failover_managed_record', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('service_id')->index();
            $table->unsignedBigInteger('active_service_id')->nullable()->unique('machine_managed_dns_active_service');
            $table->unsignedInteger('service_revision');
            $table->unsignedBigInteger('admin_id');
            $table->string('context_hash', 64);
            $table->string('proof_hash', 64)->unique();
            $table->text('payload');
            $table->unsignedInteger('enrolled_at');
            $table->unsignedInteger('superseded_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('v2_machine_failover_managed_record') && DB::table('v2_machine_failover_managed_record')->exists())
            throw new RuntimeException('Managed DNS ownership records must be retained.');
        Schema::dropIfExists('v2_machine_failover_managed_record');
    }
};
