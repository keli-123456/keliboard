<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\TicketAiAssistantService;
use App\Services\TicketAiAutoReplyService;
use App\Services\TicketService;
use App\Support\Setting;
use Tests\TestCase;

final class TicketAiAutoReplyServiceTest extends TestCase
{
    public function test_allows_only_low_risk_high_confidence_knowledge_backed_reply(): void
    {
        $this->bindSettings();

        $this->assertNull($this->service()->rejectionReason($this->safeResult()));
    }

    public function test_rejects_unstructured_risky_or_human_review_results(): void
    {
        $this->bindSettings();
        $service = $this->service();

        $this->assertSame('unstructured_output', $service->rejectionReason($this->safeResult([
            'structured_output' => false,
        ])));
        $this->assertSame('risk_not_low', $service->rejectionReason($this->safeResult([
            'risk' => 'medium',
        ])));
        $this->assertSame('needs_human', $service->rejectionReason($this->safeResult([
            'needs_human' => true,
        ])));
    }

    public function test_troubleshooting_is_not_a_promise_of_recovery(): void
    {
        $this->bindSettings();
        foreach ([
            '请检查切换后是否已经恢复正常，若仍失败请贴出具体报错。',
            '暂时无法承诺修复时间。请先比较同一网络下两条线路的表现。',
            '您已更新订阅但没有恢复，请提供一次连接的具体错误文字。',
        ] as $draft) {
            $this->assertNull($this->service()->rejectionReason($this->safeResult(['draft' => $draft])), $draft);
        }
    }

    public function test_rejects_low_confidence_missing_knowledge_and_disallowed_category(): void
    {
        $this->bindSettings();
        $service = $this->service();

        $this->assertSame('low_confidence', $service->rejectionReason($this->safeResult([
            'confidence' => 0.89,
        ])));
        $this->assertSame('knowledge_not_matched', $service->rejectionReason($this->safeResult([
            'matched_knowledge' => [],
        ])));
        $this->assertSame('category_not_allowed', $service->rejectionReason($this->safeResult([
            'category' => '其他',
        ])));
    }

    public function test_broad_mode_extends_categories_without_bypassing_safety_gates(): void
    {
        $this->bindSettings([
            'ticket_ai_auto_reply_mode' => 'broad',
        ]);

        $service = $this->service();
        $this->assertNull($service->rejectionReason($this->safeResult(['category' => '其他'])));
        foreach (['支付退款', '账号安全', '服务器故障'] as $category) {
            $this->assertSame('needs_human', $service->rejectionReason($this->safeResult(['category' => $category])));
        }
        foreach ([
            [['risk' => 'high'], 'risk_not_low'],
            [['needs_human' => true], 'needs_human'],
            [['confidence' => 0.51], 'low_confidence'],
            [['matched_knowledge' => []], 'knowledge_not_matched'],
        ] as [$override, $reason]) {
            $this->assertSame($reason, $service->rejectionReason($this->safeResult($override)));
        }
        $this->assertSame('unstructured_output', $this->service()->rejectionReason($this->safeResult([
            'structured_output' => false,
        ])));
        $this->assertSame('empty_draft', $this->service()->rejectionReason($this->safeResult([
            'draft' => ' ',
        ])));
    }

    public function test_invalid_confidence_is_never_allowed(): void
    {
        $this->bindSettings(['ticket_ai_auto_reply_mode' => 'broad']);
        foreach ([null, 'unknown', NAN, INF, -1, 1.01] as $confidence) {
            $this->assertSame('low_confidence', $this->service()->rejectionReason(
                $this->safeResult(['confidence' => $confidence])
            ));
        }
    }

    public function test_withdrawal_tickets_are_excluded_but_payment_questions_are_not(): void
    {
        $service = $this->service();
        $ticket = (new Ticket())->forceFill(['subject' => '佣金提现申请']);
        $message = (new TicketMessage())->forceFill(['message' => '请帮忙处理']);

        $this->assertSame('withdrawal_excluded', $service->exclusionReason($ticket, $message));

        $ticket->subject = '套餐支付问题';
        $message->message = '支付后没有到账，请帮忙查询订单。';
        $this->assertNull($service->exclusionReason($ticket, $message));

        $message->message = 'I need to cash out my commission.';
        $this->assertSame('withdrawal_excluded', $service->exclusionReason($ticket, $message));
    }

    public function test_backend_grounded_reply_does_not_require_a_knowledge_article(): void
    {
        $this->bindSettings();

        $this->assertNull($this->service()->rejectionReason($this->safeResult([
            'matched_knowledge' => [],
            'system_grounded' => true,
        ])));
        $this->assertSame('knowledge_not_matched', $this->service()->rejectionReason($this->safeResult([
            'matched_knowledge' => [],
            'system_grounded' => false,
        ])));
    }

    public function test_empty_category_selection_disables_all_automatic_sends(): void
    {
        $this->bindSettings([
            'ticket_ai_auto_reply_allowed_categories' => [],
        ]);

        $this->assertSame('category_not_allowed', $this->service()->rejectionReason($this->safeResult()));
    }

    public function test_ticket_ai_queue_is_consumed_in_local_and_production(): void
    {
        $horizon = require dirname(__DIR__, 3) . '/config/horizon.php';

        $job = new \App\Jobs\ProcessTicketAiAutoReplyJob(1, 2, true);

        $this->assertContains('ticket_ai', $horizon['environments']['production']['Xboard']['queue']);
        $this->assertContains('ticket_ai', $horizon['environments']['local']['Xboard']['queue']);
        $this->assertSame(3, $job->tries);
        $this->assertSame([10, 30], $job->backoff);
    }

    private function service(): TicketAiAutoReplyService
    {
        return new TicketAiAutoReplyService(new TicketAiAssistantService(), new TicketService());
    }

    /** @return array<string, mixed> */
    private function safeResult(array $overrides = []): array
    {
        return array_merge([
            'structured_output' => true,
            'risk' => 'low',
            'needs_human' => false,
            'confidence' => 0.95,
            'category' => '订阅与节点',
            'draft' => '请重新导入订阅后再试。',
            'matched_knowledge' => [['id' => 1, 'title' => '订阅导入']],
        ], $overrides);
    }

    private function bindSettings(array $overrides = []): void
    {
        $values = array_merge([
            'ticket_ai_auto_reply_mode' => 'strict',
            'ticket_ai_auto_reply_min_confidence' => 0.9,
            'ticket_ai_auto_reply_require_knowledge' => true,
            'ticket_ai_auto_reply_allowed_categories' => ['客户端连接', '订阅与节点', '套餐订单'],
        ], $overrides);

        app()->instance(Setting::class, new class($values) extends Setting {
            public function __construct(private array $values)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
            }
        });
    }
}
