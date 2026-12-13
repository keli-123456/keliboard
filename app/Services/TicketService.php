<?php
namespace App\Services;


use App\Exceptions\ApiException;
use App\Jobs\ProcessTicketAiAutoReplyJob;
use App\Jobs\SendEmailJob;
use App\Models\Ticket;
use App\Models\TicketAiSuggestion;
use App\Models\TicketMessage;
use App\Models\TicketMessageAttachment;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\Plugin\HookManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TicketService
{
    private function assertStaffReplyAllowed(Ticket $ticket, int $userId): void
    {
        $limit = (int) config('tickets.staff_reply_limit', 2);
        if ($limit <= 0) {
            return;
        }

        $actor = User::find($userId);
        if (!$actor || !$actor->is_staff || $actor->is_admin) {
            return;
        }

        $recentUserIds = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('user_id')
            ->all();

        if (count($recentUserIds) < $limit) {
            return;
        }

        $ticketOwnerId = (int) $ticket->user_id;
        foreach ($recentUserIds as $uid) {
            if ((int) $uid === $ticketOwnerId) {
                return;
            }
        }

        throw new ApiException("用户未回复前，员工最多连续回复{$limit}条消息", 400);
    }

    public function reply($ticket, $message, $userId, array $images = [])
    {
        $stored = [];
        try {
            DB::beginTransaction();
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);

            if (!empty($images)) {
                $attachmentService = new TicketAttachmentService();
                $stored = $attachmentService->storeUploadedImages($images, (int) $ticket->id, (int) $ticketMessage->id);
                foreach ($stored as $meta) {
                    $ok = TicketMessageAttachment::create([
                        'ticket_id' => $ticket->id,
                        'ticket_message_id' => $ticketMessage->id,
                        'user_id' => $userId,
                        'disk' => $meta['disk'],
                        'path' => $meta['path'],
                        'mime' => $meta['mime'],
                        'size' => $meta['size'],
                        'width' => $meta['width'],
                        'height' => $meta['height'],
                    ]);
                    if (!$ok) {
                        throw new \Exception();
                    }
                }
            }

            $autoReplied = null;
            if ((int) $userId === (int) $ticket->user_id) {
                $autoReplied = $this->tryAutoReplyToUserMessage(
                    $ticket,
                    (string) ($ticket->subject ?? ''),
                    (string) $message,
                    false
                );
            }

            if ((int) $userId !== (int) $ticket->user_id) {
                $ticket->reply_status = Ticket::REPLY_STATUS_WAITING_USER;
            } else {
                $ticket->reply_status = $autoReplied
                    ? Ticket::REPLY_STATUS_AUTO_REPLIED
                    : Ticket::REPLY_STATUS_WAITING_ADMIN;
            }
            if (!$ticketMessage || !$ticket->save()) {
                throw new \Exception();
            }
            DB::commit();
            if ((int) $userId === (int) $ticket->user_id && $autoReplied === null) {
                $this->dispatchAiAutoReply((int) $ticket->id, (int) $ticketMessage->id, false);
            }
            return $ticketMessage;
        } catch (\Exception $e) {
            DB::rollback();
            $attachmentService = new TicketAttachmentService();
            foreach ($stored as $meta) {
                try {
                    $attachmentService->deleteDerivedFiles($meta['disk'], $meta['path'], $meta['mime'] ?? null);
                    Storage::disk($meta['disk'])->delete($meta['path']);
                } catch (\Exception) {
                }
            }
            return false;
        }
    }

    public function replyByAdmin($ticketId, $message, $userId, array $images = [], array $options = []): void
    {
        $stored = [];
        try {
            DB::beginTransaction();
            /** @var Ticket|null $ticket */
            $ticket = Ticket::where('id', $ticketId)->lockForUpdate()->first();
            if (!$ticket) {
                throw new ApiException('工单不存在');
            }

            $this->assertStaffReplyAllowed($ticket, (int) $userId);

            $ticket->status = Ticket::STATUS_OPENING;
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);

            if (!empty($images)) {
                $attachmentService = new TicketAttachmentService();
                $stored = $attachmentService->storeUploadedImages($images, (int) $ticket->id, (int) $ticketMessage->id);
                foreach ($stored as $meta) {
                    $ok = TicketMessageAttachment::create([
                        'ticket_id' => $ticket->id,
                        'ticket_message_id' => $ticketMessage->id,
                        'user_id' => $userId,
                        'disk' => $meta['disk'],
                        'path' => $meta['path'],
                        'mime' => $meta['mime'],
                        'size' => $meta['size'],
                        'width' => $meta['width'],
                        'height' => $meta['height'],
                    ]);
                    if (!$ok) {
                        throw new ApiException('工单附件创建失败');
                    }
                }
            }

            if ($userId !== $ticket->user_id) {
                $ticket->reply_status = Ticket::REPLY_STATUS_WAITING_USER;
            } else {
                $ticket->reply_status = Ticket::REPLY_STATUS_WAITING_ADMIN;
            }
            try {
                app(TicketAiAssistantService::class)->markSent(
                    isset($options['ai_suggestion_id']) ? (int) $options['ai_suggestion_id'] : null,
                    (int) $ticket->id,
                    (int) $userId,
                    $ticketMessage,
                    (string) $message
                );
            } catch (\Throwable $e) {
                Log::warning('ticket AI suggestion mark-sent failed', [
                    'ticket_id' => (int) $ticket->id,
                    'ai_suggestion_id' => $options['ai_suggestion_id'] ?? null,
                    'message' => $e->getMessage(),
                ]);
            }
            if (!$ticketMessage || !$ticket->save()) {
                throw new ApiException('工单回复失败');
            }
            if ((int) $userId !== (int) $ticket->user_id) {
                try {
                    app(TicketAiConversationService::class)->recordHumanReply($ticket, $ticketMessage);
                } catch (\Throwable $e) {
                    Log::warning('ticket AI human handoff state update failed', [
                        'ticket_id' => (int) $ticket->id,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
            DB::commit();
            HookManager::call('ticket.reply.admin.after', [$ticket, $ticketMessage]);
        } catch (\Exception $e) {
            DB::rollBack();
            $attachmentService = new TicketAttachmentService();
            foreach ($stored as $meta) {
                try {
                    $attachmentService->deleteDerivedFiles($meta['disk'], $meta['path'], $meta['mime'] ?? null);
                    Storage::disk($meta['disk'])->delete($meta['path']);
                } catch (\Exception) {
                }
            }
            throw $e;
        }
        $this->sendEmailNotify($ticket, $ticketMessage);
    }

    public function createTicket($userId, $subject, $level, $message, array $images = [], array $options = [])
    {
        $stored = [];
        try {
            DB::beginTransaction();
            // Lock the owner even when there is no existing ticket row to lock yet.
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            if (Ticket::where('status', 0)->where('user_id', $userId)->lockForUpdate()->first()) {
                DB::rollBack();
                throw new ApiException('存在未关闭的工单');
            }
            $agentContext = isset($options['agent_context']) && is_array($options['agent_context'])
                ? $options['agent_context']
                : [];
            $agentUserId = $this->normalizePositiveInteger($agentContext['agent_user_id'] ?? null);
            $agentDomainId = $this->normalizePositiveInteger($agentContext['agent_domain_id'] ?? null);
            $siteContext = isset($options['site_context']) && is_array($options['site_context'])
                ? $options['site_context']
                : [];
            $ticketPayload = [
                'user_id' => $userId,
                'agent_user_id' => $agentUserId,
                'agent_domain_id' => $agentDomainId,
                'subject' => $subject,
                'level' => $level,
                'status' => Ticket::STATUS_OPENING,
                'reply_status' => Ticket::REPLY_STATUS_WAITING_ADMIN,
            ];
            $siteScope = app(SiteDataScopeService::class);
            if (isset($options['withdrawal'])) {
                if (!$siteScope->hasColumn('v2_ticket', 'withdrawal')) {
                    throw new ApiException(__('Withdrawal storage is not ready. Please contact the administrator.'), 503);
                }
                $ticketPayload['withdrawal'] = $options['withdrawal'];
            }
            if ($siteScope->hasColumn('v2_ticket', 'site_id')) {
                $siteId = $siteScope->siteIdFromContext($siteContext);
                if ($siteId === null) {
                    $siteId = $this->normalizePositiveInteger(User::query()->where('id', $userId)->value('site_id'));
                }
                $ticketPayload['site_id'] = $siteId;
            }
            $ticket = Ticket::create($ticketPayload);
            if (!$ticket) {
                throw new ApiException('工单创建失败');
            }
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);
            if (!$ticketMessage) {
                DB::rollBack();
                throw new ApiException('工单消息创建失败');
            }

            if (!empty($images)) {
                $attachmentService = new TicketAttachmentService();
                $stored = $attachmentService->storeUploadedImages($images, (int) $ticket->id, (int) $ticketMessage->id);
                foreach ($stored as $meta) {
                    $ok = TicketMessageAttachment::create([
                        'ticket_id' => $ticket->id,
                        'ticket_message_id' => $ticketMessage->id,
                        'user_id' => $userId,
                        'disk' => $meta['disk'],
                        'path' => $meta['path'],
                        'mime' => $meta['mime'],
                        'size' => $meta['size'],
                        'width' => $meta['width'],
                        'height' => $meta['height'],
                    ]);
                    if (!$ok) {
                        throw new ApiException('工单附件创建失败');
                    }
                }
            }

            $autoReplied = $this->tryAutoReplyToUserMessage(
                $ticket,
                (string) $subject,
                (string) $message,
                true
            );
            $ticket->reply_status = $autoReplied
                ? Ticket::REPLY_STATUS_AUTO_REPLIED
                : Ticket::REPLY_STATUS_WAITING_ADMIN;
            if (!$ticket->save()) {
                throw new ApiException('工单状态更新失败');
            }

            DB::commit();
            if ($autoReplied === null) {
                $this->dispatchAiAutoReply((int) $ticket->id, (int) $ticketMessage->id, true);
            }
            return $ticket;
        } catch (\Exception $e) {
            DB::rollBack();
            $attachmentService = new TicketAttachmentService();
            foreach ($stored as $meta) {
                try {
                    $attachmentService->deleteDerivedFiles($meta['disk'], $meta['path'], $meta['mime'] ?? null);
                    Storage::disk($meta['disk'])->delete($meta['path']);
                } catch (\Exception) {
                }
            }
            throw $e;
        }
    }


    public function replyByAiAutomation(
        int $ticketId,
        int $sourceMessageId,
        int $suggestionId,
        string $category,
        string $message,
        bool $allowSourceAttachments = false,
        array $approval = []
    ): ?TicketMessage {
        $ticket = null;
        $ticketMessage = DB::transaction(function () use (
            $ticketId,
            $sourceMessageId,
            $suggestionId,
            $category,
            $message,
            $allowSourceAttachments,
            $approval,
            &$ticket
        ): ?TicketMessage {
            $ticket = Ticket::query()->where('id', $ticketId)->lockForUpdate()->first();
            if (!$ticket || (int) $ticket->status !== Ticket::STATUS_OPENING) {
                return null;
            }
            if ((int) $ticket->reply_status !== Ticket::REPLY_STATUS_WAITING_ADMIN) {
                return null;
            }
            if (!(bool) admin_setting('ticket_ai_enable', false)
                || !(bool) admin_setting('ticket_ai_auto_reply_enable', false)) {
                return null;
            }

            $sourceMessage = TicketMessage::query()
                ->where('id', $sourceMessageId)
                ->where('ticket_id', $ticketId)
                ->where('user_id', $ticket->user_id)
                ->first();
            if (!$sourceMessage || ($sourceMessage->attachments()->exists() && !$allowSourceAttachments)) {
                return null;
            }

            $latestMessageId = (int) TicketMessage::query()
                ->where('ticket_id', $ticketId)
                ->max('id');
            if ($latestMessageId !== $sourceMessageId) {
                return null;
            }

            $automation = app(TicketAiAutoReplyService::class);
            if ($automation->exclusionReason($ticket, $sourceMessage) !== null
                || app(TicketAiBusinessContextService::class)->requiresHumanReview(
                    (string) $ticket->subject . "\n" . (string) $sourceMessage->message
                )) {
                return null;
            }
            $conversation = app(TicketAiConversationService::class);
            if (!$conversation->preflight($ticket, $sourceMessage)['allow']) {
                return null;
            }
            $suggestion = TicketAiSuggestion::query()->whereKey($suggestionId)
                ->where('ticket_id', $ticketId)->whereNull('admin_id')
                ->where('status', TicketAiSuggestion::STATUS_GENERATED)->lockForUpdate()->first();
            if (!$suggestion || (int) ($approval['suggestion_id'] ?? 0) !== $suggestionId
                || $suggestion->draft !== $message || ($approval['draft'] ?? null) !== $message
                || $suggestion->category !== $category) {
                return null;
            }
            $scope = [
                'type' => $ticket->agent_user_id ? 'agent' : ($ticket->site_id ? 'site' : 'platform'),
                'site_id' => $ticket->site_id, 'agent_user_id' => $ticket->agent_user_id,
                'agent_domain_id' => $ticket->agent_domain_id,
            ];
            foreach (['site_id', 'agent_user_id', 'agent_domain_id'] as $field) {
                if ((int) $suggestion->{$field} !== (int) $scope[$field]) {
                    return null;
                }
            }
            if ($suggestion->scope_type !== $scope['type']) {
                return null;
            }
            if ($suggestion->model === TicketAiOfficialLookup::REPLY_MODEL || isset($approval['official_reply'])) {
                $proof = $approval['official_reply'] ?? null;
                if (!TicketAiOfficialLookup::enabled() || $suggestion->model !== TicketAiOfficialLookup::REPLY_MODEL
                    || ($approval['grounding_type'] ?? null) !== TicketAiOfficialLookup::GROUNDING
                    || !is_array($proof) || ($proof['source_message_id'] ?? null) !== $sourceMessageId
                    || ($proof['source_hash'] ?? null) !== hash('sha256', (string) $sourceMessage->message)
                    || app(TicketAiOfficialLookup::class)->controlledDraft($proof) !== $message) {
                    return null;
                }
            }
            $isClarification = $suggestion->model === 'system:clarification'
                && ($approval['grounding_type'] ?? null) === 'controlled_clarification';
            $analysis = $suggestion->image_analysis;
            if ($suggestion->model === TicketAiVisionService::CLARIFICATION_MODEL) {
                if (($approval['grounding_type'] ?? null) !== TicketAiVisionService::CLARIFICATION_GROUNDING
                    || $message !== TicketAiVisionService::CLARIFICATION_TEXT || $analysis !== null
                    || !(bool) admin_setting('ticket_ai_vision_enable', false) || $conversation->hasImageClarification($ticket)
                    || !app(TicketAiVisionService::class)->failedSourceMatches(
                        $ticket, $sourceMessage, (int) ($approval['image_failure_suggestion_id'] ?? 0)
                    )) {
                    return null;
                }
                $isClarification = true;
            }
            if ($analysis !== null || ($sourceMessage->attachments()->exists() && !$isClarification)) {
                $vision = app(TicketAiVisionService::class);
                if (!(bool) admin_setting('ticket_ai_vision_enable', false) || !is_array($analysis)
                    || !$vision->sameAnalysis($analysis, $approval['image_analysis'] ?? null)
                    || !$vision->sourceStillMatches($ticket, $sourceMessage, $analysis)) {
                    return null;
                }
            }
            $policy = app(TicketAiPolicyService::class)->resolve($scope, admin_setting('ticket_ai_scope_policies', []));
            if (!$policy['enabled'] || $automation->rejectionReason(array_merge($approval, $suggestion->only([
                'structured_output', 'risk', 'needs_human', 'confidence', 'category', 'draft', 'matched_knowledge',
            ]))) !== null) {
                return null;
            }

            $maxPerTicket = max(1, min(10, (int) admin_setting('ticket_ai_auto_reply_max_per_ticket', 3)));
            $sentCount = TicketMessage::query()
                ->where('ticket_id', $ticketId)
                ->where('is_auto_reply', 1)
                ->where('auto_reply_rule', 'like', 'ai:%')
                ->count();
            if ($sentCount >= $maxPerTicket) {
                return null;
            }

            $senderId = $this->resolveAutoReplySenderId((int) $ticket->user_id);
            if ($senderId === null) {
                return null;
            }

            $ticketMessage = TicketMessage::create([
                'user_id' => $senderId,
                'ticket_id' => $ticketId,
                'message' => $message,
                'is_auto_reply' => 1,
                'auto_reply_rule' => 'ai:' . mb_substr($category, 0, 100, 'UTF-8'),
            ]);
            if (!$ticketMessage) {
                throw new ApiException('AI ticket auto-reply failed');
            }

            $ticket->reply_status = Ticket::REPLY_STATUS_AUTO_REPLIED;
            $ticket->auto_reply_count = max(0, (int) ($ticket->auto_reply_count ?? 0)) + 1;
            $ticket->auto_reply_last_at = time();
            $ticket->last_auto_reply_rule = $ticketMessage->auto_reply_rule;
            if (!$ticket->save()) {
                throw new ApiException('AI ticket auto-reply state update failed');
            }

            app(TicketAiAssistantService::class)->markSent(
                $suggestionId,
                $ticketId,
                $senderId,
                $ticketMessage,
                $message
            );
            if (!$conversation->recordSent($ticket, $sourceMessage, $ticketMessage, $approval, $isClarification)) {
                throw new ApiException('AI ticket conversation state update failed');
            }

            return $ticketMessage;
        });

        if (!$ticket || !$ticketMessage) {
            return null;
        }

        HookManager::call('ticket.reply.admin.after', [$ticket, $ticketMessage]);
        $this->sendEmailNotify($ticket, $ticketMessage);

        return $ticketMessage;
    }

    private function dispatchAiAutoReply(int $ticketId, int $sourceMessageId, bool $isNewTicket): void
    {
        if (!(bool) admin_setting('ticket_ai_auto_reply_enable', false)) {
            return;
        }
        if (!$isNewTicket && !(bool) admin_setting('ticket_ai_auto_reply_on_user_reply', true)) {
            return;
        }

        try {
            // afterResponse runs synchronously and bypasses the worker's retry policy.
            ProcessTicketAiAutoReplyJob::dispatch($ticketId, $sourceMessageId, $isNewTicket)->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('ticket AI auto-reply dispatch failed', [
                'ticket_id' => $ticketId,
                'source_message_id' => $sourceMessageId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function normalizePositiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value !== '' && ctype_digit($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * @return array{message_id:int, rule_label:?string}|null
     */
    private function tryAutoReplyToUserMessage(Ticket $ticket, string $subject, string $message, bool $isNewTicket): ?array
    {
        try {
            return $this->autoReplyToUserMessage($ticket, $subject, $message, $isNewTicket);
        } catch (\Throwable $e) {
            Log::warning('ticket auto-reply failed', [
                'ticket_id' => (int) $ticket->id,
                'is_new_ticket' => $isNewTicket,
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * @return array{message_id:int, rule_label:?string}|null
     */
    private function autoReplyToUserMessage(Ticket $ticket, string $subject, string $message, bool $isNewTicket): ?array
    {
        if (!(bool) admin_setting('ticket_auto_reply_enable', 0)) {
            return null;
        }
        if (!$isNewTicket && !(bool) admin_setting('ticket_auto_reply_on_user_reply', 1)) {
            return null;
        }
        if ((bool) admin_setting('ticket_auto_reply_reply_once_per_ticket', 1) && $this->hasAutoReplyAlready($ticket)) {
            return null;
        }

        $maxPerTicket = max(0, (int) admin_setting('ticket_auto_reply_max_per_ticket', 3));
        if ($maxPerTicket > 0 && (int) ($ticket->auto_reply_count ?? 0) >= $maxPerTicket) {
            return null;
        }

        $cooldownSeconds = max(0, (int) admin_setting('ticket_auto_reply_cooldown_seconds', 0));
        $lastAutoReplyAt = (int) ($ticket->auto_reply_last_at ?? 0);
        if ($cooldownSeconds > 0 && $lastAutoReplyAt > 0 && (time() - $lastAutoReplyAt) < $cooldownSeconds) {
            return null;
        }

        $decision = $this->resolveAutoReplyDecision($subject, $message, $isNewTicket);
        if ($decision === null) {
            return null;
        }

        $senderId = $this->resolveAutoReplySenderId((int) $ticket->user_id);
        if ($senderId === null) {
            return null;
        }

        $ticketMessage = TicketMessage::create([
            'user_id' => $senderId,
            'ticket_id' => $ticket->id,
            'message' => $decision['reply'],
            'is_auto_reply' => 1,
            'auto_reply_rule' => $decision['rule_label'],
        ]);

        if (!$ticketMessage) {
            throw new ApiException('工单自动回复失败');
        }

        $ticket->auto_reply_count = max(0, (int) ($ticket->auto_reply_count ?? 0)) + 1;
        $ticket->auto_reply_last_at = time();
        $ticket->last_auto_reply_rule = $decision['rule_label'];
        if (!$ticket->save()) {
            throw new ApiException('工单自动回复状态更新失败');
        }

        return [
            'message_id' => (int) $ticketMessage->id,
            'rule_label' => $decision['rule_label'],
        ];
    }

    private function hasAutoReplyAlready(Ticket $ticket): bool
    {
        return TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('is_auto_reply', 1)
            ->exists();
    }

    /**
     * @return array{reply: string, rule_label: ?string}|null
     */
    private function resolveAutoReplyDecision(string $subject, string $message, bool $isNewTicket): ?array
    {
        $rules = $this->normalizeAutoReplyRules(admin_setting('ticket_auto_reply_rules', []));
        foreach ($rules as $rule) {
            if (!$rule['enabled']) {
                continue;
            }
            if ($rule['keyword'] === '' || $rule['reply'] === '') {
                continue;
            }
            if ($this->matchesAutoReplyRule($rule, $subject, $message)) {
                return [
                    'reply' => $rule['reply'],
                    'rule_label' => $this->buildAutoReplyRuleLabel($rule),
                ];
            }
        }

        // 默认回复仅在“新建工单”且“未配置任何关键词规则”时生效
        if (!$isNewTicket) {
            return null;
        }
        if (count($rules) > 0) {
            return null;
        }

        $defaultMessage = trim((string) admin_setting('ticket_auto_reply_default_message', ''));
        if ($defaultMessage === '') {
            return null;
        }

        return [
            'reply' => $defaultMessage,
            'rule_label' => 'default',
        ];
    }

    /**
     * @return array<int, array{
     *   enabled: bool,
     *   name: string,
     *   keyword: string,
     *   exclude_keyword: string,
     *   scope: string,
     *   match_mode: string,
     *   priority: int,
     *   reply: string
     * }>
     */
    private function normalizeAutoReplyRules(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $rules = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $scope = strtolower(trim((string) ($item['scope'] ?? 'both')));
            if (!in_array($scope, ['subject', 'message', 'both'], true)) {
                $scope = 'both';
            }
            $matchMode = strtolower(trim((string) ($item['match_mode'] ?? 'contains')));
            if (!in_array($matchMode, ['contains', 'exact', 'regex'], true)) {
                $matchMode = 'contains';
            }
            $rules[] = [
                'enabled' => isset($item['enabled']) ? (bool) $item['enabled'] : true,
                'name' => trim((string) ($item['name'] ?? '')),
                'keyword' => trim((string) ($item['keyword'] ?? '')),
                'exclude_keyword' => trim((string) ($item['exclude_keyword'] ?? '')),
                'scope' => $scope,
                'match_mode' => $matchMode,
                'priority' => max(0, (int) ($item['priority'] ?? 0)),
                'reply' => trim((string) ($item['reply'] ?? '')),
                '__index' => count($rules),
            ];
        }

        usort($rules, function (array $a, array $b) {
            $priorityCmp = ((int) $b['priority']) <=> ((int) $a['priority']);
            if ($priorityCmp !== 0) {
                return $priorityCmp;
            }
            return ((int) $a['__index']) <=> ((int) $b['__index']);
        });

        return array_map(function (array $item) {
            unset($item['__index']);
            return $item;
        }, $rules);
    }

    private function matchesAutoReplyRule(array $rule, string $subject, string $message): bool
    {
        $haystack = match ($rule['scope']) {
            'subject' => $subject,
            'message' => $message,
            default => trim($subject . "\n" . $message),
        };
        if ($haystack === '') {
            return false;
        }

        $keywords = $this->splitAutoReplyKeywords((string) ($rule['keyword'] ?? ''));
        if (count($keywords) === 0) {
            return false;
        }

        $excludeKeywords = $this->splitAutoReplyKeywords((string) ($rule['exclude_keyword'] ?? ''));
        if ($this->containsAnyKeyword($haystack, $excludeKeywords)) {
            return false;
        }

        $matchMode = (string) ($rule['match_mode'] ?? 'contains');
        foreach ($keywords as $keyword) {
            if ($this->matchAutoReplyKeyword($haystack, $keyword, $matchMode)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<int, string>
     */
    private function splitAutoReplyKeywords(string $keywordRaw): array
    {
        $parts = preg_split('/[\r\n,，]+/u', $keywordRaw) ?: [];
        $keywords = [];
        foreach ($parts as $part) {
            $item = trim((string) $part);
            if ($item !== '') {
                $keywords[] = $item;
            }
        }
        return $keywords;
    }

    /**
     * @param array<int, string> $keywords
     */
    private function containsAnyKeyword(string $haystack, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (mb_stripos($haystack, $keyword, 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    }

    private function matchAutoReplyKeyword(string $haystack, string $keyword, string $matchMode): bool
    {
        $mode = strtolower(trim($matchMode));
        if ($mode === 'exact') {
            return mb_strtolower(trim($haystack), 'UTF-8') === mb_strtolower(trim($keyword), 'UTF-8');
        }

        if ($mode === 'regex') {
            $pattern = $this->normalizeRegexPattern($keyword);
            if ($pattern === null) {
                return false;
            }
            $matched = @preg_match($pattern, $haystack);
            return $matched === 1;
        }

        return mb_stripos($haystack, $keyword, 0, 'UTF-8') !== false;
    }

    private function normalizeRegexPattern(string $pattern): ?string
    {
        $candidate = trim($pattern);
        if ($candidate === '') {
            return null;
        }

        $first = $candidate[0];
        $lastPos = strrpos($candidate, $first);
        if (in_array($first, ['/', '#', '~', '%'], true) && $lastPos !== false && $lastPos > 0) {
            return $candidate;
        }

        return '/' . $candidate . '/u';
    }

    /**
     * @param array{
     *   name: string,
     *   keyword: string
     * } $rule
     */
    private function buildAutoReplyRuleLabel(array $rule): ?string
    {
        $name = trim((string) ($rule['name'] ?? ''));
        if ($name !== '') {
            return mb_substr($name, 0, 120, 'UTF-8');
        }

        $keywords = $this->splitAutoReplyKeywords((string) ($rule['keyword'] ?? ''));
        if (count($keywords) === 0) {
            return null;
        }

        return mb_substr((string) $keywords[0], 0, 120, 'UTF-8');
    }

    private function resolveAutoReplySenderId(int $ticketOwnerId): ?int
    {
        $sender = User::query()
            ->where('is_admin', 1)
            ->where('id', '!=', $ticketOwnerId)
            ->orderBy('id')
            ->first(['id']);

        if ($sender) {
            return (int) $sender->id;
        }

        $staff = User::query()
            ->where('is_staff', 1)
            ->where('id', '!=', $ticketOwnerId)
            ->orderBy('id')
            ->first(['id']);

        if ($staff) {
            return (int) $staff->id;
        }

        // 兜底使用系统发送人，避免与用户 ID 冲突导致用户无法继续回复
        return 0;
    }

    // 半小时内不再重复通知
    private function sendEmailNotify(Ticket $ticket, TicketMessage $ticketMessage)
    {
        $user = User::find($ticket->user_id);
        $cacheKey = 'ticket_sendEmailNotify_' . $ticket->user_id;
        if (!Cache::get($cacheKey)) {
            Cache::put($cacheKey, 1, 1800);
            $notificationContext = app(NotificationSiteContextService::class)->forTicket($ticket, $user);
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => '您在' . $notificationContext['app_name'] . '的工单得到了回复',
                'template_name' => 'notify',
                'template_value' => app(NotificationSiteContextService::class)->templateValues($notificationContext, [
                    'content' => "主题：{$ticket->subject}\r\n回复内容：{$ticketMessage->message}"
                ]),
                'dispatch_context' => app(NotificationSiteContextService::class)->dispatchContext($notificationContext),
            ]);
        }
    }
}
