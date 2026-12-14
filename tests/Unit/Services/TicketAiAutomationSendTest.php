<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\TicketAiProviderException;
use App\Jobs\ProcessTicketAiAutoReplyJob;
use App\Models\Ticket;
use App\Models\TicketAiConversation;
use App\Models\TicketAiConversationEvent;
use App\Models\TicketAiRequestLog;
use App\Models\TicketAiSuggestion;
use App\Models\TicketMessage;
use App\Services\TicketAiAssistantService;
use App\Services\TicketAiAutoReplyService;
use App\Services\TicketAiBusinessContextService;
use App\Services\TicketAiContextService;
use App\Services\TicketAiConversationService;
use App\Services\TicketAiOfficialLookup;
use App\Services\TicketAiVisionService;
use App\Services\TicketService;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class TicketAiAutomationSendTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    use \Illuminate\Foundation\Testing\Concerns\InteractsWithTime;

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInMemoryDatabase();
        $this->createTables();
        $this->settings();
    }

    public function test_safe_reply_is_sent_once_with_tracking_in_the_same_transaction(): void
    {
        [$ticket, $source, $suggestion] = $this->fixture();
        $reply = $this->send($ticket, $source, $suggestion);
        $this->assertNotNull($reply);
        $this->assertTrue($reply->is_auto_reply);
        $this->assertSame(TicketAiSuggestion::STATUS_SENT, $suggestion->fresh()->status);
        $this->assertSame(Ticket::REPLY_STATUS_AUTO_REPLIED, $ticket->fresh()->reply_status);
        $state = TicketAiConversation::where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame(1, $state->auto_reply_count);
        $this->assertSame((int) $reply->id, $state->last_reply_message_id);
        $this->assertNull($this->send($ticket, $source, $suggestion));
        $this->assertSame(2, TicketMessage::where('ticket_id', $ticket->id)->count());
    }

    public function test_verified_official_answer_is_sent_by_the_worker_without_a_model_call(): void
    {
        [$ticket, $source] = $this->fixture();
        config(['tickets.ai_official_lookup' => true]);
        $source->update(['message' => 'Windows: address already in use.']);
        Crypt::swap(new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));
        $this->settings(['ticket_ai_base_url' => 'https://ai.example.test/v1', 'ticket_ai_model' => 'test-model',
            'ticket_ai_api_key' => Crypt::encryptString('sk-test'), 'ticket_ai_knowledge_enable' => false]);
        $context = $this->createMock(TicketAiContextService::class);
        $context->method('build')->willReturn(['scope' => ['type' => 'platform'],
            'conversation' => [['role' => 'user', 'content' => $source->message]], 'business' => []]);
        Http::preventStrayRequests();
        Http::fake(TicketAiOfficialLookupTest::portDocuments());

        $assistant = new TicketAiAssistantService($context);
        $capability = $assistant->capabilities();
        $this->assertTrue($capability['available'], (string) $capability['reason']);
        $worker = new TicketAiAutoReplyService($assistant);
        $worker->process((int) $ticket->id, (int) $source->id, true);
        $worker->process((int) $ticket->id, (int) $source->id, true);
        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->where('is_auto_reply', true)->count(),
            (string) TicketAiConversation::where('ticket_id', $ticket->id)->value('handoff_reason'));
        $reply = TicketMessage::where('ticket_id', $ticket->id)->where('is_auto_reply', true)->sole();
        $this->assertStringContainsString(TicketAiOfficialLookupTest::WINDOWS, $reply->message);
        $this->assertStringContainsString('未占用的本地代理端口', $reply->message);
        $this->assertSame(TicketAiSuggestion::STATUS_SENT,
            TicketAiSuggestion::where('model', TicketAiOfficialLookup::REPLY_MODEL)->sole()->status);
        Http::assertSentCount(1);
    }

    public function test_release_is_only_context_and_a_redundant_question_is_removed_before_sending(): void
    {
        [$ticket, $source] = $this->fixture();
        config(['tickets.ai_official_lookup' => true]);
        $source->update(['message' => 'Windows 10，Clash Verge 2.3.1，内核 Mihomo v1.19.2，节点连接提示 timeout']);
        $worker = $this->retryWorker($source);
        $step = '先对比同一节点在两个网络下的连接结果。';
        Http::fake([
            'https://api.github.com/repos/MetaCubeX/mihomo/releases/tags/v1.19.2' => Http::response([
                'tag_name' => 'v1.19.2', 'draft' => false, 'prerelease' => false, 'body' => 'Mihomo timeout UNTRUSTED_CHANGELOG',
            ]),
            'https://ai.example.test/v1/chat/completions' => function ($request) use ($step) {
                $messages = $request->data()['messages'];
                $ctx = json_decode($messages[array_key_last($messages)]['content'], true);
                $this->assertStringContainsString('v1.19.2', $ctx['official_sources'][0]['title']);
                $this->assertStringNotContainsString('UNTRUSTED_CHANGELOG', $ctx['official_sources'][0]['excerpt']);
                $provided = $ctx['ticket_context']['support_progress']['provided'];
                foreach (['client', 'version', 'core', 'core_version', 'error', 'platform'] as $field) {
                    $this->assertContains($field, $provided);
                }
                $payload = $this->answerPayload();
                $answer = json_decode($payload['choices'][0]['message']['content'], true);
                $answer['draft'] = $step . '请补充客户端名称、内核版本和完整报错。';
                $answer['official_source_refs'] = [];
                $payload['choices'][0]['message']['content'] = json_encode($answer);
                return Http::response($payload);
            },
        ]);
        $worker->process($ticket->id, $source->id, true);
        Http::assertSentCount(2);
        $this->assertSame($step, TicketMessage::where('is_auto_reply', true)->sole()->message);
        $this->assertSame('test-model', TicketAiSuggestion::where('status', 'sent')->sole()->model);
    }

    public function test_cited_release_still_requires_review_instead_of_automatic_delivery(): void
    {
        [$ticket, $source] = $this->fixture();
        config(['tickets.ai_official_lookup' => true]);
        $source->update(['message' => 'Mihomo v1.19.2 timeout']);
        $worker = $this->retryWorker($source);
        $payload = $this->answerPayload();
        $answer = json_decode($payload['choices'][0]['message']['content'], true);
        $answer['official_source_refs'] = [1];
        $answer['draft'] = '官方发布记录仅能证明该版本已发布。';
        $payload['choices'][0]['message']['content'] = json_encode($answer);
        Http::fake([
            'https://api.github.com/repos/MetaCubeX/mihomo/releases/tags/v1.19.2' => Http::response([
                'tag_name' => 'v1.19.2', 'draft' => false, 'prerelease' => false, 'body' => 'Release notes',
            ]),
            'https://ai.example.test/v1/chat/completions' => Http::response($payload),
        ]);
        $worker->process($ticket->id, $source->id, true);
        Http::assertSentCount(2);
        $this->assertFalse(TicketMessage::where('is_auto_reply', true)->exists());
        $this->assertTrue(TicketAiSuggestion::where('model', 'test-model')->sole()->needs_human);
        $this->assertSame('needs_human', TicketAiConversationEvent::sole()->reason);
    }

    public function test_release_lookup_cannot_replace_a_failed_model_request(): void
    {
        [$ticket, $source] = $this->fixture();
        config(['tickets.ai_official_lookup' => true]);
        $source->update(['message' => 'Mihomo v1.19.2 timeout']);
        $worker = $this->retryWorker($source);
        Http::fake([
            'https://api.github.com/repos/MetaCubeX/mihomo/releases/tags/v1.19.2' => Http::response([
                'tag_name' => 'v1.19.2', 'draft' => false, 'prerelease' => false, 'body' => 'Release notes',
            ]),
            'https://ai.example.test/v1/chat/completions' => Http::response([], 429, ['Retry-After' => '35']),
        ]);
        $this->attempt($source, 1, 35)->handle($worker);
        Http::assertSentCount(2);
        $this->assertSame(0, TicketMessage::where('is_auto_reply', true)->count());
        $this->assertFalse(TicketAiSuggestion::where('model', TicketAiOfficialLookup::REPLY_MODEL)->exists());
    }

    private function retryWorker(TicketMessage $source, bool $vision = false, array $operations = []): TicketAiAutoReplyService
    {
        Crypt::swap(new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));
        Log::swap(new \Psr\Log\NullLogger());
        $this->settings(['ticket_ai_base_url' => 'https://ai.example.test/v1', 'ticket_ai_model' => 'test-model',
            'ticket_ai_api_key' => Crypt::encryptString('sk-test'), 'ticket_ai_knowledge_enable' => false,
            'ticket_ai_vision_enable' => $vision, 'ticket_ai_auto_reply_require_knowledge' => false]);
        $context = $this->createMock(TicketAiContextService::class);
        $conversation = [['role' => 'user', 'content' => $source->message]];
        $scope = ['type' => 'platform'];
        $business = $operations ? (new TicketAiBusinessContextService())->build(null, $scope, [], [], $conversation, $operations)
            : ['requires_human' => false];
        $context->method('build')->willReturn(compact('scope', 'business', 'operations', 'conversation'));
        Http::preventStrayRequests();
        return new TicketAiAutoReplyService(new TicketAiAssistantService($context));
    }

    private function attempt(TicketMessage $source, int $attempt, ?int $expectedRelease): ProcessTicketAiAutoReplyJob
    {
        $job = new ProcessTicketAiAutoReplyJob((int) $source->ticket_id, (int) $source->id, true);
        $queue = $this->createMock(Job::class);
        $queue->method('attempts')->willReturn($attempt);
        if ($expectedRelease !== null) {
            $queue->expects($this->once())->method('release')->with($expectedRelease);
        } else {
            $queue->expects($this->never())->method('release');
        }
        return $job->setJob($queue);
    }

    private function answerPayload(): array
    {
        return ['choices' => [['message' => ['content' => json_encode([
            'draft' => '请检查更新订阅时的网络连接。', 'category' => '客户端连接', 'risk' => 'low',
            'needs_human' => false, 'confidence' => 0.96, 'knowledge_refs' => [],
        ])]]]];
    }

    public static function nodeReplyScenarios(): array
    {
        return [
            'safe comparison' => [[], [], null],
            'one clarification' => [['draft' => '请问同一网络下其他节点也无法访问同一网页吗？'], [], null],
            'medium remains medium' => [['risk' => 'medium'], [], 'risk_not_low'],
            'manual review is binding' => [['needs_human' => true], [], 'needs_human'],
            'real incident' => [['category' => '服务器故障'], [], 'needs_human'],
            'unsupported repair claim' => [['draft' => '工程师已经修复了线路，请重试。'], [], 'needs_human'],
            'unsupported deadline' => [['draft' => '预计十分钟内恢复。'], [], 'needs_human'],
            'critical overrides low risk' => [[], ['requires_human' => true], 'risk_not_low'],
            'unavailable overrides low risk' => [[], ['status' => 'unavailable'], 'risk_not_low'],
        ];
    }

    #[DataProvider('nodeReplyScenarios')]
    public function test_automatic_node_triage_preserves_real_escalations(array $answer, array $overrides, ?string $held): void
    {
        [$ticket, $source] = $this->fixture();
        $source->update(['message' => 'iPad 小火箭导入成功但不能连接。']);
        $operations = $overrides + [
            'status' => 'degraded', 'node_status_advisory' => true, 'requires_human' => false,
            'customer_safe_summary' => '该账号仍有在线节点。',
            'tools' => ['eligible_nodes' => ['status' => 'degraded', 'online_count' => 38, 'offline_count' => 8]],
            'active_incidents' => [['type' => 'infrastructure_nodes_offline', 'severity' => 'warning']],
        ];
        $worker = $this->retryWorker($source, operations: $operations);
        $draft = $answer['draft'] ?? '请保持同一网络，选择另一条线路打开同一网页，对比两次结果。';
        Http::fake(['https://ai.example.test/v1/chat/completions' => function ($request) use ($answer, $draft, $overrides) {
            $system = collect($request->data()['messages'])->first(
                fn ($message) => str_starts_with($message['content'], 'verified_operational_context')
            )['content'];
            if ($overrides === []) {
                $this->assertStringContainsString('不得仅凭此提高风险', $system);
                $this->assertStringContainsString('has_online_nodes', $system);
                $this->assertStringNotContainsString('offline_count', $system);
                $this->assertStringNotContainsString('infrastructure_nodes_offline', $system);
            } else {
                $this->assertStringNotContainsString('不得仅凭此提高风险', $system);
            }
            $payload = $this->answerPayload();
            $reply = &$payload['choices'][0]['message']['content'];
            $reply = json_encode($answer + ['draft' => $draft] + json_decode($reply, true));
            return Http::response($payload);
        }]);
        $worker->process($ticket->id, $source->id, true);
        $worker->process($ticket->id, $source->id, true);
        Http::assertSentCount(1);
        $sent = TicketMessage::where('is_auto_reply', true);
        if ($held === null) {
            $this->assertSame($draft, $sent->sole()->message);
            $this->assertSame('sent', TicketAiConversationEvent::sole()->event);
        } else {
            $this->assertFalse($sent->exists());
            $this->assertSame($held, TicketAiConversation::sole()->handoff_reason);
        }
    }

    public function test_transient_requests_are_released_twice_and_eventual_success_is_sent_once(): void
    {
        [, $source] = $this->fixture();
        $worker = $this->retryWorker($source);
        Http::fakeSequence()->push([], 429)->push([], 503)->push($this->answerPayload());
        $this->attempt($source, 1, 10)->handle($worker);
        $this->travel(10)->seconds();
        $this->attempt($source, 2, 30)->handle($worker);
        $this->assertSame(0, TicketAiConversationEvent::count());
        $this->attempt($source, 3, null)->handle($worker);
        $this->attempt($source, 3, null)->handle($worker);
        Http::assertSentCount(3);
        $this->assertSame('sent', TicketAiConversationEvent::sole()->event);
        $this->assertSame(1, TicketMessage::where('is_auto_reply', 1)->count());
    }

    public function test_exhaustion_is_only_recorded_by_final_failure_callback(): void
    {
        [, $source] = $this->fixture();
        $worker = $this->retryWorker($source);
        Http::fakeSequence()->push([], 429)->push([], 429)->push([], 429, ['Retry-After' => '42'])
            ->push($this->answerPayload());
        $this->attempt($source, 1, 10)->handle($worker);
        $this->travel(10)->seconds();
        $this->attempt($source, 2, 30)->handle($worker);
        $this->travel(30)->seconds();
        $job = $this->attempt($source, 3, null);
        try {
            $job->handle($worker);
            $this->fail('Final attempt must fail for the queue worker');
        } catch (TicketAiProviderException $error) {
            $this->assertSame('rate_limited', $error->errorCode());
            $this->assertSame(0, TicketAiConversationEvent::count());
            $job->failed($error);
        }
        Http::assertSentCount(3);
        $this->assertSame('provider_rate_limited', TicketAiConversationEvent::sole()->reason);
        $this->assertSame(0, TicketMessage::where('is_auto_reply', 1)->count());
        $worker->process($source->ticket_id, $source->id, true);
        $next = TicketMessage::create(['ticket_id' => $source->ticket_id, 'user_id' => 10, 'message' => '更新订阅仍然报错']);
        $this->attempt($next, 1, 42)->handle($worker);
        Http::assertSentCount(3);
        $this->travel(42)->seconds();
        $worker->process($source->ticket_id, $next->id, false);
        $worker->process($source->ticket_id, $next->id, false);
        Http::assertSentCount(4);
        $this->assertSame($next->id, TicketAiConversationEvent::where('event', 'sent')->sole()->source_message_id);
    }

    public function test_legacy_provider_holds_need_same_scope_rate_limit_evidence_and_no_takeover(): void
    {
        (require base_path('database/migrations/2026_07_13_000002_create_ticket_ai_request_logs.php'))->up();
        $service = app(TicketAiConversationService::class);
        foreach (['missing', 'wrong_scope', 'staff', 'different_error', 'sensitive', 'rate_limited'] as $case) {
            [$ticket, $source] = $this->fixture();
            if ($case !== 'missing') {
                TicketAiRequestLog::record(['ticket_id' => $ticket->id,
                    'site_id' => $case === 'wrong_scope' ? 42 : null,
                    'error_code' => $case === 'different_error' ? 'timeout' : 'rate_limited']);
            }
            $service->recordFailure($ticket->id, $source->id, 'provider_retries_exhausted');
            if (in_array($case, ['staff', 'sensitive'], true)) {
                TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $case === 'staff' ? 99 : 10,
                    'message' => $case === 'staff' ? '我来处理' : '申请退款']);
            }
            $next = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 10, 'message' => '如何导入？']);
            $this->assertSame($case === 'rate_limited', $service->preflight($ticket, $next)['allow'], $case);
        }
    }

    public function test_retry_after_is_respected_and_new_messages_or_staff_stop_old_retries(): void
    {
        Http::fake(['*' => Http::response([], 429, ['Retry-After' => '42'])]);
        foreach ([10, 999] as $sender) {
            [$ticket, $source] = $this->fixture();
            $worker = $this->retryWorker($source);
            $this->attempt($source, 1, 42)->handle($worker);
            TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $sender, 'message' => 'newer']);
            $this->travel(42)->seconds();
            $this->attempt($source, 2, null)->handle($worker);
        }
        Http::assertSentCount(2);
        $this->assertSame(0, TicketMessage::where('is_auto_reply', 1)->count());
    }

    public function test_image_throttle_waits_then_uses_actionable_text_without_claiming_to_read_image(): void
    {
        [$ticket, $source] = $this->screenshotFixture();
        $source->message = 'Clash Verge 更新订阅提示 timeout';
        $source->save();
        $worker = $this->retryWorker($source, true);
        Http::fakeSequence()->push([], 429)->push([], 429)->push($this->answerPayload());
        $this->attempt($source, 1, 10)->handle($worker);
        $this->travel(10)->seconds();
        $this->attempt($source, 2, 30)->handle($worker);
        $this->travel(30)->seconds();
        $this->assertSame(0, TicketAiConversationEvent::count());
        $this->attempt($source, 3, null)->handle($worker);
        Http::assertSentCount(3);
        $request = Http::recorded()->last()[0]->data();
        $payload = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Clash Verge 更新订阅提示 timeout', $payload);
        $this->assertStringContainsString('本次只使用工单文字', $payload);
        $this->assertStringNotContainsString('data:image', $payload);
        $event = TicketAiConversationEvent::sole();
        $this->assertSame('sent', $event->event, $event->reason);
        $analysis = TicketAiSuggestion::where('status', 'sent')->sole()->image_analysis;
        $this->assertTrue($analysis['text_only']);
        $this->assertSame('vision_rate_limited', $analysis['reason']);
        $this->assertEmpty($analysis['observations']);
        $this->assertSame(1, TicketMessage::where('is_auto_reply', 1)->count());
    }

    public function test_actionable_text_without_verified_image_does_not_override_sensitive_reasons_or_mutated_sources(): void
    {
        [$ticket, $source, $suggestion, $analysis] = $this->screenshotFixture();
        $held = array_replace($analysis, ['analysis_version' => 'ticket-vision-v2', 'attachment_count' => 1,
            'status' => 'held', 'reason' => 'vision_unavailable', 'reason_codes' => ['vision_unavailable'],
            'needs_human' => true, 'confidence' => 0.0, 'observations' => []]);
        $vision = new TicketAiVisionService();
        $approved = $vision->allowTextFallback($ticket, $held, $source->id);
        $this->assertTrue($approved['text_only']);
        $this->assertTrue($vision->sourceStillMatches($ticket, $source, $approved));
        $this->assertTrue($vision->sameAnalysis(array_reverse($approved, true), array_replace($approved, ['confidence' => 0])));
        $this->assertFalse($vision->sameAnalysis($approved, array_replace($approved, ['text_only' => 1])));
        foreach (['image_sensitive', 'attachment_scope_mismatch', 'image_context_changed', 'image_needs_human'] as $reason) {
            $unsafe = array_replace($held, ['reason_codes' => [$held['reason'], $reason]]);
            $this->assertArrayNotHasKey('text_only', $vision->allowTextFallback($ticket, $unsafe, $source->id));
        }
        $original = $source->message;
        foreach (['请看图', '客户端连不上，要求退款', '账号安全，如何修改密码？'] as $text) {
            $source->update(['message' => $text]);
            $this->assertFalse($vision->sourceStillMatches($ticket, $source, $approved));
            $this->assertArrayNotHasKey('text_only', $vision->allowTextFallback($ticket, $held, $source->id));
        }
        $source->update(['message' => $original]);
        $suggestion->image_analysis = $approved;
        $suggestion->save();
        Storage::disk('local')->put("ticket_attachments/{$ticket->id}/{$source->id}/test.png", 'different');
        $this->assertNull((new TicketService())->replyByAiAutomation($ticket->id, $source->id, $suggestion->id,
            $suggestion->category, $suggestion->draft, true, $this->approval($suggestion) + ['image_analysis' => $approved]));
        $this->assertSame(0, TicketMessage::where('is_auto_reply', 1)->count());
    }

    public function test_new_message_does_not_inherit_a_previous_image_throttle(): void
    {
        [, $first] = $this->screenshotFixture();
        $worker = $this->retryWorker($first, true);
        Http::fake(['*' => Http::response([], 429)]);
        $this->attempt($first, 1, 10)->handle($worker);
        $this->travel(10)->seconds();
        [, $other] = $this->screenshotFixture();
        $this->assertSame('vision_rate_limited', (new TicketAiVisionService())->analyze(
            Ticket::findOrFail($other->ticket_id), ['vision_enable' => true, 'model' => 'test-model',
                'api_key' => 'sk-test', 'base_url' => 'https://ai.example.test/v1'], $other->id, true
        )['analysis']['reason']);
        Http::assertSentCount(2);
    }

    public function test_throttled_image_delays_another_ticket_without_recording_a_fake_provider_failure(): void
    {
        (require base_path('database/migrations/2026_07_13_000002_create_ticket_ai_request_logs.php'))->up();
        [, $first] = $this->screenshotFixture();
        [, $second] = $this->fixture();
        Http::fakeSequence()->push([], 429, ['Retry-After' => '42'])->push($this->answerPayload());
        $this->freezeTime();
        $this->attempt($first, 1, 42)->handle($this->retryWorker($first, true));
        $this->travel(5)->seconds();
        $worker = $this->retryWorker($second);
        $this->attempt($second, 1, 37)->handle($worker);
        Http::assertSentCount(1);
        $this->assertSame('rate_limited', TicketAiRequestLog::sole()->error_code);
        $this->assertSame(0, TicketAiRequestLog::where('ticket_id', $second->ticket_id)->count());
        $this->assertSame(0, TicketAiConversationEvent::count());
        $this->travel(37)->seconds();
        $this->attempt($second, 2, null)->handle($worker);
        Http::assertSentCount(2);
        $this->assertSame('sent', TicketAiConversationEvent::sole()->event);
    }

    public function test_text_cooldown_defers_an_image_before_any_preflight_or_clarification(): void
    {
        (require base_path('database/migrations/2026_07_13_000002_create_ticket_ai_request_logs.php'))->up();
        [, $text] = $this->fixture();
        [, $image] = $this->screenshotFixture();
        Http::fake(['*' => Http::response([], 429, ['Retry-After' => '50'])]);
        $this->freezeTime();
        $this->attempt($text, 1, 50)->handle($this->retryWorker($text));
        $this->attempt($image, 1, 50)->handle($this->retryWorker($image, true));
        Http::assertSentCount(1);
        $this->assertSame(0, TicketMessage::where('is_auto_reply', 1)->count());
        $this->assertSame(0, TicketAiRequestLog::where('ticket_id', $image->ticket_id)->count());
    }

    public function test_worker_uses_automatic_contract_and_sends_once_without_disabling_draft_review(): void
    {
        [$ticket, $source] = $this->fixture();
        Crypt::swap(new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));
        $this->settings(['ticket_ai_base_url' => 'https://ai.example.test/v1', 'ticket_ai_model' => 'test-model',
            'ticket_ai_api_key' => Crypt::encryptString('sk-test'), 'ticket_ai_knowledge_enable' => false,
            'ticket_ai_auto_reply_require_knowledge' => false]);
        $context = $this->createMock(TicketAiContextService::class);
        $context->method('build')->willReturn(['scope' => ['type' => 'platform'], 'business' => ['requires_human' => false],
            'operations' => ['status' => 'healthy'], 'conversation' => [['role' => 'user', 'content' => $source->message]]]);
        $contracts = [];
        Http::preventStrayRequests();
        Http::fake(['https://ai.example.test/v1/chat/completions' => function ($request) use (&$contracts) {
            $messages = $request->data()['messages'];
            $contract = json_decode($messages[array_key_last($messages)]['content'], true)['output_contract'];
            $contracts[] = $contract;
            return Http::response(['choices' => [['message' => ['content' => json_encode([
                'draft' => '请使用客户端的订阅导入功能。', 'risk' => 'low', 'category' => '客户端连接',
                'confidence' => 0.98, 'needs_human' => $contract['review_required'], 'knowledge_refs' => [],
            ])]]]]);
        }]);
        $assistant = new TicketAiAssistantService($context);
        $worker = new TicketAiAutoReplyService($assistant);
        $worker->process((int) $ticket->id, (int) $source->id, true);
        $worker->process((int) $ticket->id, (int) $source->id, true);

        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->where('is_auto_reply', true)->count());
        $this->assertSame('sent', TicketAiConversationEvent::where('ticket_id', $ticket->id)->sole()->event);
        $draft = $assistant->suggest($ticket->fresh(), null, 99, (int) $source->id);
        $this->assertTrue($draft['needs_human']);
        $this->assertSame([false, true], array_column($contracts, 'review_required'));
        $this->assertSame(['automatic_customer_reply', 'admin_review_draft'], array_column($contracts, 'reply_mode'));
        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->where('is_auto_reply', true)->count());
        Http::assertSentCount(2);
    }

    public function test_default_eight_answers_and_saved_limits_exclude_delivered_clarifications(): void
    {
        foreach ([8, 3, 1] as $limit) {
            $this->settings($limit === 8 ? [] : ['ticket_ai_auto_reply_max_per_ticket' => $limit]);
            [$ticket, $source, $template] = $this->fixture();
            $template->update(['model' => 'system:clarification']);
            $this->assertNotNull($this->send($ticket, $source, $template,
                $this->approval($template) + ['grounding_type' => 'controlled_clarification']));
            for ($n = 1; $n <= $limit + 1; $n++) {
                $next = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 10, 'message' => "补充 $n"]);
                $ticket->refresh()->update(['reply_status' => Ticket::REPLY_STATUS_WAITING_ADMIN]);
                $draft = $template->replicate();
                $draft->fill(['status' => 'generated', 'draft' => "排查 $n", 'model' => 'test-model'])->save();
                $this->assertSame($n <= $limit, $this->send($ticket, $next, $draft) !== null, "limit $limit answer $n");
            }
            $state = TicketAiConversation::where('ticket_id', $ticket->id)->sole();
            $this->assertSame('reply_limit_reached', $state->handoff_reason);
            $this->assertSame(1, $state->follow_up_count);
            $this->assertSame($limit, TicketAiConversationEvent::where('ticket_id', $ticket->id)->where('event', 'sent')->count());
            $extra = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 10, 'message' => '再次补充']);
            $this->assertFalse(app(TicketAiConversationService::class)->preflight($ticket, $extra)['allow']);
        }
    }

    public function test_a_human_taking_over_during_the_first_draft_prevents_the_alternative_request(): void
    {
        [$ticket, $source, $first] = $this->fixture();
        $first->update(['draft' => '请检查更新订阅时的网络连接。']);
        $this->assertNotNull($this->send($ticket, $source, $first));
        $ticket->refresh()->update(['reply_status' => Ticket::REPLY_STATUS_WAITING_ADMIN]);
        $next = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 10, 'message' => '已检查，更新仍然失败']);
        $worker = $this->retryWorker($next);
        Http::fake(function () use ($ticket) {
            $human = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 99, 'message' => '人工处理']);
            app(TicketAiConversationService::class)->recordHumanReply($ticket, $human);
            return Http::response($this->answerPayload());
        });
        $worker->process($ticket->id, $next->id, false);
        Http::assertSentCount(1);
        $this->assertSame('human_replied', TicketAiConversation::sole()->handoff_reason);
        $this->assertSame(1, TicketMessage::where('is_auto_reply', 1)->count());
    }

    public function test_an_alternative_cannot_cycle_back_to_a_previously_sent_step(): void
    {
        [$ticket, $source, $first] = $this->fixture();
        $this->assertNotNull($this->send($ticket, $source, $first));
        $ticket->refresh()->update(['reply_status' => Ticket::REPLY_STATUS_WAITING_ADMIN]);
        $next = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 10, 'message' => '已导入，仍然报错']);
        $second = $first->replicate();
        $second->fill(['draft' => '请检查客户端核心是否在运行。'])->save();
        $this->assertNotNull($this->send($ticket, $next, $second));
        $this->assertTrue(app(TicketAiConversationService::class)->isDuplicateDraft($ticket, $first->draft));
    }

    public static function alternativeAnswers(): array
    {
        return [
            'different safe step' => ['请切换到另一网络后，单独测试订阅更新。', 'low', null],
            'still duplicate' => ['请检查更新订阅时的网络连接。', 'low', 'duplicate_reply'],
            'must review alternative' => ['请人工复核。', 'high', 'risk_not_low'],
        ];
    }

    #[DataProvider('alternativeAnswers')]
    public function test_duplicate_answer_gets_one_alternative_with_the_same_safety_gates(
        string $draft, string $risk, ?string $reason
    ): void {
        [$ticket, $source, $first] = $this->fixture();
        $first->update(['draft' => '请检查更新订阅时的网络连接。']);
        $this->assertNotNull($this->send($ticket, $source, $first));
        $ticket->refresh()->update(['reply_status' => Ticket::REPLY_STATUS_WAITING_ADMIN]);
        $next = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 10, 'message' => '检查后更新订阅依然失败']);
        $worker = $this->retryWorker($next);
        $alternative = $this->answerPayload();
        $alternative['choices'][0]['message']['content'] = json_encode([
            'draft' => $draft, 'risk' => $risk, 'category' => '客户端连接', 'confidence' => 0.96,
            'needs_human' => false, 'knowledge_refs' => [],
        ]);
        Http::fakeSequence()->push($this->answerPayload())->push($alternative);
        $worker->process($ticket->id, $next->id, false);
        $worker->process($ticket->id, $next->id, false);
        Http::assertSentCount(2);
        $this->assertStringContainsString('换一种安全', json_encode(Http::recorded()[1][0]->data(), JSON_UNESCAPED_UNICODE));
        $this->assertSame($reason, TicketAiConversation::sole()->handoff_reason);
        $this->assertSame($reason ? 1 : 2, TicketMessage::where('is_auto_reply', 1)->count());
        if ($reason === null) {
            $this->assertSame($draft, TicketMessage::latest('id')->first()->message);
        }
    }

    public static function resumableHolds(): array
    {
        return [
            'low-risk request for detail' => ['needs_human', 'low', 'generated'],
            'technical reassessment' => ['risk_not_low', 'medium', 'generated'],
            'fresh details after repeated draft' => ['duplicate_reply', 'low', 'discarded'],
        ];
    }

    #[DataProvider('resumableHolds')]
    public function test_model_hold_is_reconsidered_only_after_a_new_supplement_and_sent_once(
        string $reason, string $risk, string $status
    ): void
    {
        [$ticket, $source, $held] = $this->fixture();
        $held->update(['needs_human' => $reason !== 'duplicate_reply', 'risk' => $risk,
            'status' => $status, 'category' => '订阅与节点']);
        $conversation = app(TicketAiConversationService::class);
        $conversation->recordRejected($ticket, $source, (int) $held->id, $reason);
        $this->assertFalse($conversation->preflight($ticket, $source)['allow']);
        $repeat = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 10, 'message' => $source->message]);
        $this->assertFalse($conversation->preflight($ticket, $repeat)['allow']);
        $supplement = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $ticket->user_id,
            'message' => 'Windows Clash，已补充版本，错误为核心尚未启动。']);
        $suggestion = $held->replicate();
        $suggestion->fill(['status' => 'generated', 'risk' => 'low', 'needs_human' => false,
            'draft' => '请先启动客户端核心，再测试已选节点。'])->save();
        $assistant = $this->createMock(TicketAiAssistantService::class);
        $assistant->expects($this->once())->method('suggest')->willReturn($this->approval($suggestion));
        $worker = new TicketAiAutoReplyService($assistant);
        $worker->process((int) $ticket->id, (int) $supplement->id, false);
        $worker->process((int) $ticket->id, (int) $supplement->id, false);

        $state = TicketAiConversation::where('ticket_id', $ticket->id)->sole();
        $this->assertSame('active', $state->status);
        $this->assertNull($state->handoff_reason);
        $this->assertSame((int) $supplement->id, $state->last_source_message_id);
        $this->assertSame(1, $state->auto_reply_count);
        $this->assertSame(['handoff', 'resumed', 'sent'], TicketAiConversationEvent::where('ticket_id', $ticket->id)->orderBy('id')->pluck('event')->all());
        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->where('is_auto_reply', true)->count());
        $this->assertSame($status, $held->fresh()->status);
        $this->assertSame('sent', $suggestion->fresh()->status);
    }

    public static function nonResumableHolds(): array
    {
        return [
            'medium risk' => [['risk' => 'medium'], []],
            'medium security' => [['risk' => 'medium', 'category' => '账号安全'], ['reason' => 'risk_not_low']],
            'medium payment' => [['risk' => 'medium', 'category' => '支付退款'], ['reason' => 'risk_not_low']],
            'high technical' => [['risk' => 'high'], ['reason' => 'risk_not_low']],
            'technical after human request' => [['risk' => 'medium'], ['reason' => 'risk_not_low', 'old_message' => '请转人工']],
            'technical after withdrawal' => [['risk' => 'medium'], ['reason' => 'risk_not_low', 'old_message' => '我要提现']],
            'no new evidence' => [['risk' => 'medium'], ['reason' => 'risk_not_low', 'new_message' => '在吗？']],
            'account compromise' => [['risk' => 'medium'], ['reason' => 'risk_not_low', 'old_message' => '账号被盗了']],
            'transfer to staff' => [['risk' => 'medium'], ['reason' => 'risk_not_low', 'old_message' => '请转接人工']],
            'high risk' => [['risk' => 'high'], []],
            'refund' => [['category' => '支付退款'], []],
            'account security' => [['category' => '账号安全'], []],
            'service failure' => [['category' => '服务器故障'], []],
            'unstructured' => [['structured_output' => false], []],
            'low confidence' => [['confidence' => 0.89], []],
            'reviewed by admin' => [['admin_id' => 99], []],
            'other tenant' => [['scope_type' => 'site', 'site_id' => 9], []],
            'discarded' => [['status' => 'discarded'], []],
            'unsafe image' => [['image_analysis' => ['status' => 'held']], []],
            'actual human reply' => [[], ['human_reply' => true]],
            'previous human request' => [[], ['old_message' => '请转人工客服']],
            'previous sensitive action' => [[], ['old_message' => '申请退款']],
            'new human request' => [[], ['new_message' => '请转人工客服']],
            'policy hold without a suggestion' => [[], ['without_suggestion' => true]],
            'explicit handoff' => [[], ['reason' => 'user_requested_human']],
            'strict mode' => [[], ['strict' => true]],
        ];
    }

    #[DataProvider('nonResumableHolds')]
    public function test_supplement_cannot_resume_hard_safety_or_unverified_handoffs(array $attributes, array $options): void
    {
        [$ticket, $source, $held] = $this->fixture();
        $held->forceFill(array_merge(['needs_human' => true], $attributes))->save();
        if (isset($options['old_message'])) {
            $source->update(['message' => $options['old_message']]);
        }
        if ($options['strict'] ?? false) {
            $this->settings(['ticket_ai_auto_reply_mode' => 'strict']);
        }
        $conversation = app(TicketAiConversationService::class);
        $conversation->recordRejected($ticket, $source, ($options['without_suggestion'] ?? false) ? null : (int) $held->id,
            $options['reason'] ?? 'needs_human');
        if ($options['human_reply'] ?? false) {
            TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 99, 'message' => '人工正在处理']);
        }
        $supplement = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $ticket->user_id,
            'message' => $options['new_message'] ?? 'Windows Clash 仍然报错']);
        $this->assertFalse($conversation->preflight($ticket, $supplement)['allow']);
        $state = TicketAiConversation::where('ticket_id', $ticket->id)->sole();
        $this->assertSame('human_required', $state->status);
        $this->assertSame(0, TicketAiConversationEvent::where('ticket_id', $ticket->id)->where('event', 'resumed')->count());
    }

    public function test_official_reply_is_revalidated_against_the_source_and_current_settings(): void
    {
        [$ticket, $source, $suggestion] = $this->fixture();
        $source->update(['message' => 'Windows: address already in use.']);
        $proof = ['kind' => 'port', 'source' => 'winsock', 'source_message_id' => (int) $source->id,
            'source_hash' => hash('sha256', $source->message)];
        $suggestion->update(['model' => TicketAiOfficialLookup::REPLY_MODEL,
            'draft' => (new TicketAiOfficialLookup())->controlledDraft($proof), 'matched_knowledge' => []]);
        $approval = $this->approval($suggestion) + ['system_grounded' => true,
            'grounding_type' => TicketAiOfficialLookup::GROUNDING, 'official_reply' => $proof];

        $this->assertNull($this->send($ticket, $source, $suggestion, $approval));
        config(['tickets.ai_official_lookup' => true]);
        $this->assertNull($this->send($ticket, $source, $suggestion));
        $this->assertNull($this->send($ticket, $source, $suggestion, array_replace($approval,
            ['official_reply' => array_replace($proof, ['source' => 'https://untrusted.test'])])));
        $source->update(['message' => 'Different problem.']);
        $this->assertNull($this->send($ticket, $source, $suggestion, $approval));
        $source->update(['message' => 'Windows: address already in use.']);
        $this->assertNotNull($this->send($ticket, $source, $suggestion, $approval));
    }

    public static function continuationResponses(): array
    {
        return [
            'invalid schema then valid' => ['invalid_schema', 'valid', 'sent', 'auto_reply_sent', 2],
            'empty then valid' => ['empty', 'valid', 'sent', 'auto_reply_sent', 2],
            'truncated then valid' => ['truncated', 'valid', 'sent', 'auto_reply_sent', 2],
            'plain text then valid' => ['unstructured', 'valid', 'sent', 'auto_reply_sent', 2],
            'still invalid' => ['invalid_schema', 'empty', 'failed', 'unstructured_output', 2],
            'filtered response' => ['filtered', null, 'failed', 'needs_human', 1],
            'explicit refusal' => ['refused', null, 'failed', 'needs_human', 1],
            'valid but unsafe after retry' => ['truncated', 'unsafe', 'handoff', 'needs_human', 2],
        ];
    }

    #[DataProvider('continuationResponses')]
    public function test_supplement_continues_once_through_a_recoverable_provider_response(
        string $first, ?string $second, string $event, string $reason, int $calls
    ): void {
        [$ticket, $source] = $this->fixture();
        $source->update(['message' => '节点连不上。']);
        Crypt::swap(new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));
        $this->settings(['ticket_ai_base_url' => 'https://ai.example.test/v1', 'ticket_ai_model' => 'test-model',
            'ticket_ai_api_key' => Crypt::encryptString('sk-test')]);
        Schema::create('v2_knowledge', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('category');
            $table->text('body');
            $table->boolean('show');
        });
        DB::table('v2_knowledge')->insert(['id' => 1, 'title' => 'Clash 节点连接排查', 'category' => '客户端连接',
            'body' => 'Clash: verify the selected profile is active.', 'show' => true]);
        (require base_path('database/migrations/2026_07_13_000002_create_ticket_ai_request_logs.php'))->up();

        $context = $this->createMock(TicketAiContextService::class);
        $context->expects($this->exactly(2))->method('build')->willReturnCallback(function (Ticket $current): array {
            $messages = $current->messages()->get()->map(fn (TicketMessage $msg) => [
                'role' => (int) $msg->user_id === (int) $current->user_id ? 'user' : 'assistant',
                'content' => $msg->message,
            ])->all();
            return ['scope' => ['type' => 'platform'], 'conversation' => $messages, 'business' => []];
        });
        $worker = new TicketAiAutoReplyService(new TicketAiAssistantService($context));
        $worker->process((int) $ticket->id, (int) $source->id, true);
        $this->assertSame('clarification_sent', TicketAiConversationEvent::where('ticket_id', $ticket->id)->sole()->reason);

        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app()));
        \Illuminate\Support\Facades\Bus::fake();
        $supplement = (new TicketService())->reply($ticket->fresh(), 'Clash 客户端显示节点连接失败。', (int) $ticket->user_id);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\ProcessTicketAiAutoReplyJob::class,
            fn ($job) => $job->connection === 'redis' && $job->queue === 'ticket_ai' && $job->afterCommit);
        \Illuminate\Support\Facades\Bus::assertNotDispatchedAfterResponse(\App\Jobs\ProcessTicketAiAutoReplyJob::class);

        $answer = '请确认 Clash 正在使用刚更新的订阅配置，再重试出错的节点。';
        $payload = static fn (string $kind): array => ['choices' => [[
            'finish_reason' => match ($kind) {'truncated' => 'length', 'filtered' => 'content_filter', default => 'stop'},
            'message' => ['content' => match ($kind) {
                'valid', 'unsafe' => json_encode(['draft' => $answer, 'risk' => 'low', 'category' => '客户端连接',
                    'confidence' => 0.98, 'needs_human' => $kind === 'unsafe', 'knowledge_refs' => [1]]),
                'empty', 'refused' => null,
                'unstructured' => 'This invalid output must not be sent or copied.',
                default => '{"draft":[],"sentinel":"invalid-output"}',
            }, 'refusal' => $kind === 'refused' ? 'Filtered.' : null],
        ]]];
        Http::preventStrayRequests();
        $sequence = Http::fakeSequence('https://ai.example.test/v1/chat/completions')->push($payload($first));
        if ($second !== null) {
            $sequence->push($payload($second));
        }
        $logs = new class {
            public array $warnings = [];
            public function warning(string $message, array $context): void { $this->warnings[] = $context; }
            public function info(string $message, array $context): void {}
        };
        Log::swap($logs);

        $worker->process((int) $ticket->id, (int) $supplement->id, false);
        $worker->process((int) $ticket->id, (int) $supplement->id, false);

        $this->assertCount($calls, Http::recorded(), json_encode($logs->warnings));
        foreach (Http::recorded() as $idx => [$request]) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString($supplement->message, $body);
            $this->assertStringNotContainsString('invalid-output', $body);
            $this->assertSame($idx === 1, str_contains($body, '只返回一个简洁的 JSON 对象'));
        }
        $outcome = TicketAiConversationEvent::where('ticket_id', $ticket->id)->where('source_message_id', $supplement->id)->sole();
        $this->assertSame($event, $outcome->event);
        $this->assertSame($reason, $outcome->reason);
        $this->assertSame($event === 'sent' ? 4 : 3, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame($event === 'failed' ? 1 : 0, count($logs->warnings));
        if ($event === 'sent') {
            $this->assertSame($answer, TicketMessage::findOrFail($outcome->reply_message_id)->message);
        }
        $this->assertSame($second === 'valid' || $second === 'unsafe' ? ['failed', 'success'] : array_fill(0, $calls, 'failed'),
            TicketAiRequestLog::where('ticket_id', $ticket->id)->orderBy('id')->pluck('status')->all());
    }

    public function test_persisted_safety_decisions_cannot_be_overridden_by_approval_data(): void
    {
        foreach ([
            ['risk' => 'high'], ['needs_human' => true], ['confidence' => 0.2],
            ['structured_output' => false], ['matched_knowledge' => []], ['category' => '支付退款'],
            ['admin_id' => 99], ['status' => 'superseded'], ['status' => 'discarded'],
            ['scope_type' => 'site', 'site_id' => 9],
        ] as $attributes) {
            [$ticket, $source, $suggestion] = $this->fixture();
            $approval = $this->approval($suggestion);
            $suggestion->forceFill($attributes)->save();
            $this->assertNull($this->send($ticket, $source, $suggestion, $approval), json_encode($attributes));
            $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->count());
        }
    }

    public function test_settings_and_tenant_policy_are_rechecked_at_send_time(): void
    {
        foreach ([
            ['ticket_ai_enable' => false], ['ticket_ai_auto_reply_enable' => false],
            ['ticket_ai_scope_policies' => [['scope_type' => 'platform', 'enabled' => false]]],
            ['ticket_ai_auto_reply_min_confidence' => 1],
        ] as $settings) {
            [$ticket, $source, $suggestion] = $this->fixture();
            $this->settings($settings);
            $this->assertNull($this->send($ticket, $source, $suggestion), json_encode($settings));
            $this->settings();
        }
    }

    public function test_sensitive_source_or_subject_is_blocked_even_when_the_model_claims_low_risk(): void
    {
        foreach ([
            ['subject' => '申请退款'], ['message' => 'Please unban my account'],
            ['message' => '节点连不上，请帮我解除黑名单'],
            ['message' => '请排查并修复上述失效的线路'], ['subject' => '这些节点什么时候能恢复？'],
        ] as $changes) {
            [$ticket, $source, $suggestion] = $this->fixture();
            if (isset($changes['subject'])) {
                $ticket->subject = $changes['subject'];
                $ticket->save();
            } else {
                $source->message = $changes['message'];
                $source->save();
            }
            $this->assertNull($this->send($ticket, $source, $suggestion));
        }
    }

    public function test_send_rechecks_service_promises_and_operational_holds(): void
    {
        foreach ([
            ['工程师正在修复，半小时内恢复。', []],
            ['节点已修复。', []],
            ['We will fix this shortly.', []],
            ['请检查是否已经恢复，如仍异常我们会在今晚修复。', []],
            ['我们无法承诺修复时间，但后台已经转交运维。', []],
            ['先对比另一条线路的访问结果。', ['status' => 'degraded', 'requires_human' => true]],
            ['先对比另一条线路的访问结果。', ['status' => 'unavailable']],
        ] as [$draft, $evidence]) {
            [$ticket, $source, $suggestion] = $this->fixture();
            $suggestion->update(['draft' => $draft]);
            $this->assertNull($this->send($ticket, $source, $suggestion,
                $this->approval($suggestion) + ['operational_evidence' => $evidence]));
        }
        $this->assertFalse(TicketMessage::where('is_auto_reply', true)->exists());
    }

    public function test_a_human_reply_during_generation_stays_in_control_after_the_user_replies(): void
    {
        [$ticket, $source, $suggestion] = $this->fixture();
        (new TicketService())->replyByAdmin((int) $ticket->id, '人工已经接管', 99);
        $this->assertNull($this->send($ticket, $source, $suggestion));

        $next = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $ticket->user_id, 'message' => '补充详情']);
        $ticket->reply_status = Ticket::REPLY_STATUS_WAITING_ADMIN;
        $ticket->save();
        $this->assertNull($this->send($ticket, $next, $suggestion));
        $state = TicketAiConversation::where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame('human_replied', $state->handoff_reason);
        $this->assertSame(0, $state->auto_reply_count);
    }

    public function test_source_draft_and_ticket_must_still_match(): void
    {
        [$ticket, $source, $suggestion] = $this->fixture();
        $approval = $this->approval($suggestion);
        $approval['draft'] = '替换后的文本';
        $this->assertNull($this->send($ticket, $source, $suggestion, $approval));
        $approval = $this->approval($suggestion);
        $approval['suggestion_id'] = 9999;
        $this->assertNull($this->send($ticket, $source, $suggestion, $approval));
        [$other] = $this->fixture();
        $this->assertNull($this->send($other, $source, $suggestion));
        TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $ticket->user_id, 'message' => '新增问题']);
        $this->assertNull($this->send($ticket, $source, $suggestion));
    }

    public function test_state_tracking_failure_rolls_back_the_reply_and_suggestion(): void
    {
        [$ticket, $source, $suggestion] = $this->fixture();
        $conversation = $this->createPartialMock(TicketAiConversationService::class, ['recordSent']);
        $conversation->method('recordSent')->willThrowException(new \RuntimeException('tracking failed'));
        app()->instance(TicketAiConversationService::class, $conversation);
        try {
            $this->send($ticket, $source, $suggestion);
            $this->fail('Expected transaction failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('tracking failed', $exception->getMessage());
        }
        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame(TicketAiSuggestion::STATUS_GENERATED, $suggestion->fresh()->status);
        $this->assertSame(Ticket::REPLY_STATUS_WAITING_ADMIN, $ticket->fresh()->reply_status);
    }

    public function test_unsafe_generation_is_held_as_a_reviewable_draft_not_sent_or_discarded(): void
    {
        [$ticket, $source, $suggestion] = $this->fixture();
        $assistant = $this->createMock(TicketAiAssistantService::class);
        $assistant->expects($this->once())->method('suggest')->willReturn(array_merge(
            $this->approval($suggestion), ['needs_human' => true]
        ));
        $assistant->expects($this->never())->method('discardAutomationSuggestion');
        $sender = $this->createMock(TicketService::class);
        $sender->expects($this->never())->method('replyByAiAutomation');
        (new TicketAiAutoReplyService($assistant, $sender))->process((int) $ticket->id, (int) $source->id, true);
        $this->assertSame('needs_human', TicketAiConversation::where('ticket_id', $ticket->id)->firstOrFail()->handoff_reason);
        $this->assertSame(TicketAiSuggestion::STATUS_GENERATED, $suggestion->fresh()->status);
    }

    public function test_unavailable_sent_state_rolls_back_instead_of_silently_losing_tracking(): void
    {
        [$ticket, $source, $suggestion] = $this->fixture();
        $conversation = $this->createPartialMock(TicketAiConversationService::class, ['recordSent']);
        $conversation->method('recordSent')->willReturn(false);
        app()->instance(TicketAiConversationService::class, $conversation);
        try {
            $this->send($ticket, $source, $suggestion);
            $this->fail('Expected unavailable tracking to block sending.');
        } catch (\App\Exceptions\ApiException $exception) {
            $this->assertStringContainsString('state update failed', $exception->getMessage());
        }
        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame(TicketAiSuggestion::STATUS_GENERATED, $suggestion->fresh()->status);
    }

    public function test_sensitive_ticket_is_handed_off_without_calling_the_provider(): void
    {
        [$ticket, $source] = $this->fixture();
        $ticket->subject = '申请退款';
        $ticket->save();
        $assistant = $this->createMock(TicketAiAssistantService::class);
        $assistant->expects($this->never())->method('suggest');
        $assistant->expects($this->never())->method('suggestClarification');
        (new TicketAiAutoReplyService($assistant))->process((int) $ticket->id, (int) $source->id, true);
        $this->assertSame('needs_human', TicketAiConversation::where('ticket_id', $ticket->id)->firstOrFail()->handoff_reason);
    }

    public function test_verified_screenshot_can_be_sent_and_is_not_counted_as_a_clarification(): void
    {
        [$ticket, $source, $suggestion, $analysis] = $this->screenshotFixture();
        $approval = array_merge($this->approval($suggestion), ['image_analysis' => $analysis]);
        $sent = (new TicketService())->replyByAiAutomation((int) $ticket->id, (int) $source->id, (int) $suggestion->id,
            $suggestion->category, $suggestion->draft, true, $approval);
        $this->assertNotNull($sent);
        $state = TicketAiConversation::where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame(1, $state->auto_reply_count);
        $this->assertSame(0, $state->follow_up_count);
    }

    public function test_changed_or_unverified_screenshot_cannot_be_sent_even_with_otherwise_safe_text(): void
    {
        [$ticket, $source, $suggestion, $analysis] = $this->screenshotFixture();
        $sender = new TicketService();
        $approval = array_merge($this->approval($suggestion), ['image_analysis' => $analysis]);
        $path = \App\Models\TicketMessageAttachment::where('ticket_message_id', $source->id)->firstOrFail()->path;
        Storage::disk('local')->put($path, 'changed');
        $this->assertNull($sender->replyByAiAutomation((int) $ticket->id, (int) $source->id, (int) $suggestion->id,
            $suggestion->category, $suggestion->draft, true, $approval));
        $suggestion->image_analysis = null;
        $suggestion->save();
        $this->assertNull($sender->replyByAiAutomation((int) $ticket->id, (int) $source->id, (int) $suggestion->id,
            $suggestion->category, $suggestion->draft, true, $approval));
    }

    public function test_verified_image_context_can_follow_a_text_reply_without_resending_the_original_image(): void
    {
        [$ticket, $followup, $suggestion, $approval] = $this->imageFollowupFixture();
        $this->assertTrue($approval['image_analysis']['context_reused']);
        $sent = (new TicketService())->replyByAiAutomation((int) $ticket->id, (int) $followup->id, (int) $suggestion->id,
            $suggestion->category, $suggestion->draft, false, $approval);
        $this->assertNotNull($sent);
        $this->assertSame(0, TicketAiConversation::where('ticket_id', $ticket->id)->firstOrFail()->follow_up_count);
    }

    public function test_image_context_is_rechecked_when_a_followup_answer_is_sent(): void
    {
        [$ticket, $followup, $suggestion, $approval, $original] = $this->imageFollowupFixture();
        $original->image_analysis = array_replace($original->image_analysis, ['status' => 'held']);
        $original->save();
        $this->assertNull((new TicketService())->replyByAiAutomation((int) $ticket->id, (int) $followup->id, (int) $suggestion->id,
            $suggestion->category, $suggestion->draft, false, $approval));
        $this->assertSame(2, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame('generated', $suggestion->fresh()->status);
    }

    public static function anonymizedScreenshotCases(): array
    {
        // Failure mix from the eight pending non-sensitive cases; all message text is synthetic.
        return [
            '01 uncertain' => ['image_needs_human', 'Still: the screenshot error says local port is in use.'],
            '02 uncertain' => ['image_needs_human', 'Still: Clash reports an invalid configuration.'],
            '03 uncertain' => ['image_needs_human', 'The screenshot says the profile format is invalid.'],
            '04 uncertain' => ['image_needs_human', 'Still getting TLS handshake failure on this client.'],
            '05 uncertain' => ['image_needs_human', 'The screenshot shows a DNS lookup timeout.'],
            '06 unavailable' => ['vision_unavailable', 'Still: importing the profile says unsupported protocol.'],
            '07 unavailable' => ['vision_unavailable', 'The screenshot error is address already in use.'],
            '08 unsupported topic' => ['image_unsupported_topic', 'Still: the screenshot says the local proxy port is in use.'],
        ];
    }

    #[DataProvider('anonymizedScreenshotCases')]
    public function test_screenshot_clarification_then_text_followup(string $reason, string $supplement): void
    {
        [$ticket, $source, $failure] = $this->heldScreenshotFixture($reason);
        $context = $this->createMock(TicketAiContextService::class);
        $context->expects($this->once())->method('build')->willReturn(['scope' => ['type' => 'platform'], 'business' => []]);
        $assistant = $this->getMockBuilder(TicketAiAssistantService::class)
            ->setConstructorArgs([$context])->onlyMethods(['suggest'])->getMock();
        $calls = 0;
        $assistant->expects($this->exactly(2))->method('suggest')->willReturnCallback(function (Ticket $current) use ($failure, $supplement, &$calls) {
            if (++$calls === 1) {
                return $this->approval($failure) + ['image_analysis' => $failure->image_analysis];
            }

            $this->assertSame($supplement, TicketMessage::where('ticket_id', $current->id)->latest('id')->value('message'));
            $this->assertNull(app(TicketAiVisionService::class)->analyze($current, ['vision_enable' => true])['analysis']);
            $suggestion = $failure->replicate();
            $suggestion->forceFill(['status' => 'generated', 'risk' => 'low', 'needs_human' => false,
                'confidence' => 0.95, 'image_analysis' => null, 'draft' => 'A safe answer based on the new text.'])->save();
            return $this->approval($suggestion);
        });
        $automation = new TicketAiAutoReplyService($assistant);
        $automation->process((int) $ticket->id, (int) $source->id, true);
        $automation->process((int) $ticket->id, (int) $source->id, true);

        $state = TicketAiConversation::where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame('waiting_user', $state->status);
        $this->assertNull($state->handoff_reason);
        $this->assertSame(1, $state->follow_up_count);
        $this->assertSame(2, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame(TicketAiVisionService::CLARIFICATION_TEXT, TicketMessage::findOrFail($state->last_reply_message_id)->message);
        $this->assertSame('image_clarification_sent', TicketAiConversationEvent::where('ticket_id', $ticket->id)->firstOrFail()->reason);
        $this->assertSame('superseded', $failure->fresh()->status);

        app()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, new \Illuminate\Bus\Dispatcher(app()));
        \Illuminate\Support\Facades\Bus::fake();
        $followup = (new TicketService())->reply($ticket->fresh(), $supplement, (int) $ticket->user_id);
        $this->assertInstanceOf(TicketMessage::class, $followup);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\ProcessTicketAiAutoReplyJob::class);
        \Illuminate\Support\Facades\Bus::assertNotDispatchedAfterResponse(\App\Jobs\ProcessTicketAiAutoReplyJob::class);
        $automation->process((int) $ticket->id, (int) $followup->id, false);

        $state->refresh();
        $this->assertSame('active', $state->status);
        $this->assertSame(1, $state->follow_up_count);
        $this->assertSame(2, $state->auto_reply_count);
        $this->assertNull($state->handoff_reason);
        $this->assertSame('A safe answer based on the new text.', TicketMessage::findOrFail($state->last_reply_message_id)->message);
        $this->assertSame(Ticket::STATUS_OPENING, (int) $ticket->fresh()->status);
    }

    public function test_sensitive_or_mismatched_image_failures_do_not_send_clarification(): void
    {
        foreach (['image_sensitive', 'attachment_scope_mismatch', 'image_context_changed'] as $code) {
            [$ticket, $source, $failure] = $this->heldScreenshotFixture('vision_unavailable', [$code]);
            $assistant = $this->createMock(TicketAiAssistantService::class);
            $assistant->expects($this->once())->method('suggest')->willReturn($this->approval($failure) + [
                'image_analysis' => $failure->image_analysis,
            ]);
            $assistant->expects($this->never())->method('suggestClarification');
            (new TicketAiAutoReplyService($assistant))->process((int) $ticket->id, (int) $source->id, true);
            $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->count());
            $this->assertSame('human_required', TicketAiConversation::where('ticket_id', $ticket->id)->value('status'));
        }
    }

    #[DataProvider('invalidatedScreenshotClarifications')]
    public function test_image_clarification_rechecks_source_and_analysis_before_sending(bool $newMessage): void
    {
        [$ticket, $source, $failure] = $this->heldScreenshotFixture('vision_unavailable');
        $clarification = $failure->replicate();
        $clarification->forceFill(['model' => TicketAiVisionService::CLARIFICATION_MODEL, 'draft' => TicketAiVisionService::CLARIFICATION_TEXT,
            'image_analysis' => null, 'risk' => 'low', 'needs_human' => false, 'confidence' => 1.0])->save();
        if ($newMessage) {
            TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $ticket->user_id, 'message' => 'The error text is invalid configuration.']);
        } else {
            $newer = $failure->replicate();
            $newer->image_analysis = array_replace($failure->image_analysis, ['reason' => 'image_sensitive']);
            $newer->save();
        }
        $approval = $this->approval($clarification) + [
            'grounding_type' => TicketAiVisionService::CLARIFICATION_GROUNDING,
            'image_failure_suggestion_id' => (int) $failure->id,
        ];
        $this->assertNull((new TicketService())->replyByAiAutomation((int) $ticket->id, (int) $source->id,
            (int) $clarification->id, $clarification->category, $clarification->draft, true, $approval));
        $this->assertSame(0, TicketMessage::where('ticket_id', $ticket->id)->where('is_auto_reply', 1)->count());
    }

    public static function invalidatedScreenshotClarifications(): array
    {
        return ['newer sensitive analysis' => [false], 'newer user message' => [true]];
    }

    public function test_second_failed_screenshot_does_not_repeat_the_text_request(): void
    {
        [$ticket, $source, $failure] = $this->heldScreenshotFixture('vision_unavailable');
        $state = TicketAiConversation::create(['ticket_id' => $ticket->id, 'status' => 'active']);
        TicketAiConversationEvent::create(['ticket_id' => $ticket->id, 'conversation_id' => $state->id,
            'event' => 'follow_up_sent', 'reason' => 'image_clarification_sent', 'source_message_id' => $source->id - 1]);

        $assistant = $this->createMock(TicketAiAssistantService::class);
        $assistant->expects($this->once())->method('suggest')->willReturn($this->approval($failure) + [
            'image_analysis' => $failure->image_analysis,
        ]);
        $assistant->expects($this->never())->method('suggestClarification');
        (new TicketAiAutoReplyService($assistant))->process((int) $ticket->id, (int) $source->id, false);

        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame('risk_not_low', $state->fresh()->handoff_reason);
    }

    private function heldScreenshotFixture(string $reason, array $extraReasons = []): array
    {
        [$ticket, $source, $failure, $analysis] = $this->screenshotFixture();
        $failure->forceFill(['risk' => 'medium', 'needs_human' => true, 'confidence' => 0,
            'image_analysis' => array_replace($analysis, ['status' => 'held', 'needs_human' => true, 'confidence' => 0,
                'reason' => $reason, 'reason_codes' => [$reason, ...$extraReasons], 'context_reused' => false, 'observations' => []]),
        ])->save();
        return [$ticket, $source, $failure];
    }

    private function imageFollowupFixture(): array
    {
        [$ticket, , $original, $analysis] = $this->screenshotFixture();
        $analysis += ['analysis_version' => 'ticket-vision-v2', 'context_reused' => false,
            'observations' => ['client' => 'v2rayN', 'error_text' => 'Local port already in use']];
        $original->image_analysis = $analysis; $original->save();
        $followup = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => $ticket->user_id, 'message' => '还是截图里的问题']);
        $reused = app(\App\Services\TicketAiVisionService::class)->analyze($ticket, ['vision_enable' => true])['analysis'];
        $suggestion = $original->replicate();
        $suggestion->image_analysis = $reused; $suggestion->save();
        return [$ticket, $followup, $suggestion, array_merge($this->approval($suggestion), ['image_analysis' => $reused]), $original];
    }

    private function screenshotFixture(): array
    {
        if (!extension_loaded('gd')) $this->markTestSkipped('GD required.');
        $this->settings(['ticket_ai_vision_enable' => true]);
        [$ticket, $source, $suggestion] = $this->fixture();
        Storage::fake('local');
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);
        $path = "ticket_attachments/{$ticket->id}/{$source->id}/test.png";
        Storage::disk('local')->put($path, $bytes);
        $attachment = \App\Models\TicketMessageAttachment::create(['ticket_id' => $ticket->id, 'ticket_message_id' => $source->id,
            'user_id' => $ticket->user_id, 'disk' => 'local', 'path' => $path, 'mime' => 'image/png', 'size' => strlen($bytes)]);
        $analysis = ['status' => 'ready', 'needs_human' => false, 'confidence' => 0.99, 'source_message_id' => (int) $source->id,
            'attachment_hashes' => [(string) $attachment->id => hash('sha256', $bytes)]];
        $suggestion->image_analysis = $analysis;
        $suggestion->save();
        return [$ticket, $source, $suggestion, $analysis];
    }

    private function send(Ticket $ticket, TicketMessage $source, TicketAiSuggestion $suggestion, ?array $approval = null): ?TicketMessage
    {
        return (new TicketService())->replyByAiAutomation((int) $ticket->id, (int) $source->id, (int) $suggestion->id,
            (string) $suggestion->category, (string) $suggestion->draft, false, $approval ?? $this->approval($suggestion));
    }

    private function approval(TicketAiSuggestion $suggestion): array
    {
        return array_merge($suggestion->only([
            'structured_output', 'category', 'risk', 'needs_human', 'confidence', 'draft', 'matched_knowledge',
        ]), ['suggestion_id' => (int) $suggestion->id]);
    }

    private function fixture(): array
    {
        $ticket = Ticket::create([
            'user_id' => 10, 'subject' => '客户端咨询', 'status' => Ticket::STATUS_OPENING,
            'reply_status' => Ticket::REPLY_STATUS_WAITING_ADMIN,
        ]);
        $source = TicketMessage::create(['ticket_id' => $ticket->id, 'user_id' => 10, 'message' => 'Windows 客户端如何导入？']);
        $suggestion = TicketAiSuggestion::create([
            'ticket_id' => $ticket->id, 'scope_type' => 'platform', 'structured_output' => true,
            'category' => '客户端连接', 'risk' => 'low', 'needs_human' => false, 'confidence' => 0.95,
            'draft' => '请使用客户端的订阅导入功能。', 'matched_knowledge' => [['id' => 1, 'title' => '导入教程']],
        ]);
        Cache::put('ticket_sendEmailNotify_10', 1, 1800);
        return [$ticket, $source, $suggestion];
    }

    private function settings(array $overrides = []): void
    {
        $this->bindTestSettings(array_merge([
            'ticket_ai_enable' => true, 'ticket_ai_auto_reply_enable' => true,
            'ticket_ai_auto_reply_mode' => 'broad', 'ticket_ai_auto_reply_min_confidence' => 0.9,
            'ticket_ai_auto_reply_require_knowledge' => true,
        ], $overrides));
    }

    private function createTables(): void
    {
        Schema::create('v2_user', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_staff')->default(false);
        });
        Schema::create('v2_ticket', function (Blueprint $table): void {
            $table->id();
            $table->integer('user_id');
            $table->integer('site_id')->nullable();
            $table->integer('agent_user_id')->nullable();
            $table->integer('agent_domain_id')->nullable();
            $table->string('subject');
            $table->integer('status')->default(0);
            $table->integer('reply_status')->default(1);
            $table->integer('auto_reply_count')->default(0);
            $table->integer('auto_reply_last_at')->nullable();
            $table->string('last_auto_reply_rule')->nullable();
            $table->integer('created_at');
            $table->integer('updated_at');
        });
        Schema::create('v2_ticket_message', function (Blueprint $table): void {
            $table->id();
            $table->integer('ticket_id');
            $table->integer('user_id');
            $table->text('message');
            $table->boolean('is_auto_reply')->default(false);
            $table->string('auto_reply_rule')->nullable();
            $table->integer('created_at');
            $table->integer('updated_at');
        });
        foreach ([
            '2026_01_01_000001_create_v2_ticket_message_attachment_table.php',
            '2026_05_02_000001_create_v2_ticket_ai_suggestion_table.php',
            '2026_07_13_000001_add_ticket_ai_scope_to_suggestions.php',
            '2026_08_18_000001_create_ticket_ai_conversation_tables.php',
            '2026_11_01_000001_add_image_analysis_to_ticket_ai_suggestions.php',
        ] as $file) {
            (require base_path('database/migrations/' . $file))->up();
        }
    }
}
