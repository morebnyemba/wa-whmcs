<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Admin\AdminAccounts;
use App\Domain\Admin\ConversationPolicy;
use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditLog;
use App\Domain\Conversations\Conversation;
use App\Http\Middleware\SecurityHeaders;
use App\Support\ConnectionInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-04 (FR-15, §9.1, ADR-007, ADR-009): admin login, roles, installation scoping and audit. */
class AuthTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery';

    private function makeAdmin(string $role = Admin::ROLE_AGENT, array $installationIds = [], array $attrs = []): Admin
    {
        $admin = Admin::create(array_merge([
            'email' => $role.random_int(1000, 99999).'@example.test',
            'name' => ucfirst($role),
            'password_hash' => self::PASSWORD,
            'role' => $role,
            'status' => Admin::STATUS_ACTIVE,
        ], $attrs));
        $admin->installations()->sync($installationIds);

        return $admin->fresh();
    }

    // ---- Login -----------------------------------------------------------------------------------

    public function test_login_page_renders_without_inline_scripts_or_styles(): void
    {
        $html = $this->get('/login')->assertOk()
            ->assertHeader('Content-Security-Policy', SecurityHeaders::CSP)
            ->assertSee('/assets/auth.css', false)
            ->getContent();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('style="', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertFileExists(public_path('assets/auth.css'));
    }

    public function test_login_page_says_staff_only_and_shows_the_visitors_own_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '197.221.10.20'])
            ->get('/login', ['X-Forwarded-For' => '6.6.6.6'])->assertOk()
            ->assertSee('Authorized staff only')->assertSee('We are tracking your connection')
            ->assertSee('197.221.10.20')->assertDontSee('6.6.6.6')
            ->assertSee('data-network-url="/login/network"', false);
    }

    public function test_network_name_is_looked_up_once_cleaned_and_audited_with_the_sign_in(): void
    {
        $lookup = $this->fakeReverseDns(['197.221.10.20' => 'Host-20.ISP.example.', '197.221.10.21' => '<b>x</b>.example']);
        $admin = $this->makeAdmin();
        $this->withServerVariables(['REMOTE_ADDR' => '197.221.10.20']);

        $this->post('/login', ['email' => $admin->email, 'password' => 'wrong-password']);
        $this->assertSame([], $lookup->asked, 'signing in never waits on DNS');

        $response = $this->get('/login/network')->assertOk()->assertExactJson(['network' => 'host-20.isp.example']);
        $this->assertSame([], $response->headers->getCookies());
        $this->get('/login/network')->assertOk();
        $this->assertSame(['197.221.10.20'], $lookup->asked);

        $this->post('/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect('/');
        $log = AuditLog::query()->where('action', 'login')->sole();
        $this->assertSame('host-20.isp.example', $log->meta['network']);
        $this->assertSame('197.221.10.20', $log->ip);

        // Unsafe names, unnamed addresses and private addresses give no name.
        foreach (['197.221.10.21', '197.221.10.22', '192.168.1.5'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->get('/login/network')->assertExactJson(['network' => null]);
        }
        $this->assertNotContains('192.168.1.5', $lookup->asked);
    }

    public function test_network_prefers_the_provider_name_and_sends_only_the_address_block(): void
    {
        $lookup = $this->fakeReverseDns(['41.220.16.77' => 'host.isp.example'], [
            '0.16.220.41.origin.asn.cymru.com' => ['64500 | 41.220.0.0/16 | ZW | afrinic | 2010-01-01', '37204 64501 | 41.220.16.0/20 | ZW | afrinic | 2010-04-16'],
            'AS37204.asn.cymru.com' => ["37204 | ZW | afrinic | 2010-04-16 | TELONE - Telone\x07 PVT, Ltd, ZW"],
            '8.b.d.0.0.b.8.4.1.0.0.2.origin6.asn.cymru.com' => [],
            '0.0.0.0.0.6.8.4.1.0.0.2.origin6.asn.cymru.com' => ['15169 | 2001:4860::/32 | US | arin | 2005-03-14'],
            'AS15169.asn.cymru.com' => ['15169 | US | arin | 2000-03-30 | GOOGLE, US'],
        ]);

        $this->assertSame('Telone PVT, Ltd', $lookup->network('41.220.16.77'));
        $this->assertSame('Telone PVT, Ltd', $lookup->knownNetwork('41.220.16.77'));
        $this->assertSame('GOOGLE', $lookup->network('2001:4860::8888'));
        $this->assertSame([], $lookup->asked, 'reverse DNS is only the fallback');
        $this->assertStringNotContainsString('77', implode(' ', $lookup->queried), 'the full address is never sent');
    }

    /**
     * @param  array<string, string>  $names
     * @param  array<string, list<string>>  $txt
     */
    private function fakeReverseDns(array $names, array $txt = []): ConnectionInfo
    {
        $fake = new class($names, $txt) extends ConnectionInfo
        {
            /** @var list<string> */
            public array $asked = [];

            /** @var list<string> */
            public array $queried = [];

            /**
             * @param  array<string, string>  $names
             * @param  array<string, list<string>>  $txt
             */
            public function __construct(private array $names, private array $txt) {}

            protected function txt(string $name): array
            {
                $this->queried[] = $name;

                return $this->txt[$name] ?? [];
            }

            protected function reverseName(string $ip): ?string
            {
                $this->asked[] = $ip;

                return $this->names[$ip] ?? $ip;
            }
        };
        $this->app->instance(ConnectionInfo::class, $fake);

        return $fake;
    }

    public function test_passwords_are_hashed_with_argon2id(): void
    {
        $admin = $this->makeAdmin();
        $raw = DB::table('admins')->where('id', $admin->id)->value('password_hash');

        $this->assertStringStartsWith('$argon2id$', $raw);
        $this->assertSame('argon2id', password_get_info($raw)['algoName']);
        $this->assertArrayNotHasKey('password_hash', $admin->toArray());
    }

    public function test_successful_login_regenerates_the_session_and_is_audited(): void
    {
        $admin = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);
        $this->startSession();
        $before = session()->getId();

        $this->post('/login', ['email' => strtoupper($admin->email), 'password' => self::PASSWORD])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($admin);
        $this->assertNotSame($before, session()->getId(), 'session id must be regenerated on login');
        $this->assertNotNull($admin->fresh()->last_login_at);

        $log = AuditLog::query()->where('action', 'login')->sole();
        $this->assertSame($admin->id, (int) $log->admin_id);
        $this->assertSame('127.0.0.1', $log->ip);
        $this->assertSame('admin', $log->subject_type);
    }

    public function test_wrong_password_unknown_email_disabled_and_sso_only_are_rejected_and_audited(): void
    {
        $active = $this->makeAdmin();
        $disabled = $this->makeAdmin(attrs: ['status' => Admin::STATUS_DISABLED]);
        $ssoOnly = $this->makeAdmin(attrs: ['password_hash' => null]);

        $this->post('/login', ['email' => $active->email, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'nobody@example.test', 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $disabled->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $ssoOnly->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->assertGuest();

        $reasons = AuditLog::query()->where('action', 'login_failed')->orderBy('id')->get()
            ->map(fn (AuditLog $l) => $l->meta['reason'])->all();
        $this->assertSame(['bad_password', 'unknown_email', 'disabled', 'no_password'], $reasons);
        $unknown = AuditLog::query()->where('action', 'login_failed')->orderBy('id')->skip(1)->first();
        $this->assertSame('n***@example.test', $unknown->meta['email'], 'emails are masked in the audit log (§14)');
        $this->assertFalse(AuditLog::query()->get()->contains(
            fn (AuditLog $l) => str_contains((string) json_encode($l->meta), $active->email),
        ), 'no unmasked emails in audit meta');
        $this->assertFalse(AuditLog::query()->get()->contains(
            fn (AuditLog $l) => str_contains(json_encode($l->meta), self::PASSWORD) || str_contains(json_encode($l->meta), 'wrong-password'),
        ), 'passwords never reach the audit log');
    }

    public function test_login_is_throttled_to_five_attempts_per_minute(): void
    {
        $admin = $this->makeAdmin();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $admin->email, 'password' => 'wrong-'.$i]);
        }
        $this->postJson('/login', ['email' => $admin->email, 'password' => self::PASSWORD])
            ->assertStatus(429)
            ->assertJsonPath('errors.email.0', fn (string $m) => str_contains($m, 'Too many'));
        $this->assertGuest();
        $this->assertSame(1, AuditLog::query()->where('action', 'login_locked')->count());

        $this->travel(61)->seconds();
        $this->post('/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_account_locks_after_ten_failures_across_ips(): void
    {
        $admin = $this->makeAdmin();

        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])
                ->post('/login', ['email' => $admin->email, 'password' => 'wrong']);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->postJson('/login', ['email' => $admin->email, 'password' => self::PASSWORD])
            ->assertStatus(429);
        $this->assertGuest();
        $this->assertSame('lockout', AuditLog::query()->where('action', 'login_locked')->sole()->meta['reason']);
    }

    public function test_logout_invalidates_the_session_and_is_audited(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->post('/logout')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame(1, AuditLog::query()->where('action', 'logout')->where('admin_id', $admin->id)->count());
    }

    public function test_a_disabled_admin_loses_an_open_session(): void
    {
        $admin = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);
        $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);
        $this->actingAs($admin)->get('/settings/admins')->assertOk();

        $admin->forceFill(['status' => Admin::STATUS_DISABLED])->save();

        $this->get('/settings/admins')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_session_cookie_settings_follow_the_security_section(): void
    {
        $this->assertStringContainsString("env('SESSION_LIFETIME', 480)", (string) file_get_contents(config_path('session.php')), '8 h idle timeout');
        $this->assertStringContainsString('SESSION_LIFETIME=480', (string) file_get_contents(base_path('.env.example')));
        $this->assertTrue(config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));
        $this->assertSame('admins', config('auth.guards.web.provider'));
        $this->assertSame(Admin::class, config('auth.providers.admins.model'));
        $this->assertSame('argon2id', config('hashing.driver'));
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/settings/admins')->assertRedirect('/login');
    }

    // ---- Roles and scoping ----------------------------------------------------------------------

    public function test_visible_installation_ids_by_role(): void
    {
        $one = $this->makeInstallation('WHMCS-1');
        $two = $this->makeInstallation('WHMCS-2');

        $super = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);
        $agent1 = $this->makeAdmin(Admin::ROLE_AGENT, [$one->id]);
        $agentBoth = $this->makeAdmin(Admin::ROLE_AGENT, [$one->id, $two->id]);
        $agentNone = $this->makeAdmin(Admin::ROLE_AGENT);
        $disabled = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN, attrs: ['status' => Admin::STATUS_DISABLED]);

        $this->assertSame([$one->id, $two->id], $super->visibleInstallationIds());
        $this->assertSame([$one->id], $agent1->visibleInstallationIds());
        $this->assertSame([$one->id, $two->id], $agentBoth->visibleInstallationIds());
        $this->assertSame([], $agentNone->visibleInstallationIds());
        $this->assertSame([], $disabled->visibleInstallationIds());

        $this->assertTrue($super->canSeeAllInstallations());
        $this->assertTrue($agentBoth->canSeeAllInstallations());
        $this->assertFalse($agent1->canSeeAllInstallations());
        $this->assertFalse($disabled->canSeeAllInstallations());
    }

    public function test_conversation_policy_scopes_by_installation(): void
    {
        $one = $this->makeInstallation('WHMCS-1');
        $two = $this->makeInstallation('WHMCS-2');
        $number = $this->makeSharedNumber();
        $conv1 = $this->makeConversation($one, $number);
        $conv2 = $this->makeConversation($two, $number);
        $client2 = $this->makeClient($two, 7, '+263770000007');
        $client1 = $this->makeClient($one, 8, '+263770000008');

        $super = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);
        $agent1 = $this->makeAdmin(Admin::ROLE_AGENT, [$one->id]);

        foreach (['view', 'reply', 'archive', 'retry', 'link'] as $ability) {
            $this->assertTrue(Gate::forUser($agent1)->allows($ability, $conv1), "agent1 $ability conv1");
            $this->assertFalse(Gate::forUser($agent1)->allows($ability, $conv2), "agent1 $ability conv2");
            $this->assertTrue(Gate::forUser($super)->allows($ability, $conv2), "super $ability conv2");
        }

        $this->assertTrue(Gate::forUser($agent1)->allows('link', [$conv1, $client1]));
        $this->assertFalse(Gate::forUser($agent1)->allows('link', [$conv1, $client2]), 'link target in an invisible installation');

        $listed = ConversationPolicy::scopeVisible(Conversation::query(), $agent1)->pluck('id')->all();
        $this->assertSame([$conv1->id], $listed);
        $this->assertCount(2, ConversationPolicy::scopeVisible(Conversation::query(), $super)->get());
    }

    public function test_shared_number_null_conversations_follow_adr_007(): void
    {
        $one = $this->makeInstallation('WHMCS-1');
        $two = $this->makeInstallation('WHMCS-2');
        $number = $this->makeSharedNumber();

        $unmatched = $this->makeConversation(null, $number);

        $cross = $this->makeConversation(null, $number);
        $cross->update(['match_status' => 'matched']);
        $phone = '+'.$cross->waContact->wa_id;
        $this->makeClient($one, 11, $phone);
        $this->makeClient($two, 12, $phone);

        $super = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);
        $agent1 = $this->makeAdmin(Admin::ROLE_AGENT, [$one->id]);
        $agentBoth = $this->makeAdmin(Admin::ROLE_AGENT, [$one->id, $two->id]);

        $this->assertSame([$one->id, $two->id], ConversationPolicy::involvedInstallationIds($cross));
        $this->assertSame([], ConversationPolicy::involvedInstallationIds($unmatched));

        $this->assertTrue(Gate::forUser($super)->allows('view', $unmatched));
        $this->assertTrue(Gate::forUser($agentBoth)->allows('view', $unmatched));
        $this->assertFalse(Gate::forUser($agent1)->allows('view', $unmatched), 'unmatched: all-installation admins only');

        $this->assertTrue(Gate::forUser($super)->allows('view', $cross));
        $this->assertTrue(Gate::forUser($agentBoth)->allows('reply', $cross));
        $this->assertFalse(Gate::forUser($agent1)->allows('view', $cross), 'cross-installation thread hidden from single-installation agents');

        // A NULL thread carrying an installation-2 message is hidden from an installation-1 agent even without a client match.
        $third = $this->makeInstallation('WHMCS-3');
        $agent12 = $this->makeAdmin(Admin::ROLE_AGENT, [$one->id, $two->id]);
        $onlyOne = $this->makeConversation(null, $number);
        $onlyOne->update(['match_status' => 'matched']);
        $this->makeClient($one, 13, '+'.$onlyOne->waContact->wa_id);
        $this->makeOutboundMessage($onlyOne)->forceFill(['installation_id' => $two->id])->save();
        $this->assertSame([$one->id, $two->id], ConversationPolicy::involvedInstallationIds($onlyOne));
        $this->assertTrue(Gate::forUser($agent12)->allows('view', $onlyOne), 'agent sees every involved installation');
        $this->assertFalse(Gate::forUser($agent12)->allows('view', $unmatched), 'not all installations once a third exists');
        $this->assertFalse(Gate::forUser($agent1)->allows('view', $onlyOne));
        $this->assertNotNull($third);
    }

    public function test_disabled_admins_are_denied_everything(): void
    {
        $one = $this->makeInstallation();
        $conv = $this->makeConversation($one);
        $admin = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN, attrs: ['status' => Admin::STATUS_DISABLED]);

        $this->assertFalse(Gate::forUser($admin)->allows('view', $conv));
        $this->assertFalse(Gate::forUser($admin)->allows('manage-settings'));
    }

    // ---- Admin settings -------------------------------------------------------------------------

    public function test_only_super_admins_reach_admin_settings(): void
    {
        $one = $this->makeInstallation();
        $agent = $this->makeAdmin(Admin::ROLE_AGENT, [$one->id]);
        $super = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);

        $this->actingAs($agent)->get('/settings/admins')->assertForbidden();
        $this->actingAs($agent)->post('/settings/admins', [])->assertForbidden();
        $this->actingAs($super)->get('/settings/admins')->assertOk()
            ->assertSee($agent->email)
            ->assertDontSee('style="', false);
    }

    public function test_super_admin_creates_and_updates_an_agent_with_access_and_sso_mapping(): void
    {
        $one = $this->makeInstallation('WHMCS-1');
        $two = $this->makeInstallation('WHMCS-2');
        $super = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);

        $this->actingAs($super)->post('/settings/admins', [
            'name' => 'Agent Smith',
            'email' => 'Smith@Example.test',
            'role' => 'agent',
            'status' => 'active',
            'password' => 'a-long-enough-password',
            'installation_ids' => [$one->id],
            'sso' => [$one->id => 42, $two->id => ''],
        ])->assertRedirect('/settings/admins')->assertSessionHasNoErrors();

        $agent = Admin::query()->where('email', 'smith@example.test')->sole();
        $this->assertSame([$one->id], $agent->visibleInstallationIds());
        $this->assertTrue(Hash::check('a-long-enough-password', $agent->password_hash));
        $this->assertSame(42, (int) DB::table('admin_whmcs_identities')
            ->where(['installation_id' => $one->id, 'admin_id' => $agent->id])->value('whmcs_admin_id'));

        $log = AuditLog::query()->where('action', 'admin_saved')->sole();
        $this->assertSame($super->id, (int) $log->admin_id);
        $this->assertSame($agent->id, (int) $log->subject_id);
        $this->assertTrue($log->meta['created']);
        $this->assertArrayNotHasKey('password', $log->meta);

        // Update: grant both installations, keep the password, drop the SSO mapping.
        $this->post('/settings/admins', [
            'id' => $agent->id, 'name' => 'Agent Smith', 'email' => 'smith@example.test',
            'role' => 'agent', 'status' => 'active', 'password' => '',
            'installation_ids' => [$one->id, $two->id], 'sso' => [$one->id => ''],
        ])->assertSessionHasNoErrors();

        $agent = $agent->fresh();
        $this->assertSame([$one->id, $two->id], $agent->visibleInstallationIds());
        $this->assertTrue(Hash::check('a-long-enough-password', $agent->password_hash));
        $this->assertSame(0, DB::table('admin_whmcs_identities')->where('admin_id', $agent->id)->count());
    }

    public function test_settings_validation_short_password_duplicate_email_and_last_super_admin(): void
    {
        $super = $this->makeAdmin(Admin::ROLE_SUPER_ADMIN);

        $this->actingAs($super)->post('/settings/admins', [
            'name' => 'X', 'email' => 'x@example.test', 'role' => 'agent', 'status' => 'active', 'password' => 'short',
        ])->assertSessionHasErrors('password');

        $this->post('/settings/admins', [
            'name' => 'X', 'email' => $super->email, 'role' => 'agent', 'status' => 'active',
        ])->assertSessionHasErrors('email');

        $this->post('/settings/admins', [
            'id' => $super->id, 'name' => $super->name, 'email' => $super->email, 'role' => 'agent', 'status' => 'active',
        ])->assertSessionHasErrors('role');
        $this->assertTrue($super->fresh()->isSuperAdmin(), 'the last active super admin cannot be demoted');
    }

    public function test_an_sso_identity_cannot_be_mapped_to_two_admins(): void
    {
        $one = $this->makeInstallation();
        $accounts = app(AdminAccounts::class);
        $a = $accounts->save(['email' => 'a@example.test', 'name' => 'A'], ssoMappings: [$one->id => 5]);

        $this->expectException(ValidationException::class);
        try {
            $accounts->save(['email' => 'b@example.test', 'name' => 'B'], ssoMappings: [$one->id => 5]);
        } finally {
            $this->assertSame($a->id, (int) DB::table('admin_whmcs_identities')->value('admin_id'));
            $this->assertFalse(Admin::query()->where('email', 'b@example.test')->exists(), 'rolled back');
        }
    }

    // ---- artisan wagw:admin:create --------------------------------------------------------------

    public function test_artisan_creates_the_first_super_admin(): void
    {
        $this->artisan('wagw:admin:create', ['email' => 'Owner@Example.test', '--name' => 'Owner'])
            ->expectsQuestion('Password (min 12 characters)', 'owner-password-123')
            ->expectsQuestion('Repeat the password', 'owner-password-123')
            ->expectsOutputToContain('Created super_admin owner@example.test')
            ->assertSuccessful();

        $admin = Admin::query()->where('email', 'owner@example.test')->sole();
        $this->assertTrue($admin->isSuperAdmin());
        $this->assertStringStartsWith('$argon2id$', $admin->password_hash);
        $this->assertSame(1, AuditLog::query()->where('action', 'admin_saved')->whereNull('admin_id')->count());

        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'owner-password-123'])->assertRedirect('/');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_artisan_rejects_short_or_mismatched_passwords_and_duplicates(): void
    {
        $this->artisan('wagw:admin:create', ['email' => 'a@example.test'])
            ->expectsQuestion('Password (min 12 characters)', 'short')
            ->assertFailed();

        $this->artisan('wagw:admin:create', ['email' => 'a@example.test'])
            ->expectsQuestion('Password (min 12 characters)', 'long-enough-password')
            ->expectsQuestion('Repeat the password', 'different-password')
            ->assertFailed();
        $this->assertSame(0, Admin::query()->count());

        $this->makeAdmin(attrs: ['email' => 'taken@example.test']);
        $this->artisan('wagw:admin:create', ['email' => 'taken@example.test'])->assertFailed();

        $this->artisan('wagw:admin:create', ['email' => 'agent@example.test', '--role' => 'boss'])->assertFailed();
    }

    public function test_artisan_creates_an_agent_with_installation_access(): void
    {
        $one = $this->makeInstallation();
        $this->artisan('wagw:admin:create', ['email' => 'agent@example.test', '--role' => 'agent', '--installation' => [$one->id]])
            ->expectsQuestion('Password (min 12 characters)', 'agent-password-123')
            ->expectsQuestion('Repeat the password', 'agent-password-123')
            ->assertSuccessful();

        $this->assertSame([$one->id], Admin::query()->where('email', 'agent@example.test')->sole()->visibleInstallationIds());
    }

    // ---- Audit ----------------------------------------------------------------------------------

    public function test_audit_record_strips_secrets_and_bodies_and_takes_installation_from_subject(): void
    {
        $one = $this->makeInstallation();
        $conv = $this->makeConversation($one);
        $admin = $this->makeAdmin(Admin::ROLE_AGENT, [$one->id]);
        $this->actingAs($admin);

        $log = Audit::record('reply_sent', $conv, [
            'message_uuid' => 'abc', 'body' => 'hello there', 'token' => 'EAAG-secret',
            'nested' => ['password' => 'x', 'kept' => 1],
        ]);

        $this->assertSame($admin->id, (int) $log->admin_id);
        $this->assertSame($one->id, (int) $log->installation_id);
        $this->assertSame('conversation', $log->subject_type);
        $this->assertSame($conv->id, (int) $log->subject_id);
        $this->assertSame(['message_uuid' => 'abc', 'nested' => ['kept' => 1]], $log->fresh()->meta);
        $this->assertNotNull($log->created_at);
    }
}
