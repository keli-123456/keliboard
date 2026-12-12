<?php

namespace Tests\Integration\SubscriptionControl;

use Tests\Support\WithBurstRedis;
use Tests\TestCase;

final class SubscriptionUaBurstRedisTest extends TestCase
{
    use WithBurstRedis;

    public function test_family_window_uses_thirty_seconds_and_deduplicates_retries(): void
    {
        $this->withBurstRedis(function (\Redis $redis) {
            config(['cache.default' => 'redis']);
            $analyzer = new \App\Services\RiskCenter\Rules\SubscriptionRiskAnalyzer([
                'enable_multi_ua_detection' => true, 'multi_ua_window_seconds' => 30, 'multi_ua_allowed_count' => 1,
            ]);
            $key = 'ua-test:subscription_control:risk:ua:19:'.hash('sha256','sample').':families';
            $pull = fn ($ua) => $analyzer->inspectSubscriptionPull(19, 'sample', '192.0.2.1', $ua);
            self::assertSame([], $pull('mihomo/1'));
            self::assertSame([], $pull('mihomo/2'));
            self::assertSame(1, $redis->zCard($key));
            self::assertLessThanOrEqual(30, $redis->ttl($key));
            $now = $redis->zScore($key, 'mihomo');
            self::assertNotFalse($now);
            $redis->zAdd($key, $now-31000000, 'old');
            $redis->zAdd($key, $now-25000000, 'recent');
            $decisions = $pull('mihomo/3');
            self::assertSame(['recent','mihomo'], $redis->zRange($key, 0, -1));
            self::assertEqualsCanonicalizing(['recent','mihomo'], $decisions[0]['meta']['ua_categories']);
        });
    }

    public function test_rolling_window_arrival_and_delayed_delivery_evidence(): void
    {
        $this->withBurstRedis(function (\Redis $redis) {
            $script = file_get_contents(resource_path('risk-center/multi-ua-burst.lua'));
            // Replace the clock only in the disposable test copy of the script.
            $script = str_replace("redis.call('TIME')", "{'1700000000', ARGV[3]}", $script);
            $sample = fn ($scope, $us, $op, $value) => $redis->eval($script,
                ["$scope:clients","$scope:state","$scope:intervals",$op,$value,$us], 3);
            $enter = fn ($t,$k) => $sample('same',$t,'enter',$k);
            $outside = $enter(0,'first:ios')[0];
            $first = $enter(1999999,'one:?');
            self::assertSame(2,$first[1]);
            self::assertSame(1,$enter(2000001,'one:linux')[1]);
            self::assertSame(2,$enter(2050000,'one:windows')[1]);
            self::assertSame(3,$enter(2500000,'two:ios')[1]);
            $fourth = $enter(3200000,'three:ios');
            self::assertSame([4,4,0], array_map('intval',array_slice($fourth,1)));
            self::assertSame(0,(int)$sample('same',3300000,'success',$outside)[3]);
            self::assertSame(0,(int)$sample('other',3400000,'success',$first[0])[3]);
            self::assertGreaterThan(0,(int)$sample('same',8500000,'success',$first[0])[3]);
            self::assertSame(1,$enter(8600000,'three:ios')[1]);
            $sample('new',0,'enter','one:ios');
            $sample('new',100,'success','1700000000000000');
            foreach ([['two:ios',200],['three:ios',300]] as [$type,$t]) $sample('new',$t,'enter',$type);
            self::assertGreaterThan(0,(int)$sample('new',400,'enter','four:ios')[3]);
        });
    }

    public function test_overlapping_connections_do_not_double_count_or_emit_duplicate_alerts(): void
    {
        $this->withBurstRedis(function (\Redis $redis, int $port, string $password) {
            $sha = $redis->script('load', file_get_contents(resource_path('risk-center/multi-ua-burst.lua')));
            $command = static function (...$parts) {
                $bytes = '*'.count($parts)."\r\n";
                foreach ($parts as $part) $bytes .= '$'.strlen($part)."\r\n".$part."\r\n";
                return $bytes;
            };
            $sockets = [];
            try {
                for ($i=0; $i<24; $i++) {
                    $s = stream_socket_client("tcp://127.0.0.1:$port", timeout: 1);
                    stream_set_timeout($s, 2);
                    fwrite($s, $command('AUTH',$password));
                    self::assertSame("+OK\r\n",fgets($s));
                    $sockets[] = $s;
                }
                foreach ($sockets as $i => $s) fwrite($s, $command('EVALSHA',$sha,'3','clients','state','intervals','enter','product'.($i%4).':ios'));
                $notices = [];
                foreach ($sockets as $s) {
                    self::assertSame("*4\r\n",fgets($s));
                    self::assertStringStartsWith('$',fgets($s)); fgets($s); // arrival, bulk string
                    self::assertLessThanOrEqual(4,(int)substr(fgets($s),1));
                    $notices[] = (int)substr(fgets($s),1);
                    self::assertSame("$1\r\n",fgets($s));
                    self::assertSame("0\r\n",fgets($s));
                }
                sort($notices);
                self::assertSame([3,4],array_values(array_filter($notices)));
                self::assertSame(4,$redis->zCard('clients'));
            } finally { foreach ($sockets as $s) fclose($s); }
        });
    }
}
