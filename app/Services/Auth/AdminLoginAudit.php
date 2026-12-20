<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Http\Request;

final class AdminLoginAudit
{
    public static function record(User $user, string $flow, bool $success, ?Request $request = null): void
    {
        if (!$user->is_admin || !in_array($flow, ['password', 'one_time_link'], true)) {
            return;
        }

        try {
            $ip = $request?->getClientIp();
            $now = time();
            AdminAuditLog::query()->insert([
                'admin_id' => $user->id,
                'action' => $success ? 'auth.login_success' : 'auth.login_failed',
                'method' => $flow === 'password' ? 'POST' : 'GET',
                'uri' => $flow === 'password' ? '/passport/auth/login' : '/passport/auth/token2Login',
                'request_data' => json_encode(['flow' => $flow], JSON_THROW_ON_ERROR),
                'ip' => filter_var($ip, FILTER_VALIDATE_IP) ?: null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable) {
            // An unavailable audit table must not break the login path.
        }
    }
}
