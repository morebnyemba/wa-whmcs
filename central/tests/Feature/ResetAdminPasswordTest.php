<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Admin\AdminAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ResetAdminPasswordTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $status = Admin::STATUS_ACTIVE): Admin
    {
        $admin = app(AdminAccounts::class)->save([
            'email' => 'owner@example.test', 'name' => 'Owner', 'role' => Admin::ROLE_SUPER_ADMIN,
            'status' => Admin::STATUS_ACTIVE, 'password' => 'old-password-123',
        ]);
        $admin->forceFill(['status' => $status])->save();

        return $admin;
    }

    public function test_reset_sets_password_clears_lockout_and_ends_sessions(): void
    {
        $admin = $this->admin();
        DB::table('sessions')->insert(['id' => 's1', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);
        $lockKey = 'login-lock:'.sha1('owner@example.test');
        RateLimiter::hit($lockKey, 900);

        app(AdminAccounts::class)->resetPassword($admin, 'new-password-456');

        $this->assertTrue(Hash::check('new-password-456', $admin->fresh()->password_hash));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
        $this->assertSame(0, RateLimiter::attempts($lockKey));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin_password_reset', 'subject_id' => $admin->id]);
    }

    public function test_reset_refuses_short_passwords(): void
    {
        $admin = $this->admin();
        $this->expectException(ValidationException::class);
        app(AdminAccounts::class)->resetPassword($admin, 'short');
    }

    public function test_activate_reenables_a_disabled_admin(): void
    {
        $admin = $this->admin(Admin::STATUS_DISABLED);
        app(AdminAccounts::class)->resetPassword($admin, 'new-password-456', reactivate: true);
        $this->assertTrue($admin->fresh()->isActive());
    }

    public function test_command_resets_and_can_sign_in(): void
    {
        $this->admin();
        $this->artisan('wagw:admin:password', ['email' => 'Owner@Example.test'])
            ->expectsQuestion('New password (min 12 characters)', 'new-password-456')
            ->expectsQuestion('Repeat the password', 'new-password-456')
            ->expectsOutputToContain('Password reset for owner@example.test')
            ->assertSuccessful();

        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'new-password-456'])->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_command_rejects_unknown_email_and_mismatch(): void
    {
        $this->admin();
        $this->artisan('wagw:admin:password', ['email' => 'nobody@example.test'])->assertFailed();
        $this->artisan('wagw:admin:password', ['email' => 'owner@example.test'])
            ->expectsQuestion('New password (min 12 characters)', 'new-password-456')
            ->expectsQuestion('Repeat the password', 'different-password')
            ->assertFailed();
    }
}
