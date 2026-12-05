<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_failover_dns_ttl_pending', function (Blueprint $t) {
            $t->unsignedBigInteger('set_id');
            $t->string('record_id', 40);
            $t->primary(['set_id', 'record_id']);
            $t->char('scope_hash', 64);
            $t->char('after_hash', 64);
        });
        Schema::table('v2_failover_member_aaaa', fn (Blueprint $t) => $t->unsignedInteger('publication_ttl')->nullable());
        Schema::table('v2_failover_ipv6_sync', fn (Blueprint $t) => $t->char('marker_scope', 64)->nullable());
    }

    public function down(): void
    {
        if (DB::table('v2_failover_dns_ttl_pending')->exists()
            || DB::table('v2_failover_ipv6_sync')->whereNotNull('marker_scope')->exists())
            throw new RuntimeException('managed_dns_ttl_receipts_remain');
        Schema::drop('v2_failover_dns_ttl_pending');
        Schema::table('v2_failover_member_aaaa', fn (Blueprint $t) => $t->dropColumn('publication_ttl'));
        Schema::table('v2_failover_ipv6_sync', fn (Blueprint $t) => $t->dropColumn('marker_scope'));
    }
};
