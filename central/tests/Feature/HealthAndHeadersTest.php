<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use Tests\TestCase;

class HealthAndHeadersTest extends TestCase
{
    public function test_health_route_is_up(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_every_response_carries_security_headers(): void
    {
        $response = $this->get('/up');

        $response->assertHeader('Content-Security-Policy', SecurityHeaders::CSP);
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'same-origin');
        $response->assertHeaderMissing('Strict-Transport-Security'); // plain http in tests
        $this->assertStringNotContainsString("'unsafe-inline'", SecurityHeaders::CSP);
    }

    public function test_hsts_is_sent_over_https(): void
    {
        $this->get('https://localhost/up')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_headers_are_also_set_on_404s(): void
    {
        $this->get('/does-not-exist')->assertNotFound()->assertHeader('X-Frame-Options', 'DENY');
    }
}
