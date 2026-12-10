<?php

namespace Plugin\SubscriptionControl\Services;

// Compatibility name for integrations using the former core plugin.
class_alias(\App\Services\RiskCenter\Rules\SubscriptionTrustedEgressResolver::class, __NAMESPACE__ . '\\SubscriptionTrustedEgressResolver');
