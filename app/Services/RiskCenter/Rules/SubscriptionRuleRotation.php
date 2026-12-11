<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

use App\Models\User;
use App\Services\RiskCenter\SubscriptionPolicy;
use App\Services\UserSyncService;
use App\Utils\Helper;
use RuntimeException;

final class SubscriptionRuleRotation
{
    public const TABLE = 'v2_subscription_rule_rotation';

    /** False means the hit was already handled, superseded or revoked. */
    public function apply(User $observed, string $code, string $action, array $observedConfig, ?int $quotaStart = null): bool
    {
        if (!SubscriptionPolicy::builtin() || !in_array($action, SubscriptionRiskResponsePolicy::ROTATIONS, true)
            || SubscriptionRiskResponsePolicy::rotation($code, $observedConfig) !== $action) return false;
        $db = $observed->getConnection();
        return $db->transaction(function () use ($db, $observed, $code, $action, $observedConfig, $quotaStart) {
            if ($db->getDriverName() === 'sqlite') {
                $db->table($observed->getTable())->whereRaw('1 = 0')->update(['id' => 0]);
            }
            // A save in the admin panel and an old scheduler snapshot cannot race a rotation.
            $policy = SubscriptionPolicy::query()->sharedLock()->firstOrFail();
            if (!$policy->is_enabled) return false;
            $live = SubscriptionPolicy::engineValues($policy->config);
            if ($live !== $observedConfig) return false;

            $user = $observed->newQuery()->lockForUpdate()->find($observed->getKey());
            if (!$user || !$user->token || !$user->uuid || !hash_equals((string) $user->token, (string) $observed->token)
                || !hash_equals((string) $user->uuid, (string) $observed->uuid)) return false;
            $receipts = $db->table(self::TABLE);
            $last = (clone $receipts)->where('user_id', $user->id)->where('rule_code', $code)->orderByDesc('id')->lockForUpdate()->first();
            $now = time();
            $until = $now + self::window($code, $live);
            $scope = $quotaStart === null ? null : hash('sha256', $user->token.':'.$quotaStart);
            if ($last && $last->action === $action && $last->expires_at > $now && $last->hit_scope === $scope) {
                if ($until > $last->expires_at) (clone $receipts)->where('id', $last->id)->update(['expires_at' => $until]);
                return false;
            }
            $uuid = $action !== 'reset_subscription';
            $sync = $uuid ? app(UserSyncService::class) : null;
            $sync?->syncUser($user, 'subscription_rule_before');
            if ($uuid) $user->uuid = Helper::guid(true);
            if ($action !== 'reset_uuid') $user->token = Helper::guid();
            if (!$user->saveQuietly()) throw new RuntimeException('subscription_rule_rotation_failed');
            $sync?->syncUser($user, 'subscription_rule_after');
            $receipts->insert(['user_id' => $user->id, 'rule_code' => $code, 'action' => $action,
                'hit_scope' => $scope, 'applied_at' => $now, 'expires_at' => $until]);
            return true;
        }, 3);
    }

    private static function window(string $code, array $values): int
    {
        [$key, $default] = match ($code) {
            'source_batch_pull' => ['source_batch_window_seconds', 600],
            'multi_ua_pull' => ['multi_ua_window_seconds', 600],
            'multi_region_pull' => ['multi_region_pull_window_seconds', 600],
            'ip_limit' => ['ip_limit_window', 600],
            'subscription_leak_guard' => ['leak_guard_window_seconds', 600],
            'behavior_baseline_observation' => ['behavior_baseline_event_cooldown_seconds', 600],
            'one_time' => ['one_time_duration', 3600],
            default => ['notify_cooldown_seconds', 1800],
        };
        return max(60, (int) ($values[$key] ?? $default));
    }
}
