<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Admin\SsoVerifier;
use App\Domain\Audit\AuditLog;
use App\Domain\Integrations\Installation;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-20 (FR-16, §6.5, ADR-009): SSO into the dashboard from WHMCS with a single-use, POSTed, signed token. */
class SsoTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private const SSO_SECRET = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    /** Pinned vector; whmcs-addon/tests/SsoTokenTest.php asserts the addon mints the same bytes. */
    private const VECTOR_TOKEN = 'v1.eyJpc3MiOiIwMUpGMDAwMDAwMDAwMDAwMDAwMDAwMDAwMCIsImFkbSI6NywiaWF0IjoxNzAwMDAwMDAwLCJleHAiOjE3MDAwMDAwNjAsImp0aSI6IjAxMjM0NTY3ODlhYmNkZWYwMTIzNDU2Nzg5YWJjZGVmIn0.6016445c222f3a7d5f57a3d15813a30363bcb3fc7f596b6ed5f9a2d1cc93de94';

    private Installation $inst;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-17 10:00:00');
        $this->inst = $this->makeInstallation();
        $this->inst->forceFill(['sso_secret_enc' => self::SSO_SECRET])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeAdmin(string $role = Admin::ROLE_AGENT, array $attrs = []): Admin
    {
        $admin = Admin::create(array_merge([
            'email' => $role.random_int(1000, 99999).'@example.test',
            'name' => ucfirst($role),
            'password_hash' => null,
            'role' => $role,
            'status' => Admin::STATUS_ACTIVE,
        ], $attrs));
        $admin->installations()->sync([$this->inst->id]);

        return $admin->fresh();
    }

    private function map(Admin $admin, int $whmcsAdminId, ?Installation $inst = null): void
    {
        DB::table('admin_whmcs_identities')->insert([
            'installation_id' => ($inst ?? $this->inst)->id,
            'whmcs_admin_id' => $whmcsAdminId,
            'admin_id' => $admin->id,
        ]);
    }

    private function token(int $adm = 7, array $overrides = [], ?string $secret = null): string
    {
        $iat = Carbon::now()->getTimestamp();

        return SsoVerifier::encode(array_merge([
            'iss' => $this->inst->public_id,
            'adm' => $adm,
            'iat' => $iat,
            'exp' => $iat + 60,
            'jti' => bin2hex(random_bytes(16)),
        ], $overrides), $secret ?? self::SSO_SECRET);
    }

    private function lastFailure(): AuditLog
    {
        return AuditLog::query()->where('action', 'sso_failed')->latest('id')->firstOrFail();
    }

    // ---- Happy path ------------------------------------------------------------------------------

    public function test_valid_token_signs_in_the_mapped_admin_regenerates_the_session_and_redirects_to_inbox(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);
        $this->startSession();
        $before = session()->getId();

        $this->post('/sso/whmcs', ['token' => $this->token(7)])->assertRedirect(route('inbox'));

        $this->assertAuthenticatedAs($admin);
        $this->assertNotSame($before, session()->getId(), 'session id must be regenerated on SSO login');
        $this->assertNotNull($admin->fresh()->last_login_at);

        $log = AuditLog::query()->where('action', 'sso_login')->sole();
        $this->assertSame($admin->id, (int) $log->admin_id);
        $this->assertSame($this->inst->id, (int) $log->installation_id);
        $this->assertSame(7, $log->meta['whmcs_admin_id']);
        $this->assertSame(1, DB::table('used_nonces')->where('scope', 'sso')->count());
    }

    public function test_sso_replaces_an_existing_session_of_another_admin(): void
    {
        $other = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);
        $admin = $this->makeAdmin();
        $this->map($admin, 7);

        $this->actingAs($other)->post('/sso/whmcs', ['token' => $this->token(7)])->assertRedirect(route('inbox'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_pinned_token_vector_matches_the_addon_format(): void
    {
        $token = SsoVerifier::encode([
            'iss' => '01JF0000000000000000000000',
            'adm' => 7,
            'iat' => 1700000000,
            'exp' => 1700000060,
            'jti' => '0123456789abcdef0123456789abcdef',
        ], self::SSO_SECRET);

        $this->assertSame(self::VECTOR_TOKEN, $token);
        [, $payload, $sig] = explode('.', $token);
        $this->assertSame(hash_hmac('sha256', 'v1.'.$payload, self::SSO_SECRET), $sig);
    }

    // ---- Single use, POST only ------------------------------------------------------------------

    public function test_replayed_token_gets_403_and_is_audited(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);
        $token = $this->token(7);

        $this->post('/sso/whmcs', ['token' => $token])->assertRedirect(route('inbox'));
        $this->post('/logout');
        $this->assertGuest();

        $this->post('/sso/whmcs', ['token' => $token])->assertForbidden()
            ->assertSee(route('login'), false);

        $this->assertGuest();
        $this->assertSame('replayed', $this->lastFailure()->meta['reason']);
        $this->assertSame(1, AuditLog::query()->where('action', 'sso_login')->count());
    }

    public function test_only_post_is_accepted_and_the_token_is_never_read_from_the_query_string(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);
        $token = $this->token(7);

        $this->get('/sso/whmcs?token='.urlencode($token))->assertStatus(405);
        $this->post('/sso/whmcs?token='.urlencode($token))->assertForbidden();
        $this->assertGuest();
        $this->assertSame('malformed', $this->lastFailure()->meta['reason']);

        // The token was not consumed by either attempt and still works once, in the body.
        $this->post('/sso/whmcs', ['token' => $token])->assertRedirect(route('inbox'));
    }

    public function test_csrf_check_is_removed_only_on_the_sso_route(): void
    {
        // Laravel skips CSRF under unit tests, so check the resolved middleware stack instead.
        $router = app('router');
        // Middleware groups are registered on the router when the HTTP kernel is built.
        app(HttpKernel::class);
        $gathered = fn (string $name) => $router->gatherRouteMiddleware($router->getRoutes()->getByName($name));

        $isCsrf = fn ($m) => is_string($m) && class_exists($m) && is_a($m, PreventRequestForgery::class, true);

        $this->assertNotEmpty(array_filter($gathered('login.attempt'), $isCsrf), 'web group must still carry CSRF');
        $this->assertSame([], array_values(array_filter($gathered('sso.whmcs'), $isCsrf)), 'SSO route must not run CSRF');
        $this->assertContains(StartSession::class, $gathered('sso.whmcs'), 'SSO still needs the web session');
    }

    public function test_route_is_throttled_to_10_per_minute(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post('/sso/whmcs', ['token' => 'garbage'])->assertForbidden();
        }
        $this->post('/sso/whmcs', ['token' => 'garbage'])->assertStatus(429);
    }

    // ---- TTL ------------------------------------------------------------------------------------

    public function test_token_expires_after_60_seconds_plus_leeway(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);

        $fresh = $this->token(7);
        Carbon::setTestNow(Carbon::now()->addSeconds(60 + SsoVerifier::CLOCK_LEEWAY_SECONDS));
        $this->post('/sso/whmcs', ['token' => $fresh])->assertRedirect(route('inbox'));
        $this->post('/logout');

        $old = $this->token(7);
        Carbon::setTestNow(Carbon::now()->addSeconds(60 + SsoVerifier::CLOCK_LEEWAY_SECONDS + 1));
        $this->post('/sso/whmcs', ['token' => $old])->assertForbidden();
        $this->assertGuest();
        $this->assertSame('expired', $this->lastFailure()->meta['reason']);
    }

    public function test_lifetime_longer_than_60_seconds_or_future_iat_is_rejected(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);
        $now = Carbon::now()->getTimestamp();

        $this->post('/sso/whmcs', ['token' => $this->token(7, ['exp' => $now + 61])])->assertForbidden();
        $this->assertSame('bad_lifetime', $this->lastFailure()->meta['reason']);

        $this->post('/sso/whmcs', ['token' => $this->token(7, ['exp' => $now])])->assertForbidden();
        $this->assertSame('bad_lifetime', $this->lastFailure()->meta['reason']);

        $future = $now + SsoVerifier::CLOCK_LEEWAY_SECONDS + 5;
        $this->post('/sso/whmcs', ['token' => $this->token(7, ['iat' => $future, 'exp' => $future + 60])])->assertForbidden();
        $this->assertSame('not_yet_valid', $this->lastFailure()->meta['reason']);

        $this->assertGuest();
        $this->assertSame(0, DB::table('used_nonces')->count(), 'rejected tokens must not consume a jti');
    }

    // ---- Mapping --------------------------------------------------------------------------------

    public function test_unmapped_admin_gets_403_with_an_audit_entry_and_no_auto_provisioning(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);
        $adminsBefore = Admin::query()->count();

        $this->post('/sso/whmcs', ['token' => $this->token(99)])->assertForbidden()
            ->assertHeader('Content-Security-Policy', SecurityHeaders::CSP)
            ->assertSee(route('login'), false);

        $this->assertGuest();
        $this->assertSame($adminsBefore, Admin::query()->count());
        $log = $this->lastFailure();
        $this->assertSame('unmapped', $log->meta['reason']);
        $this->assertSame(99, $log->meta['whmcs_admin_id']);
        $this->assertSame($this->inst->id, (int) $log->installation_id);
        $this->assertNull($log->admin_id);
        $this->assertSame('127.0.0.1', $log->ip);
    }

    public function test_mapping_on_another_installation_does_not_count(): void
    {
        $other = $this->makeInstallation('WHMCS-2');
        $admin = $this->makeAdmin();
        $this->map($admin, 7, $other);

        $this->post('/sso/whmcs', ['token' => $this->token(7)])->assertForbidden();
        $this->assertGuest();
        $this->assertSame('unmapped', $this->lastFailure()->meta['reason']);
    }

    public function test_disabled_admin_is_rejected(): void
    {
        $admin = $this->makeAdmin(attrs: ['status' => Admin::STATUS_DISABLED]);
        $this->map($admin, 7);

        $this->post('/sso/whmcs', ['token' => $this->token(7)])->assertForbidden();
        $this->assertGuest();
        $log = $this->lastFailure();
        $this->assertSame('admin_disabled', $log->meta['reason']);
        $this->assertSame($admin->id, (int) $log->admin_id);
    }

    // ---- Signature and installation -------------------------------------------------------------

    public function test_bad_signature_tampered_payload_and_garbage_are_rejected(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);

        $this->post('/sso/whmcs', ['token' => $this->token(7, secret: str_repeat('ef', 32))])->assertForbidden();
        $this->assertSame('bad_signature', $this->lastFailure()->meta['reason']);
        $this->assertArrayNotHasKey('whmcs_admin_id', $this->lastFailure()->meta);

        // Swap the payload for one claiming another admin, keeping the original signature.
        [$v, , $sig] = explode('.', $this->token(7));
        [, $payload8] = explode('.', $this->token(8));
        $this->post('/sso/whmcs', ['token' => "$v.$payload8.$sig"])->assertForbidden();
        $this->assertSame('bad_signature', $this->lastFailure()->meta['reason']);

        foreach (['', 'garbage', 'v2.abc.'.str_repeat('0', 64), str_repeat('a', 2000)] as $bad) {
            $this->post('/sso/whmcs', ['token' => $bad])->assertForbidden();
            $this->assertSame('malformed', $this->lastFailure()->meta['reason']);
        }
        $this->post('/sso/whmcs', ['token' => ['array']])->assertForbidden();

        $this->assertGuest();
        $this->assertSame(0, DB::table('used_nonces')->count());
    }

    public function test_unknown_disabled_or_unconfigured_installation_is_rejected(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);

        $this->post('/sso/whmcs', ['token' => $this->token(7, ['iss' => '01JFZZZZZZZZZZZZZZZZZZZZZZ'])])->assertForbidden();
        $this->assertSame('unknown_installation', $this->lastFailure()->meta['reason']);

        $this->inst->forceFill(['status' => 'disabled'])->save();
        $this->post('/sso/whmcs', ['token' => $this->token(7)])->assertForbidden();
        $this->assertSame('installation_disabled', $this->lastFailure()->meta['reason']);

        $this->inst->forceFill(['status' => 'active', 'sso_secret_enc' => null])->save();
        $this->post('/sso/whmcs', ['token' => $this->token(7)])->assertForbidden();
        $this->assertSame('sso_not_configured', $this->lastFailure()->meta['reason']);

        $this->assertGuest();
    }

    public function test_token_is_never_written_to_the_audit_log(): void
    {
        $admin = $this->makeAdmin();
        $this->map($admin, 7);
        $token = $this->token(7);
        $this->post('/sso/whmcs', ['token' => $token]);
        $this->post('/sso/whmcs', ['token' => $token]);

        [, $payload, $sig] = explode('.', $token);
        foreach (AuditLog::query()->get() as $log) {
            $json = json_encode($log->meta);
            $this->assertStringNotContainsString($sig, (string) $json);
            $this->assertStringNotContainsString($payload, (string) $json);
        }
    }
}
