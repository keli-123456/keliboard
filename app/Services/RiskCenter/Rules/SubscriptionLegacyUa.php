<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

final class SubscriptionLegacyUa
{
    public static function isExcluded(string $userAgent, array $config): bool
    {
        $keywords = (string) ($config['ua_reset_exclude_keywords'] ?? '');
        foreach (preg_split('/[\r\n，,]+/', $keywords) as $entry) {
            $keyword = trim($entry);
            if ($keyword !== '' && stripos($userAgent, $keyword) !== false) {
                return true;
            }
        }
        return false;
    }
}
