<?php

namespace App\Jobs;

use App\Exceptions\TicketAiProviderException;
use App\Services\TicketAiAutoReplyService;
use App\Services\TicketAiConversationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessTicketAiAutoReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    // The suggestion budget is 70s; Redis reserves the job for 90s.
    public int $timeout = 80;
    public array $backoff = [10, 30];

    public function __construct(
        private int $ticketId,
        private int $sourceMessageId,
        private bool $isNewTicket
    ) {
        $this->onConnection('redis')->onQueue('ticket_ai');
    }

    public function handle(TicketAiAutoReplyService $service): void
    {
        $attempt = $this->attempts();
        try {
            $service->process($this->ticketId, $this->sourceMessageId, $this->isNewTicket, $attempt >= $this->tries);
        } catch (TicketAiProviderException $error) {
            if ($attempt >= $this->tries || !$this->job || !$error->retryable()) {
                throw $error;
            }
            $this->release(max($this->backoff[$attempt - 1], $error->retryAfter ?? 0));
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('ticket AI auto-reply job exhausted retries', [
            'ticket_id' => $this->ticketId,
            'source_message_id' => $this->sourceMessageId,
            'is_new_ticket' => $this->isNewTicket,
            'exception' => $exception ? $exception::class : null,
            'message' => $exception?->getMessage(),
        ]);

        try {
            app(TicketAiConversationService::class)->recordFailure(
                $this->ticketId,
                $this->sourceMessageId,
                match (true) {
                    $exception instanceof TicketAiProviderException && $exception->errorCode() === 'rate_limited' => 'provider_rate_limited',
                    $exception instanceof TicketAiProviderException && $exception->retryable() => 'provider_retries_exhausted',
                    default => 'automation_exception',
                }
            );
        } catch (Throwable) {
        }
    }
}
