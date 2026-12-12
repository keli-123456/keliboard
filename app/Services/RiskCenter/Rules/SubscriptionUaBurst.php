<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

final class SubscriptionUaBurst
{
    public const CODE = 'multi_ua_burst';
    public const SWITCH = 'enable_multi_ua_burst';
    public const FIELD = [self::SWITCH => ['type' => 'boolean', 'default' => false,
        'label' => '启用订阅多 UA 突发', 'description' => '滚动 2 秒按客户端和平台计数；3 类限流，4 类且有成功订阅响应才重置订阅与 UUID。全部被拒只告警，不重置。']];

    public static function client(string $agent): ?string
    {
        $ua = strtolower(rawurldecode(substr($agent, 0, 512)));
        // Only recognised product tokens form categories; arbitrary strings,
        // versions and transport retry suffixes cannot manufacture new types.
        if (str_starts_with($ua, 'mozilla/')) {
            $p = match (true) {
                (bool) preg_match('~\bedg(?:a|ios)?/~', $ua) => 'edge',
                (bool) preg_match('~\b(?:firefox|fxios)/~', $ua) => 'firefox',
                (bool) preg_match('~\b(?:chrome|crios)/~', $ua) => 'chrome',
                str_contains($ua, 'version/') && str_contains($ua, 'safari/') => 'safari',
                default => null,
            };
            if ($p === null) return null;
        } else {
            if (!preg_match('~^\s*(clashforwindows|clash[ -]?verge(?:[ -]?rev)?|clashmetaforandroid|clashforandroid|clash[.]?meta|mihomo|clashnyanpasu|openclash|clashx(?: pro)?|clash|v2rayng|v2rayn|v2raytun|v2aya|shadowrocket|stash|quantumult(?:[ -]?x)?|surge|loon|sing-?box|hiddify(?:[ -]?next)?|flclash|keli[- ]?core|keli-native-client|nekobox|nekoray|happ|sparkle|throne|karing|streisand|surfboard|curl|wget)(?=$|[^a-z0-9])~', $ua, $m)) return null;
            $p = str_replace([' ', '-', '.'], '', $m[1]);
        }
        $p = match ($p) {
            'clashmeta' => 'mihomo', 'clashvergerev' => 'clashverge', 'hiddifynext' => 'hiddify',
            'kelinativeclient' => 'kelicore', default => $p,
        };
        $os = match (true) {
            in_array($p, ['v2rayng', 'clashforandroid', 'clashmetaforandroid'], true) => 'android',
            (bool) preg_match('~\b(?:ios|ipados|iphone|ipad)\b~', $ua) => 'ios',
            (bool) preg_match('~\bandroid\b~', $ua) => 'android',
            (bool) preg_match('~\b(?:windows|win32|win64)\b~', $ua) => 'windows',
            (bool) preg_match('~\b(?:macos|mac os x|macintosh|osx)\b~', $ua) => 'macos',
            (bool) preg_match('~\blinux\b~', $ua) => 'linux', default => '?',
        };
        return "$p:$os";
    }

    public static function scope(User $user): string
    {
        return hash_hmac('sha256', implode("\0", [$user->id, $user->token, $user->uuid]), (string) config('app.key'));
    }

    public function sample(string $scope, string $operation, string $value): array
    {
        static $script;
        $script ??= file_get_contents(resource_path('risk-center/multi-ua-burst.lua'));
        $store = Cache::store('redis')->getStore();
        $base = $store->getPrefix().'risk:ua-burst:{'.$scope.'}:';
        $result = $store->connection()->eval($script, 3, $base.'classes', $base.'state', $base.'intervals', $operation, $value);
        if (!is_array($result) || count($result) !== 4) throw new \RuntimeException('invalid_burst_sample');
        return array_map('intval', $result);
    }
}
