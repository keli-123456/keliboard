<?php

namespace Plugin\SubscriptionControl\Services;

// Compatibility name for integrations using the former core plugin.
class_alias(\App\Services\RiskCenter\Rules\SubscriptionSourceIpBlockService::class, __NAMESPACE__ . '\\SubscriptionSourceIpBlockService');
