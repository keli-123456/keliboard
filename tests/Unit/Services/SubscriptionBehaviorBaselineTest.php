<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\RiskCenter\Rules\SubscriptionRiskAnalyzer;
use App\Services\RiskCenter\Rules\SubscriptionBehaviorBaseline as BuiltinBaseline;
use Illuminate\Support\Facades\Cache;
use Plugin\SubscriptionControl\Services\SubscriptionBehaviorBaseline;
use Tests\TestCase;

final class SubscriptionBehaviorBaselineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_it_waits_for_a_mature_baseline_before_reporting_deviation(): void
    {
        $baseline = new SubscriptionBehaviorBaseline([
            'behavior_baseline_min_observations' => 8,
            'behavior_baseline_score_threshold' => 45,
        ]);

        for ($index = 0; $index < 8; $index++) {
            $this->assertNull($baseline->observe(
                1001,
                'token-a',
                'ip-a',
                'sing-box',
                '中国/广东',
                ['中国/广东'],
                false,
                false,
                true
            ));
        }

        $event = $baseline->observe(
            1001,
            'token-a',
            'ip-b',
            'script',
            '美国',
            ['中国/广东'],
            false,
            true,
            false
        );

        $this->assertNotNull($event);
        $this->assertGreaterThanOrEqual(45, $event['risk_score']);
        $this->assertContains('behavior_new_risky_ua', $event['signals']);
        $this->assertContains('behavior_new_region', $event['signals']);
        $this->assertContains('behavior_new_ip', $event['signals']);
        $this->assertContains('behavior_online_region_mismatch', $event['signals']);
        $this->assertContains('behavior_combined_deviation', $event['signals']);
    }

    public function test_a_single_low_weight_change_remains_observation_free(): void
    {
        $baseline = new SubscriptionBehaviorBaseline([
            'behavior_baseline_min_observations' => 3,
            'behavior_baseline_score_threshold' => 45,
        ]);

        for ($index = 0; $index < 3; $index++) {
            $baseline->observe(1002, 'token-b', 'ip-a', 'sing-box', '中国/上海', ['中国/上海'], false, false, true);
        }

        $this->assertNull($baseline->observe(
            1002,
            'token-b',
            'ip-b',
            'mihomo',
            '中国/上海',
            ['中国/上海'],
            false,
            false,
            true
        ));
    }

    public function test_it_never_stores_the_plain_subscription_token_in_cache_keys(): void
    {
        $baseline = new SubscriptionBehaviorBaseline([
            'behavior_baseline_min_observations' => 3,
        ]);

        $baseline->observe(1003, 'plain-secret-token', 'ip-a', 'sing-box', '日本', ['日本']);

        $this->assertFalse(Cache::has('subscription_control:behavior_baseline:1003:plain-secret-token'));
    }

    private function matureAnalyzer(): SubscriptionRiskAnalyzer
    {
        $analyzer = new SubscriptionRiskAnalyzer([
            'enable_behavior_baseline_observation' => true,
            'behavior_baseline_min_observations' => 3,
            'behavior_baseline_score_threshold' => 1,
            'ua_reset_exclude_keywords' => "Other,\n  ClashforWindows/0.19.23  ，Another",
            'enable_ip_intelligence' => false,
            'ip_region_overrides' => ['192.0.2.1' => 'region-a', '192.0.2.2' => 'region-b'],
        ]);
        for ($i = 0; $i < 3; $i++) {
            self::assertSame([], $analyzer->inspectSubscriptionPull(17, 'sample', '192.0.2.1', 'Sparkle/1'));
        }
        return $analyzer;
    }

    public function test_excluded_ua_neither_scores_nor_teaches_the_whole_legacy_category(): void
    {
        $analyzer = $this->matureAnalyzer();
        self::assertSame([], $analyzer->inspectSubscriptionPull(17, 'sample', '192.0.2.1', 'Desktop CLASHFORWINDOWS/0.19.23 win64'));
        $next = $analyzer->inspectSubscriptionPull(17, 'sample', '192.0.2.1', 'ClashforWindows/0.19.24');
        self::assertCount(1, $next);
        self::assertSame(['behavior_new_risky_ua'], $next[0]['meta']['signals']);
        self::assertSame(35, $next[0]['meta']['risk_score']);
    }

    public function test_managed_exit_does_not_score_or_train_geography_but_keeps_ua_and_timing(): void
    {
        $engine = new \App\Services\RiskCenter\Rules\SubscriptionBehaviorBaseline([
            'behavior_baseline_min_observations' => 3, 'behavior_baseline_score_threshold' => 1,
        ]);
        for ($i = 0; $i < 3; $i++) $engine->observe(17, 'sample', 'home', 'mobile', 'home');
        $key = 'subscription_control:behavior_baseline:17:' . hash('sha256', 'sample');
        Cache::put($key, array_replace(Cache::get($key), ['last_seen_at' => time()-1, 'average_interval_seconds' => 300]), 600);
        $event = $engine->observe(17, 'sample', 'managed', 'mobile', 'overseas', ['home'], true);
        self::assertSame(['behavior_pull_burst'], $event['signals']);
        self::assertSame(['home'], $event['regions']);
        self::assertSame(1, $event['ip_count']);
        $event = $engine->observe(17, 'sample', 'managed', 'script', 'overseas', ['home'], true, true);
        self::assertContains('behavior_new_risky_ua', $event['signals']);
        self::assertNotContains('behavior_online_region_mismatch', $event['signals']);
        $event = $engine->observe(17, 'sample', 'unmanaged', 'mobile', 'overseas', ['home']);
        self::assertContains('behavior_new_region', $event['signals']);
        self::assertContains('behavior_online_region_mismatch', $event['signals']);
    }

    public function test_enforcement_has_a_floor_but_does_not_lower_a_higher_admin_threshold(): void
    {
        foreach ([[1, 'observe', 35], [1, 'reset_token_uuid', null], [80, 'reset_uuid', null]] as [$threshold, $action, $score]) {
            $token = $action;
            $rule = new \App\Services\RiskCenter\Rules\SubscriptionBehaviorBaseline([
                'behavior_baseline_min_observations' => 3, 'behavior_baseline_score_threshold' => $threshold,
                'response_behavior_baseline' => $action,
            ]);
            for ($i=0; $i<3; $i++) $rule->observe(17, $token, 'home', 'mobile', 'home');
            $event = $threshold === 80
                ? $rule->observe(17, $token, 'away', 'script', 'home', ['away'])
                : $rule->observe(17, $token, 'home', 'new-app', 'home');
            self::assertSame($score, $event['risk_score'] ?? null);
        }
    }

    public function test_same_network_change_keeps_three_facts_but_counts_as_one_dimension(): void
    {
        $analyzer = $this->matureAnalyzer();
        $event = $analyzer->inspectSubscriptionPull(17, 'sample', '192.0.2.2', 'ClashforWindows/0.19.23',
            ['online_ips' => ['192.0.2.1']])[0]['meta'];
        self::assertSame(30, $event['risk_score']);
        self::assertSame(['behavior_new_region', 'behavior_new_ip', 'behavior_online_region_mismatch'], $event['signals']);
    }

    public function test_observed_throttled_and_suppressed_hits_do_not_change_mature_samples(): void
    {
        foreach (['observe', 'reset_token_uuid'] as $action) {
            $rule = new BuiltinBaseline(['response_behavior_baseline' => $action]);
            $key = 'subscription_control:behavior_baseline:17:'.hash('sha256', $action);
            for ($i=0; $i<8; $i++) $rule->observe(17, $action, 'old', 'mobile', 'home');
            $original = array_replace(Cache::get($key), ['last_seen_at'=>time()-2, 'average_interval_seconds'=>300]);
            Cache::put($key, $original, 600);
            $first = $rule->observe(17, $action, 'new', 'script', 'away', ['home']);
            self::assertSame(105, $first['risk_score']);
            for ($i=0; $i<10; $i++) {
                self::assertNull($rule->observe(17, $action, 'new', 'script', 'away', ['home']));
            }
            self::assertSame($original, Cache::get($key));
            self::assertSame(85, $rule->observe(17, $action, 'new', 'script', 'home', ['home'])['risk_score']);
            self::assertSame($original, Cache::get($key));
        }
    }

    public function test_another_rule_takes_priority_without_training_or_consuming_baseline_cooldown(): void
    {
        $normal = $this->matureAnalyzer();
        $key = 'subscription_control:behavior_baseline:17:'.hash('sha256', 'sample');
        $original = Cache::get($key);
        $guard = new SubscriptionRiskAnalyzer([
            'enable_client_ua_whitelist'=>true, 'enable_behavior_baseline_observation'=>true,
            'behavior_baseline_min_observations'=>3, 'behavior_baseline_score_threshold'=>1,
            'enable_ip_intelligence'=>false, 'ip_region_overrides'=>['192.0.2.1'=>'region-a'],
        ]);
        $decision = $guard->inspectSubscriptionPull(17, 'sample', '192.0.2.1', 'curl/8');
        self::assertSame(['client_ua_not_allowed'], array_column($decision,'code'));
        self::assertSame($original, Cache::get($key));
        $next = $normal->inspectSubscriptionPull(17, 'sample', '192.0.2.1', 'curl/8');
        self::assertSame(['behavior_new_risky_ua'], $next[0]['meta']['signals']);
    }

    public function test_high_trigger_does_not_teach_a_risky_deviation_and_clean_pulls_still_train(): void
    {
        $rule = new BuiltinBaseline(['behavior_baseline_score_threshold'=>95]);
        $key = 'subscription_control:behavior_baseline:17:'.hash('sha256', 'sample');
        for ($i=0; $i<8; $i++) $rule->observe(17,'sample','old','mobile','home');
        $original = Cache::get($key);
        self::assertNull($rule->observe(17, 'sample', 'new', 'script', 'away'));
        self::assertSame($original, Cache::get($key));
        self::assertNull($rule->observe(17, 'sample', 'old', 'mobile', 'home'));
        self::assertSame(9, Cache::get($key)['observations']);
    }

    public static function independentSignals(): array
    {
        return [
            'region only' => [false, true, ['behavior_online_region_mismatch'], 20],
            'burst only' => [true, false, ['behavior_pull_burst'], 25],
            'region and burst' => [true, true, ['behavior_pull_burst', 'behavior_online_region_mismatch', 'behavior_combined_deviation'], 60],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('independentSignals')]
    public function test_exclusion_removes_only_the_ua_evidence(bool $burst, bool $mismatch, array $signals, int $score): void
    {
        $analyzer = $this->matureAnalyzer();
        if ($burst) {
            $key = 'subscription_control:behavior_baseline:17:' . hash('sha256', 'sample');
            Cache::put($key, array_replace(Cache::get($key), ['last_seen_at' => time()-1, 'average_interval_seconds' => 300]), 600);
        }
        $result = $analyzer->inspectSubscriptionPull(17, 'sample', '192.0.2.1', 'ClashforWindows/0.19.23',
            ['online_ips' => [$mismatch ? '192.0.2.2' : '192.0.2.1']]);
        self::assertCount(1, $result);
        self::assertSame($signals, $result[0]['meta']['signals']);
        self::assertSame($score, $result[0]['meta']['risk_score']);
    }
}
