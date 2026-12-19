<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SubscriptionRuleHealth
{
    private const PREFIX = 'risk:subscription:failure:';
    private const RULES = ['source', 'client', 'source_batch', 'multi_ua', 'multi_region', 'region_online',
        'leak_guard', 'behavior_baseline', 'legacy_ua', 'online_ip', 'rate_limit', 'ip_limit', 'one_time',
        'ip_intelligence', 'audit', 'pipeline', 'multi_ua_burst', 'ai'];

    public static function failed(string $rule, \Throwable $error): void
    {
        if (!in_array($rule, self::RULES, true)) $rule = 'pipeline';
        try {
            if (!Cache::add(self::PREFIX . $rule, time(), 300)) return;
        } catch (\Throwable) {
            // Diagnostics must not depend on a working counter store.
        }
        try {
            Log::warning('subscription_rule_failed', ['rule' => $rule, 'type' => $error::class]);
        } catch (\Throwable) {}
    }

    public static function recent(): array
    {
        try {
            $rows = Cache::many(array_map(fn ($rule) => self::PREFIX . $rule, self::RULES));
            return array_values(array_filter(self::RULES, fn ($rule) => !empty($rows[self::PREFIX . $rule])));
        } catch (\Throwable) {
            return ['diagnostics'];
        }
    }
}
