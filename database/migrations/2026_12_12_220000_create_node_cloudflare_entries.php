<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_node_cf_entry', function (Blueprint $t) {
            $t->id();
            // Keep the ownership receipts after a node is removed, until remote cleanup is verified.
            $t->foreignId('node_id')->nullable()->unique()->constrained('v2_server')->nullOnDelete();
            $t->foreignId('credential_id')->constrained('v2_machine_dns_credential')->restrictOnDelete();
            $t->string('hostname', 253)->unique();
            $t->char('marker', 32)->unique();
            $t->unsignedBigInteger('admin_id');
            $t->json('config');
            $t->json('receipts')->nullable();
            $t->boolean('enabled');
            $t->string('state', 64);
            $t->unsignedInteger('verified_at')->nullable();
            $t->unsignedInteger('due_at')->index();
            $t->unsignedInteger('lease_until')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('v2_node_cf_entry')->exists()) throw new RuntimeException('node_cf_entries_in_use');
        Schema::drop('v2_node_cf_entry');
    }
};
