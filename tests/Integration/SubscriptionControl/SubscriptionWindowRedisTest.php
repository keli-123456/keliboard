<?php

namespace Tests\Integration\SubscriptionControl;

use App\Services\RiskCenter\Rules\SubscriptionRiskAnalyzer;
use App\Services\RiskCenter\Rules\SubscriptionRuleHealth;
use App\Services\RiskCenter\Rules\SubscriptionWindow;
use Tests\Support\WithBurstRedis;
use Tests\TestCase;

final class SubscriptionWindowRedisTest extends TestCase
{
    use WithBurstRedis;

    public function test_region_source_and_leak_windows_honor_seconds_and_repeated_values(): void
    {
        $this->withBurstRedis(function (\Redis $redis) {
            config(['cache.default' => 'redis']);
            $rules = new SubscriptionRiskAnalyzer([
                'enable_ip_intelligence' => false,
                'enable_multi_region_pull_detection' => true, 'multi_region_pull_window_seconds' => 30,
                'multi_region_pull_allowed_count' => 1,
                'ip_region_overrides' => ['192.0.2.1' => 'home', '192.0.2.2' => 'away'],
                'enable_source_batch_detection' => true, 'source_batch_window_seconds' => 5, 'source_batch_user_threshold' => 2,
            ]);
            $pull = fn ($id, $n, $ua) => $rules->inspectSubscriptionPull($id, 'link', "192.0.2.$n", $ua);
            self::assertSame([], $pull(1, 1, 'mihomo/1'));
            self::assertSame([], $pull(1, 1, 'mihomo/2'));
            $region = 'ua-test:subscription_control:risk:region:1:'.hash('sha256','link').':window';
            $source = 'ua-test:subscription_control:risk:source_batch:{'.hash('sha256','192.0.2.1').'}:window';
            self::assertGreaterThan(0, $redis->ttl($region));
            self::assertLessThanOrEqual(30, $redis->ttl($region));
            self::assertSame(1, $redis->zCard($source));
            self::assertLessThanOrEqual(5, $redis->ttl($source));
            $hit = $pull(2, 1, 'Surge/5')[0];
            self::assertSame('source_batch_pull', $hit['code']);
            self::assertSame(2, $hit['meta']['source_user_count']);
            self::assertSame(['mihomo', 'surge'], $hit['meta']['source_ua_categories']);
            $at = $redis->zScore($region, 'home');
            $redis->zAdd($region, $at - 30000000, 'outside');
            $redis->zAdd($region, $at - 26000000, 'inside');
            self::assertSame(['away','home','inside'], $pull(1, 2, 'mihomo/2')[0]['meta']['regions']);
            $leak = new \ReflectionMethod($rules, 'rememberLeakGuardHit');
            self::assertSame(1, $leak->invoke($rules, 1, 'link', 5));
            self::assertSame(2, $leak->invoke($rules, 1, 'link', 5));
            self::assertSame(1, $leak->invoke($rules, 1, 'changed', 5));
            self::assertSame([], SubscriptionRuleHealth::recent());
        });
    }

    public function test_one_failed_counter_cannot_discard_other_decisions(): void
    {
        $this->withBurstRedis(function (\Redis $redis) {
            config(['cache.default' => 'redis']);
            $analyzer = new SubscriptionRiskAnalyzer([
                'enable_ip_intelligence' => false,
                'enable_client_ua_whitelist' => true, 'client_ua_whitelist' => 'mihomo',
                'enable_source_batch_detection' => true,
                'enable_multi_ua_detection' => true, 'multi_ua_allowed_count' => 1,
            ]);
            $source = 'ua-test:subscription_control:risk:source_batch:{'.hash('sha256','192.0.2.1').'}:window';
            $redis->set($source.':categories', 'malformed');
            $analyzer->inspectSubscriptionPull(2, 'link', '192.0.2.1', 'mihomo/1');
            $hits = $analyzer->inspectSubscriptionPull(2, 'link', '192.0.2.1', 'fixture-unknown/1');
            self::assertSame(['client_ua_not_allowed', 'multi_ua_pull'], array_column($hits, 'code'));
            self::assertSame(0, $redis->exists($source), 'A failed category write must not leave the account counted.');
            self::assertSame(['source_batch'], SubscriptionRuleHealth::recent());
            self::assertLessThanOrEqual(300, $redis->ttl('ua-test:risk:subscription:failure:source_batch'));
        });
    }

    public function test_parallel_workers_count_each_account_once_and_keep_all_categories(): void
    {
        $this->withBurstRedis(function (\Redis $redis, int $port, string $password) {
            config(['cache.default' => 'redis']);
            $sha = $redis->script('load', file_get_contents(resource_path('risk-center/subscription-window.lua')));
            $key = 'ua-test:batch:{source}';
            $command = static function (...$parts) {
                $bytes = '*'.count($parts)."\r\n";
                foreach ($parts as $part) $bytes .= '$'.strlen($part)."\r\n".$part."\r\n";
                return $bytes;
            };
            $sockets = [];
            try {
                for ($i = 0; $i < 24; ++$i) {
                    $s = stream_socket_client("tcp://127.0.0.1:$port", timeout: 1);
                    $sockets[] = $s;
                    stream_set_timeout($s, 2);
                    fwrite($s, $command('AUTH', $password));
                    self::assertSame("+OK\r\n", fgets($s));
                }
                foreach ($sockets as $i => $s) {
                    fwrite($s, $command('EVALSHA', $sha, '2', $key, $key.':categories', '30',
                        (string) ($i % 12), 'type'.($i % 3), '1'));
                }
                $new = $first = 0;
                foreach ($sockets as $s) {
                    self::assertSame("*4\r\n", fgets($s));
                    if (fgets($s) === ":0\r\n") ++$first;
                    if (fgets($s) === ":1\r\n") ++$new;
                    self::assertStringStartsWith(':', fgets($s));
                    self::assertSame("*0\r\n", fgets($s));
                }
                self::assertSame(1, $first);
                self::assertSame(12, $new);
                $state = SubscriptionWindow::remember('batch:{source}', '1', 30, 'type0');
                self::assertFalse($state['was_new']);
                self::assertSame(12, $state['count']);
                self::assertSame(['type0','type1','type2'], $state['values']);
            } finally {
                foreach ($sockets as $s) fclose($s);
            }
        });
    }
}
