<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_machine_cloud_resource', function (Blueprint $t) {
            $t->json('cleanup_meta')->nullable();
            $t->string('cleanup_state', 32)->nullable();
            $t->unsignedInteger('cleanup_archived_at')->nullable()->index();
        });
        Schema::create('v2_machine_cleanup_event', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('resource_id')->nullable()->index();
            $t->unsignedBigInteger('account_id')->nullable();
            $t->string('provider', 32)->nullable();
            $t->string('external_id', 80)->nullable();
            $t->string('action', 40);
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->unsignedInteger('created_at');
        });
        Schema::create('v2_machine_cleanup_policy', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->boolean('enabled')->default(false);
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedInteger('wait_hours')->default(24);
            $t->unsignedInteger('enabled_since')->nullable();
        });
        DB::table('v2_machine_cleanup_policy')->insert(['id' => 1]);
    }

    public function down(): void
    {
        if (DB::table('v2_machine_cleanup_policy')->where('enabled', true)->exists()
            || DB::table('v2_machine_cleanup_event')->exists()) throw new RuntimeException('Retain cleanup audit and dispatch evidence.');
        Schema::drop('v2_machine_cleanup_policy');
        Schema::drop('v2_machine_cleanup_event');
        Schema::table('v2_machine_cloud_resource', fn (Blueprint $t) => $t->dropColumn(['cleanup_meta','cleanup_state','cleanup_archived_at']));
    }
};
