<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Controllers\V2\Admin\SubscriptionControlController;
use App\Services\RiskCenter\Rules\SubscriptionRuleRotation;
use App\Services\RiskCenter\SubscriptionAccountActivity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

    public function test_activity_is_admin_only_and_rejects_yesterday_or_future_snapshots(): void
    {
        $controller = new SubscriptionControlController();
        $activity = new SubscriptionAccountActivity();
        $now = CarbonImmutable::now('Asia/Shanghai');
        $start = $now->startOfDay()->timestamp;
        foreach ([[false, $start, 403], [true, $start - 1, 409], [true, $now->timestamp + 300, 409]] as [$admin, $stamp, $status]) {
            $request = Request::create('/', 'POST', ['as_of' => $stamp, 'page' => 1, 'per_page' => 6, 'filter' => 'all']);
            $request->setUserResolver(static fn () => (object) ['is_admin' => $admin]);
            try {
                $controller->accountActivity($request, $activity);
                self::fail('An out-of-scope request should not query any data');
            } catch (HttpException $e) {
                self::assertSame($status, $e->getStatusCode());
            }
        }
    }

    public function test_account_activity_groups_by_id_and_shows_current_account_email_not_event_identifiers(): void
    {
        $this->createReceipts();
        (require database_path('migrations/2026_05_30_000001_create_subscription_control_event_table.php'))->up();
        DB::statement('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, is_admin INTEGER, is_staff INTEGER, email TEXT)');
        DB::statement("INSERT INTO v2_user VALUES (1,0,0,'current@example.test'),(2,0,0,NULL),(3,0,0,'receipt+only@example.test'),
            (4,1,0,'admin@example.test'),(5,0,1,'staff@example.test'),(6,0,0,'  ')");
        $start = CarbonImmutable::now('Asia/Shanghai')->startOfDay()->timestamp;
        $event = static function (?int $user, string $code, int $offset) use ($start): void {
            DB::table('v2_subscription_control_event')->insert([
                'event_id' => "$user-$offset", 'code' => $code, 'reason' => 'fixture', 'action' => 'reset_uuid',
                'user_id' => $user, 'client_ip' => '192.0.2.' . ($offset % 2 + 11), 'region' => 'region-example',
                'ua_category' => 'clash', 'user_agent' => 'private-agent', 'email' => 'private@example.test',
                'created_at' => $start + $offset, 'updated_at' => $start + $offset,
            ]);
        };
        for ($i = 0; $i < 60; $i++) {
            $event(1, 'rate_limit', $i);
        }
        foreach ([-1, 61] as $outside) {
            $event(1, 'multi_region_pull', $outside);
        }
        $event(2, 'rate_limit', 0);
        $event(2, 'multi_region_pull', 60);
        $event(6, 'ua_blacklist', 0);
        $event(6, 'multi_ua_burst', 1);
        $event(6, 'behavior_baseline_observation', 2);
        foreach ([4, 5, 7, null] as $excluded) {
            $event($excluded, 'ua_reset', 0);
        }
        foreach ([[3, 10], [3, 15], [2, 60], [1, -1], [1, 61]] as [$user, $offset]) {
            DB::table(SubscriptionRuleRotation::TABLE)->insert([
                'user_id' => $user, 'rule_code' => 'rate_limit', 'action' => 'reset_uuid',
                'applied_at' => $start + $offset, 'expires_at' => $start + 500,
            ]);
        }
        $activity = new SubscriptionAccountActivity();
        $until = $start + 60;
        $all = $activity->page($start, $until, 1, 6, 'all', null);
        self::assertSame([3, 2, 1, 6], array_column($all['items'], 'user_id'));
        self::assertSame(['receipt+only@example.test', null, 'current@example.test', null], array_column($all['items'], 'email'));
        self::assertSame([2, 1, 0, 0], array_column($all['items'], 'resets'));
        self::assertSame([0, 2, 1, 1], array_column($all['items'], 'families'));
        self::assertSame([0, 2, 60, 3], array_column($all['items'], 'events'));
        self::assertSame(2, $all['items'][0]['timeline'][0]['hits']);
        self::assertTrue($all['items'][1]['timeline'][0]['receipt']);
        self::assertSame(60, $all['items'][2]['timeline'][0]['hits']);
        self::assertSame(2, $all['items'][2]['ips']);
        self::assertSame(1, $all['items'][2]['regions']);
        self::assertSame(1, $all['items'][2]['clients']);
        self::assertDoesNotMatchRegularExpression('/private|192\.0|region-example/', json_encode($all));
        self::assertSame([2, 6], array_column($activity->page($start, $until, 1, 6, 'multiple', null)['items'], 'user_id'));
        self::assertSame(2, $activity->page($start, $until, 2, 1, 'reset', null)['items'][0]['user_id']);
        self::assertSame(0, $activity->page($start, $until, 1, 6, 'reset', 1)['total']);
        self::assertSame(1, $activity->page($start, $until, 1, 6, 'all', 1)['total']);
        $request = Request::create('/', 'POST', [
            'as_of' => $start, 'page' => 1, 'per_page' => 6, 'filter' => 'all', 'user_id' => '1',
        ]);
        $request->setUserResolver(static fn () => (object) ['is_admin' => true]);
        $response = (new SubscriptionControlController())->accountActivity($request, $activity);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame([1], array_column($response->getData(true)['data']['items'], 'user_id'));
        $request->request->remove('user_id');
        $request->merge(['email' => 'receipt+only@example.test', 'as_of' => $start]);
        $this->assertSame(0, (new SubscriptionControlController())->accountActivity($request, $activity)->getData(true)['data']['total']);
        self::assertSame([3], array_column($activity->page($start, $until, 1, 6, 'reset', null, 'receipt+only@example.test')['items'], 'user_id'));
        foreach (['private@example.test', 'admin@example.test', 'staff@example.test'] as $email) {
            self::assertSame(0, $activity->page($start, $until, 1, 6, 'all', null, $email)['total']);
        }
        DB::statement('DROP TABLE ' . SubscriptionRuleRotation::TABLE);
        self::assertNull($activity->page($start, $until, 1, 6, 'all', 1)['items'][0]['resets']);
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
        self::assertSame(4, $stats['today_events']);
        self::assertSame(1, $stats['today_event_accounts']);
        self::assertGreaterThanOrEqual($now->timestamp, $stats['as_of']);
        self::assertSame(['false_positive'=>1,'confirmed_leak'=>1],$stats['today_verdicts']);
        self::assertSame(1,$stats['today_rule_hits'][0]['accounts']);
        self::assertEquals([2,null,null], array_column($stats['today_rule_hits'],'pull_percent'));
    }
}
