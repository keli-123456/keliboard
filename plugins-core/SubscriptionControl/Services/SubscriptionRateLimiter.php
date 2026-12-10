<?php

namespace Plugin\SubscriptionControl\Services;

// Compatibility name for integrations using the former core plugin.
class_alias(\App\Services\RiskCenter\Rules\SubscriptionRateLimiter::class, __NAMESPACE__ . '\\SubscriptionRateLimiter');
