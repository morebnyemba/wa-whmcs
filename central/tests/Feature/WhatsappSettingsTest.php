<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Settings\AppSetting;
use App\Domain\Settings\MetaSettings;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** ADR-013: Meta credentials in Settings > WhatsApp: encrypted, write-only, .env fallback, audited; numbers. */
class WhatsappSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'EAAGtesttoken1234567890abcdefXYZ';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_only_super_admins_can_open_or_change_it(): void
    {
        $this->get('/settings/whatsapp')->assertRedirect('/login');
        $agent = $this->admin('agent');
        $this->actingAs($agent)->get('/settings/whatsapp')->assertForbidden();
        $this->actingAs($agent)->post('/settings/whatsapp', ['access_token' => self::TOKEN])->assertForbidden();
        $this->assertSame(0, AppSetting::query()->count());
    }

    public function test_saved_values_are_encrypted_applied_and_never_sent_back(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/settings/whatsapp', [
            'access_token' => self::TOKEN, 'app_secret' => 'abcdef0123456789abcdef0123456789', 'waba_id' => '100000000000001',
        ])->assertRedirect(route('settings.whatsapp'));

        $row = AppSetting::query()->find('meta.access_token');
        $this->assertNotNull($row);
        $this->assertStringNotContainsString(self::TOKEN, $row->getRawOriginal('value'));
        $this->assertSame(self::TOKEN, Crypt::decryptString($row->getRawOriginal('value')));
        $this->assertSame(self::TOKEN, config('wagw.meta.access_token'));

        // A fresh boot applies the stored values over .env.
        config(['wagw.meta.access_token' => 'from-env-value-0000000000']);
        MetaSettings::applyToConfig();
        $this->assertSame(self::TOKEN, config('wagw.meta.access_token'));

        $this->actingAs($admin)->get('/settings/whatsapp')->assertOk()
            ->assertDontSee(self::TOKEN)->assertDontSee('abcdef0123456789abcdef0123456789')
            ->assertSee('100000000000001') // the account ID is not a secret
            ->assertHeader('Cache-Control', 'no-store, private');

        $audit = AuditLog::query()->where('action', 'meta_settings_updated')->latest('id')->first();
        $this->assertSame(['access_token', 'app_secret', 'waba_id'], $audit->meta['changed']);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($audit->meta));
    }

    public function test_empty_fields_keep_values_and_clear_falls_back_to_env(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/settings/whatsapp', ['access_token' => self::TOKEN]);
        $this->actingAs($admin)->post('/settings/whatsapp', ['access_token' => ''])->assertSessionHas('status');
        $this->assertSame(self::TOKEN, config('wagw.meta.access_token'));

        $this->actingAs($admin)->post('/settings/whatsapp', ['clear_access_token' => '1']);
        $this->assertNull(AppSetting::query()->find('meta.access_token'));
        $this->assertNotSame(self::TOKEN, config('wagw.meta.access_token'));
    }

    public function test_invalid_values_are_rejected(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/settings/whatsapp', ['access_token' => 'has spaces in it but is long enough', 'waba_id' => 'abc'])
            ->assertSessionHasErrors(['access_token', 'waba_id']);
        $this->assertSame(0, AppSetting::query()->count());
    }

    public function test_a_new_verify_token_is_shown_once_and_stored(): void
    {
        $admin = $this->admin();
        $html = $this->actingAs($admin)->post('/settings/whatsapp/verify-token')->assertOk()->assertSee('shown only once')->getContent();
        $token = (string) config('wagw.meta.verify_token');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $token);
        $this->assertStringContainsString($token, $html);
        $this->actingAs($admin)->get('/settings/whatsapp')->assertDontSee($token);
    }

    public function test_connection_test_lists_numbers_and_a_number_can_be_added(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/settings/whatsapp', ['access_token' => self::TOKEN, 'waba_id' => '100000000000001']);
        $fake = (new FakeGateway)->setPhoneNumbers('100000000000001', [
            ['id' => '200000000000001', 'display_phone_number' => '+263 77 000 0000', 'verified_name' => 'Slyker Support', 'quality_rating' => 'GREEN'],
        ]);
        $this->app->instance(WhatsAppGateway::class, $fake);

        $this->actingAs($admin)->post('/settings/whatsapp/test')->assertOk()
            ->assertSee('Connected to Meta')->assertSee('+263 77 000 0000')->assertSee('Slyker Support');

        $this->actingAs($admin)->post('/settings/whatsapp/numbers', ['phone_number_id' => '200000000000001'])
            ->assertRedirect(route('settings.whatsapp'));
        $number = WhatsappNumber::query()->where('phone_number_id', '200000000000001')->first();
        $this->assertNotNull($number);
        $this->assertNull($number->installation_id);
        $this->assertSame('Slyker Support', $number->label);

        $this->actingAs($admin)->post('/settings/whatsapp/numbers', ['phone_number_id' => '999999'])
            ->assertSessionHasErrors('phone_number_id');
    }

    public function test_connection_test_explains_missing_credentials(): void
    {
        config(['wagw.meta.access_token' => null, 'wagw.meta.waba_id' => null]);
        $this->actingAs($this->admin())->post('/settings/whatsapp/test')->assertOk()
            ->assertSee('Enter the access token and the WhatsApp Business Account ID first.');
    }

    public function test_subscription_check_and_subscribe_this_app(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/settings/whatsapp', ['access_token' => self::TOKEN, 'waba_id' => '100000000000001']);
        $this->app->instance(WhatsAppGateway::class, new FakeGateway);

        $this->actingAs($admin)->post('/settings/whatsapp/subscription')->assertOk()->assertSee('No app is subscribed');
        $this->actingAs($admin)->post('/settings/whatsapp/subscribe')->assertOk()
            ->assertSee('This app is now subscribed')->assertSee('Subscribed: WhatsApp Gateway.');
        $this->assertSame(1, AuditLog::query()->where('action', 'meta_app_subscribed')->count());
    }

    public function test_a_number_is_registered_with_its_pin_which_is_never_stored(): void
    {
        $admin = $this->admin();
        $fake = (new FakeGateway)->setPhoneNumbers('100000000000001', [['id' => '200000000000001', 'display_phone_number' => '+263 77 000 0000']]);
        $this->app->instance(WhatsAppGateway::class, $fake);
        $number = WhatsappNumber::query()->create(['phone_number_id' => '200000000000001', 'display_phone_number' => '+263 77 000 0000',
            'waba_id' => '100000000000001', 'label' => 'Support', 'status' => 'active']);

        $this->actingAs($admin)->post('/settings/whatsapp/numbers/'.$number->id.'/register', ['pin' => '12a'])->assertOk()->assertSee('The PIN is 6 digits.');
        $this->assertSame([], $fake->registered);

        $this->actingAs($admin)->post('/settings/whatsapp/numbers/'.$number->id.'/register', ['pin' => '482913'])->assertOk()
            ->assertSee('is registered with the Cloud API');
        $this->assertSame(['200000000000001' => '482913'], $fake->registered);
        $audit = AuditLog::query()->where('action', 'meta_number_registered')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('482913', json_encode($audit->meta));
        $this->assertNull(session()->getOldInput('pin'));
    }

    public function test_webhook_self_test_passes_when_the_app_answers(): void
    {
        config(['wagw.meta.verify_token' => 'verify-token-for-tests-123']);
        $url = route('webhooks.meta.verify');
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/api/v1/')) {
                return Http::response(['error' => ['code' => 'invalid_signature']], 401);
            }
            if ($request->method() === 'GET') {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $this->assertSame('facebookexternalua', $request->header('User-Agent')[0]);

                return Http::response($q['hub_challenge'] ?? $q['hub.challenge'] ?? '', 200);
            }

            return Http::response(['error' => 'invalid_signature'], 401);
        });

        $this->actingAs($this->admin())->post('/settings/whatsapp/webhook-check')->assertOk()
            ->assertSee('The app answered with the challenge')->assertSee('rejected the missing signature')
            ->assertSee('asked for the addon')
            ->assertDontSee('Your hosting is blocking calls to the app');
        $this->assertStringStartsWith($url, (string) Http::recorded()[0][0]->url());
    }

    public function test_webhook_self_test_reports_a_bot_check_in_front_of_the_app(): void
    {
        config(['wagw.meta.verify_token' => 'verify-token-for-tests-123']);
        Http::fake(['*' => Http::response('<!DOCTYPE html><html><head><title>One moment, please...</title></head><body></body></html>', 200)]);

        $this->actingAs($this->admin())->post('/settings/whatsapp/webhook-check')->assertOk()
            ->assertSee('Your hosting is blocking calls to the app')->assertSee('One moment, please...')->assertSee('/webhooks/meta')->assertSee('/api/v1/');
    }

    private function admin(string $role = 'super_admin'): Admin
    {
        return Admin::create(['email' => $role.Str::random(6).'@example.test', 'name' => 'Owner', 'role' => $role, 'status' => 'active']);
    }
}
