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
            $filtered = $this->stats(['email' => 'nobody@example.test', 'limit' => 1]);
            self::assertSame(0, $filtered['recent_reset_count']);
            self::assertSame(2, $filtered['today_reset_accounts']);
            self::assertSame(3, $filtered['today_reset_count']);
            CarbonImmutable::setTestNow($midnight->addDay());
            $next = $this->stats();
            self::assertSame(1, $next['today_reset_accounts']);
            self::assertSame(1, $next['today_reset_count']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
