<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SubscriptionRiskPolicy extends Model
{
    protected $table = 'v2_subscription_risk_policy';
    protected $guarded = ['id', 'import_digest'];
    protected $casts = ['is_enabled' => 'boolean', 'ai_gate_enabled' => 'boolean'];
}
