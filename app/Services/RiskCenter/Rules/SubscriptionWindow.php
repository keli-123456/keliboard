<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Cache;

final class SubscriptionWindow
{
    /** A single Redis clock and transaction for pruning, counting and identifying a new value. */
    public static function remember(string $key, string $value, int $seconds, ?string $category = null, bool $countOnly = false): array
    {
        $store = Cache::getStore();
        if ($store instanceof RedisStore) {
            $base = $store->getPrefix() . $key;
            $keys = [$base];
            if ($category !== null) $keys[] = $base . ':categories';
            static $script;
            $script ??= file_get_contents(resource_path('risk-center/subscription-window.lua'));
            $reply = $store->connection()->eval($script, count($keys), ...array_merge($keys, [
                $seconds, $value, $category ?? '', (int) $countOnly,
            ]));
            if (!is_array($reply) || count($reply) !== 4 || !is_array($reply[3])) {
                throw new \RuntimeException('invalid_subscription_window');
            }
            [$had, $new, $count, $values] = $reply;
        } else {
            return Cache::lock($key . ':lock', 5)->block(1, static function () use ($key, $value, $seconds, $category, $countOnly) {
                $now = time();
                $state = Cache::get($key, []);
                $fresh = static fn ($at) => is_numeric($at) && $now - (int) $at < $seconds;
                $items = array_filter($state['values'] ?? [], $fresh);
                $had = (bool) $items;
                $new = !isset($items[$value]);
                $items[$value] = $now;
                $categories = array_filter($state['categories'] ?? [], $fresh);
                if ($category !== null) $categories[$category] = $now;
                if (!Cache::put($key, ['values' => $items, 'categories' => $categories], $seconds)) {
                    throw new \RuntimeException('subscription_window_write_failed');
                }
                $values = $countOnly ? [] : array_keys($category === null ? $items : $categories);
                sort($values, SORT_STRING);
                return ['had_values' => $had, 'was_new' => $new, 'count' => count($items), 'values' => $values];
            });
        }
        sort($values, SORT_STRING);
        return ['had_values' => (bool) $had, 'was_new' => (bool) $new, 'count' => (int) $count, 'values' => $values];
    }
}
