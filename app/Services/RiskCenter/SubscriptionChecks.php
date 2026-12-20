<?php

namespace App\Services\RiskCenter;

use App\Jobs\SendEmailJob;
use App\Jobs\SendTelegramJob;
use App\Services\Plugin\InterceptResponseException;
use App\Services\RiskCenter\Rules\SubscriptionUsageQuota;
use App\Services\RiskCenter\Rules\SubscriptionBehaviorBaseline;
use App\Services\RiskCenter\Rules\SubscriptionRuleRotation;
use App\Services\RiskCenter\Rules\SubscriptionRuleHealth;
use App\Services\RiskCenter\Rules\SubscriptionRotationFailed;
use App\Services\NotificationSiteContextService;
use App\Services\UserOnlineService;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Services\RiskCenter\Rules\SubscriptionClientIpResolver;
use App\Services\RiskCenter\Rules\SubscriptionControlEventStore;
use App\Services\RiskCenter\Rules\SubscriptionIpIntelligenceService;
use App\Services\RiskCenter\Rules\SubscriptionLegacyUa;
use App\Services\RiskCenter\Rules\ManagedNodeRouteService;
use App\Services\RiskCenter\Rules\SubscriptionRiskAnalyzer;
use App\Services\RiskCenter\Rules\SubscriptionRateLimiter;
use App\Services\RiskCenter\Rules\SubscriptionRiskResponsePolicy;
use App\Services\RiskCenter\Rules\SubscriptionTrustedEgressResolver;

trait SubscriptionChecks
{
    private const RECENT_EVENTS_KEY = 'subscription_control:recent_events';
    private const RECENT_EVENTS_LIMIT = 100;

    public function registerRiskSchedule(Schedule $schedule): void
    {
        $schedule
            ->call(function (): void {
                (new SubscriptionControlEventStore())->prune($this->eventRetentionDays());
                if (SubscriptionPolicy::builtin() && \Illuminate\Support\Facades\Schema::hasTable(SubscriptionRuleRotation::TABLE)) {
                    \Illuminate\Support\Facades\DB::table(SubscriptionRuleRotation::TABLE)
                        ->where('expires_at', '<', time() - 86400 * $this->eventRetentionDays())->delete();
                }
            })
            ->name('plugin:subscription_control:prune_events')
            ->daily()
            ->onOneServer()
            ->withoutOverlapping(10);

        if (SubscriptionPolicy::builtin()) {
            $schedule->call(function (): void {
                (new SubscriptionControlEventStore())->repairPending($this->eventRetentionDays());
            })->name('risk:subscription:repair_audit')->everyMinute()->onOneServer()->withoutOverlapping(5);
        }

        if ($this->getConfig('enable_node_source_ip_managed_routes', true)) {
            $schedule
                ->call(function (): void {
                    (new ManagedNodeRouteService())->sync($this->riskAnalyzerConfig());
                })
                ->name('plugin:subscription_control:managed_node_routes')
                ->everyFiveMinutes()
                ->onOneServer()
                ->withoutOverlapping(10);
        }

        if (!$this->getConfig('enable_online_ip_threshold', false)) {
            return;
        }

        $schedule
            ->call(function (): void {
                $this->scanOnlineIpThreshold();
            })
            ->name('plugin:subscription_control:online_ip_threshold')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping(10);
    }

