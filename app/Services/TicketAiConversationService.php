<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketAiConversation;
use App\Models\TicketAiConversationEvent;
use App\Models\TicketAiRequestLog;
use App\Models\TicketAiSuggestion;
use App\Models\TicketMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TicketAiConversationService
{
    private const RESUMABLE_HANDOFF_REASONS = ['category_not_allowed'];
    private const IMAGE_CLARIFICATION_SENT = 'image_clarification_sent';
    private const TECHNICAL_CATEGORIES = ['客户端连接', '订阅与节点'];

    public static function answerLimit(): int
    {
        return max(1, min(10, (int) (admin_setting('ticket_ai_auto_reply_max_per_ticket', 8) ?? 8)));
    }

    private function answerLimitReached(Ticket $ticket): bool
    {
        // Only a recorded, delivered clarification is free. Untracked legacy replies still count.
        $clarifications = TicketAiConversationEvent::where('ticket_id', $ticket->id)
            ->where('event', 'follow_up_sent')->whereIn('reason', ['clarification_sent', self::IMAGE_CLARIFICATION_SENT])
            ->whereNotNull('reply_message_id')->select('reply_message_id');

        return TicketMessage::where('ticket_id', $ticket->id)
            ->where('is_auto_reply', 1)->where('auto_reply_rule', 'like', 'ai:%')
            ->whereNotIn('id', $clarifications)->count() >= self::answerLimit();
    }

    private const HUMAN_REQUEST_PATTERNS = [
        '人工客服', '转人工', '转接人工', '找人工', '真人客服', '人工处理', '人工回复',
        '找客服', '转接客服', '客服人员', '人工接管', '不要ai', '别用ai',
        '不要机器人', '别用机器人', 'human agent', 'live agent',
    ];

    private const PROBLEM_PATTERNS = [
        '不能用', '用不了', '连不上', '连接不上', '连接失败', '导入失败', '导入不了',
        '没有节点', '没节点', '节点不可用', '打不开', '报错', '失败', '断流', '很慢', '太慢',
        'not working', 'failed', 'error', 'timeout',
    ];

    private const DETAIL_PATTERNS = [
        'windows', 'android', 'ios', 'iphone', 'ipad', 'macos', 'mac ',
        '小火箭', 'shadowrocket', 'clash', 'karing', 'v2ray', 'sing-box', 'singbox',
        'loon', 'stash', 'hiddify', 'nekobox', '版本', '完整错误', '错误码', '错误代码',
        '提示为', '提示：', '截图', '日志', '订阅导入', '某个节点',
    ];

    /** @return array{allow:bool,reason:?string,handoff:bool} */
    public function preflight(Ticket $ticket, TicketMessage $sourceMessage): array
    {
        return $this->withLockedState($ticket, fn (TicketAiConversation $state): array =>
            $this->preflightState($ticket, $sourceMessage, $state)
        ) ?? ['allow' => false, 'reason' => 'automation_state_unavailable', 'handoff' => true];
    }

    private function preflightState(Ticket $ticket, TicketMessage $sourceMessage, TicketAiConversation $state): array
    {
        if ((int) $ticket->status !== Ticket::STATUS_OPENING || $state->status === TicketAiConversation::STATUS_RESOLVED) {
            return ['allow' => false, 'reason' => 'ticket_closed', 'handoff' => false];
        }
        if ($state->status === TicketAiConversation::STATUS_HUMAN_REQUIRED) {
            if (!$this->resumeOnNewMessage($ticket, $sourceMessage, $state)) {
                return ['allow' => false, 'reason' => $state->handoff_reason ?: 'human_required', 'handoff' => true];
            }
        }
        $humanReply = TicketMessage::query()->where('ticket_id', $ticket->id)
            ->where('user_id', '!=', $ticket->user_id)
            ->where(fn ($query) => $query->where('is_auto_reply', 0)->orWhereNull('is_auto_reply'))
            ->orderByDesc('id')->first();
        if ($humanReply) {
            $this->recordHumanState($state, $humanReply);
            return ['allow' => false, 'reason' => 'human_replied', 'handoff' => true];
        }
        if ((int) ($state->last_source_message_id ?? 0) >= (int) $sourceMessage->id) {
            return ['allow' => false, 'reason' => 'duplicate_source_message', 'handoff' => false];
        }
        if ($sourceMessage->attachments()->exists() && !$this->broadMode()
            && !(bool) admin_setting('ticket_ai_vision_enable', false)) {
            $this->handoff($state, $sourceMessage, 'attachment');
            return ['allow' => false, 'reason' => 'attachment', 'handoff' => true];
        }
        if ($this->requestsHuman($ticket, $sourceMessage)) {
            $this->handoff($state, $sourceMessage, 'user_requested_human');
            return ['allow' => false, 'reason' => 'user_requested_human', 'handoff' => true];
        }

        if ($this->answerLimitReached($ticket)) {
            $this->handoff($state, $sourceMessage, 'reply_limit_reached');
            return ['allow' => false, 'reason' => 'reply_limit_reached', 'handoff' => true];
        }

        if ($state->status === TicketAiConversation::STATUS_WAITING_USER) {
            $state->status = TicketAiConversation::STATUS_ACTIVE;
            $state->last_activity_at = time();
            $state->save();
        }

        return ['allow' => true, 'reason' => null, 'handoff' => false];
    }

    private function resumeOnNewMessage(Ticket $ticket, TicketMessage $source, TicketAiConversation $state): bool
    {
        $reason = $state->handoff_reason;
        $providerFailure = in_array($reason, ['provider_rate_limited', 'provider_retries_exhausted'], true);
        $oldLimit = $reason === 'reply_limit_reached';
        $modelHold = $this->broadMode() && in_array($reason, ['needs_human', 'risk_not_low', 'duplicate_reply'], true);
        if ((!$providerFailure && !$oldLimit && !$modelHold)
            || (int) $source->ticket_id !== (int) $ticket->id || (int) $source->user_id !== (int) $ticket->user_id
            || (int) $source->id <= (int) $state->last_source_message_id
            || (int) TicketMessage::where('ticket_id', $ticket->id)->max('id') !== (int) $source->id) {
            return false;
        }

        $event = TicketAiConversationEvent::where('conversation_id', $state->id)->latest('id')->first();
        $scope = $this->scopeFields($ticket);
        if (!$event || $event->event !== ($providerFailure ? 'failed' : 'handoff') || $event->reason !== $reason
            || (int) $event->ticket_id !== (int) $ticket->id
            || (int) $event->source_message_id !== (int) $state->last_source_message_id
            || $event->only(array_keys($scope)) !== $scope) {
            return false;
        }

        $messages = TicketMessage::where('ticket_id', $ticket->id)->orderBy('id')->get();
        $previous = $messages->find($state->last_source_message_id);
        if (!$previous || (int) $previous->user_id !== (int) $ticket->user_id
            || ($oldLimit && $this->answerLimitReached($ticket))
            || ($reason === 'provider_retries_exhausted' && !$this->wasRateLimited($previous, $event))) {
            return false;
        }
        if ($modelHold && (!$this->hasNewDetails($source, $previous) || !$this->canReassessSuggestion($ticket, $event))) {
            return false;
        }

        $business = app(TicketAiBusinessContextService::class);
        $automation = app(TicketAiAutoReplyService::class);
        foreach ($messages as $message) {
            if ((int) $message->user_id !== (int) $ticket->user_id && !$message->is_auto_reply) {
                return false;
            }
            if ((int) $message->user_id === (int) $ticket->user_id
                && ($business->requiresHumanReview((string) $ticket->subject . "\n" . (string) $message->message)
                    || $this->requestsHuman($ticket, $message)
                    || $automation->exclusionReason($ticket, $message) !== null)) {
                return false;
            }
        }

        $state->status = TicketAiConversation::STATUS_ACTIVE;
        $state->handoff_reason = null;
        $state->handoff_at = null;
        $state->last_reason = 'user_supplement_resumed';
        $state->last_activity_at = time();
        $state->save();
        $this->recordEvent($state, 'resumed', 'user_supplement_resumed', [
            'source_message_id' => (int) $source->id,
            'suggestion_id' => $event->suggestion_id,
        ]);

        return true;
    }

    private function hasNewDetails(TicketMessage $source, TicketMessage $previous): bool
    {
        if ($source->attachments()->exists()) {
            return true;
        }
        $text = $this->normalizedMessage($source);
        return $text !== $this->normalizedMessage($previous)
            && preg_match('/[\pL\pN]/u', $text) === 1
            && !preg_match('/^(?:在吗|有人吗|你好|谢谢|好的|收到|hi|hello|thanks|ok)[\pP\s]*$/u', $text);
    }

    private function wasRateLimited(TicketMessage $previous, TicketAiConversationEvent $event): bool
    {
        // Older jobs used a single reason for all provider failures. Do not infer a 429 without evidence.
        if (!DB::connection()->getSchemaBuilder()->hasTable('v2_ticket_ai_request_log')) {
            return false;
        }
        $log = TicketAiRequestLog::where('ticket_id', $event->ticket_id)->whereNull('admin_id')
            ->whereBetween('created_at', [(int) $previous->created_at, (int) $event->created_at])
            ->latest('id')->first();
        return $log && $log->status === TicketAiRequestLog::STATUS_FAILED && $log->error_code === 'rate_limited'
            && $log->only(['scope_type', 'agent_user_id', 'agent_domain_id', 'site_id'])
                === $event->only(['scope_type', 'agent_user_id', 'agent_domain_id', 'site_id']);
    }

    private function canReassessSuggestion(Ticket $ticket, TicketAiConversationEvent $event): bool
    {
        // A previous decision is evidence for reassessment, never permission to send that draft.
        $duplicate = $event->reason === 'duplicate_reply';
        $suggestion = TicketAiSuggestion::whereKey($event->suggestion_id)->where('ticket_id', $ticket->id)
            ->whereNull('admin_id')->where('status', $duplicate
                ? TicketAiSuggestion::STATUS_DISCARDED : TicketAiSuggestion::STATUS_GENERATED)->first();
        if (!$suggestion || !$suggestion->structured_output
            || !is_finite((float) $suggestion->confidence)
            || (float) $suggestion->confidence < max(0.5, min(1.0, (float) admin_setting('ticket_ai_auto_reply_min_confidence', 0.9)))
            || (float) $suggestion->confidence > 1
            || ($suggestion->image_analysis !== null && ($suggestion->image_analysis['status'] ?? null) !== 'ready')) {
            return false;
        }
        foreach ($this->scopeFields($ticket) as $field => $value) {
            if ($suggestion->{$field} !== $value) {
                return false;
            }
        }
        $technical = in_array($suggestion->category, self::TECHNICAL_CATEGORIES, true);
        return match ($event->reason) {
            'needs_human' => $suggestion->risk === 'low' && $suggestion->needs_human
                && ($technical || in_array($suggestion->category, ['套餐订单', '其他'], true)),
            'risk_not_low' => $technical && $suggestion->risk === 'medium',
            'duplicate_reply' => $technical && $suggestion->risk === 'low' && !$suggestion->needs_human,
            default => false,
        };
    }

    public function clarification(Ticket $ticket, TicketMessage $sourceMessage): ?string
    {
        if (!$this->available()) {
            return null;
        }
        $state = $this->stateFor($ticket);
        if (!$state || (int) $state->follow_up_count >= 1 || (int) $state->auto_reply_count > 0) {
            return null;
        }

        $message = $this->normalizedMessage($sourceMessage);
        if ((bool) admin_setting('ticket_ai_vision_enable', false) && $sourceMessage->attachments()->exists()) {
            return null;
        }
        if ((bool) admin_setting('ticket_ai_vision_enable', false)
            && app(TicketAiVisionService::class)->followupContext($ticket, $sourceMessage) !== null) {
            return null;
        }
        $subject = mb_strtolower(trim((string) $ticket->subject));
        $combined = trim($subject . ' ' . $message);
        if (TicketMessage::where('ticket_id', $ticket->id)->where('id', '<', $sourceMessage->id)->exists()) {
            return null;
        }
        $provided = self::progress([], $combined)['provided'];
        if ($this->broadMode() && $sourceMessage->attachments()->exists() && mb_strlen($message) < 20) {
            return in_array('error', $provided, true) ? null
                : '已收到附件，但自动客服目前不能直接读取图片内容。请粘贴截图中的完整错误文字，遮住账号、订阅链接和密码。';
        }
        if (!$this->containsAny($combined, self::PROBLEM_PATTERNS)) {
            return null;
        }
        if ($this->containsAny($combined, self::DETAIL_PATTERNS) || $provided !== []) {
            return null;
        }

        return '请问页面显示的具体报错是什么？可以粘贴错误文字，请先遮住账号、订阅链接和密码。';
    }

    // Keep only field names, never user text or assistant guesses, in the progress hint.
    public static function progress(array $conversation, string $subject, ?array $analysis = null): array
    {
        $user = [$subject];
        $asked = [];
        foreach ($conversation as $turn) {
            if (($turn['role'] ?? '') === 'user') {
                $user[] = $turn['content'];
            } elseif (($turn['role'] ?? '') === 'assistant') {
                $asked = array_merge($asked, self::questions($turn['content']));
            }
        }
        $text = strip_tags(implode("\n", $user));
        $client = 'clash(?:[ -]?verge(?: rev)?)?|sparkle|quantumult(?:\s*x)?|小火箭|shadowrocket|karing|v2ray[na]|sing-?box|loon|stash|hiddify|nekobox|surge|flclash';
        $os = 'windows|安卓|android|ios|iphone|ipad|macos|苹果|linux';
        $core = 'mihomo|clash[ -]?meta|sing-?box|xray(?:-core)?|verge-mihomo';
        $version = '[ \t,，]*(?:版本|version)?[ \t]*[:：]?[ \t]*v?\d{1,3}(?:\.\d{1,4}){1,3}(?![\d.])';
        $patterns = [
            'client' => "/(?:$client)/iu",
            'platform' => "/(?:$os)/iu",
            'platform_version' => "/(?:$os|系统版本)\s*[:：]?\s*\d+/iu",
            'version' => "/(?:$client|应用|软件|客户端|app)$version/iu",
            'core' => "/(?:$core)/iu",
            'core_version' => "/(?:$core|内核|core)$version/iu",
            'error' => '/(?:错误|报错|提示|error)\s*[：:]\s*\S|超时|timed? out|timeout|refused|握手失败|证书错误|端口被占用|address already in use|没(?:有)?反应|无响应|无反应|不显示节点|节点列表为空|\b[45]\d\d\b/iu',
            'stage' => '/导入|更新订阅|订阅更新|节点连接|连接节点|import|profile update/iu',
        ];
        $provided = array_keys(array_filter($patterns, static fn ($pattern) => preg_match($pattern, $text)));
        if (($analysis['status'] ?? '') === 'ready') {
            foreach (['client' => 'client', 'app_version' => 'version', 'core' => 'core',
                'core_version' => 'core_version', 'error_text' => 'error'] as $name => $field) {
                if (!empty($analysis['observations'][$name])) {
                    $provided[] = $field;
                }
            }
        }
        return [
            'provided' => array_values(array_unique($provided)),
            'already_asked' => array_values(array_unique($asked)),
        ];
    }

    private static function questions(string $draft): array
    {
        $fields = [];
        foreach (preg_split('/[。；\n]|(?<=[?？!！])/u', $draft) ?: [] as $sentence) {
            $fields = array_merge($fields, self::questionFields($sentence));
        }
        return array_values(array_unique($fields));
    }

    private static function questionFields(string $draft): array
    {
        if (!preg_match('/请问|补充|告诉|提供|发一下|粘贴|贴出|是什么|是多少|哪个|什么版本|请.{0,6}确认.{0,18}版本|[？?]|please (?:send|provide|share)/iu', $draft)) {
            return [];
        }
        return array_keys(array_filter([
            'client' => '/客户端名|(?:哪个|什么|哪款|使用的)客户端(?!版本)|客户端是(?:什么|哪)|客户端[和及]版本|软件名|client name/iu',
            'platform' => '/操作系统(?!版本)|设备系统(?!版本)|什么系统|系统类型|operating system/iu',
            'platform_version' => '/系统(?:及|和|的)?版本|(?:windows|ios|android)\s*版本|os version/iu',
            'version' => '/(?:客户端(?:名称)?|应用|软件|sparkle|clash verge|quantumult x)(?:和|及|的|是什么|是哪个)?版本|app version/iu',
            'core' => '/内核名|(?:实际|哪个|什么|选用的|使用的)内核|内核[和及]版本|core name/iu',
            'core_version' => '/(?:内核|mihomo)(?:和|及|的)?版本|core version/iu',
            'error' => '/错误(?:文字|提示|信息|码|原文)|报错(?:内容|文字|信息|提示|原文)|(?:完整|具体)报错|error (?:text|message)/iu',
            'stage' => '/导入.{0,15}还是.{0,15}(?:节点|连接)/u',
        ], static fn ($pattern) => preg_match($pattern, $draft)));
    }

    private const MISSING_QUESTIONS = [
        'client' => '请问使用的是哪款客户端？',
        'platform' => '请问使用的是什么系统？',
        'platform_version' => '请问系统版本是多少？',
        'version' => '请问客户端版本是多少？',
        'core' => '请问实际使用的是哪个内核？',
        'core_version' => '请问内核版本是多少？',
        'error' => '请粘贴具体报错文字，先遮住账号、订阅链接和密码。',
        'stage' => '是导入订阅失败，还是连接节点失败？',
    ];

    /** Drop standalone repeated requests, not diagnostic steps or security warnings. */
    public static function trimRepeatedQuestions(string $draft, array $progress): string
    {
        $known = array_merge($progress['provided'], $progress['already_asked']);
        if (!$known) {
            return $draft;
        }
        $parts = preg_split('/(?<=[。！？!?；\n])/u', $draft, -1, PREG_SPLIT_NO_EMPTY) ?: [$draft];
        $kept = [];
        $asked = false;
        foreach ($parts as $part) {
            $fields = self::questionFields($part);
            if (array_intersect($fields, $known)
                && preg_match('/^\s*(?:\d+[、.)]\s*)?(?:请(?:问|再|您|补充|告诉|提供|发|粘贴|贴出)|麻烦|能否|请先确认|please (?:send|provide|share))/iu', $part)
                && !preg_match('/请勿|不要|遮|密码|凭证|链接|隐私|敏感|token|uuid|检查|尝试|切换|对比/iu', $part)) {
                $missing = array_values(array_diff($fields, $known));
                if (!$asked && $missing) {
                    $kept[] = self::MISSING_QUESTIONS[$missing[0]];
                    $asked = true;
                }
                continue;
            }
            $kept[] = $part;
            $asked = $asked || $fields !== [];
        }
        // Never send just a salutation after removing the sole question.
        $remaining = trim(implode('', $kept));
        return preg_match('/^(?:您好|你好|好的|感谢反馈|收到|谢谢|hi|hello)?[\s\pP]*$/iu', $remaining) ? $draft : $remaining;
    }

    public function isDuplicateDraft(Ticket $ticket, string $draft, ?array $analysis = null): bool
    {
        if (!$this->available()) {
            return false;
        }
        $state = $this->stateFor($ticket);
        $hash = hash('sha256', trim($draft));

        if ($state && $state->last_draft_hash !== null && hash_equals((string) $state->last_draft_hash, $hash)) {
            return true;
        }
        $questions = self::questions($draft);
        if (!$questions && !$state?->last_draft_hash) {
            return false;
        }
        $recent = TicketMessage::where('ticket_id', $ticket->id)->latest('id')->limit(12)->get(['user_id', 'message'])
            ->map(fn ($row) => ['role' => (int) $row->user_id === (int) $ticket->user_id ? 'user' : 'assistant',
                'content' => (string) $row->message])->all();
        foreach ($recent as $turn) {
            if ($turn['role'] === 'assistant' && trim($turn['content']) === trim($draft)) {
                return true;
            }
        }
        if (!$questions) {
            return false;
        }
        $progress = self::progress($recent, (string) $ticket->subject, $analysis);
        return (bool) array_intersect($questions, array_merge($progress['provided'], $progress['already_asked']));
    }

    public function hasImageClarification(Ticket $ticket, ?int $imageMessageId = null, ?int $beforeMessageId = null): bool
    {
        if (!$this->available()) {
            return false;
        }
        $query = TicketAiConversationEvent::query()->where('ticket_id', $ticket->id)
            ->where('event', 'follow_up_sent')->where('reason', self::IMAGE_CLARIFICATION_SENT);
        if ($imageMessageId !== null) {
            $query->where('source_message_id', $imageMessageId);
        }
        if ($beforeMessageId !== null) {
            $query->where('reply_message_id', '<', $beforeMessageId);
        }
        return $query->exists();
    }

    public function resumeBroadAutomation(Ticket $ticket): void
    {
        if (!$this->broadMode()) {
            return;
        }
        $this->withLockedState($ticket, fn (TicketAiConversation $state) => $this->resumeState($state));
    }

    private function resumeState(TicketAiConversation $state): void
    {
        if (
            $state->status !== TicketAiConversation::STATUS_HUMAN_REQUIRED
            || !in_array((string) ($state->handoff_reason ?? ''), self::RESUMABLE_HANDOFF_REASONS, true)
        ) {
            return;
        }

        $previousReason = (string) ($state->handoff_reason ?? '');
        $state->status = TicketAiConversation::STATUS_ACTIVE;
        $state->handoff_reason = null;
        $state->handoff_at = null;
        $state->low_confidence_count = 0;
        $state->last_reason = 'broad_mode_resumed';
        $state->last_activity_at = time();
        $state->save();
        $this->recordEvent($state, 'resumed', 'broad_mode_resumed', [
            'previous_reason' => $previousReason,
        ]);
    }

    /** @param array<string, mixed> $result */
    public function recordSent(
        Ticket $ticket,
        TicketMessage $sourceMessage,
        TicketMessage $replyMessage,
        array $result,
        bool $followUp
    ): bool {
        return $this->withLockedState($ticket, fn (TicketAiConversation $state) =>
            $this->recordSentState($state, $sourceMessage, $replyMessage, $result, $followUp)
        ) ?? false;
    }

    private function recordSentState(
        TicketAiConversation $state, TicketMessage $sourceMessage, TicketMessage $replyMessage,
        array $result, bool $followUp
    ): bool {
        if (in_array($state->status, [TicketAiConversation::STATUS_HUMAN_REQUIRED, TicketAiConversation::STATUS_RESOLVED], true)
            || (int) $state->last_source_message_id >= (int) $sourceMessage->id) {
            return false;
        }

        $state->status = $followUp
            ? TicketAiConversation::STATUS_WAITING_USER
            : TicketAiConversation::STATUS_ACTIVE;
        $state->auto_reply_count = max(0, (int) $state->auto_reply_count) + 1;
        if ($followUp) {
            $state->follow_up_count = max(0, (int) $state->follow_up_count) + 1;
        }
        $state->low_confidence_count = 0;
        $state->last_source_message_id = (int) $sourceMessage->id;
        $state->last_reply_message_id = (int) $replyMessage->id;
        $state->last_draft_hash = hash('sha256', trim((string) ($result['draft'] ?? $replyMessage->message)));
        $state->last_reason = !$followUp ? 'auto_reply_sent'
            : (($result['grounding_type'] ?? null) === TicketAiVisionService::CLARIFICATION_GROUNDING
                ? self::IMAGE_CLARIFICATION_SENT : 'clarification_sent');
        $state->last_activity_at = time();
        $state->save();

        $this->recordEvent($state, $followUp ? 'follow_up_sent' : 'sent', $state->last_reason, [
            'source_message_id' => (int) $sourceMessage->id,
            'suggestion_id' => isset($result['suggestion_id']) ? (int) $result['suggestion_id'] : null,
            'reply_message_id' => (int) $replyMessage->id,
        ]);
        return true;
    }

    public function recordRejected(
        Ticket $ticket,
        TicketMessage $sourceMessage,
        ?int $suggestionId,
        string $reason
    ): void {
        $this->withLockedState($ticket, fn (TicketAiConversation $state) =>
            $this->recordRejectedState($state, $sourceMessage, $suggestionId, $reason)
        );
    }

    private function recordRejectedState(
        TicketAiConversation $state, TicketMessage $sourceMessage, ?int $suggestionId, string $reason
    ): void {
        if (in_array($state->status, [TicketAiConversation::STATUS_HUMAN_REQUIRED, TicketAiConversation::STATUS_RESOLVED], true)
            || (int) $state->last_source_message_id >= (int) $sourceMessage->id) {
            return;
        }

        $state->last_source_message_id = (int) $sourceMessage->id;
        $state->last_reason = $reason;
        $state->last_activity_at = time();
        $handoff = $reason !== 'low_confidence';
        if ($reason === 'low_confidence') {
            $state->low_confidence_count = max(0, (int) $state->low_confidence_count) + 1;
            $handoff = (int) $state->low_confidence_count >= 2;
        }
        if ($handoff) {
            $state->status = TicketAiConversation::STATUS_HUMAN_REQUIRED;
            $state->handoff_reason = $reason;
            $state->handoff_at = $state->handoff_at ?: time();
        }
        $state->save();

        $this->recordEvent($state, $handoff ? 'handoff' : 'held', $reason, [
            'source_message_id' => (int) $sourceMessage->id,
            'suggestion_id' => $suggestionId,
        ]);
    }

    public function recordFailure(int $ticketId, int $sourceMessageId, string $reason): void
    {
        if (!$this->available()) {
            return;
        }
        DB::transaction(function () use ($ticketId, $sourceMessageId, $reason): void {
            $ticket = Ticket::query()->whereKey($ticketId)->lockForUpdate()->first();
            if (!$ticket || (int) $ticket->status !== Ticket::STATUS_OPENING) {
                return;
            }
            if ($sourceMessageId > 0) {
                $latest = TicketMessage::query()->where('ticket_id', $ticketId)->latest('id')->first(['id', 'user_id']);
                if (!$latest || (int) $latest->id !== $sourceMessageId || (int) $latest->user_id !== (int) $ticket->user_id) {
                    return;
                }
            }
            $state = $this->stateFor($ticket);
            if ($state !== null) {
                $this->recordFailureState($state, $sourceMessageId, $reason);
            }
        });
    }

    private function recordFailureState(TicketAiConversation $state, int $sourceMessageId, string $reason): void
    {
        if (in_array($state->status, [TicketAiConversation::STATUS_HUMAN_REQUIRED, TicketAiConversation::STATUS_RESOLVED], true)
            || ($sourceMessageId > 0 && (int) $state->last_source_message_id >= $sourceMessageId)) {
            return;
        }

        // A response-format failure belongs to this message, not a permanent human takeover.
        $recoverable = $reason === 'unstructured_output';
        $state->status = $recoverable ? TicketAiConversation::STATUS_ACTIVE : TicketAiConversation::STATUS_HUMAN_REQUIRED;
        $state->failure_count = max(0, (int) $state->failure_count) + 1;
        $state->last_source_message_id = $sourceMessageId > 0 ? $sourceMessageId : $state->last_source_message_id;
        $state->last_reason = $reason;
        if (!$recoverable) {
            $state->handoff_reason = $reason;
            $state->handoff_at = $state->handoff_at ?: time();
        }
        $state->last_activity_at = time();
        $state->save();

        $this->recordEvent($state, 'failed', $reason, [
            'source_message_id' => $sourceMessageId > 0 ? $sourceMessageId : null,
        ]);
    }

    public function recordHumanReply(Ticket $ticket, TicketMessage $message): void
    {
        $this->withLockedState($ticket, fn (TicketAiConversation $state) => $this->recordHumanState($state, $message));
    }

    private function recordHumanState(TicketAiConversation $state, TicketMessage $message): void
    {
        if ($state->handoff_reason === 'human_replied') {
            return;
        }
        $state->status = TicketAiConversation::STATUS_HUMAN_REQUIRED;
        $state->handoff_reason = 'human_replied';
        $state->handoff_at = time();
        $state->last_reason = 'human_replied';
        $state->last_activity_at = time();
        $state->save();
        $this->recordEvent($state, 'handoff', 'human_replied', [
            'reply_message_id' => (int) $message->id,
        ]);
    }

    public function markClosed(Ticket $ticket): void
    {
        $this->withLockedState($ticket, fn (TicketAiConversation $state) => $this->closeState($state), false);
    }

    private function closeState(TicketAiConversation $state): void
    {
        if ($state->status === TicketAiConversation::STATUS_RESOLVED) {
            return;
        }
        $state->status = TicketAiConversation::STATUS_RESOLVED;
        $state->last_reason = 'ticket_closed';
        $state->last_activity_at = time();
        $state->save();
        $this->recordEvent($state, 'resolved', 'ticket_closed');
    }

    /** @return array<string, mixed> */
    public function stats(int $days): array
    {
        $days = max(1, min(90, $days));
        $empty = [
            'conversations' => 0,
            'auto_replies' => 0,
            'follow_ups' => 0,
            'handoffs' => 0,
            'failures' => 0,
            'resolved_without_handoff' => 0,
            'automatic_resolution_rate' => 0.0,
            'handoff_rate' => 0.0,
            'top_handoff_reasons' => [],
            'top_failure_reasons' => [],
        ];
        if (!$this->available()) {
            return $empty;
        }

        $since = time() - ($days * 86400);
        $base = TicketAiConversation::query()->where('last_activity_at', '>=', $since);
        $conversations = (clone $base)->count();
        $autoReplies = (int) ((clone $base)->sum('auto_reply_count') ?? 0);
        $followUps = (int) ((clone $base)->sum('follow_up_count') ?? 0);
        $handoffs = (clone $base)->whereNotNull('handoff_at')->count();
        $failures = (int) ((clone $base)->sum('failure_count') ?? 0);
        $resolved = (clone $base)
            ->where('status', TicketAiConversation::STATUS_RESOLVED)
            ->whereNull('handoff_at')
            ->where('auto_reply_count', '>', 0)
            ->count();
        $autoRepliedConversations = (clone $base)->where('auto_reply_count', '>', 0)->count();
        $events = TicketAiConversationEvent::query()->where('created_at', '>=', $since);

        return array_merge($empty, [
            'conversations' => (int) $conversations,
            'auto_replies' => $autoReplies,
            'follow_ups' => $followUps,
            'handoffs' => (int) $handoffs,
            'failures' => $failures,
            'resolved_without_handoff' => (int) $resolved,
            'automatic_resolution_rate' => $autoRepliedConversations > 0
                ? round($resolved / $autoRepliedConversations, 4)
                : 0.0,
            'handoff_rate' => $conversations > 0 ? round($handoffs / $conversations, 4) : 0.0,
            'top_handoff_reasons' => $this->groupReasons((clone $events)->where('event', 'handoff')),
            'top_failure_reasons' => $this->groupReasons((clone $events)->where('event', 'failed')),
        ]);
    }

    private function handoff(TicketAiConversation $state, TicketMessage $sourceMessage, string $reason): void
    {
        $state->status = TicketAiConversation::STATUS_HUMAN_REQUIRED;
        $state->last_source_message_id = (int) $sourceMessage->id;
        $state->last_reason = $reason;
        $state->handoff_reason = $reason;
        $state->handoff_at = $state->handoff_at ?: time();
        $state->last_activity_at = time();
        $state->save();
        $this->recordEvent($state, 'handoff', $reason, [
            'source_message_id' => (int) $sourceMessage->id,
        ]);
    }

    private function stateFor(Ticket $ticket): ?TicketAiConversation
    {
        try {
            $state = TicketAiConversation::query()->firstOrCreate(
                ['ticket_id' => (int) $ticket->id],
                array_merge($this->scopeFields($ticket), [
                    'status' => TicketAiConversation::STATUS_ACTIVE,
                    'last_activity_at' => time(),
                ])
            );
            $state->fill($this->scopeFields($ticket));
            if ($state->isDirty(['scope_type', 'site_id', 'agent_user_id', 'agent_domain_id'])) {
                $state->save();
            }

            return $state;
        } catch (\Throwable $e) {
            Log::warning('ticket AI conversation state unavailable', [
                'ticket_id' => (int) $ticket->id,
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function withLockedState(Ticket $ticket, callable $callback, bool $create = true): mixed
    {
        if (!$this->available()) {
            return null;
        }

        // Serialize automation and human handoffs using the same ticket lock as message sending.
        return DB::transaction(function () use ($ticket, $callback, $create) {
            $locked = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->first();
            $state = $locked ? ($create ? $this->stateFor($locked)
                : TicketAiConversation::query()->where('ticket_id', $locked->id)->first()) : null;
            return $state ? $callback($state) : null;
        });
    }

    /** @param array<string, mixed> $extra */
    private function recordEvent(
        TicketAiConversation $state,
        string $event,
        ?string $reason,
        array $extra = []
    ): void {
        TicketAiConversationEvent::query()->create(array_merge(
            $this->scopeFieldsFromState($state),
            [
                'conversation_id' => (int) $state->id,
                'ticket_id' => (int) $state->ticket_id,
                'event' => $event,
                'reason' => $reason,
            ],
            $extra
        ));
    }

    /** @return array<string, mixed> */
    private function scopeFields(Ticket $ticket): array
    {
        $agentUserId = (int) ($ticket->agent_user_id ?? 0) ?: null;
        $siteId = (int) ($ticket->site_id ?? 0) ?: null;

        return [
            'scope_type' => $agentUserId !== null ? 'agent' : ($siteId !== null ? 'site' : 'platform'),
            'site_id' => $siteId,
            'agent_user_id' => $agentUserId,
            'agent_domain_id' => (int) ($ticket->agent_domain_id ?? 0) ?: null,
        ];
    }

    /** @return array<string, mixed> */
    private function scopeFieldsFromState(TicketAiConversation $state): array
    {
        return [
            'scope_type' => (string) $state->scope_type,
            'site_id' => $state->site_id,
            'agent_user_id' => $state->agent_user_id,
            'agent_domain_id' => $state->agent_domain_id,
        ];
    }

    private function requestsHuman(Ticket $ticket, TicketMessage $message): bool
    {
        $text = mb_strtolower(trim((string) $ticket->subject)) . "\n" . $this->normalizedMessage($message);
        return $this->containsAny($text, self::HUMAN_REQUEST_PATTERNS)
            || preg_match('/^(?:请问)?(?:你们)?人工(?:在哪[里儿]?|在吗|呢)?[\pP\h]*$/mu', $text) === 1;
    }

    private function normalizedMessage(TicketMessage $message): string
    {
        return mb_strtolower(trim(strip_tags((string) $message->message)));
    }

    /** @param array<int, string> $patterns */
    private function containsAny(string $value, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (str_contains($value, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function broadMode(): bool
    {
        return strtolower(trim((string) admin_setting('ticket_ai_auto_reply_mode', 'broad'))) !== 'strict';
    }

    /** @return array<int, array{reason:string,total:int}> */
    private function groupReasons($query): array
    {
        return $query
            ->whereNotNull('reason')
            ->select('reason', DB::raw('COUNT(*) as total'))
            ->groupBy('reason')
            ->orderByDesc('total')
            ->limit(8)
            ->get()
            ->map(fn ($row): array => [
                'reason' => (string) $row->reason,
                'total' => (int) $row->total,
            ])
            ->all();
    }

    private function available(): bool
    {
        try {
            $schema = app('db')->connection()->getSchemaBuilder();
            return $schema->hasTable('v2_ticket_ai_conversation')
                && $schema->hasTable('v2_ticket_ai_conversation_event');
        } catch (\Throwable) {
            return false;
        }
    }
}
