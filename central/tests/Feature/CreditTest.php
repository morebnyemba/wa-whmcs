<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The development credit to Slyker Tech Web Services is shown on the sign-in screen and every dashboard page. */
class CreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_credit_links_to_slyker_tech_on_sign_in_and_dashboard_pages(): void
    {
        $this->get('/login')->assertOk()->assertSee('Slyker Tech Web Services')->assertSee('href="https://slykertech.net"', false);

        $admin = Admin::create(['email' => 'owner@example.test', 'name' => 'Owner', 'role' => 'super_admin', 'status' => 'active']);
        foreach (['/inbox', '/notifications', '/monitoring', '/settings/installations', '/settings/rules', '/settings/templates', '/settings/admins'] as $page) {
            $this->actingAs($admin)->get($page)->assertOk()
                ->assertSee('Developed by', false)->assertSee('href="https://slykertech.net"', false);
        }
    }
}
