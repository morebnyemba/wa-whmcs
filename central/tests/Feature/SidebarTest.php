<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Http\Controllers\Dashboard\SidebarController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The sidebar can be collapsed to an icon rail; the choice is remembered in a cookie and needs no JavaScript. */
class SidebarTest extends TestCase
{
    use RefreshDatabase;

    public function test_collapsing_and_expanding_is_remembered_and_rendered_server_side(): void
    {
        $admin = Admin::create(['email' => 'owner@example.test', 'name' => 'Owner', 'role' => 'super_admin', 'status' => 'active']);

        $this->actingAs($admin)->get('/inbox')->assertOk()
            ->assertSee('<body class="app"', false)->assertSee('Collapse sidebar')->assertSee('All systems normal');

        $this->actingAs($admin)->from('/notifications')->post('/ui/sidebar', ['state' => 'collapsed'])
            ->assertRedirect('/notifications')
            ->assertCookie(SidebarController::COOKIE, 'collapsed');

        $this->actingAs($admin)->withCookie(SidebarController::COOKIE, 'collapsed')->get('/settings/installations')->assertOk()
            ->assertSee('<body class="app is-collapsed"', false)->assertSee('Expand sidebar')
            ->assertDontSee('<script', false);

        $this->actingAs($admin)->post('/ui/sidebar', ['state' => 'expanded'])->assertCookie(SidebarController::COOKIE, 'expanded');
    }

    public function test_guests_cannot_toggle(): void
    {
        $this->post('/ui/sidebar', ['state' => 'collapsed'])->assertRedirect('/login');
    }
}
