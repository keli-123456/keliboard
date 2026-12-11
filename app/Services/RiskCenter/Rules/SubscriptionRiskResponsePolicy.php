<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

/** Behavioral suspicion cannot authorize account-wide credential rotation. */
final class SubscriptionRiskResponsePolicy
{
    // Separate from the legacy *_action fields: importing an old value must not activate it.
    private const REQUEST_RULES = [
        'source_batch_pull' => 'source_batch', 'multi_ua_pull' => 'multi_ua',
        'multi_region_pull' => 'multi_region', 'multi_region_online' => 'region_online',
        'ip_limit' => 'ip_limit', 'ua_reset' => 'legacy_ua',
        'online_ip_threshold' => 'online_ip', 'subscription_leak_guard' => 'leak_guard',
    ];
    private const REQUEST_ACTIONS = ['observe', 'throttle', 'block'];

    public static function fields(): array
    {
        $fields = [];
        foreach (self::REQUEST_RULES as $code => $rule) {
            $fields['response_'.$rule] = ['type' => 'action', 'options' => self::REQUEST_ACTIONS, 'default' => self::forEvent($code)];
        }
        $fields['response_malicious_ua'] = ['type' => 'action', 'options' => ['block', 'block_and_ban_ip'], 'default' => 'block_and_ban_ip'];
        return $fields;
    }

    public static function configured(string $code, string $requested, array $config): string
    {
        $key = self::REQUEST_RULES[$code] ?? null;
        $override = $key === null ? null : ($config['response_'.$key] ?? null);
        if (!in_array($override, self::REQUEST_ACTIONS, true) || ($code === 'subscription_leak_guard' && $requested === 'observe')) {
            return self::forEvent($code, $requested);
        }
        return $override;
    }

    public static function hasRequestOverride(string $code, array $config): bool
    {
        return isset(self::REQUEST_RULES[$code])
            && in_array($config['response_'.self::REQUEST_RULES[$code]] ?? null, self::REQUEST_ACTIONS, true);
    }

    public static function forEvent(string $code, string $requested = ''): string
    {
        if (in_array($code, ['source_ip_denylist', 'ua_blacklist', 'ua_block_only', 'credential_rotation_failed'], true)) return 'block';
        if ($code === 'one_time') return $requested === 'block' ? 'block' : 'reset_token_uuid';
        if ($code === 'client_ua_not_allowed') return strtolower(trim($requested)) === 'block' ? 'block' : 'observe';
        if ($code === 'subscription_leak_guard' && $requested === 'observe') return 'observe';
        if (in_array($code, ['source_batch_pull', 'subscription_leak_guard', 'ip_limit', 'rate_limit'], true)) return 'throttle';
        return 'observe';
    }

    public static function forConfig(string $key): string
    {
        return match ($key) {
            'source_ip_deny_action' => 'block',
            'source_batch_action', 'leak_guard_action', 'leak_guard_escalate_action', 'ip_limit_action' => 'throttle',
            default => 'observe',
        };
    }
}
