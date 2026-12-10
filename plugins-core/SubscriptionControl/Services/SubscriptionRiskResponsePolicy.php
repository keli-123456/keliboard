<?php

namespace Plugin\SubscriptionControl\Services;

// Compatibility name for integrations using the former core plugin.
class_alias(\App\Services\RiskCenter\Rules\SubscriptionRiskResponsePolicy::class, __NAMESPACE__ . '\\SubscriptionRiskResponsePolicy');
