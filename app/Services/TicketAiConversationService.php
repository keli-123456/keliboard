<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketAiConversation;
use App\Models\TicketAiConversationEvent;
use App\Models\TicketAiSuggestion;
use App\Models\TicketMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TicketAiConversationService
{
    private const RESUMABLE_HANDOFF_REASONS = ['category_not_allowed'];
    private const IMAGE_CLARIFICATION_SENT = 'image_clarification_sent';

    private const HUMAN_REQUEST_PATTERNS = [
        '人工客服', '转人工', '找人工', '真人客服', '人工处理', '人工回复',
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
            if (!$this->resumeLowRiskSupplement($ticket, $sourceMessage, $state)) {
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
        if ($this->containsAny(mb_strtolower((string) $ticket->subject) . ' ' . $this->normalizedMessage($sourceMessage), self::HUMAN_REQUEST_PATTERNS)) {
            $this->handoff($state, $sourceMessage, 'user_requested_human');
            return ['allow' => false, 'reason' => 'user_requested_human', 'handoff' => true];
        }

        $sentCount = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('is_auto_reply', 1)
            ->where('auto_reply_rule', 'like', 'ai:%')
            ->count();
        $maxPerTicket = max(1, min(10, (int) admin_setting('ticket_ai_auto_reply_max_per_ticket', 3)));
        if ($sentCount >= $maxPerTicket) {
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

    private function resumeLowRiskSupplement(Ticket $ticket, TicketMessage $source, TicketAiConversation $state): bool
    {
        if (!$this->broadMode() || $state->handoff_reason !== 'needs_human'
            || (int) $source->ticket_id !== (int) $ticket->id || (int) $source->user_id !== (int) $ticket->user_id
            || (int) $source->id <= (int) $state->last_source_message_id
            || (int) TicketMessage::where('ticket_id', $ticket->id)->max('id') !== (int) $source->id) {
            return false;
        }

        $messages = TicketMessage::where('ticket_id', $ticket->id)->orderBy('id')->get();
        $business = app(TicketAiBusinessContextService::class);
        foreach ($messages as $message) {
            if ((int) $message->user_id !== (int) $ticket->user_id && !$message->is_auto_reply) {
                return false;
            }
            if ((int) $message->user_id === (int) $ticket->user_id
                && ($business->requiresHumanReview((string) $ticket->subject . "\n" . (string) $message->message)
                    || $this->containsAny(mb_strtolower((string) $ticket->subject) . ' ' . $this->normalizedMessage($message), self::HUMAN_REQUEST_PATTERNS))) {
                return false;
            }
        }

        // Only a persisted low-risk model hold can be reconsidered on a new user message.
        $event = TicketAiConversationEvent::where('conversation_id', $state->id)->latest('id')->first();
        if (!$event || $event->event !== 'handoff' || $event->reason !== 'needs_human'
            || (int) $event->source_message_id !== (int) $state->last_source_message_id) {
            return false;
        }
        $suggestion = TicketAiSuggestion::whereKey($event->suggestion_id)->where('ticket_id', $ticket->id)
            ->whereNull('admin_id')->where('status', TicketAiSuggestion::STATUS_GENERATED)->first();
        if (!$suggestion || !$suggestion->structured_output || $suggestion->risk !== 'low' || !$suggestion->needs_human
            || !is_finite((float) $suggestion->confidence)
            || (float) $suggestion->confidence < max(0.5, min(1.0, (float) admin_setting('ticket_ai_auto_reply_min_confidence', 0.9)))
            || (float) $suggestion->confidence > 1
            || !in_array($suggestion->category, ['客户端连接', '订阅与节点', '套餐订单', '其他'], true)
            || ($suggestion->image_analysis !== null && ($suggestion->image_analysis['status'] ?? null) !== 'ready')) {
            return false;
        }
        foreach (['site_id', 'agent_user_id', 'agent_domain_id'] as $field) {
            if ((int) $suggestion->{$field} !== (int) $ticket->{$field}) {
                return false;
            }
        }
        $scopeType = $ticket->agent_user_id ? 'agent' : ($ticket->site_id ? 'site' : 'platform');
        if ($suggestion->scope_type !== $scopeType) {
            return false;
        }

        $state->status = TicketAiConversation::STATUS_ACTIVE;
        $state->handoff_reason = null;
        $state->handoff_at = null;
        $state->last_reason = 'user_supplement_resumed';
        $state->last_activity_at = time();
        $state->save();
        $this->recordEvent($state, 'resumed', 'user_supplement_resumed', [
            'source_message_id' => (int) $source->id,
            'suggestion_id' => (int) $suggestion->id,
        ]);

        return true;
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
        if ($this->broadMode() && $sourceMessage->attachments()->exists() && mb_strlen($message) < 20) {
            return "已收到您上传的附件，但自动客服目前不能直接读取图片内容。请补充截图中的完整错误文字、客户端名称与应用版本、实际内核及版本。\n"
                . '请不要发送订阅链接、Token、UUID、密码或验证码。';
        }
        $subject = mb_strtolower(trim((string) $ticket->subject));
        $combined = trim($subject . ' ' . $message);
        if (!$this->containsAny($combined, self::PROBLEM_PATTERNS)) {
            return null;
        }
        if ($this->containsAny($combined, self::DETAIL_PATTERNS)
            || self::progress([], $combined)['provided'] !== []
            || TicketMessage::where('ticket_id', $ticket->id)->where('id', '<', $sourceMessage->id)->exists()) {
            return null;
        }

        return "我先帮您定位问题，请补充以下信息：\n"
            . "1. 使用的客户端名称、应用版本，以及实际内核和版本（若能找到）；\n"
            . "2. 是订阅无法导入，还是某个节点无法连接；\n"
            . "3. 页面显示的完整错误文字（也可以附截图）。\n"
            . '请不要发送订阅链接、Token、UUID、密码或验证码。';
    }

    // Keep only field names, never user text or assistant guesses, in the progress hint.
    public static function progress(array $conversation, string $subject): array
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
        $text = implode("\n", $user);
        $patterns = [
            'client' => '/clash|小火箭|shadowrocket|karing|v2ray|sing-?box|loon|stash|hiddify|nekobox|surge/iu',
            'platform' => '/windows|安卓|android|ios|iphone|ipad|macos|苹果|linux/iu',
            'version' => '/\bv?\d{1,3}\.\d{1,3}(?:\.\d{1,4})?\b/iu',
            'error' => '/(?:错误|报错|提示|error)\s*[：:]\s*\S|超时|timed? out|timeout|refused|握手失败|证书错误|端口被占用|\b[45]\d\d\b/iu',
            'stage' => '/导入|更新订阅|订阅更新|节点连接|连接节点|import|profile update/iu',
        ];
        return [
            'provided' => array_keys(array_filter($patterns, static fn ($pattern) => preg_match($pattern, $text))),
            'already_asked' => array_values(array_unique($asked)),
        ];
    }

    private static function questions(string $draft): array
    {
        if (!preg_match('/请问|补充|告诉|提供|发一下|粘贴|贴出|是什么|是多少|哪个|什么版本|[？?]|please (?:send|provide|share)/iu', $draft)) {
            return [];
        }
        return array_keys(array_filter([
            'client' => '/客户端名|哪个客户端|什么客户端|哪款客户端|client name/iu',
            'platform' => '/操作系统|设备系统|什么系统|系统类型|operating system/iu',
            'version' => '/客户端版本|应用版本|软件版本|什么版本|app version/iu',
            'error' => '/错误文字|错误提示|报错内容|完整报错|错误信息|错误码|error (?:text|message)/iu',
            'stage' => '/导入.{0,15}还是.{0,15}(?:节点|连接)/u',
        ], static fn ($pattern) => preg_match($pattern, $draft)));
    }

    public function isDuplicateDraft(Ticket $ticket, string $draft): bool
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
        if (!$questions) {
            return false;
        }
        $recent = TicketMessage::where('ticket_id', $ticket->id)->latest('id')->limit(12)->get(['user_id', 'message'])
            ->map(fn ($row) => ['role' => (int) $row->user_id === (int) $ticket->user_id ? 'user' : 'assistant',
                'content' => (string) $row->message])->all();
        $progress = self::progress($recent, (string) $ticket->subject);
        return !array_diff($questions, $progress['provided'], $progress['already_asked']);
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
