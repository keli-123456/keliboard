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
    private const ACCOUNT_COOLDOWN = 1800;

    /** False means the hit was already handled, superseded or revoked. */
    public function apply(User $observed, string $code, string $action, array $observedConfig, ?int $quotaStart = null,
        ?string $verifiedBanIp = null, ?string &$banStatus = null, ?bool &$accountCooldown = null,
        array $audit = [], ?string &$eventId = null): bool
    {
        $accountCooldown = false;
        $eventId = null;
        if (!SubscriptionPolicy::builtin() || !in_array($action, SubscriptionRiskResponsePolicy::ROTATIONS, true)
            || SubscriptionRiskResponsePolicy::rotation($code, $observedConfig) !== $action) return false;
        if ($verifiedBanIp !== null && ($code !== 'ua_blacklist' ||
            SubscriptionRiskResponsePolicy::responseWithRotation($code, $observedConfig) !== 'block_and_ban_ip' ||
            !filter_var($verifiedBanIp, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE))) throw new RuntimeException('invalid_rule_source_ban');
        $db = $observed->getConnection();
        $outcome = null;
        $auditId = $db->getSchemaBuilder()->hasColumn(self::TABLE, 'event_id') ? 'sc_' . bin2hex(random_bytes(16)) : null;
        $rotated = $db->transaction(function () use ($db, $observed, $code, $action, $observedConfig, $quotaStart, $verifiedBanIp, &$outcome, &$accountCooldown, $audit, $auditId) {
            $outcome = null;
            $accountCooldown = false;
            if ($db->getDriverName() === 'sqlite') {
                $db->table($observed->getTable())->whereRaw('1 = 0')->update(['id' => 0]);
            }
            // A save in the admin panel and an old scheduler snapshot cannot race a rotation.
            $policyQuery = SubscriptionPolicy::query();
            $policy = ($verifiedBanIp === null ? $policyQuery->sharedLock() : $policyQuery->lockForUpdate())->firstOrFail();
            if (!$policy->is_enabled) return false;
            $live = SubscriptionPolicy::engineValues($policy->config);
            if ($live !== $observedConfig && ($verifiedBanIp === null || !self::onlyExtendedActiveDenylist($observedConfig, $live))) return false;

            $user = $observed->newQuery()->lockForUpdate()->find($observed->getKey());
            if (!$user || !$user->token || !$user->uuid || !hash_equals((string) $user->token, (string) $observed->token)
                || !hash_equals((string) $user->uuid, (string) $observed->uuid)) return false;
            if ($code === SubscriptionUaBurst::CODE && !(new \App\Services\UserService())->isAvailable($user)) return false;
            $receipts = $db->table(self::TABLE);
            if ($verifiedBanIp !== null) {
                $rules = SubscriptionPolicy::decode($policy->config);
                $added = false;
                $new = SubscriptionPolicy::withBlockedIp($rules, $verifiedBanIp, $added);
                if (!$added && ($rules['enable_source_ip_denylist'] ?? false)) return false;
                $policy->config = json_encode($new, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $policy->saveOrFail();
                $outcome = $added ? 'added' : 'already_blocked';
            }
            $last = (clone $receipts)->where('user_id', $user->id)->where('rule_code', $code)->orderByDesc('id')->lockForUpdate()->first();
            $now = time();
            $until = $now + self::window($code, $live);
            $scope = $quotaStart === null ? null : hash('sha256', $user->token.':'.$quotaStart);
            if ($last && $last->action === $action && $last->expires_at > $now && $last->hit_scope === $scope) {
                if ($until > $last->expires_at) (clone $receipts)->where('id', $last->id)->update(['expires_at' => $until]);
                return false;
            }
            // The account row above serializes the HTTP and scheduled paths. A different
            // rule can still reject the request or ban a verified source, but not rotate twice.
            if ((clone $receipts)->where('user_id', $user->id)->where('rule_code', '<>', $code)
                ->where('applied_at', '>', $now - self::ACCOUNT_COOLDOWN)->orderByDesc('id')->lockForUpdate()->first(['id'])) {
                $accountCooldown = true;
                return false;
            }
            $uuid = $action !== 'reset_subscription';
            $sync = $uuid ? app(UserSyncService::class) : null;
            $sync?->syncUser($user, 'subscription_rule_before');
            if ($uuid) $user->uuid = Helper::guid(true);
            if ($action !== 'reset_uuid') $user->token = Helper::guid();
            if (!$user->saveQuietly()) throw new RuntimeException('subscription_rule_rotation_failed');
            $sync?->syncUser($user, 'subscription_rule_after');
            $receipt = ['user_id' => $user->id, 'rule_code' => $code, 'action' => $action,
                'hit_scope' => $scope, 'applied_at' => $now, 'expires_at' => $until];
            if ($auditId !== null) {
                // Only retain decision evidence, never credentials, IPs or raw request headers.
                $snapshot = array_intersect_key($audit, array_flip(['reason', 'decision_details', 'online_ip_count',
                    'threshold', 'hit_count', 'risk_score', 'score_threshold', 'signals', 'ua_category']));
                if ($outcome !== null) $snapshot['reason'] = '恶意 UA 命中，订阅来源 IP 已永久封禁';
                $receipt += ['event_id' => $auditId, 'audit_due_at' => $now + 120,
                    'pending_audit' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)];
            }
            $receipts->insert($receipt);
            return true;
        }, 3);
        $banStatus = $outcome;
        if ($rotated) $eventId = $auditId;
        return $rotated;
    }

    // Independent hits may append literal IPs while this request waits for the policy lock.
    // Never adopt edits to trusted proxies, rules, deny ranges or a newly enabled denylist.
    private static function onlyExtendedActiveDenylist(array $before, array $now): bool
    {
        if (empty($before['enable_source_ip_denylist'])) return false;
        $old = rtrim((string) ($before['source_ip_deny_cidrs'] ?? ''), "\r\n");
        $new = (string) ($now['source_ip_deny_cidrs'] ?? '');
        unset($before['source_ip_deny_cidrs'], $now['source_ip_deny_cidrs']);
        $prefix = $old === '' ? '' : $old . "\n";
        if ($before !== $now || !str_starts_with($new, $prefix)) return false;
        foreach (explode("\n", substr($new, strlen($prefix))) as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) return false;
        }
        return true;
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
