<?php

namespace Tests\Feature;

use Tests\TestCase;

class MaintenanceModeTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->app->maintenanceMode()->deactivate();
        parent::tearDown();
    }

    public function test_webhooks_stay_reachable_during_deploys_while_the_dashboard_returns_503(): void
    {
        $this->app->maintenanceMode()->activate([]);

        $this->get('/')->assertStatus(503);
        // The Meta webhook route must never return 503 during maintenance (ADR-003, §10.3).
        $this->assertNotSame(503, $this->get('/webhooks/meta')->getStatusCode());
        $this->assertNotSame(503, $this->postJson('/webhooks/meta', [])->getStatusCode());
    }
}
