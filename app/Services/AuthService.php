<?php

namespace App\Services;

use App\Models\User;
use App\Services\Auth\AdminLoginAudit;
use App\Services\Auth\AdminSessionPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    private User $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function generateAuthData(?string $loginFlow = null, ?Request $request = null): array
    {
        $token = $this->user->is_admin
            ? AdminSessionPolicy::issue($this->user)
            : $this->user->createToken(Str::random(20), ['*'], now()->addYear());
        if ($loginFlow !== null) {
            AdminLoginAudit::record($this->user, $loginFlow, true, $request);
        }

        // Format token: remove ID prefix and add Bearer
        $tokenParts = explode('|', $token->plainTextToken);
        $formattedToken = 'Bearer ' . ($tokenParts[1] ?? $tokenParts[0]);

        return [
            'token' => $this->user->token,
            'auth_data' => $formattedToken,
            'is_admin' => $this->user->is_admin,
            'is_staff' => $this->user->is_staff,
        ];
    }

    public function getSessions(): array
    {
        return $this->user->tokens()->get()->toArray();
    }

    public function removeSession(string $sessionId): bool
    {
        $this->user->tokens()->where('id', $sessionId)->delete();
        return true;
    }

    public function removeAllSessions(): bool
    {
        $this->user->tokens()->delete();
        return true;
    }

    public static function findUserByBearerToken(string $bearerToken): ?User
    {
        $token = trim(preg_replace('/^Bearer\s+/i', '', trim($bearerToken)) ?? '');
        if ($token === '') {
            return null;
        }

        $accessToken = PersonalAccessToken::findToken($token);
        if (!$accessToken || !self::tokenIsValid($accessToken)) {
            return null;
        }

        $tokenable = $accessToken->tokenable;

        return $tokenable instanceof User && AdminSessionPolicy::allows($accessToken, $tokenable)
            ? $tokenable
            : null;
    }

    private static function tokenIsValid(PersonalAccessToken $accessToken): bool
    {
        if ($accessToken->expires_at && $accessToken->expires_at->isPast()) {
            return false;
        }

        $expiration = config('sanctum.expiration');
        if (
            is_numeric($expiration)
            && (int) $expiration > 0
            && $accessToken->created_at
            && $accessToken->created_at->lte(now()->subMinutes((int) $expiration))
        ) {
            return false;
        }

        return true;
    }

    /**
     * 解密认证数据
     *
     * @param string $authorization
     * @return array|null 用户数据或null
     */
    public static function decryptAuthData(string $authorization): ?array
    {
        $user = self::findUserByBearerToken($authorization);
        
        if (!$user) {
            return null;
        }
        
        return [
            'id' => $user->id,
            'email' => $user->email,
            'is_admin' => (bool)$user->is_admin,
            'is_staff' => (bool)$user->is_staff
        ];
    }
}
