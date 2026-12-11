<?php

declare(strict_types=1);

namespace App\Services\RiskCenter\Rules;

use App\Models\User;
use App\Utils\Helper;
use Closure;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class SubscriptionUsageQuota
{
    public const ADMITTED = 'admitted';
    public const ROTATED = 'rotated';
    public const STALE = 'stale';

    public function admitIp(int $id, string $ip, int $limit, int $window): bool
    {
        return $this->underAccountLock($id, ['id'], function (?User $user) use ($id, $ip, $limit, $window) {
            if (!$user) throw new RuntimeException('Quota account unavailable');
            $key = "subscription_control:ip_limit:{$id}";
            $now = time();
            $ips = array_filter(Cache::get($key, []), static fn ($at) => $at > $now - $window);
            if (!isset($ips[$ip]) && count($ips) >= $limit) return false;
            $ips[$ip] = $now;
            $this->put($key, $ips, $window);
            return true;
        });
    }

    public function consumeLink(int $id, string $token, int $limit, int $window, bool $explicitAction = false): string|int
    {
        $key = "subscription_control:usage:{$id}:{$token}";
        $result = $this->underAccountLock($id, ['*'], function (?User $user) use ($key, $token, $limit, $window, $explicitAction) {
            if (!$user || $token === '' || !hash_equals((string) $user->token, $token)) return self::STALE;
            $now = time();
            $state = Cache::get($key);
            if ($state === null || $now - $state['created_at'] > $window) {
                $state = ['created_at' => $now, 'uses' => 0];
            }
            if ($state['uses'] >= $limit) {
                if ($explicitAction) return (int) $state['created_at'];
                $user->uuid = Helper::guid(true);
                $user->token = Helper::guid();
                try {
                    if (!$user->save()) throw new RuntimeException('Update rejected');
                } catch (\Throwable) {
                    // The transaction must roll back. Never attach a SQL exception containing credentials.
                    throw new SubscriptionRotationFailed('Credential update not confirmed');
                }
                return self::ROTATED;
            }
            $state['uses']++;
            $state['last_used'] = $now;
            $this->put($key, $state, $window);
            return self::ADMITTED;
        });
        if ($result === self::ROTATED && (new User())->getConnection()->transactionLevel() === 0) {
            // The committed credential, not deletion of its counter, rejects late requests.
            rescue(static fn () => Cache::forget($key), null, false);
        }
        return $result;
    }

    private function put(string $key, array $state, int $ttl): void
    {
        if (!Cache::put($key, $state, $ttl)) throw new RuntimeException('Quota write unconfirmed');
    }

    private function underAccountLock(int $id, array $columns, Closure $operation): mixed
    {
        $model = new User();
        $db = $model->getConnection();
        // Use the same non-expiring row lock for counters and credential changes. Keep audit I/O outside it.
        return $db->transaction(function () use ($model, $db, $id, $columns, $operation) {
            if ($db->getDriverName() === 'sqlite') {
                // SQLite ignores FOR UPDATE; reserve its writer lock before reading, without changing any row.
                $db->table($model->getTable())->whereRaw('1 = 0')->update(['id' => 0]);
            }
            return $operation($model->newQuery()->lockForUpdate()->find($id, $columns));
        });
    }
}
