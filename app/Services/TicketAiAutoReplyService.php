<?php

namespace App\Services;

use App\Exceptions\TicketAiProviderException;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TicketAiAutoReplyService
{
    private const DEFAULT_ALLOWED_CATEGORIES = ['客户端连接', '订阅与节点', '套餐订单'];
    private const MODE_BROAD = 'broad';
    private const MODE_STRICT = 'strict';
    private const WITHDRAWAL_PATTERNS = [
        '提现', '提取佣金', '佣金提取', 'withdraw', 'payout', 'cash out',
    ];

    public function __construct(
        private ?TicketAiAssistantService $assistant = null,
        private ?TicketService $ticketService = null,
        private ?TicketAiConversationService $conversation = null
    ) {
        $this->assistant ??= app(TicketAiAssistantService::class);
        $this->ticketService ??= app(TicketService::class);
        $this->conversation ??= app(TicketAiConversationService::class);
    }

    public function process(int $ticketId, int $sourceMessageId, bool $isNewTicket, bool $lastAttempt = false): void
    {
        if (!$this->isEnabled($isNewTicket)) {
            return;
        }

        $lock = Cache::lock('ticket_ai_auto_reply:' . $ticketId, 180);
        if (!$lock->get()) {
            // A newer message can arrive while a superseded generation still owns the lock.
            throw new \RuntimeException('ticket_ai_busy');
        }
        try {
            $this->processLocked($ticketId, $sourceMessageId, $lastAttempt);
        } catch (\Throwable $e) {
            $providerError = $e instanceof TicketAiProviderException ? $e : null;
            Log::warning('ticket AI auto-reply failed', [
                'ticket_id' => $ticketId,
                'source_message_id' => $sourceMessageId,
                'message' => $e->getMessage(),
                'provider_response_issue' => $providerError?->responseIssue,
            ]);

            if ($providerError?->retryable()) {
                throw $e;
            } else {
                try {
                    $reason = $providerError?->errorCode() !== 'invalid_response' ? 'automation_exception'
                        : ($providerError->responseIssue === 'content_filtered' ? 'needs_human' : 'unstructured_output');
                    $this->conversation->recordFailure($ticketId, $sourceMessageId, $reason);
                } catch (\Throwable $trackingError) {
                    Log::warning('ticket AI automation failure tracking failed', [
                        'ticket_id' => $ticketId,
                        'message' => $trackingError->getMessage(),
                    ]);
                }
            }
        } finally {
            $lock->release();
        }
    }

    public function rejectionReason(array $result): ?string
    {
        if (!(bool) ($result['structured_output'] ?? false)) {
            return 'unstructured_output';
        }
        if (trim((string) ($result['draft'] ?? '')) === '') {
            return 'empty_draft';
        }
        if (strtolower((string) ($result['risk'] ?? '')) !== 'low') {
            return 'risk_not_low';
        }
        if ((bool) ($result['needs_human'] ?? true)
            || !empty($result['operational_evidence']['requires_human'])
            || ($result['operational_evidence']['status'] ?? '') === 'unavailable'
            || TicketAiBusinessContextService::claimsServiceAction((string) $result['draft'])) {
            return 'needs_human';
        }
        $confidence = $result['confidence'] ?? null;
        if (!is_numeric($confidence) || !is_finite((float) $confidence)
            || (float) $confidence > 1 || (float) $confidence < $this->minimumConfidence()) {
            return 'low_confidence';
        }
        if (in_array((string) ($result['category'] ?? ''), ['支付退款', '账号安全', '服务器故障'], true)) {
            return 'needs_human';
        }
        if ($this->automationMode() !== self::MODE_BROAD
            && !in_array((string) ($result['category'] ?? ''), $this->allowedCategories(), true)) {
            return 'category_not_allowed';
        }
        if (
            (bool) admin_setting('ticket_ai_auto_reply_require_knowledge', true)
            && count((array) ($result['matched_knowledge'] ?? [])) === 0
            && !(bool) ($result['system_grounded'] ?? false)
        ) {
            return 'knowledge_not_matched';
        }

        return null;
    }

    public function exclusionReason(Ticket $ticket, TicketMessage $sourceMessage): ?string
    {
        $content = mb_strtolower(trim(
            (string) ($ticket->subject ?? '') . "\n" . (string) ($sourceMessage->message ?? '')
        ));
        foreach (self::WITHDRAWAL_PATTERNS as $pattern) {
            if (str_contains($content, $pattern)) {
                return 'withdrawal_excluded';
            }
        }

        return null;
    }

    private function processLocked(int $ticketId, int $sourceMessageId, bool $lastAttempt): void
    {
        $ticket = Ticket::query()->find($ticketId);
        $sourceMessage = TicketMessage::query()
            ->where('id', $sourceMessageId)
            ->where('ticket_id', $ticketId)
            ->first();

        if (!$ticket || !$sourceMessage || !$this->canGenerate($ticket, $sourceMessage)) {
            return;
        }

        $exclusion = $this->exclusionReason($ticket, $sourceMessage);
        if ($exclusion === null && app(TicketAiBusinessContextService::class)->requiresHumanReview(
            (string) $ticket->subject . "\n" . (string) $sourceMessage->message
        )) {
            $exclusion = 'needs_human';
        }
        if ($exclusion !== null) {
            $this->conversation->recordRejected($ticket, $sourceMessage, null, $exclusion);
            Log::info('ticket AI auto-reply excluded by policy', [
                'ticket_id' => $ticketId,
                'source_message_id' => $sourceMessageId,
                'reason' => $exclusion,
            ]);
            return;
        }
        if ($this->automationMode() === self::MODE_BROAD) {
            $this->conversation->resumeBroadAutomation($ticket);
        }

        $preflight = $this->conversation->preflight($ticket, $sourceMessage);
        if (!$preflight['allow']) {
            return;
        }

        $clarification = $this->conversation->clarification($ticket, $sourceMessage);
        $isClarification = $clarification !== null;
        $result = $isClarification
            ? $this->assistant->suggestClarification($ticket, $clarification)
            : $this->assistant->suggest($ticket, null, null, $sourceMessageId, $lastAttempt,
                fn (array $candidate): bool => $this->shouldTryAlternative($ticket, $sourceMessage, $candidate));
        $suggestionId = isset($result['suggestion_id']) ? (int) $result['suggestion_id'] : null;
        if (!$isClarification && $suggestionId && ($result['risk'] ?? null) === 'medium'
            && empty($result['image_analysis']['text_only'])
            && (bool) admin_setting('ticket_ai_vision_enable', false)
            && app(TicketAiVisionService::class)->isClarifiableFailure($result['image_analysis'] ?? null, $sourceMessageId)
            && !$this->conversation->hasImageClarification($ticket)) {
            $failureId = $suggestionId;
            $result = $this->assistant->suggestClarification($ticket, TicketAiVisionService::CLARIFICATION_TEXT, true);
            $result['image_failure_suggestion_id'] = $failureId;
            $suggestionId = isset($result['suggestion_id']) ? (int) $result['suggestion_id'] : null;
            $isClarification = true;
        }
        $rejection = $this->rejectionReason($result);
        if ($rejection !== null) {
            $this->conversation->recordRejected($ticket, $sourceMessage, $suggestionId, $rejection);
            Log::info('ticket AI auto-reply held for review', [
                'ticket_id' => $ticketId,
                'source_message_id' => $sourceMessageId,
                'reason' => $rejection,
                'category' => $result['category'] ?? null,
                'risk' => $result['risk'] ?? null,
                'confidence' => $result['confidence'] ?? null,
            ]);
            return;
        }

        if ($this->conversation->isDuplicateDraft($ticket, $result['draft'], $result['image_analysis'] ?? null)) {
            $this->assistant->discardAutomationSuggestion($suggestionId, $ticketId);
            $this->conversation->recordRejected($ticket, $sourceMessage, $suggestionId, 'duplicate_reply');
            return;
        }

        $sent = $this->ticketService->replyByAiAutomation(
            $ticketId,
            $sourceMessageId,
            (int) $suggestionId,
            (string) $result['category'],
            (string) $result['draft'],
            $isClarification || ($result['image_analysis']['status'] ?? null) === 'ready'
                || ($result['image_analysis']['text_only'] ?? false) === true,
            $result
        );
        if (!$sent) {
            $this->assistant->discardAutomationSuggestion($suggestionId, $ticketId);
            $this->conversation->recordRejected($ticket, $sourceMessage, $suggestionId, 'send_conflict');
            return;
        }
    }

    private function shouldTryAlternative(Ticket $ticket, TicketMessage $source, array $candidate): bool
    {
        if (!empty($candidate['system_grounded']) || $this->rejectionReason($candidate) !== null
            || !in_array($candidate['category'] ?? '', ['客户端连接', '订阅与节点'], true)
            || !$this->conversation->isDuplicateDraft($ticket, $candidate['draft'], $candidate['image_analysis'] ?? null)) {
            return false;
        }
        $current = $ticket->fresh();
        return $current && $this->canGenerate($current, $source)
            && $this->conversation->preflight($current, $source)['allow'];
    }

    private function isEnabled(bool $isNewTicket): bool
    {
        if (!(bool) admin_setting('ticket_ai_enable', false)) {
            return false;
        }
        if (!(bool) admin_setting('ticket_ai_auto_reply_enable', false)) {
            return false;
        }

        return $isNewTicket || (bool) admin_setting('ticket_ai_auto_reply_on_user_reply', true);
    }

    private function canGenerate(Ticket $ticket, TicketMessage $sourceMessage): bool
    {
        if ((int) $ticket->status !== Ticket::STATUS_OPENING) {
            return false;
        }
        if ((int) $ticket->reply_status !== Ticket::REPLY_STATUS_WAITING_ADMIN) {
            return false;
        }
        if ((int) $sourceMessage->user_id !== (int) $ticket->user_id) {
            return false;
        }

        $latestMessageId = (int) TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->max('id');

        return $latestMessageId === (int) $sourceMessage->id;
    }

    private function minimumConfidence(): float
    {
        return max(0.5, min(1.0, (float) admin_setting('ticket_ai_auto_reply_min_confidence', 0.9)));
    }

    private function automationMode(): string
    {
        $mode = strtolower(trim((string) admin_setting('ticket_ai_auto_reply_mode', self::MODE_BROAD)));

        return $mode === self::MODE_STRICT ? self::MODE_STRICT : self::MODE_BROAD;
    }

    /** @return array<int, string> */
    private function allowedCategories(): array
    {
        $value = admin_setting('ticket_ai_auto_reply_allowed_categories', self::DEFAULT_ALLOWED_CATEGORIES);
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : preg_split('/[,，\r\n]+/u', $value);
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $category): string => trim((string) $category),
            is_array($value) ? $value : []
        ))));
    }
}
