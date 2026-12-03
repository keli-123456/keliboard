<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_machine_instance_login', function (Blueprint $table) {
            $table->char('identity', 64)->primary();
            $table->foreignId('account_id')->constrained('v2_machine_cloud_account')->cascadeOnDelete();
            $table->text('ciphertext');
        });
        Schema::table('v2_machine_cloud_account', fn (Blueprint $table) => $table->boolean('retain_instance_login')->default(false));
    }

    public function down(): void
    {
        if (DB::table('v2_machine_instance_login')->exists()) throw new RuntimeException('Retained instance credentials must be preserved before rollback.');
        Schema::table('v2_machine_cloud_account', fn (Blueprint $table) => $table->dropColumn('retain_instance_login'));
        Schema::dropIfExists('v2_machine_instance_login');
    }
};
