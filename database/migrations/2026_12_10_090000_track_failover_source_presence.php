<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_machine_owned_instance', function (Blueprint $t) {
            $t->unsignedInteger('agent_seen_at')->nullable()->index();
            $t->unsignedInteger('power_read_due_at')->nullable();
            $t->json('power_read_receipt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_machine_owned_instance', function (Blueprint $t) {
            $t->dropIndex(['agent_seen_at']);
        });
        Schema::table('v2_machine_owned_instance', fn (Blueprint $t) => $t->dropColumn(['agent_seen_at', 'power_read_due_at', 'power_read_receipt']));
    }
};
