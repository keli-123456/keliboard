<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_subscription_rule_rotation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->string('rule_code', 48);
            $t->string('action', 24);
            $t->char('hit_scope', 64)->nullable();
            $t->unsignedBigInteger('applied_at');
            $t->unsignedBigInteger('expires_at')->index();
            $t->index(['user_id', 'rule_code', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_subscription_rule_rotation');
    }
};
