<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const TABLE = 'v2_failover_operator_request';

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $t) {
            $t->char('request_key', 64)->primary();
            $t->unsignedBigInteger('admin_id');
            $t->unsignedBigInteger('service_id');
            $t->unsignedBigInteger('active_service_id')->nullable()->unique();
            $t->char('confirmation_hash', 64);
            $t->string('status', 16);
            $t->string('reason', 64)->nullable();
            $t->unsignedInteger('created_at');
            $t->unsignedInteger('expires_at');
            $t->unsignedInteger('started_at')->nullable();
            $t->unsignedInteger('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->whereNotNull('active_service_id')->exists())
            throw new RuntimeException('operator_request_pending');
        Schema::drop(self::TABLE);
    }
};
