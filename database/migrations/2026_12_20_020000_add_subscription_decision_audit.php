<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_subscription_control_event', 'decision_details')) {
            Schema::table('v2_subscription_control_event', function (Blueprint $t) {
                $t->json('decision_details')->nullable();
            });
        }
        if (!Schema::hasColumn('v2_subscription_rule_rotation', 'event_id')) {
            Schema::table('v2_subscription_rule_rotation', function (Blueprint $t) {
                $t->string('event_id', 64)->nullable()->unique();
                $t->text('pending_audit')->nullable();
                $t->unsignedBigInteger('audit_due_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::table('v2_subscription_rule_rotation', function (Blueprint $t) {
            $t->dropUnique(['event_id']);
            $t->dropIndex(['audit_due_at']);
            $t->dropColumn(['event_id', 'pending_audit', 'audit_due_at']);
        });
        Schema::table('v2_subscription_control_event', fn (Blueprint $t) => $t->dropColumn('decision_details'));
    }
};
