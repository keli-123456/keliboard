<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\User;
use App\Models\AdminAuditLog;
use App\Services\Auth\AdminLoginAudit;
use App\Services\AuthService;
use Illuminate\Http\Request;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class AuthServiceTest extends TestCase
{
    use InteractsWithInMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpInMemoryDatabase();
        $this->createUserTable();
        $this->createPersonalAccessTokenTable();
    }

    public function test_active_bearer_token_resolves_its_user(): void
    {
        $user = $this->createUser();
        $token = $user->createToken('active-session', ['*'], now()->addMinute());
        $secret = explode('|', $token->plainTextToken, 2)[1];

        $resolved = AuthService::findUserByBearerToken('Bearer ' . $secret);

        $this->assertSame($user->id, $resolved?->id);
    }

    public function test_expired_bearer_token_is_rejected(): void
    {
        $user = $this->createUser();
        $token = $user->createToken('expired-session', ['*'], now()->subMinute());
        $secret = explode('|', $token->plainTextToken, 2)[1];

        $this->assertNull(AuthService::findUserByBearerToken('Bearer ' . $secret));
    }

    public function test_global_sanctum_expiration_is_enforced(): void
    {
        config(['sanctum.expiration' => 60]);
        $user = $this->createUser();
        $token = $user->createToken('old-session', ['*']);
        $token->accessToken->forceFill(['created_at' => now()->subMinutes(61)])->save();
        $secret = explode('|', $token->plainTextToken, 2)[1];

        $this->assertNull(AuthService::findUserByBearerToken('Bearer ' . $secret));
    }

    public function test_admin_login_audit_does_not_require_the_risk_event_table_or_store_credentials(): void
    {
        (require base_path('database/migrations/2026_03_12_000002_create_v2_admin_audit_log_table.php'))->up();
        $user = $this->createUser();
        $request = Request::create('/login?verify=fixture-link', 'POST', ['password' => 'fixture-input']);
        (new AuthService($user))->generateAuthData('password', $request);
        $this->assertSame(0, AdminAuditLog::query()->count());

        $user->forceFill(['is_admin' => true])->save();
        (new AuthService($user))->generateAuthData('password', $request);
        (new AuthService($user))->generateAuthData('one_time_link', $request);
        AdminLoginAudit::record($user, 'password', false, $request);
        $rows = AdminAuditLog::query()->orderBy('id')->get();
        $this->assertSame(['auth.login_success', 'auth.login_success', 'auth.login_failed'], $rows->pluck('action')->all());
        $this->assertSame('/passport/auth/login', $rows[0]->uri);
        $this->assertSame('{"flow":"one_time_link"}', $rows[1]->request_data);
        $this->assertStringNotContainsString('fixture-', $rows->toJson());
    }

    public function test_missing_admin_audit_table_does_not_prevent_token_issuance(): void
    {
        $user = $this->createUser();
        $user->forceFill(['is_admin' => true])->save();
        $outcome = (new AuthService($user))->generateAuthData('password');
        $this->assertTrue($outcome['is_admin']);
        $this->assertSame(1, $user->tokens()->count());
    }

    private function createUser(): User
    {
        return User::query()->create([
            'email' => 'staff@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'uuid' => bin2hex(random_bytes(16)),
            'token' => bin2hex(random_bytes(16)),
            'is_staff' => true,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }
}