    /**
     * 检查订阅访问权限
     *
     * @param array $servers 服务器列表
     * @param User $user 用户对象
     * @param Request $request 请求对象
     * @return array 返回服务器列表
     */
    public function checkSubscribeAccess($servers, $user, $request)
    {
        $sampleUser = $user instanceof User ? clone $user : null;
        $sampleOutcome = 'allowed';
        $aiBlocked = false;
        try {
            if (!$user) {
                return $servers;
            }

            $this->recordPullTelemetry('pulls');

            // AI permissions and legacy response policies remain independent.
            $restriction = null;
            try { $restriction = app(\App\Services\SubscriptionAiAutomationService::class)->restriction($user); }
            catch (\Throwable $e) { SubscriptionRuleHealth::failed('ai', $e); }
            if ($restriction) {
                $aiBlocked = true;
                $this->intercept(response('订阅正在短时安全保护中，请稍后重试。此限制不会重置节点凭据。', $restriction['status'], [
                    'Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => (string) $restriction['retry_after'],
                    'Cache-Control' => 'no-store',
                ]));
            }

            $riskConfig = $this->riskAnalyzerConfig();
            $resolver = new SubscriptionClientIpResolver($riskConfig);
            $ipInfo = $resolver->resolve($request);
            $ip = (string) $ipInfo['client_ip'];
            $ipMeta = $this->clientIpMeta($ipInfo);
            $userAgent = $request->header('User-Agent', '');
            $userAgentLower = strtolower($userAgent);

            $riskAnalyzer = new SubscriptionRiskAnalyzer(
                $riskConfig,
                new SubscriptionIpIntelligenceService($riskConfig)
            );
            $trustedEgress = $riskAnalyzer->isTrustedEgressIp($ip);

            // These UA rules run before the analyzer. A denied source must not rotate an account.
            if ($this->getConfig('enable_source_ip_denylist') && !$trustedEgress &&
                (SubscriptionRiskResponsePolicy::rotation('ua_blacklist', $riskConfig) || SubscriptionRiskResponsePolicy::rotation('ua_block_only', $riskConfig))) {
                $intel = null;
                $deny = $riskAnalyzer->inspectSourceIpDenylist($ip, false, $intel);
                if ($deny) $this->interceptRiskDecision('source_ip_denylist', $deny['reason'], 403, $user,
                    $deny['meta'] + ['action' => 'block', 'client_ip' => $ip, 'user_agent' => $userAgent] + $ipMeta);
            }

            if ($this->getConfig('enable_ua_blacklist', false) && $this->isBlacklistedUA($userAgentLower)) {
                $meta = ['client_ip' => $ip, 'user_agent' => $userAgent, 'action' => 'block'] + $ipMeta;
                $verifiedPeer = filter_var($request->server('REMOTE_ADDR'), FILTER_VALIDATE_IP) !== false;
                $status = match (true) {
                    !SubscriptionRiskResponsePolicy::bansMaliciousSource($riskConfig) => 'not_requested',
                    !$verifiedPeer || $trustedEgress || $resolver->isTrustedProxy($ip) => 'unverified_or_trusted',
                    !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) => 'non_public_ip',
                    SubscriptionRiskResponsePolicy::rotation('ua_blacklist', $riskConfig) !== null => 'pending',
                    default => $this->denyMaliciousSource($ip),
                };
                $meta['permanent_source_ip_block_status'] = $status;
                $meta['permanent_source_ip_block_ip'] = $ip;
                $meta['permanent_source_ip_blocked'] = in_array($status, ['added', 'already_blocked'], true);
                $reason = $meta['permanent_source_ip_blocked']
                    ? '恶意 UA 命中，订阅来源 IP 已永久封禁' : '恶意 UA 命中，本次订阅请求已拒绝';
                $this->interceptRiskDecision('ua_blacklist', $reason, 403, $user, $meta);
            }
            // Browser UA rules never add the source to the IP denylist.
            if ($this->getConfig('enable_ua_block_only', false) && $this->isBlockOnlyUA($userAgentLower)) {
                $this->interceptRiskDecision('ua_block_only', '当前客户端不允许直接访问订阅', 403, $user, [
                    'client_ip' => $ip,
                    'user_agent' => $userAgent,
                    'action' => 'block',
                ] + $ipMeta);
            }

            try {
                $riskDecisionHalted = false;
                $learnBaseline = null;
                $decisions = $riskAnalyzer->inspectSubscriptionPull(
                    (int) $user->id,
                    (string) $user->token,
                    $ip,
                    $userAgent,
                    [
                        'online_ips' => $this->collectOnlineIpsForRisk((int) $user->id),
                        'plan_id' => $user->plan_id,
                        'expired_at' => $user->expired_at,
                        'transfer_enable' => $user->transfer_enable,
                        'used_traffic' => (int) $user->u + (int) $user->d,
                    ],
                    static function (\Closure $learn) use (&$learnBaseline): void {
                        $learnBaseline = $learn;
                    }
                );
                $servers = $this->applyRiskDecisions($servers, $user, $decisions, $ip, $userAgent, $ipMeta, $riskDecisionHalted);
                $ipMeta['prior_rules'] = array_column($decisions, 'code');
                if ($riskDecisionHalted) {
                    $sampleOutcome = 'legacy_blocked';
                    return $servers;
                }
            } catch (InterceptResponseException $e) {
                throw $e;
            } catch (\Throwable $error) {
                SubscriptionRuleHealth::failed('pipeline', $error);
                $learnBaseline = null;
            }

            try {
                // A UA match alone is not proof of leakage; only the configured rule action applies.
                if ($this->getConfig('enable_ua_reset_token', false) && $this->isResetUA($userAgentLower)) {
                    $learnBaseline = null;
                    $this->respondToBehaviorRisk('ua_reset', '客户端标识异常', $user, [
                        'client_ip' => $ip,
                        'user_agent' => $userAgent,
                    ] + $ipMeta);
                    $ipMeta['prior_rules'][] = 'ua_reset';
                }
            } catch (InterceptResponseException $e) {
                throw $e;
            } catch (\Throwable $error) {
                SubscriptionRuleHealth::failed('legacy_ua', $error);
                $learnBaseline = null;
            }

            try {
                // The request and scheduled scan share one account/rule receipt.
                if ($this->getConfig('enable_online_ip_threshold', false)) {
                    $onlineIpThreshold = max(1, (int) $this->getConfig('online_ip_threshold', 10));
                    $onlineIpCount = app(UserOnlineService::class)->getOnlineCount((int) $user->id);
                    if ($onlineIpCount > $onlineIpThreshold) {
                        $learnBaseline = null;
                        $this->handleOnlineIpThreshold(
                            $user,
                            $onlineIpCount,
                            $onlineIpThreshold,
                            [
                                'client_ip' => $ip,
                                'user_agent' => $userAgent,
                                'source' => 'subscribe_request',
                            ] + $ipMeta,
                            true
                        );
                    }
                }
            } catch (InterceptResponseException $e) {
                throw $e;
            } catch (\Throwable $error) {
                SubscriptionRuleHealth::failed('online_ip', $error);
                $learnBaseline = null;
            }

            // 2. 检查IP限制（时间窗口内不同IP数量）
            if (!$trustedEgress && $this->getConfig('enable_ip_limit', false)) {
                $admitted = $this->quotaDecision($user, 'ip_limit', fn () => app(SubscriptionUsageQuota::class)->admitIp(
                    (int) $user->id, $ip, (int) $this->getConfig('ip_limit_count', 3), (int) $this->getConfig('ip_limit_window', 600)
                ));
                if (!$admitted) {
                    $learnBaseline = null;
                    $this->respondToBehaviorRisk('ip_limit', '订阅请求来源数量超限', $user, [
                        'client_ip' => $ip,
                        'user_agent' => $userAgent,
                    ] + $ipMeta);
                    $ipMeta['prior_rules'][] = 'ip_limit';
                }
            }

            // 3. 检查访问频率限制
            if ($this->getConfig('enable_rate_limit', false)) {
                if (!$this->quotaDecision($user, 'rate_limit', fn () => $this->checkRateLimit($user->id))) {
                    $this->respondToBehaviorRisk('rate_limit', '订阅访问频率超限，本次请求已限流', $user, [
                        'client_ip' => $ip,
                        'user_agent' => $userAgent,
                    ] + $ipMeta);
                }
            }

            // 4. 检查阅后即焚（直接限制订阅链接的使用次数）
            if ($this->getConfig('enable_one_time', false)) {
                $explicitAction = SubscriptionRiskResponsePolicy::rotation('one_time', $riskConfig);
                $use = $this->quotaDecision($user, 'one_time', fn () => app(SubscriptionUsageQuota::class)->consumeLink(
                    (int) $user->id, (string) $user->token, (int) $this->getConfig('one_time_max_uses', 10), (int) $this->getConfig('one_time_duration', 3600), $explicitAction !== null
                ));
                if ($use === SubscriptionUsageQuota::STALE) {
                    $this->intercept(response('订阅链接已失效。', 403, ['Cache-Control' => 'no-store']));
                }
                if ($use === SubscriptionUsageQuota::ROTATED || is_int($use)) {
                    $this->interceptRiskDecision('one_time', '订阅链接使用次数已达上限', 403, $user, [
                        'action' => $explicitAction ?? 'reset_token_uuid', 'quota_start' => is_int($use) ? $use : null, 'client_ip' => $ip, 'user_agent' => $userAgent,
                    ] + $ipMeta);
                }
            }
            $this->recordPullTelemetry('allowed');
            if ($learnBaseline !== null) {
                $request->attributes->set('risk.baseline.learn', $learnBaseline);
            }

        } catch (InterceptResponseException $e) {
            $sampleOutcome = $aiBlocked ? 'ai_blocked' : 'legacy_blocked';
            // 交由全局异常处理器返回 403
            throw $e;
        } catch (\Throwable $e) {
            $sampleOutcome = 'error';
            $this->recordPullTelemetry('errors');
            SubscriptionRuleHealth::failed('pipeline', $e);
            $this->intercept(response('订阅安全检查暂不可用，请稍后重试。', 503, ['Cache-Control' => 'no-store']));
        } finally {
            if ($sampleUser) {
                try { app(\App\Services\SubscriptionAiBehaviorService::class)->capture($sampleUser, $request, $this->riskAnalyzerConfig(), $sampleOutcome, true); }
                catch (\Throwable) {
                    rescue(static fn () => Log::warning('[SubscriptionControl] Independent behavior observation unavailable; access result unchanged'), null, false);
                }
            }
        }

