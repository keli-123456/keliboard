<?php

namespace Tests\Unit\Services;

use App\Exceptions\TicketAiProviderException;
use App\Services\TicketAiRequestGate;
use Illuminate\Foundation\Testing\Concerns\InteractsWithTime;
use Tests\TestCase;

final class TicketAiRequestGateTest extends TestCase
{
    use InteractsWithTime;

    private const CHANNEL = ['base_url' => 'https://ai.example.test/v1', 'model' => 'test', 'api_key' => 'one'];

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function deferred(int $wait, array $settings = self::CHANNEL): void
    {
        try {
            TicketAiRequestGate::run($settings, fn () => $this->fail('Must not contact provider'));
            $this->fail('Should defer');
        } catch (TicketAiProviderException $e) {
            $this->assertSame('local_wait', $e->responseIssue);
            $this->assertSame($wait, $e->retryAfter);
        }
    }

    public function test_concurrent_calls_are_bounded_and_the_longest_cooldown_wins(): void
    {
        $this->freezeTime();
        try {
            TicketAiRequestGate::run(self::CHANNEL, function () {
                try {
                    TicketAiRequestGate::run(self::CHANNEL, function () {
                        $this->deferred(10);
                        throw new TicketAiProviderException('rate_limited', retryAfter: 65);
                    });
                } catch (TicketAiProviderException $e) {
                    $this->assertSame(65, $e->retryAfter);
                }
                throw new TicketAiProviderException('rate_limited', retryAfter: 12);
            });
        } catch (TicketAiProviderException $e) {
            $this->assertSame(12, $e->retryAfter);
        }
        $this->travel(13)->seconds();
        $this->deferred(52, ['base_url' => 'https://ai.example.test/v1/'] + self::CHANNEL);
        foreach (['model' => 'different', 'base_url' => 'https://example.test', 'api_key' => 'other'] as $k => $v) {
            $this->assertSame([true], TicketAiRequestGate::run([$k => $v] + self::CHANNEL, fn () => [true]));
        }
        $this->travel(52)->seconds();
        $this->assertSame([true], TicketAiRequestGate::run(self::CHANNEL, fn () => [true]));
    }
}
