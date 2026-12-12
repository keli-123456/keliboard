<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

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
    public const ROTATIONS = ['reset_subscription', 'reset_uuid', 'reset_token_uuid'];
    private const EXTRA_RULES = [
        'ua_blacklist' => 'malicious_ua', 'ua_block_only' => 'browser_ua',
        'client_ua_not_allowed' => 'client_ua_whitelist', 'behavior_baseline_observation' => 'behavior_baseline',
        'one_time' => 'one_time',
    ];

    public static function rotation(string $code, array $config): ?string
    {
        if ($code === SubscriptionUaBurst::CODE) return ($config[SubscriptionUaBurst::SWITCH] ?? false) === true ? 'reset_token_uuid' : null;
        $rule = (self::REQUEST_RULES + self::EXTRA_RULES)[$code] ?? null;
        $value = $rule === null ? null : ($config['response_'.$rule] ?? null);
        if (is_array($value) && self::validAction($value, self::combinedResponses($rule))) return $value['credentials'];
        return in_array($value, self::ROTATIONS, true) ? $value : null;
    }

    private static function combinedResponses(string $rule): array
    {
        return $rule === 'malicious_ua' ? ['block_and_ban_ip'] : (in_array($rule, self::REQUEST_RULES, true) ? ['throttle'] : []);
    }

    public static function validAction(mixed $value, array $combined): bool
    {
        return is_array($value) && count($value) === 2
            && in_array($value['response'] ?? null, $combined, true)
            && in_array($value['credentials'] ?? null, self::ROTATIONS, true);
    }

    public static function responseWithRotation(string $code, array $config): ?string
    {
        $rule = (self::REQUEST_RULES + self::EXTRA_RULES)[$code] ?? null;
        $value = $rule === null ? null : ($config['response_'.$rule] ?? null);
        return is_array($value) && self::validAction($value, self::combinedResponses($rule)) ? $value['response'] : null;
    }

    public static function bansMaliciousSource(array $config): bool
    {
        return ($config['response_malicious_ua'] ?? 'block_and_ban_ip') === 'block_and_ban_ip'
            || self::responseWithRotation('ua_blacklist', $config) === 'block_and_ban_ip';
    }

    public static function fields(): array
    {
        $fields = [];
        foreach (self::REQUEST_RULES as $code => $rule) {
            $fields['response_'.$rule] = ['type' => 'action', 'options' => self::REQUEST_ACTIONS, 'default' => self::forEvent($code)];
        }
        foreach (['malicious_ua' => ['block_and_ban_ip','block'], 'browser_ua' => ['block'],
            'client_ua_whitelist' => ['by_client'], 'behavior_baseline' => ['observe'], 'one_time' => ['reset_token_uuid']] as $rule => $options) {
            $fields['response_'.$rule] = ['type' => 'action', 'options' => $options, 'default' => $options[0]];
        }
        foreach ($fields as $key => &$field) {
            $field['options'] = array_values(array_unique(array_merge($field['options'], self::ROTATIONS)));
            $field['combine_with_rotation'] = self::combinedResponses(substr($key, strlen('response_')));
        }
        return $fields;
    }

    public static function configured(string $code, string $requested, array $config): string
    {
        if ($code !== 'subscription_leak_guard' || $requested !== 'observe') {
            $rotation = self::rotation($code, $config);
            if ($rotation !== null) return $rotation;
        }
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
