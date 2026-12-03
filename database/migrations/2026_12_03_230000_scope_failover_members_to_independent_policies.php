<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const TABLE = 'v2_machine_failover_member';
    private const INDEX = 'failover_member_machine_policy';

    public function up(): void
    {
        Schema::table(self::TABLE, function (Blueprint $t) {
            $t->index(['machine_id', 'policy_id'], self::INDEX);
            $t->dropUnique(['machine_id']);
        });
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->groupBy('machine_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Shared panel machines still have multiple failover members.');
        }
        Schema::table(self::TABLE, function (Blueprint $t) {
            $t->unique('machine_id');
            $t->dropIndex(self::INDEX);
        });
    }
};
