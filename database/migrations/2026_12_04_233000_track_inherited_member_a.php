<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_failover_member_a', function (Blueprint $t) {
            $t->boolean('inherited')->default(false);
            $t->unsignedInteger('publication_ttl')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('v2_failover_member_a')->where('inherited', true)->exists())
            throw new RuntimeException('Retain inherited DNS publication ownership.');
        Schema::table('v2_failover_member_a', fn (Blueprint $t) => $t->dropColumn(['inherited','publication_ttl']));
    }
};
