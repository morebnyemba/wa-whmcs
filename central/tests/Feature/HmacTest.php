<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Integrations\HmacSigner;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use App\Http\Middleware\VerifyInstallationSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-05: HMAC API authentication, heartbeat/status/stats, installation settings and secret rotation. */
class HmacTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private Installation $inst;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $created = app(InstallationRegistry::class)->create('WHMCS-1', 'https://billing.example.test');
        $this->inst = $created['installation'];
        $this->secret = $created['signing_secret'];
    }

    // --- signer -------------------------------------------------------------------------------------

    public function test_canonical_string_matches_the_documented_format(): void
    {
        $canonical = HmacSigner::canonical('1700000000', str_repeat('a', 32), 'post', '/api/v1/events?x=1', '{"a":1}');

        $this->assertSame(
            "1700000000\n".str_repeat('a', 32)."\nPOST\n/api/v1/events\n".hash('sha256', '{"a":1}'),
            $canonical,
        );
        $this->assertSame(
            hash_hmac('sha256', $canonical, 'k'),
            HmacSigner::sign('k', '1700000000', str_repeat('a', 32), 'POST', 'api/v1/events', '{"a":1}'),
        );
        $sig = HmacSigner::sign('k', '1', str_repeat('b', 32), 'GET', '/x', '');
        $this->assertTrue(HmacSigner::verify('k', strtoupper($sig), '1', str_repeat('b', 32), 'GET', '/x', ''));
        $this->assertFalse(HmacSigner::verify('other', $sig, '1', str_repeat('b', 32), 'GET', '/x', ''));
        $this->assertFalse(HmacSigner::verify('', $sig, '1', str_repeat('b', 32), 'GET', '/x', ''));
    }

    // --- authentication -----------------------------------------------------------------------------

    public function test_valid_signature_passes(): void
    {
        $this->signed('GET', '/api/v1/status')
            ->assertOk()
            ->assertJsonPath('installation.public_id', $this->inst->public_id)
            ->assertJsonPath('installation.name', 'WHMCS-1');
    }

    public function test_wrong_secret_is_rejected_as_invalid_signature(): void
    {
        $this->signed('GET', '/api/v1/status', secret: 'not-the-secret')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'invalid_signature')
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
    }

    public function test_tampered_body_or_path_is_rejected(): void
    {
        $headers = HmacSigner::headers($this->inst->public_id, $this->secret, 'POST', '/api/v1/heartbeat', '{"outbox_backlog":1}');
        $this->send('POST', '/api/v1/heartbeat', $headers, '{"outbox_backlog":999}')
            ->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');

        $headers = HmacSigner::headers($this->inst->public_id, $this->secret, 'GET', '/api/v1/stats');
        $this->send('GET', '/api/v1/status', $headers)
            ->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
    }

    public function test_missing_headers_or_malformed_nonce_are_rejected(): void
    {
        $this->send('GET', '/api/v1/status', [])
            ->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');

        $this->signed('GET', '/api/v1/status', nonce: 'not-hex-'.str_repeat('z', 24))
            ->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
    }

    public function test_stale_timestamp_is_rejected_with_server_time(): void
    {
        $this->signed('GET', '/api/v1/status', timestamp: now()->getTimestamp() - 301)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'stale_timestamp')
            ->assertJsonStructure(['error' => ['server_time']]);

        $this->signed('GET', '/api/v1/status', timestamp: now()->getTimestamp() + 400)
            ->assertStatus(401)->assertJsonPath('error.code', 'stale_timestamp');

        $this->signed('GET', '/api/v1/status', timestamp: now()->getTimestamp() - 290)->assertOk();
    }

    public function test_reused_nonce_is_rejected(): void
    {
        $nonce = bin2hex(random_bytes(16));
        $this->signed('GET', '/api/v1/status', nonce: $nonce)->assertOk();

        $this->signed('GET', '/api/v1/status', nonce: $nonce)
            ->assertStatus(401)->assertJsonPath('error.code', 'nonce_reused');

        // A forged request never burns a nonce.
        $fresh = bin2hex(random_bytes(16));
        $this->signed('GET', '/api/v1/status', secret: 'forged', nonce: $fresh)->assertStatus(401);
        $this->signed('GET', '/api/v1/status', nonce: $fresh)->assertOk();
    }

    public function test_expired_nonce_rows_do_not_block_and_are_prunable(): void
    {
        $registry = app(InstallationRegistry::class);
        $nonce = bin2hex(random_bytes(16));
        $this->assertTrue($registry->consumeNonce($this->inst, $nonce));
        $this->assertFalse($registry->consumeNonce($this->inst, $nonce));

        $this->travel(HmacSigner::NONCE_TTL_SECONDS + 1)->seconds();
        $this->assertSame(1, $registry->pruneExpiredNonces());
        $this->assertTrue($registry->consumeNonce($this->inst, $nonce));
    }

    public function test_unknown_installation_is_rejected(): void
    {
        $headers = HmacSigner::headers('01JZZZZZZZZZZZZZZZZZZZZZZZ', $this->secret, 'GET', '/api/v1/status');
        $this->send('GET', '/api/v1/status', $headers)
            ->assertStatus(401)->assertJsonPath('error.code', 'unknown_installation');
    }

    public function test_the_four_rejections_have_distinct_codes(): void
    {
        $nonce = bin2hex(random_bytes(16));
        $this->signed('GET', '/api/v1/status', nonce: $nonce)->assertOk();

        $codes = [
            $this->signed('GET', '/api/v1/status', secret: 'wrong')->json('error.code'),
            $this->signed('GET', '/api/v1/status', timestamp: now()->getTimestamp() - 1000)->json('error.code'),
            $this->signed('GET', '/api/v1/status', nonce: $nonce)->json('error.code'),
            $this->send('GET', '/api/v1/status', HmacSigner::headers('nope', $this->secret, 'GET', '/api/v1/status'))->json('error.code'),
        ];

        $this->assertSame(['invalid_signature', 'stale_timestamp', 'nonce_reused', 'unknown_installation'], $codes);
    }

    public function test_disabled_installation_is_refused_only_after_a_valid_signature(): void
    {
        $this->inst->forceFill(['status' => 'disabled'])->save();

        $this->signed('GET', '/api/v1/status', secret: 'wrong')
            ->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
        $this->signed('GET', '/api/v1/status')
            ->assertStatus(403)->assertJsonPath('error.code', 'installation_disabled');
    }

    public function test_oversized_body_is_refused(): void
    {
        $body = str_repeat('x', VerifyInstallationSignature::MAX_BYTES + 1);
        $this->signed('POST', '/api/v1/heartbeat', body: $body)
            ->assertStatus(413)->assertJsonPath('error.code', 'payload_too_large');
    }

    public function test_requests_are_throttled_per_installation(): void
    {
        $key = 'wagw-api:'.$this->inst->id;
        for ($i = 0; $i < VerifyInstallationSignature::PER_MINUTE; $i++) {
            RateLimiter::hit($key, 60);
        }

        $this->signed('GET', '/api/v1/status')
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'throttled')
            ->assertHeader('Retry-After');

        $other = app(InstallationRegistry::class)->create('WHMCS-2', 'https://two.example.test');
        $this->signed('GET', '/api/v1/status', publicId: $other['installation']->public_id, secret: $other['signing_secret'])
            ->assertOk();
    }

    // --- rotation -----------------------------------------------------------------------------------

    public function test_previous_secret_works_for_24_hours_after_rotation(): void
    {
        $old = $this->secret;
        $new = app(InstallationRegistry::class)->rotateSecret($this->inst);
        $this->assertNotSame($old, $new);
        $this->assertSame(64, strlen($new));

        $this->signed('GET', '/api/v1/status', secret: $new)->assertOk();
        $this->signed('GET', '/api/v1/status', secret: $old)->assertOk();

        $this->travel(23)->hours();
        $this->signed('GET', '/api/v1/status', secret: $old)->assertOk();

        $this->travel(1)->hours();
        $this->travel(1)->seconds();
        $this->signed('GET', '/api/v1/status', secret: $old)
            ->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
        $this->signed('GET', '/api/v1/status', secret: $new)->assertOk();
    }

    public function test_rotation_from_settings_shows_the_new_secret_once_and_audits(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)
            ->post(route('settings.installations.rotate', $this->inst))
            ->assertOk()
            ->assertHeader('Cache-Control')
            ->assertSee('shown only once');

        $this->inst->refresh();
        $newSecret = $this->inst->signing_secret_enc;
        $this->assertNotSame($this->secret, $newSecret);
        $response->assertSee($newSecret);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertTrue($this->inst->prev_secret_expires_at->between(now()->addHours(24)->subMinute(), now()->addHours(24)->addMinute()));

        // Not shown again, and not stored in plain text.
        $this->actingAs($admin)->get(route('settings.installations'))
            ->assertOk()
            ->assertDontSee($newSecret)
            ->assertDontSee($this->secret)
            ->assertDontSee('shown only once');
        $raw = DB::table('installations')->where('id', $this->inst->id)->first();
        $this->assertStringNotContainsString($newSecret, $raw->signing_secret_enc);
        $this->assertStringNotContainsString($this->secret, (string) $raw->signing_secret_prev_enc);

        $log = AuditLog::query()->where('action', 'secret_rotated')->firstOrFail();
        $this->assertSame($admin->id, $log->admin_id);
        $this->assertSame($this->inst->id, $log->installation_id);
        $this->assertStringNotContainsString($newSecret, json_encode($log->meta));
    }

    // --- status, heartbeat, stats -------------------------------------------------------------------

    public function test_status_reports_clock_skew(): void
    {
        $this->signed('GET', '/api/v1/status', timestamp: now()->getTimestamp() - 120)
            ->assertOk()
            ->assertJsonPath('clock_skew_warning', true)
            ->assertJsonPath('clock_skew_max_seconds', 300)
            ->assertJson(fn ($json) => $json
                ->where('clock_skew_seconds', fn ($skew) => $skew <= -119 && $skew >= -122)
                ->has('server_time')->has('server_time_iso')->has('client_time')->etc());

        $this->signed('GET', '/api/v1/status')
            ->assertOk()
            ->assertJsonPath('clock_skew_warning', false);
    }

    public function test_heartbeat_records_version_and_backlog(): void
    {
        $this->signed('POST', '/api/v1/heartbeat', body: json_encode(['addon_version' => '1.2.3', 'outbox_backlog' => 17]))
            ->assertOk()->assertJsonPath('ok', true);

        $this->inst->refresh();
        $this->assertSame('1.2.3', $this->inst->addon_version);
        $this->assertSame(17, $this->inst->outbox_backlog);
        $this->assertNotNull($this->inst->last_heartbeat_at);

        $this->signed('POST', '/api/v1/heartbeat', body: json_encode(['outbox_backlog' => -1]))
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        // Fields left out keep their stored value.
        $this->signed('POST', '/api/v1/heartbeat', body: json_encode(['outbox_backlog' => 3]))->assertOk();
        $this->inst->refresh();
        $this->assertSame('1.2.3', $this->inst->addon_version);
        $this->assertSame(3, $this->inst->outbox_backlog);
    }

    public function test_stats_count_cross_installation_threads_as_unread_not_unmatched(): void
    {
        $number = $this->makeSharedNumber();
        $other = app(InstallationRegistry::class)->create('WHMCS-2', 'https://two.example.test')['installation'];

        // ADR-007: the contact is a client of both installations, so installation_id stays NULL.
        $this->makeClient($this->inst, 1, '+263771234123');
        $this->makeClient($other, 1, '+263771234123');
        $shared = $this->makeConversation(null, $number);
        $shared->waContact->forceFill(['wa_id' => '263771234123'])->save();
        $shared->forceFill(['match_status' => 'ambiguous', 'unread_count' => 2])->save();

        // A NULL thread that involves only the other installation (an outbound message of WHMCS-2).
        $onlyOther = $this->makeConversation(null, $number);
        $onlyOther->forceFill(['match_status' => 'matched', 'unread_count' => 5])->save();
        $onlyOther->installation_id = $other->id;
        $this->makeOutboundMessage($onlyOther);
        $onlyOther->installation_id = null;

        $this->makeConversation(null, $number)->forceFill(['unread_count' => 1])->save(); // unmatched

        $this->signed('GET', '/api/v1/stats')
            ->assertOk()
            ->assertJsonPath('unread_conversations', 1)
            ->assertJsonPath('unread_messages', 2)
            ->assertJsonPath('shared_unread_conversations', 1)
            ->assertJsonPath('unmatched_conversations', 1)
            ->assertJsonPath('unmatched_unread_conversations', 1);

        $otherSecret = app(InstallationRegistry::class)->validSecrets($other)[0];
        $this->signed('GET', '/api/v1/stats', secret: $otherSecret, publicId: $other->public_id)
            ->assertOk()
            ->assertJsonPath('unread_conversations', 2)
            ->assertJsonPath('unread_messages', 7)
            ->assertJsonPath('shared_unread_conversations', 2);
    }

    public function test_stats_count_unread_and_unmatched_for_the_installation(): void
    {
        $number = $this->makeSharedNumber();
        $other = app(InstallationRegistry::class)->create('WHMCS-2', 'https://two.example.test')['installation'];

        $this->makeConversation($this->inst, $number)->forceFill(['unread_count' => 3])->save();
        $this->makeConversation($this->inst, $number)->forceFill(['unread_count' => 2])->save();
        $this->makeConversation($this->inst, $number); // read
        $this->makeConversation($this->inst, $number)->forceFill(['unread_count' => 9, 'archived_at' => now()])->save();
        $this->makeConversation($other, $number)->forceFill(['unread_count' => 4])->save();
        $this->makeConversation(null, $number)->forceFill(['unread_count' => 1])->save();
        $this->makeConversation(null, $number);

        $this->signed('GET', '/api/v1/stats')
            ->assertOk()
            ->assertJsonPath('unread_conversations', 2)
            ->assertJsonPath('unread_messages', 5)
            ->assertJsonPath('unmatched_conversations', 2)
            ->assertJsonPath('unmatched_unread_conversations', 1)
            ->assertJsonPath('inbox_url', url('/inbox'));
    }

    // --- settings -----------------------------------------------------------------------------------

    public function test_settings_are_super_admin_only(): void
    {
        $this->get('/settings/installations')->assertRedirect('/login');

        $agent = $this->admin('agent');
        $this->actingAs($agent)->get('/settings/installations')->assertForbidden();
        $this->actingAs($agent)->post(route('settings.installations.rotate', $this->inst))->assertForbidden();
        $this->assertNull($this->inst->refresh()->prev_secret_expires_at);
    }

    public function test_super_admin_creates_an_installation_and_sees_its_secrets_once(): void
    {
        $admin = $this->admin();
        $number = $this->makeSharedNumber();

        $response = $this->actingAs($admin)->post(route('settings.installations.store'), [
            'name' => 'WHMCS-2', 'whmcs_base_url' => 'https://two.example.test/',
        ])->assertOk()->assertSee('shown only once');

        $created = Installation::query()->where('name', 'WHMCS-2')->firstOrFail();
        $this->assertSame('https://two.example.test', $created->whmcs_base_url);
        $response->assertSee($created->signing_secret_enc)->assertSee($created->sso_secret_enc)->assertSee($created->public_id);
        $this->assertNotSame($created->signing_secret_enc, $created->sso_secret_enc);

        $this->actingAs($admin)->get(route('settings.installations'))
            ->assertOk()
            ->assertSee('WHMCS-2')
            ->assertSee($number->phone_number_id)
            ->assertSee('shared (all installations)')
            ->assertDontSee($created->signing_secret_enc)
            ->assertDontSee($created->sso_secret_enc)
            ->assertDontSee('<script', false)
            ->assertDontSee('style="', false);

        $this->actingAs($admin)->post(route('settings.installations.store'), [
            'name' => 'Plain', 'whmcs_base_url' => 'http://insecure.example.test',
        ])->assertSessionHasErrors('whmcs_base_url');
    }

    public function test_update_keeps_write_only_credentials_when_left_empty(): void
    {
        $admin = $this->admin();
        $route = route('settings.installations.update', $this->inst);

        $this->actingAs($admin)->post($route, [
            'name' => 'Renamed', 'whmcs_base_url' => 'https://billing.example.test', 'status' => 'active',
            'whmcs_api_identifier' => 'ident-1', 'whmcs_api_secret' => 'api-secret-1',
        ])->assertRedirect(route('settings.installations'));

        $this->actingAs($admin)->post($route, [
            'name' => 'Renamed', 'whmcs_base_url' => 'https://billing.example.test', 'status' => 'disabled',
            'whmcs_api_identifier' => '', 'whmcs_api_secret' => '',
        ])->assertRedirect(route('settings.installations'));

        $this->inst->refresh();
        $this->assertSame('Renamed', $this->inst->name);
        $this->assertSame('disabled', $this->inst->status);
        $this->assertSame('ident-1', $this->inst->whmcs_api_identifier_enc);
        $this->assertSame('api-secret-1', $this->inst->whmcs_api_secret_enc);

        $this->actingAs($admin)->get(route('settings.installations'))
            ->assertOk()->assertDontSee('api-secret-1')->assertDontSee('ident-1');
    }

    // --- helpers ------------------------------------------------------------------------------------

    private function signed(
        string $method,
        string $path,
        string $body = '',
        ?string $secret = null,
        ?int $timestamp = null,
        ?string $nonce = null,
        ?string $publicId = null,
    ): TestResponse {
        $headers = HmacSigner::headers(
            $publicId ?? $this->inst->public_id,
            $secret ?? $this->secret,
            $method,
            $path,
            $body,
            $timestamp,
            $nonce,
        );

        return $this->send($method, $path, $headers, $body);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $path, array $headers, string $body = ''): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call($method, $path, [], [], [], $server, $body);
    }

    private function admin(string $role = 'super_admin'): Admin
    {
        return Admin::create([
            'email' => $role.'@example.test', 'name' => ucfirst($role), 'role' => $role, 'status' => 'active',
        ]);
    }
}
