<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_machine_cloud_egress', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->unsignedInteger('revision');
            $t->text('settings')->nullable();
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->unsignedBigInteger('changed_at')->nullable();
        });
        DB::table('v2_machine_cloud_egress')->insert(['id'=>1, 'revision'=>1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_machine_cloud_egress');
    }
};
