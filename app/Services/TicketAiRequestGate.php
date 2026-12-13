<?php

namespace App\Services;

use App\Exceptions\TicketAiProviderException;
use Illuminate\Support\Facades\Cache;

/** Shared by live ticket text, vision checks and extraction. Never used by diagnostics or risk AI. */
final class TicketAiRequestGate
{
    private const SLOTS = 2;

    public static function run(array $settings, callable $send): array
    {
        $key = 'ticket_ai:requests:' . hash('sha256', serialize([
            rtrim(trim($settings['base_url'] ?? ''), '/'), $settings['model'] ?? '', $settings['api_key'] ?? '',
        ]));
        $ttl = max(10, (int) ($settings['timeout'] ?? 30) + 5);
        for ($slot = 0; $slot < self::SLOTS; ++$slot) {
            $lock = Cache::lock("$key:slot:$slot", $ttl);
            if (!$lock->get()) {
                continue;
            }
            try {
                // Each slot has a single writer. A short 429 must not shorten another slot's wait.
                $until = 0;
                for ($i = 0; $i < self::SLOTS; ++$i) {
                    $until = max($until, (int) Cache::get("$key:until:$i", 0));
                }
                $remaining = $until - now()->timestamp;
                if ($remaining > 0) {
                    throw self::deferred($remaining);
                }
                try {
                    return $send();
                } catch (TicketAiProviderException $error) {
                    if ($error->errorCode() === 'rate_limited') {
                        $seconds = max(10, $error->retryAfter ?? 0);
                        Cache::put("$key:until:$slot", now()->timestamp + $seconds, $seconds);
                    }
                    throw $error;
                }
            } finally {
                $lock->release();
            }
        }

        throw self::deferred(10);
    }

    public static function deferred(int $seconds): TicketAiProviderException
    {
        return new TicketAiProviderException('rate_limited', 'local_wait', $seconds);
    }
}
