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

    private function admin(string $role = 'super_admin'): Admin
    {
        return Admin::create(['email' => $role.Str::random(6).'@example.test', 'name' => 'Owner', 'role' => $role, 'status' => 'active']);
    }
}
