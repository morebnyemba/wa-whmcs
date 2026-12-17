<?php

namespace Tests\Feature;

use App\Domain\Monitoring\SystemStatus;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\MetaFixtures;
use Tests\TestCase;

class DoctorCommandTest extends TestCase
{
    use MetaFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'wagw.meta.driver' => 'cloud',
            'wagw.meta.access_token' => 'doctor-secret-token',
            'wagw.meta.waba_id' => '1234567890',
            'wagw.meta.app_secret' => 'app-secret',
            'wagw.meta.verify_token' => 'verify',
        ]);
        $this->app->forgetInstance(WhatsAppGateway::class);
        WhatsappNumber::create([
            'phone_number_id' => '109876543210987', 'display_phone_number' => '+263 77 000 0000',
            'waba_id' => '1234567890', 'installation_id' => null, 'label' => 'Shared',
        ]);
    }

    public function test_passes_when_token_and_numbers_are_valid(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/1234567890/phone_numbers*' => Http::response($this->metaFixture('phone_numbers')),
            'graph.facebook.com/v27.0/109876543210987*' => Http::response($this->metaFixture('phone_info')),
        ]);

        $this->artisan('wagw:doctor')
            ->expectsOutputToContain('All checks passed.')
            ->doesntExpectOutputToContain('doctor-secret-token')
            ->assertExitCode(0);

        $this->assertNotNull(SystemStatus::query()->find('meta.last_ok'));
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer doctor-secret-token'));
    }

    public function test_fails_on_an_invalid_token(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response($this->metaFixture('error_190_token_expired'), 401)]);

        $this->artisan('wagw:doctor')
            ->expectsOutputToContain('auth')
            ->assertExitCode(1);
    }

    public function test_fails_when_a_registered_number_is_not_on_the_waba(): void
    {
        WhatsappNumber::create([
            'phone_number_id' => '555', 'display_phone_number' => '+263 77 111 1111',
            'waba_id' => '1234567890', 'installation_id' => null, 'label' => 'Stray',
        ]);
        Http::fake([
            'graph.facebook.com/v27.0/1234567890/phone_numbers*' => Http::response($this->metaFixture('phone_numbers')),
            'graph.facebook.com/v27.0/109876543210987*' => Http::response($this->metaFixture('phone_info')),
            'graph.facebook.com/v27.0/555*' => Http::response(['id' => '555', 'quality_rating' => 'GREEN']),
        ]);

        $this->artisan('wagw:doctor')
            ->expectsOutputToContain('not listed on WABA')
            ->assertExitCode(1);
    }

    public function test_fails_without_a_token_and_makes_no_call(): void
    {
        config(['wagw.meta.access_token' => null]);
        Http::fake();

        $this->artisan('wagw:doctor')->assertExitCode(1);

        Http::assertNothingSent();
    }
}