        // 返回服务器列表（filter钩子必须返回值）
        return $servers;
    }

    /**
     * 为前端订阅信息附加风控提示（不改变风控行为，仅用于展示/定位）
     */
    public function attachSubscribeNotice($subscribe)
    {
        try {
            $userId = request()->user()?->id;
        } catch (\Throwable) {
            $userId = null;
        }

        $notice = [
            'features' => [
                'online_ip_threshold' => (bool) $this->getConfig('enable_online_ip_threshold', false),
                'ua_reset_token' => (bool) $this->getConfig('enable_ua_reset_token', false),
                'ua_blacklist' => (bool) $this->getConfig('enable_ua_blacklist', false),
                'client_ua_whitelist' => (bool) $this->getConfig('enable_client_ua_whitelist', false),
                'source_batch_detection' => (bool) $this->getConfig('enable_source_batch_detection', false),
                'leak_guard' => (bool) $this->getConfig('enable_leak_guard', false),
                'auto_trusted_node_ips' => (bool) $this->getConfig('enable_auto_trusted_node_ips', true),
                'auto_trusted_machine_ips' => (bool) $this->getConfig('enable_auto_trusted_machine_ips', true),
                'auto_trusted_node_dns' => (bool) $this->getConfig('enable_auto_trusted_node_dns', true),
                'multi_ua_detection' => (bool) $this->getConfig('enable_multi_ua_detection', false),
                'multi_region_pull_detection' => (bool) $this->getConfig('enable_multi_region_pull_detection', false),
                'multi_region_online_detection' => (bool) $this->getConfig('enable_multi_region_online_detection', false),
                'ip_limit' => (bool) $this->getConfig('enable_ip_limit', false),
                'rate_limit' => (bool) $this->getConfig('enable_rate_limit', false),
                'one_time' => (bool) $this->getConfig('enable_one_time', false),
            ],
            'limits' => [
                'online_ip_threshold' => (int) $this->getConfig('online_ip_threshold', 10),
                'ip_limit_count' => (int) $this->getConfig('ip_limit_count', 3),
                'ip_limit_window' => (int) $this->getConfig('ip_limit_window', 600),
                'rate_limit_requests' => (int) $this->getConfig('rate_limit_requests', 10),
                'rate_limit_window' => (int) $this->getConfig('rate_limit_window', 86400),
                'source_batch_user_threshold' => (int) $this->getConfig('source_batch_user_threshold', 3),
                'source_batch_window_seconds' => (int) $this->getConfig('source_batch_window_seconds', 600),
                'leak_guard_score_threshold' => (int) $this->getConfig('leak_guard_score_threshold', 80),
                'leak_guard_window_seconds' => (int) $this->getConfig('leak_guard_window_seconds', 600),
                'multi_ua_allowed_count' => (int) $this->getConfig('multi_ua_allowed_count', 2),
                'multi_ua_window_seconds' => (int) $this->getConfig('multi_ua_window_seconds', 600),
                'multi_region_pull_allowed_count' => (int) $this->getConfig('multi_region_pull_allowed_count', 2),
                'multi_region_pull_window_seconds' => (int) $this->getConfig('multi_region_pull_window_seconds', 600),
                'multi_region_online_allowed_count' => (int) $this->getConfig('multi_region_online_allowed_count', 2),
                'one_time_max_uses' => (int) $this->getConfig('one_time_max_uses', 10),
                'one_time_duration' => (int) $this->getConfig('one_time_duration', 3600),
            ],
        ];

        if ($userId) {
            $notice['last_event'] = Cache::get("subscription_control:last_event:{$userId}");
        }

        if (is_array($subscribe)) {
            $subscribe['subscription_control'] = $notice;
            return $subscribe;
        }

        if (is_object($subscribe) && method_exists($subscribe, 'offsetSet')) {
            $subscribe->offsetSet('subscription_control', $notice);
            return $subscribe;
        }

        return $subscribe;
    }

    /**
     * 检查UA是否在黑名单中
     */
    private function isBlacklistedUA(string $userAgentLower): bool
    {
        $blacklist = $this->parseKeywordList($this->getConfig('ua_blacklist', ''));
        return $this->matchesUserAgentKeywords($userAgentLower, $blacklist, true, true);
    }

    /**
     * 检查 UA 是否只应拒绝订阅访问
     */
    private function isBlockOnlyUA(string $userAgentLower): bool
    {
        $blockOnlyList = $this->parseKeywordList($this->getConfig('ua_block_only_keywords', ''));
        // Moving WebRequestHelper between the two deny lists must not widen its match.
        return $this->matchesUserAgentKeywords($userAgentLower, $blockOnlyList, true, true);
    }

    /**
     * 检查 UA 是否命中重置规则
     */
    private function isResetUA(string $userAgentLower): bool
    {
        if (SubscriptionLegacyUa::isExcluded($userAgentLower, $this->getConfig())) {
            return false;
        }

        return SubscriptionLegacyUa::matches($userAgentLower, (string) $this->getConfig('ua_reset_keywords', ''));
    }

    private function matchesUserAgentKeywords(
        string $userAgentLower,
        array $keywords,
        bool $matchEmptyAliases,
        bool $allowV2rayAWebRequestHelper = false
    ): bool
    {
        if (empty($keywords)) {
            return false;
        }

        $userAgentLower = trim($userAgentLower);
        foreach ($keywords as $keyword) {
            $normalized = strtolower(trim($keyword));
            if ($normalized === '') {
                continue;
            }

            if ($matchEmptyAliases && $userAgentLower === '' && in_array($normalized, ['none', 'empty', 'null'], true)) {
                return true;
            }

            if ($userAgentLower !== '' && stripos($userAgentLower, $normalized) !== false) {
                if (
                    $allowV2rayAWebRequestHelper
                    && $normalized === 'webrequesthelper'
                    && str_contains($userAgentLower, 'v2raya')
                ) {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    private function quotaDecision(User $user, string $rule, \Closure $check): mixed
    {
        try {
            return $check();
        } catch (SubscriptionRotationFailed) {
            $this->interceptRiskDecision('credential_rotation_failed', '未确认凭据更新，请稍后重试', 503, $user, ['action' => 'block']);
        } catch (\Throwable $e) {
            SubscriptionRuleHealth::failed($rule, $e);
            $this->intercept(response('未确认订阅配额或凭据状态，请稍后重试。', 503, ['Cache-Control' => 'no-store']));
        }
    }

    private function denyMaliciousSource(string $ip): string
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) return 'non_public_ip';
        try {
            $added = false;
            $enabled = false;
            $values = SubscriptionPolicy::change(static function (array $rules) use ($ip, &$added, &$enabled) {
                $enabled = !($rules['enable_source_ip_denylist'] ?? false);
                return SubscriptionPolicy::withBlockedIp($rules, $ip, $added);
            });
        } catch (\Throwable $e) {
            rescue(static fn () => Log::warning('[SubscriptionControl] Source deny not persisted', ['error_type' => get_class($e)]), null, false);
            return 'persist_failed';
        }
        $this->config['source_ip_deny_cidrs'] = $values['source_ip_deny_cidrs'];
        $this->config['enable_source_ip_denylist'] = true;
        if (!SubscriptionPolicy::builtin() && ($added || $enabled)) {
            rescue(static function () {
                Cache::forget('plugin_config_' . SubscriptionPolicy::CODE);
                app(\App\Services\Plugin\PluginManager::class)->flushEnabledPluginsCache();
            }, null, false);
        }
        return $added ? 'added' : 'already_blocked';
    }

    /**
     * 检查访问频率限制
     */
    private function checkRateLimit(int $userId): bool
    {
        return app(SubscriptionRateLimiter::class)->admit($userId, (int) $this->getConfig('rate_limit_requests', 10),
            (int) $this->getConfig('rate_limit_window', 86400));
    }

    private function riskAnalyzerConfig(): array
    {
        $config = $this->getConfig();
        if (!is_array($config)) {
            $config = [];
        }
        $config['_trusted_subscription_proxy_ips'] = [];

        try {
            $resolver = new SubscriptionTrustedEgressResolver($config);
            $config['trusted_egress_ips'] = $resolver->resolve();
            $config['_trusted_subscription_proxy_ips'] = $resolver->resolveProxyEntries();
        } catch (\Throwable $e) {
            SubscriptionRuleHealth::failed('source', $e);
        }

        return $config;
    }


    private function clientIpMeta(array $ipInfo): array
    {
        return [
            'proxy_ip' => $ipInfo['proxy_ip'] ?? null,
            'client_ip_source' => $ipInfo['client_ip_source'] ?? null,
            'trusted_proxy' => (bool) ($ipInfo['trusted_proxy'] ?? false),
            'cf_ray' => $ipInfo['cf_ray'] ?? null,
        ];
    }

    private function collectOnlineIpsForRisk(int $userId): ?array
    {
        if (!$this->getConfig('enable_multi_region_online_detection', false)) {
            return [];
        }

        try {
            $summary = UserOnlineService::getUserDeviceIps($userId);
            return array_values(array_filter(
                (array) ($summary['ips'] ?? []),
                static fn($ip): bool => is_string($ip) && trim($ip) !== ''
            ));
        } catch (\Throwable $e) {
            SubscriptionRuleHealth::failed('region_online', $e);
            return null;
        }
    }

    private function applyRiskDecisions(
        array $servers,
        User $user,
        array $decisions,
        string $ip,
        string $userAgent,
        array $ipMeta,
        bool &$halt = false
    ): array
    {
        // Only annotate matches already evaluated. Never run later quota checks for an audit.
        $matches = [];
        $primary = null;
        foreach ($decisions as $match) {
            if (!is_array($match)) continue;
            $rule = (string) ($match['code'] ?? 'subscription_risk');
            $matches[$rule] = true;
            if ($primary === null && $this->normalizeRiskAction((string) ($match['action'] ?? 'reset_token_uuid'), $rule) !== 'observe') {
                $primary = $rule;
            }
        }
        $primary ??= array_key_first($matches);
        foreach ($decisions as $decision) {
            if (!is_array($decision)) {
                continue;
            }

            $code = (string) ($decision['code'] ?? 'subscription_risk');
            $reason = (string) ($decision['reason'] ?? '订阅访问行为异常');
            $action = $this->normalizeRiskAction((string) ($decision['action'] ?? 'reset_token_uuid'), $code);
            $meta = array_merge($ipMeta, (array) ($decision['meta'] ?? []), [
                'action' => $action,
                'client_ip' => $ip,
                'user_agent' => $userAgent,
            ]);
            if (count($matches) > 1) {
                $meta['decision_details']['primary'] = $primary;
                $meta['decision_details']['related'] = array_values(array_diff(array_keys($matches), [$primary]));
            }
            $epoch = \App\Services\SubscriptionControlCaseReviewService::observedCredentialEpoch($user, $code, $meta);

            if ($action === 'observe') {
                $this->recordObservation($code, $reason, $user, $meta, $epoch);
                continue;
            }

            $this->interceptRiskDecision($code, $reason, $action === 'throttle' ? 429 : 403, $user, $meta, $epoch);
        }

        return $servers;
    }

    public function scanOnlineIpThreshold(): void
    {
        if (!$this->getConfig('enable_online_ip_threshold', false)) {
            return;
        }

        $threshold = max(1, (int) $this->getConfig('online_ip_threshold', 10));
        try {
            $exceededUsers = app(UserOnlineService::class)->getUsersExceedingOnlineIpThreshold($threshold, 1000);
        } catch (\Throwable $error) {
            SubscriptionRuleHealth::failed('online_ip', $error);
            return;
        }
        if (empty($exceededUsers)) {
            return;
        }

        $columns = ['id', 'email', 'telegram_id'];
        if (SubscriptionRiskResponsePolicy::rotation('online_ip_threshold', $this->getConfig())) {
            array_push($columns, 'uuid', 'token');
        }
        $users = User::query()
            ->select($columns)
            ->whereIn('id', array_keys($exceededUsers))
            ->get()
            ->keyBy('id');

        foreach ($exceededUsers as $userId => $onlineIpCount) {
            $user = $users->get((int) $userId);
            if (!$user) {
                continue;
            }

            try {
                $this->handleOnlineIpThreshold(
                    $user,
                    (int) $onlineIpCount,
                    $threshold,
                    ['source' => 'scheduled_scan'],
                    false
                );
            } catch (\Throwable $error) {
                SubscriptionRuleHealth::failed('online_ip', $error);
            }
        }
    }

    private function handleOnlineIpThreshold(User $user, int $onlineIpCount, int $threshold, array $meta = [], bool $intercept = true): void
    {
        $reason = '在线地址数超阈值';
        $action = $this->normalizeRiskAction('', 'online_ip_threshold');
        if (in_array($action, SubscriptionRiskResponsePolicy::ROTATIONS, true)) {
            $evidence = app(UserOnlineService::class)->onlineRiskEvidence((int) $user->id, $threshold);
            $onlineIpCount = $evidence['count'];
            if ($onlineIpCount <= $threshold) return;

            $now = now()->timestamp;
            $round = ['at' => $now, 'count' => $onlineIpCount, 'confirmed_at' => $evidence['confirmed_at']];
            $rounds = [$round];
            // Only independent scheduled rounds can confirm a marginal excess.
            if ($onlineIpCount <= $threshold + 5) {
                if ($intercept) return;
                $minute = intdiv($now, 60);
                $epoch = hash('sha256', "{$user->token}:{$user->uuid}:{$threshold}:{$action}");
                $key = "subscription_control:online_round:{$user->id}:{$epoch}:";
                $prior = Cache::get($key . ($minute - 1));
                // A rolling upgrade may leave a timestamp without a count. Never invent one.
                $since = is_array($prior) ? ($prior['at'] ?? null) : $prior;
                if (!is_numeric($since) || intdiv((int) $since, 60) !== $minute - 1
                    || (is_array($prior) && (($prior['count'] ?? 0) <= $threshold
                        || ($prior['confirmed_at'] ?? 0) <= 0 || $prior['confirmed_at'] > $since))) {
                    $prior = null;
                }
                $since = $prior === null ? $now - 60 : (int) $since;
                // A stale scan must not become the first round of the next pair.
                if ($evidence['confirmed_at'] <= $since || !Cache::add($key . $minute, $round, 125)) return;
                if ($prior === null || $now - $since < 30) return;
                array_unshift($rounds, is_array($prior) ? $prior : ['at' => $since]);
            }
            $meta['decision_details']['online'] = [
                'source' => $intercept ? 'request' : 'scan',
                'rounds' => $rounds,
            ];
        }
        if (!$intercept && in_array($action, SubscriptionRiskResponsePolicy::ROTATIONS, true)) {
            $meta += ['online_ip_count' => $onlineIpCount, 'threshold' => $threshold];
            try {
                $applied = app(SubscriptionRuleRotation::class)->apply($user, 'online_ip_threshold', $action, $this->getConfig(),
                    accountCooldown: $cooldown, audit: ['reason' => $reason] + $meta, eventId: $meta['audit_event_id']);
                if ($cooldown && Cache::add("subscription_control:scan_rotation_held:{$user->id}", 1, 1800)) {
                    $this->recordObservation('online_ip_threshold', $reason . '，账号冷却中，未重复重置', $user, $meta + [
                        'action' => 'observe', 'credential_rotation_applied' => false,
                    ]);
                }
            } catch (\Throwable $e) {
                SubscriptionRuleHealth::failed('online_ip', $e);
                return;
            }
            if ($applied) {
                $this->recordRiskEvent('online_ip_threshold', $reason, (int) $user->id, $user, $meta + [
                    'action' => $action, 'credential_rotation_applied' => true,
                ]);
            }
            return;
        }
        if ($intercept && $this->normalizeRiskAction('', 'online_ip_threshold') !== 'observe') {
            $this->respondToBehaviorRisk('online_ip_threshold', $reason, $user, $meta + [
                'online_ip_count' => $onlineIpCount, 'threshold' => $threshold,
            ]);
        }
        $cooldownKey = "subscription_control:action_cooldown:{$user->id}:online_ip_threshold";
        $cooldown = max(60, (int) $this->getConfig('notify_cooldown_seconds', 1800));
        $baseMeta = array_merge($meta, [
            'action' => 'observe',
            'online_ip_count' => $onlineIpCount,
            'threshold' => $threshold,
        ]);

        if (!Cache::add($cooldownKey, time(), $cooldown)) {
            Log::info('[SubscriptionControl] 在线唯一IP数超阈值命中冷却窗口，跳过重复处理', [
                'user_id' => $user->id,
                'online_ip_count' => $onlineIpCount,
                'threshold' => $threshold,
                'source' => $meta['source'] ?? 'unknown',
            ]);

            return;
        }

        Log::info('[SubscriptionControl] 在线地址数超阈值，已记录观察', [
            'user_id' => $user->id,
            'online_ip_count' => $onlineIpCount,
            'threshold' => $threshold,
            'source' => $meta['source'] ?? 'unknown',
            'ip' => $meta['client_ip'] ?? null,
            'ua' => $meta['user_agent'] ?? null,
        ]);

        $this->recordObservation('online_ip_threshold', $reason, $user, $baseMeta);

    }

    private function respondToBehaviorRisk(string $code, string $reason, User $user, array $meta = []): void
    {
        $meta['action'] = $this->normalizeRiskAction('', $code);
        if ($meta['action'] === 'observe') {
            $this->recordObservation($code, $reason, $user, $meta);
            return;
        }
        $this->interceptRiskDecision($code, $reason, $meta['action'] === 'throttle' ? 429 : 403, $user, $meta);
    }

    private function normalizeRiskAction(string $action, string $code = ''): string
    {
        return SubscriptionRiskResponsePolicy::configured($code, $action, (array) $this->getConfig());
    }

    private function recordObservation(string $code, string $reason, User $user, array $meta, ?string $epoch = null): void
    {
        // An observation must not skip the remaining access checks when its audit sink fails.
        try { $this->recordRiskEvent($code, $reason, (int) $user->id, $user, $meta, $epoch); }
        catch (\Throwable $e) { SubscriptionRuleHealth::failed('audit', $e); }
    }

    private function recordedAction(string $code, array $meta): string
    {
        if ($code === 'multi_ua_burst') return in_array($meta['action'] ?? '', ['throttle', 'reset_token_uuid'], true) ? $meta['action'] : 'observe';
        if (($meta['credential_rotation_applied'] ?? null) === false) {
            if (($meta['source'] ?? '') === 'scheduled_scan') return 'observe';
            return ($meta['http_status'] ?? null) === 429 ? 'throttle' : 'block';
        }
        // Background scans have no subscription request to deny.
        return ($meta['source'] ?? null) === 'scheduled_scan' && $code === 'online_ip_threshold' && !in_array($meta['action'] ?? '', SubscriptionRiskResponsePolicy::ROTATIONS, true)
            ? 'observe' : $this->normalizeRiskAction((string) ($meta['action'] ?? ''), $code);
    }

    private function interceptRiskDecision(string $code, string $reason, int $status, User $user, array $meta = [], ?string $epoch = null): never
    {
        if (!empty($meta['prior_rules'])) {
            $meta['decision_details']['primary'] = $code;
            $meta['decision_details']['related'] = array_values(array_unique($meta['prior_rules']));
        }
        $desired = SubscriptionRiskResponsePolicy::rotation($code, $this->getConfig());
        $meta['action'] = $this->normalizeRiskAction((string) ($meta['action'] ?? ''), $code);
        if ($code === 'behavior_baseline_observation' && $desired !== null) {
            $score = $meta['risk_score'] ?? null;
            $throttle = (new SubscriptionBehaviorBaseline($this->getConfig()))->throttleReason(
                (int) $user->id, (string) $user->token, is_int($score) ? $score : null
            );
            if ($throttle !== null) {
                $meta['action'] = 'throttle';
                $meta['credential_rotation_applied'] = false;
                $status = 429;
                $reason = $throttle;
            }
        }
        if ($desired !== null && $meta['action'] === $desired) {
            $config = $this->getConfig();
            $response = SubscriptionRiskResponsePolicy::responseWithRotation($code, $config);
            if ($response === 'throttle') $status = 429;
            $banIp = $response === 'block_and_ban_ip' && ($meta['permanent_source_ip_block_status'] ?? null) === 'pending'
                ? $meta['permanent_source_ip_block_ip'] : null;
            try {
                $applied = app(SubscriptionRuleRotation::class)->apply($user, $code, $desired, $config,
                    $meta['quota_start'] ?? null, $banIp, $banStatus, $cooldown, ['reason' => $reason] + $meta, $meta['audit_event_id']);
            } catch (\Throwable) {
                $this->intercept(response('未确认凭据更新，请稍后重试。', 503, ['Cache-Control' => 'no-store']));
            }
            if ($banStatus !== null) {
                $meta['permanent_source_ip_block_status'] = $banStatus;
                $meta['permanent_source_ip_blocked'] = true;
                $reason = '恶意 UA 命中，订阅来源 IP 已永久封禁';
            }
            $meta['credential_rotation_applied'] = $applied;
            if ($cooldown) $reason .= '，账号冷却中，未重复重置';
            if (!$applied && !$cooldown && $banStatus === null) $this->intercept(response('订阅请求已拒绝；未再次更新凭据。', $status,
                ['Cache-Control' => 'no-store'] + ($status === 429 ? ['Retry-After' => '60'] : [])));
        }
        $meta['http_status'] = $status;
        try {
            $this->recordRiskEvent($code, $reason, (int) $user->id, $user, $meta, $epoch);
        } catch (\Throwable $e) {
            SubscriptionRuleHealth::failed('audit', $e);
        }
        $headers = ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store'];
        if ($status === 429) $headers['Retry-After'] = '60';
        $this->intercept(response($this->buildBlockMessage($code, $reason, $meta), $status, $headers));
    }

    private function recordRiskEvent(string $code, string $reason, int $userId = null, ?User $user = null, array $meta = [], ?string $epoch = null): void
    {
        $action = $this->recordedAction($code, $meta);
        $meta['action'] = $action;
        $observationOnly = $action === 'observe';
        if (!$observationOnly) {
            Cache::increment('subscription_control:blocked_count:' . date('Y-m-d'));
        }

        // 记录最近一次拦截事件，便于用户在面板中定位原因
        if ($userId) {
            if (!$observationOnly) {
                $eventTtl = 60 * 60 * 24 * 3;
                Cache::put("subscription_control:last_event:{$userId}", [
                    'code' => $code,
                    'action' => $action,
                    'reason' => $reason,
                    'at' => time(),
                    'online_ip_count' => isset($meta['online_ip_count']) ? (int) $meta['online_ip_count'] : null,
                    'source_user_count' => isset($meta['source_user_count']) ? (int) $meta['source_user_count'] : null,
                    'risk_score' => isset($meta['risk_score']) ? (int) $meta['risk_score'] : null,
                    'hit_count' => isset($meta['hit_count']) ? (int) $meta['hit_count'] : null,
                    'signals' => $meta['signals'] ?? null,
                    'active_plan_user' => isset($meta['active_plan_user']) ? (bool) $meta['active_plan_user'] : null,
                    'used_traffic' => isset($meta['used_traffic']) ? (int) $meta['used_traffic'] : null,
                    'transfer_enable' => isset($meta['transfer_enable']) ? (int) $meta['transfer_enable'] : null,
                    'threshold' => isset($meta['threshold']) ? (int) $meta['threshold'] : null,
                    'ip_asn' => isset($meta['ip_asn']) ? (int) $meta['ip_asn'] : null,
                    'ip_prefix' => $meta['ip_prefix'] ?? null,
                    'ip_country' => $meta['ip_country'] ?? null,
                    'ip_registry' => $meta['ip_registry'] ?? null,
                    'ip_org' => $meta['ip_org'] ?? null,
                    'ip_type' => $meta['ip_type'] ?? null,
                    'ip_risk_tags' => $meta['ip_risk_tags'] ?? null,
                ], $eventTtl);
            }
            try {
                if (!$user) {
                    $user = User::query()->select(['id', 'email', 'telegram_id'])->find($userId);
                }
            } catch (\Throwable $e) {
                Log::warning('[SubscriptionControl] 风控用户信息读取失败', [
                    'user_id' => $userId,
                    'code' => $code,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $notificationResult = [
            'cooldown_hit' => false,
            'email_sent' => false,
            'telegram_sent' => false,
        ];

        if ($user && !$observationOnly) {
            try {
                $notificationResult = $this->sendRiskNotifications($user, $code, $reason, $meta);
            } catch (\Throwable $e) {
                Log::warning('[SubscriptionControl] 风控通知发送失败', [
                    'user_id' => $userId,
                    'code' => $code,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->appendRecentEvent($userId, $user?->email, $code, $reason, $meta, $notificationResult, $epoch);
    }

    private function buildBlockMessage(string $code, string $reason, array $meta = []): string
    {
        $action = $this->recordedAction($code, $meta);
        $status = (int) ($meta['http_status'] ?? 403);
        $lines = [
            "订阅请求已被系统限制（{$status}）。",
        ];

        if ($action === 'throttle') {
            $lines[] = '本次订阅请求已限流，请至少等待 60 秒后重试；若仍超出所设时间窗口的额度，请等待窗口恢复。现有节点凭据未被重置。';
        } elseif ($code === 'credential_rotation_failed') {
            $lines[] = '系统未确认凭据更新成功，请稍后重试；不要按已重置处理。';
        } elseif (in_array($action, ['reset_subscription','reset_uuid'], true)) {
            $lines[] = $this->buildActionText($code, $meta);
        } elseif ($action === 'reset_token_uuid') {
            $lines[] = '订阅凭据已更新，请登录面板重新导入。旧节点凭据需等待节点应用更新后失效；已有连接是否断开取决于节点和协议。';
        } elseif ($code === 'source_ip_denylist' || ($code === 'ua_blacklist' && ($meta['permanent_source_ip_blocked'] ?? false))) {
            $lines[] = '当前订阅来源网络被限制，订阅请求已拒绝；系统不会重置您的订阅链接和节点凭据。';
        } elseif ($code === 'ua_blacklist') {
            $lines[] = '当前订阅请求已拒绝；未确认永久封禁来源 IP。您的订阅链接和节点凭据保持不变。';
        } elseif (in_array($code, ['ua_block_only', 'client_ua_not_allowed'], true)) {
            $lines[] = '当前客户端不允许直接访问订阅；系统不会封禁您的来源 IP，也不会重置您的订阅链接和节点凭据。';
        } else {
            $lines[] = '请检查客户端/网络环境后重试，或登录面板查看提示信息。';
        }

        // 不直接暴露UA关键词等敏感细节，仅给出粗粒度原因，便于定位
        $displayReason = trim((string) $reason);
        if ($displayReason !== '') {
            $lines[] = "原因：{$displayReason}";
        }

        // 追加通用自查项
        $lines[] = '常见触发：浏览器/不支持的客户端访问订阅、频繁刷新订阅、短时间内切换过多IP。';

        return implode("\n", $lines) . "\n";
    }

    /**
     * 将配置字符串拆分为关键词数组，支持逗号或换行分隔
     */
    private function parseKeywordList(string $input): array
    {
        if (trim($input) === '') {
            return [];
        }

        $parts = preg_split('/[\r\n，,]+/', $input);
        return array_values(array_filter(array_map('trim', $parts), fn($item) => $item !== ''));
    }

    private function sendRiskNotifications(User $user, string $code, string $reason, array $meta = []): array
    {
        $result = [
            'cooldown_hit' => false,
            'email_sent' => false,
            'telegram_sent' => false,
        ];

        $cooldown = max(60, (int) $this->getConfig('notify_cooldown_seconds', 1800));
        $cooldownKey = "subscription_control:notify_cooldown:{$user->id}:{$code}";

        if (!Cache::add($cooldownKey, time(), $cooldown)) {
            $result['cooldown_hit'] = true;
            return $result;
        }

        $contextService = app(NotificationSiteContextService::class);
        $notificationContext = $contextService->forUser($user);
        $subject = $this->buildNotificationSubject((string) $notificationContext['app_name']);
        $content = $this->buildNotificationContent($code, $reason, $meta, $notificationContext);

        if ($this->getConfig('enable_email_notice', true) && !empty($user->email)) {
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => $subject,
                'template_name' => 'notify',
                'template_value' => $contextService->templateValues($notificationContext, [
                    'content' => $content,
                ]),
                'dispatch_context' => $contextService->dispatchContext($notificationContext),
            ]);
            Log::info('[SubscriptionControl] 风控邮件已提交', [
                'user_id' => $user->id,
                'code' => $code,
                'email' => $user->email,
            ]);
            $result['email_sent'] = true;
        }

        if (
            $this->getConfig('enable_telegram_notice', true)
            && !empty($user->telegram_id)
            && trim((string) admin_setting('telegram_bot_token', '')) !== ''
        ) {
            SendTelegramJob::dispatch(
                (int) $user->telegram_id,
                $this->buildTelegramMessage($code, $reason, $meta, $notificationContext)
            );
            Log::info('[SubscriptionControl] 风控 TG 消息已提交', [
                'user_id' => $user->id,
                'code' => $code,
                'telegram_id' => $user->telegram_id,
            ]);
            $result['telegram_sent'] = true;
        }

        return $result;
    }

    private function buildNotificationSubject(?string $appName = null): string
    {
        $appName = trim((string) ($appName ?: admin_setting('app_name', 'XBoard')));

        return '[' . ($appName !== '' ? $appName : 'XBoard') . '] 订阅风控提醒';
    }

    private function buildNotificationContent(string $code, string $reason, array $meta = [], array $notificationContext = []): string
    {
        $lines = [
            '检测到您的订阅触发了风控规则。',
            '时间：' . date('Y-m-d H:i:s'),
            '类型：' . $reason,
            '处理：' . $this->buildActionText($code, $meta),
        ];

        if ($code === 'online_ip_threshold') {
            $threshold = max(1, (int) ($meta['threshold'] ?? 0));
            $onlineIpCount = max(0, (int) ($meta['online_ip_count'] ?? 0));
            if ($onlineIpCount > 0 && $threshold > 0) {
                $lines[] = "当前在线唯一IP数：{$onlineIpCount}（阈值 {$threshold}）";
            }
        }

        if ($code === 'subscription_leak_guard') {
            $score = max(0, (int) ($meta['risk_score'] ?? 0));
            $threshold = max(1, (int) ($meta['score_threshold'] ?? $meta['threshold'] ?? 0));
            if ($score > 0 && $threshold > 0) {
                $lines[] = "风险分：{$score}（阈值 {$threshold}）";
            }
        }

        if (!empty($meta['client_ip'])) {
            $lines[] = '来源IP：' . (string) $meta['client_ip'];
        }
        if (!empty($meta['user_agent'])) {
            $lines[] = '客户端UA：' . (string) $meta['user_agent'];
        }
        $siteSource = $this->buildNotificationSiteSourceText($notificationContext);
        if ($siteSource !== '') {
            $lines[] = $siteSource;
        }

        return implode("\n", $lines);
    }

    private function buildNotificationSiteSourceText(array $notificationContext = []): string
    {
        $appName = trim((string) ($notificationContext['app_name'] ?? admin_setting('app_name', '')));
        $brandSource = strtolower(trim((string) ($notificationContext['brand_source'] ?? 'main')));
        $sourceLabel = match ($brandSource) {
            'agent' => '代理站点',
            'site' => '分站',
            default => '主站',
        };
        return '站点来源：' . ($appName !== '' ? "{$appName}（{$sourceLabel}）" : $sourceLabel);
    }

    private function buildTelegramMessage(string $code, string $reason, array $meta = [], array $notificationContext = []): string
    {
        $lines = [
            $this->buildNotificationSubject((string) ($notificationContext['app_name'] ?? '')),
            '检测到您的订阅触发了风控规则。',
            '类型：' . $reason,
            '处理：' . $this->buildActionText($code, $meta),
        ];

        if ($code === 'online_ip_threshold') {
            $threshold = max(1, (int) ($meta['threshold'] ?? 0));
            $onlineIpCount = max(0, (int) ($meta['online_ip_count'] ?? 0));
            if ($onlineIpCount > 0 && $threshold > 0) {
                $lines[] = "当前在线唯一IP数：{$onlineIpCount}（阈值 {$threshold}）";
            }
        }

        if ($code === 'subscription_leak_guard') {
            $score = max(0, (int) ($meta['risk_score'] ?? 0));
            $threshold = max(1, (int) ($meta['score_threshold'] ?? $meta['threshold'] ?? 0));
            if ($score > 0 && $threshold > 0) {
                $lines[] = "风险分：{$score}（阈值 {$threshold}）";
            }
        }

        if (!empty($meta['client_ip'])) {
            $lines[] = '来源IP：' . (string) $meta['client_ip'];
        }
        $siteSource = $this->buildNotificationSiteSourceText($notificationContext);
        if ($siteSource !== '') {
            $lines[] = $siteSource;
        }

        return implode("\n", $lines);
    }

    private function buildActionText(string $code, array $meta = []): string
    {
        $action = $this->recordedAction($code, $meta);

        return match ($action) {
            'reset_subscription' => '仅订阅链接已重置，请重新获取链接；节点 UUID 未改变。',
            'reset_uuid' => '仅节点 UUID 已重置，节点同步后旧 UUID 失效；请用原订阅链接更新客户端。',
            'reset_token_uuid' => '订阅凭据已更新，请重新获取并导入。节点凭据需等待节点应用更新后失效，不能据此确认已有连接已断开。',
            'throttle' => '本次订阅请求已限流；请等待检测窗口额度恢复后重试，订阅链接和节点凭据未重置。',
            'observe' => '已记录观察，未拦截订阅、未重置凭据。',
            'block' => '当前订阅来源网络被限制，订阅请求已拒绝，订阅链接和节点凭据未重置。',
            default => '本次订阅请求已被拦截，请检查客户端或网络环境后重试。',
        };
    }

    private function appendRecentEvent(?int $userId, ?string $email, string $code, string $reason, array $meta = [], array $notificationResult = [], ?string $epoch = null): void
    {
        if (isset($meta['audit_event_id'])) $meta['decision_details']['receipt'] = 'linked';
        $events = Cache::get(self::RECENT_EVENTS_KEY, []);
        if (!is_array($events)) {
            $events = [];
        }

        $event = [
            'id' => $meta['audit_event_id'] ?? uniqid('sc_', true),
            'decision_details' => $meta['decision_details'] ?? null,
            'user_id' => $userId,
            'email' => $email,
            'code' => $code,
            'reason' => $reason,
            'action' => $this->recordedAction($code, $meta),
            'http_status' => $meta['http_status'] ?? null,
            'credential_rotation_applied' => $meta['credential_rotation_applied'] ?? null,
            'permanent_source_ip_block_status' => $meta['permanent_source_ip_block_status'] ?? null,
            'client_ip' => $meta['client_ip'] ?? null,
            'proxy_ip' => $meta['proxy_ip'] ?? null,
            'client_ip_source' => $meta['client_ip_source'] ?? null,
            'trusted_proxy' => isset($meta['trusted_proxy']) ? (bool) $meta['trusted_proxy'] : null,
            'cf_ray' => $meta['cf_ray'] ?? null,
            'ip_asn' => isset($meta['ip_asn']) ? (int) $meta['ip_asn'] : null,
            'ip_prefix' => $meta['ip_prefix'] ?? null,
            'ip_country' => $meta['ip_country'] ?? null,
            'ip_registry' => $meta['ip_registry'] ?? null,
            'ip_org' => $meta['ip_org'] ?? null,
            'ip_type' => $meta['ip_type'] ?? null,
            'ip_risk_tags' => $meta['ip_risk_tags'] ?? null,
            'source_ip_deny_match_type' => $meta['source_ip_deny_match_type'] ?? null,
            'source_ip_deny_match' => $meta['source_ip_deny_match'] ?? null,
            'user_agent' => $meta['user_agent'] ?? null,
            'ua_category' => $meta['ua_category'] ?? null,
            'ua_categories' => $meta['ua_categories'] ?? null,
            'region' => $meta['region'] ?? null,
            'regions' => $meta['regions'] ?? null,
            'online_regions' => $meta['online_regions'] ?? null,
            'online_ip_count' => isset($meta['online_ip_count']) ? (int) $meta['online_ip_count'] : null,
            'source_user_count' => isset($meta['source_user_count']) ? (int) $meta['source_user_count'] : null,
            'source_user_threshold' => isset($meta['source_user_threshold']) ? (int) $meta['source_user_threshold'] : null,
            'ip_count' => isset($meta['ip_count']) ? (int) $meta['ip_count'] : null,
            'risk_score' => isset($meta['risk_score']) ? (int) $meta['risk_score'] : null,
            'score_threshold' => isset($meta['score_threshold']) ? (int) $meta['score_threshold'] : null,
            'hit_count' => isset($meta['hit_count']) ? (int) $meta['hit_count'] : null,
            'signals' => $meta['signals'] ?? null,
            'active_plan_user' => isset($meta['active_plan_user']) ? (bool) $meta['active_plan_user'] : null,
            'used_traffic' => isset($meta['used_traffic']) ? (int) $meta['used_traffic'] : null,
            'transfer_enable' => isset($meta['transfer_enable']) ? (int) $meta['transfer_enable'] : null,
            'threshold' => isset($meta['threshold']) ? (int) $meta['threshold'] : null,
            'cooldown_hit' => (bool) ($notificationResult['cooldown_hit'] ?? false),
            'email_sent' => (bool) ($notificationResult['email_sent'] ?? false),
            'telegram_sent' => (bool) ($notificationResult['telegram_sent'] ?? false),
            'created_at' => time(),
        ];

        array_unshift($events, $event);

        if (count($events) > self::RECENT_EVENTS_LIMIT) {
            $events = array_slice($events, 0, self::RECENT_EVENTS_LIMIT);
        }

        Cache::put(self::RECENT_EVENTS_KEY, $events, 60 * 60 * 24 * 3);
        (new SubscriptionControlEventStore())->append($event, $this->eventRetentionDays(), $epoch);
    }

    private function eventRetentionDays(): int
    {
        return max(3, min(30, (int) $this->getConfig('event_retention_days', 14)));
    }

    private function recordPullTelemetry(string $metric): void
    {
        if (!in_array($metric, ['pulls', 'allowed', 'errors'], true)) {
            return;
        }

        $key = 'subscription_control:telemetry:' . $metric . ':' . date('Y-m-d');
        try {
            Cache::add($key, 0, 60 * 60 * 24 * 31);
            Cache::increment($key);
        } catch (\Throwable) {
            rescue(static fn () => Log::warning('[SubscriptionControl] Pull telemetry unavailable', ['metric' => $metric]), null, false);
        }
    }
}
