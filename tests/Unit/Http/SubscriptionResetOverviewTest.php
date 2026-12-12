<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Controllers\V2\Admin\SubscriptionControlController;
use App\Services\RiskCenter\Rules\SubscriptionRuleRotation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class SubscriptionResetOverviewTest extends TestCase
{
    use InteractsWithInMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInMemoryDatabase();
        $this->bindJsonResponseFactory();
    }

    private function stats(array $filters = []): array
    {
        return (new SubscriptionControlController())->overview(Request::create('/', 'GET', $filters))
            ->getData(true)['data']['stats'];
    }

    private function createReceipts(): void
    {
        (require database_path('migrations/2026_12_11_130000_create_subscription_rule_rotation_receipts.php'))->up();
    }

    public function test_unavailable_receipts_are_not_reported_as_an_empty_day(): void
    {
        $stats = $this->stats();
        self::assertNull($stats['today_reset_accounts']);
        self::assertNull($stats['today_reset_count']);
        $this->createReceipts();
        $stats = $this->stats();
        self::assertSame(0, $stats['today_reset_accounts']);
        self::assertSame(0, $stats['today_reset_count']);
    }

    public function test_beijing_day_receipts_are_independent_of_sample_and_email_filter(): void
    {
        $this->createReceipts();
        (require database_path('migrations/2026_05_30_000001_create_subscription_control_event_table.php'))->up();
        $midnight = CarbonImmutable::parse('2026-12-10 16:00:00', 'UTC');
        foreach ([
            [-1, 1, 'reset_subscription'], [0, 7, 'reset_token_uuid'], [15, 7, 'reset_uuid'],
            [86399, 9, 'reset_subscription'], [86400, 12, 'reset_uuid'],
        ] as [$offset, $userId, $action]) {
            $at = $midnight->timestamp + $offset;
            DB::table(SubscriptionRuleRotation::TABLE)->insert([
                'user_id' => $userId, 'rule_code' => 'ua_reset', 'action' => $action,
                'applied_at' => $at, 'expires_at' => $at + 3600,
            ]);
        }
        $at = time();
        for ($i = 0; $i <= 50; $i++) {
            DB::table('v2_subscription_control_event')->insert([
                'event_id' => "event-$i", 'email' => 'sample@example.test', 'code' => 'ua_reset',
                'reason' => 'fixture', 'action' => $i < 2 ? 'reset_uuid' : 'observe',
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        CarbonImmutable::setTestNow($midnight->addSeconds(86399));
        try {
            $stats = $this->stats();
            self::assertSame(50, $stats['recent_event_count']);
            self::assertSame(1, $stats['recent_reset_count']);
            self::assertSame(2, $stats['today_reset_accounts']);
            self::assertSame(3, $stats['today_reset_count']);
            self::assertSame(1, $stats['today_repeat_accounts']);
            $filtered = $this->stats(['email' => 'nobody@example.test', 'limit' => 1]);
            self::assertSame(0, $filtered['recent_reset_count']);
            self::assertSame(2, $filtered['today_reset_accounts']);
            self::assertSame(3, $filtered['today_reset_count']);
            CarbonImmutable::setTestNow($midnight->addDay());
            $next = $this->stats();
            self::assertSame(1, $next['today_reset_accounts']);
            self::assertSame(1, $next['today_reset_count']);
            self::assertSame(0, $next['today_repeat_accounts']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_daily_rule_percent_and_manual_verdicts_exclude_missing_or_inapplicable_denominators(): void
    {
        (require database_path('migrations/2026_05_30_000001_create_subscription_control_event_table.php'))->up();
        DB::statement('CREATE TABLE v2_subscription_control_case_review (status TEXT, reviewed_at INTEGER)');
        $now = CarbonImmutable::now('Asia/Shanghai')->startOfDay();
        foreach (['ua_reset','ua_reset','online_ip_threshold','multi_ua_burst'] as $i => $code) {
            DB::table('v2_subscription_control_event')->insert(['event_id'=>"e-$i",'code'=>$code,'reason'=>'fixture',
                'user_id'=>17,'action'=>'observe','created_at'=>$now->timestamp,'updated_at'=>$now->timestamp]);
        }
        foreach (['false_positive','confirmed_leak','watching'] as $status) {
            DB::table('v2_subscription_control_case_review')->insert(['status'=>$status,'reviewed_at'=>$now->timestamp]);
        }
        DB::table('v2_subscription_control_case_review')->insert(['status'=>'false_positive','reviewed_at'=>$now->timestamp-1]);
        $key = 'subscription_control:telemetry:pulls:'.$now->toDateString();
        \Illuminate\Support\Facades\Cache::forget($key);
        self::assertNull($this->stats()['today_rule_hits'][0]['pull_percent']);
        \Illuminate\Support\Facades\Cache::put($key, 100, 60);
        $stats = $this->stats(['limit'=>1,'email'=>'nobody@example.test']);
        self::assertSame(['false_positive'=>1,'confirmed_leak'=>1],$stats['today_verdicts']);
        self::assertSame(1,$stats['today_rule_hits'][0]['accounts']);
        self::assertEquals([2,null,null], array_column($stats['today_rule_hits'],'pull_percent'));
    }
}
