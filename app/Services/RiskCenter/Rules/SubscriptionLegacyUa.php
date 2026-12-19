<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

final class SubscriptionLegacyUa
{
    private const VERSION = '[0-9]{1,9}(?:\.[0-9]{1,9}){0,7}';

    public static function isExcluded(string $userAgent, array $config): bool
    {
        return self::matches($userAgent, (string) ($config['ua_reset_exclude_keywords'] ?? ''));
    }

    public static function validList(string $list): bool
    {
        foreach (self::entries($list) as $entry) {
            if (self::parse($entry) === null) return false;
        }
        return true;
    }

    public static function matches(string $userAgent, string $list): bool
    {
        foreach (self::entries($list) as $entry) {
            $rule = self::parse($entry);
            if ($rule === null) continue;
            if ($rule === []) {
                if (stripos($userAgent, $entry) !== false) return true;
                continue;
            }
            [$name, $from, $to] = $rule;
            $pattern = '~(?<![a-z0-9_.+-])' . preg_quote($name, '~') . '/(' . self::VERSION . ')(?![a-z0-9_.+-])~i';
            preg_match_all($pattern, $userAgent, $matches);
            foreach ($matches[1] as $version) {
                if ($to === null ? $version === $from
                    : version_compare($version, $from, '>=') && version_compare($version, $to, '<=')) return true;
            }
        }
        return false;
    }

    private static function entries(string $list): array
    {
        return array_filter(array_map('trim', preg_split('/[\r\n，,]+/', $list)), 'strlen');
    }

    /** Existing bare keywords retain substring matching; explicit versions are never substrings. */
    private static function parse(string $entry): ?array
    {
        $exact = str_starts_with($entry, '=');
        if (!$exact && !str_contains($entry, '..')) return [];
        $suffix = $exact ? '' : '\.\.(' . self::VERSION . ')';
        if (!preg_match('~^([^/=]+)/(' . self::VERSION . ')' . $suffix . '$~D', $exact ? substr($entry, 1) : $entry, $m)) {
            return null;
        }
        if (isset($m[3]) && version_compare($m[2], $m[3], '>')) return null;
        return [$m[1], $m[2], $m[3] ?? null];
    }
}
