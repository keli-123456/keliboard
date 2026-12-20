<?php

namespace App\Services\RiskCenter;

use App\Services\Plugin\InterceptResponseException;
use App\Models\User;
use App\Services\RiskCenter\Rules\SubscriptionRuleRotation;
use App\Services\RiskCenter\Rules\SubscriptionRuleHealth;
use App\Services\RiskCenter\Rules\SubscriptionUaBurst;
use App\Services\UserService;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SubscriptionProtection
{
    use SubscriptionChecks;

    public function __construct(private array $config) {}

    public function enterBurst(Request $request, ?User $user): bool
    {
        if (($this->config[SubscriptionUaBurst::SWITCH] ?? false) !== true || !$request->isMethod('GET') || !$user?->uuid
            || !(new UserService())->isAvailable($user)) return false;
        $token = $request->input('token', $request->route('token'));
        if (!is_string($token) || $token === '' || !hash_equals((string) $user->token, $token)) return false;
        $client = SubscriptionUaBurst::client((string) $request->userAgent());
        if ($client === null) return false;

        $user = clone $user;
        $scope = SubscriptionUaBurst::scope($user);
        $store = app(SubscriptionUaBurst::class);
        try {
            [$arrival, $count, $notice, $wave] = $store->sample($scope, 'enter', $client);
        } catch (\Throwable $e) {
            SubscriptionRuleHealth::failed('multi_ua_burst', $e);
            return false;
        }
        $request->attributes->set('risk.burst.finish', function (bool $success, bool $limited) use ($store, $scope, $user, $arrival, $count, $notice, $wave) {
            $audit = fn ($action, $reason, $n, $id = null) => $this->recordObservation(SubscriptionUaBurst::CODE, $reason, $user,
                ['action' => $action, 'audit_event_id' => $id, 'hit_count' => $n, 'window_seconds' => 2, 'threshold' => $n >= 4 ? 4 : 3,
                    'http_status' => $limited ? 429 : null, 'credential_rotation_applied' => $action === 'reset_token_uuid']);
            if ($notice === 3) $audit($limited ? 'throttle' : 'observe', '订阅在两秒内出现三类客户端', $count);
            if ($notice === 4 && !$wave) $audit('observe', '订阅在两秒内出现至少四类客户端，尚无成功拉取证据', $count);
            if ($success) [, , , $wave] = $store->sample($scope, 'success', (string) $arrival);
            $reason = '同一有效订阅在两秒内出现至少四类客户端且有成功拉取，已重置订阅和 UUID';
            if ($wave && app(SubscriptionRuleRotation::class)->apply($user, SubscriptionUaBurst::CODE, 'reset_token_uuid', $this->config, $wave,
                accountCooldown: $cooldown, audit: ['reason' => $reason, 'hit_count' => max(4, $count), 'threshold' => 4], eventId: $id)) {
                $audit('reset_token_uuid', $reason, max(4, $count), $id);
            } elseif ($notice === 4 && ($cooldown ?? false)) {
                $audit($limited ? 'throttle' : 'observe', '订阅多 UA 突发，账号冷却中，未重复重置', $count);
            }
        });
        return $count >= 3;
    }

    private static function delivered(RequestHandled $event, string $attribute): bool
    {
        $response = $event->response;
        return $response === $event->request->attributes->get($attribute) && $response->getStatusCode() === 200
            && is_string($response->getContent()) && $response->getContent() !== '';
    }

    public static function finishBaseline(RequestHandled $event): void
    {
        $attrs = $event->request->attributes;
        $learn = $attrs->get('risk.baseline.learn');
        if (!$learn instanceof \Closure) return;
        $attrs->remove('risk.baseline.learn');
        try {
            if (self::delivered($event, 'risk.baseline.rendered')) $learn();
        } catch (\Throwable $e) {
            SubscriptionRuleHealth::failed('behavior_baseline', $e);
        } finally {
            $attrs->remove('risk.baseline.rendered');
        }
    }

    public static function finishBurst(RequestHandled $event): void
    {
        $attrs = $event->request->attributes;
        $finish = $attrs->get('risk.burst.finish');
        if (!$finish instanceof \Closure) return;
        $attrs->remove('risk.burst.finish');
        $response = $event->response;
        $success = self::delivered($event, 'risk.burst.rendered');
        try {
            $finish($success, $response === $attrs->get('risk.burst.limited'));
        } catch (\Throwable $e) {
            SubscriptionRuleHealth::failed('multi_ua_burst', $e);
        }
    }

    private function getConfig(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->config : ($this->config[$key] ?? $default);
    }

    private function intercept(Response $response): never
    {
        throw new InterceptResponseException($response);
    }
}
