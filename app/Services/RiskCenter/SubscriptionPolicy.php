<?php

namespace App\Services\RiskCenter;

use App\Models\Plugin;
use App\Models\SubscriptionRiskPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SubscriptionPolicy
{
    public const CODE = 'subscription_control';

    public static function builtin(): bool
    {
        return (bool) config('risk_center.builtin_subscription', false);
    }

    public static function owns(string $code): bool
    {
        return $code === self::CODE && self::builtin();
    }

    public static function query(): Builder
    {
        return self::builtin() ? SubscriptionRiskPolicy::query()->useWritePdo()->whereKey(1)
            : Plugin::query()->where('code', self::CODE);
    }

    public static function row(bool $lock = false): Plugin|SubscriptionRiskPolicy|null
    {
        $row = self::query()->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (!$row && self::builtin()) throw new RuntimeException('subscription_risk_policy_not_imported');
        return $row;
    }

    public static function aiEnabled(): bool
    {
        $row = self::row();
        return $row && $row->is_enabled && (!self::builtin() || $row->ai_gate_enabled);
    }

    public static function decode(string $json): array
    {
        if (!str_starts_with(ltrim($json), '{') && trim($json) !== '[]') {
            throw new RuntimeException('invalid_subscription_rule_snapshot');
        }
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function fields(): array
    {
        // Only the shipped field definitions are immutable, never memoize effective rules in Octane.
        static $fields;
        return $fields ??= json_decode(file_get_contents(resource_path('risk-center/subscription-fields.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function change(callable $change): array
    {
        return DB::transaction(function () use ($change) {
            $row = self::row(true);
            if (!$row) throw new RuntimeException('subscription_risk_policy_not_imported');
            $old = self::decode((string) $row->config);
            $new = $change($old);
            if ($old !== $new) {
                $row->config = json_encode($new, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $row->saveOrFail();
            }
            return $new;
        });
    }

    public static function withBlockedIp(array $rules, string $ip, bool &$added): array
    {
        $text = (string) ($rules['source_ip_deny_cidrs'] ?? '');
        $entries = array_map('trim', preg_split('/[\r\n,，]+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
        $added = !\Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, $entries);
        if ($added) $rules['source_ip_deny_cidrs'] = $text === '' ? $ip : rtrim($text, "\r\n") . "\n" . $ip;
        $rules['enable_source_ip_denylist'] = true;
        return $rules;
    }

    public static function engine(): ?SubscriptionProtection
    {
        if (!self::builtin()) return null;
        $row = self::row();
        if (!$row->is_enabled) return null;
        return new SubscriptionProtection(self::engineValues($row->config));
    }

    public static function engineValues(string $config): array
    {
        $values = self::decode($config);
        foreach (self::fields() as $key => $field) {
            if ($field['type'] === 'json' && is_string($values[$key] ?? null) && $values[$key] !== '') {
                $parsed = json_decode($values[$key], true);
                if (json_last_error() === JSON_ERROR_NONE) $values[$key] = $parsed;
            }
        }
        return $values;
    }
}
