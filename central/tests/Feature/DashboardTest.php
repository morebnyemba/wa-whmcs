<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Contacts\WaContact;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Integrations\Installation;
use App\Domain\Monitoring\DashboardStats;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** Dashboard home (GET /): KPI tiles, activity series and outcome, all scoped like the inbox; inbox workspace layout. */
class DashboardTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private Installation $one;

    private Installation $two;

    private WhatsappNumber $shared;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->one = $this->makeInstallation('WHMCS-1');
        $this->two = $this->makeInstallation('WHMCS-2');
        $this->shared = $this->makeSharedNumber();
    }

    public function test_guests_go_to_login_and_signed_in_admins_land_on_the_dashboard(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->actingAs($this->admin())->get('/')->assertOk()
            ->assertSee('Dashboard')->assertSee('Unread messages')->assertSee('Delivery rate')
            ->assertSee(route('inbox', ['filter' => 'unread']), false)
            ->assertSee(route('notifications', ['status' => 'failed']), false)
            ->assertSee('Show as table')
            ->assertDontSee('style="', false)
            ->assertDontSee('<script>', false);
    }

    public function test_figures_are_scoped_to_the_agents_installations(): void
    {
        $mine = $this->conversation($this->one, 3);
        $other = $this->conversation($this->two, 5);
        $this->inbound($mine);
        $this->inbound($other);
        $this->inbound($other);
        $this->notification($mine, 'delivered');
        $this->notification($other, 'failed');
        $this->notification($other, 'read');

        $stats = app(DashboardStats::class);
        $super = $stats->build($this->admin());
        $agent = $stats->build($this->admin('agent', [$this->one]));

        $this->assertSame(8, $super['kpis']['unread']);
        $this->assertSame(3, $agent['kpis']['unread']);
        $this->assertSame(2, $super['kpis']['open']);
        $this->assertSame(1, $agent['kpis']['open']);
        $this->assertSame(3, $super['kpis']['inbound_today']);
        $this->assertSame(1, $agent['kpis']['inbound_today']);
        $this->assertSame(3, $super['kpis']['notifications_7d']);
        $this->assertSame(1, $agent['kpis']['notifications_7d']);
        $this->assertSame(1, $super['kpis']['failed_7d']);
        $this->assertSame(0, $agent['kpis']['failed_7d']);
        $this->assertSame(6666, $super['kpis']['delivery_bp']); // 2 of 3 delivered or read, in basis points
        $this->assertSame(10000, $agent['kpis']['delivery_bp']);
        $this->assertCount(DashboardStats::DAYS, $super['series']);
        $this->assertSame(3, end($super['series'])['in']);
        $this->assertSame(1, end($agent['series'])['in']);
        $this->assertSame([$mine->id], array_column($agent['recent'], 'id'));
    }

    public function test_agent_dashboard_does_not_show_other_installations_conversations(): void
    {
        $this->conversation($this->one, 0, 'Mine Person');
        $this->conversation($this->two, 0, 'Other Person');

        $this->actingAs($this->admin('agent', [$this->one]))->get('/')->assertOk()
            ->assertSee('Mine Person')->assertDontSee('Other Person');
    }

    public function test_conversation_view_shows_the_inbox_list_beside_the_chat(): void
    {
        $open = $this->conversation($this->one, 0, 'Open Person');
        $next = $this->conversation($this->one, 2, 'Next Person');
        $hidden = $this->conversation($this->two, 0, 'Hidden Person');

        $html = $this->actingAs($this->admin('agent', [$this->one]))->get('/conversations/'.$open->id)->assertOk()->getContent();
        $this->assertStringContainsString('id="conversation-list"', $html);
        $this->assertStringContainsString('data-id="'.$next->id.'"', $html);
        $this->assertStringNotContainsString('data-id="'.$hidden->id.'"', $html);
        $this->assertMatchesRegularExpression('#/conversations/'.$open->id.'"\s+aria-current="page"#', $html);
        $this->assertStringContainsString('data-focus-toggle', $html);
        $this->assertStringContainsString('id="customer"', $html);
    }

    public function test_pages_that_show_secrets_load_no_script_and_others_only_external_ones(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get('/settings/installations')->assertOk()->assertDontSee('<script', false);
        $this->actingAs($admin)->get('/settings/whatsapp')->assertOk()->assertDontSee('<script', false);
        foreach (['/', '/inbox', '/notifications', '/monitoring'] as $page) {
            $html = $this->actingAs($admin)->get($page)->assertOk()->getContent();
            $this->assertStringContainsString('assets/ui.js', $html, $page);
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html, $page.': no inline scripts (CSP)');
        }
    }

    private function admin(string $role = 'super_admin', array $installations = []): Admin
    {
        $admin = Admin::create(['email' => $role.Str::random(6).'@example.test', 'name' => ucfirst($role).' Person', 'role' => $role, 'status' => 'active']);
        if ($installations !== []) {
            $admin->installations()->attach(array_map(fn (Installation $i) => $i->id, $installations));
        }

        return $admin;
    }

    private function conversation(Installation $inst, int $unread = 0, ?string $profile = null): Conversation
    {
        $contact = WaContact::create(['wa_id' => (string) random_int(10 ** 11, 10 ** 12 - 1), 'profile_name' => $profile]);

        return Conversation::create([
            'whatsapp_number_id' => $this->shared->id, 'wa_contact_id' => $contact->id, 'installation_id' => $inst->id,
            'match_status' => 'matched', 'last_message_at' => now()->subMinutes(random_int(1, 300)), 'unread_count' => $unread,
        ])->refresh();
    }

    private function inbound(Conversation $conv): Message
    {
        $m = new Message(['uuid' => (string) Str::uuid(), 'conversation_id' => $conv->id, 'installation_id' => $conv->installation_id,
            'direction' => 'in', 'kind' => 'inbound', 'type' => 'text', 'body' => 'hi', 'wamid' => 'wamid.'.Str::random(20)]);
        $m->forceFill(MessageStatusMachine::initial('received'))->save();

        return $m;
    }

    /** Test setup only: production code changes status through MessageStatusMachine. */
    private function notification(Conversation $conv, string $status): Message
    {
        $m = $this->makeOutboundMessage($conv);
        $m->forceFill(['status' => $status, 'status_rank' => MessageStatusMachine::RANK[$status]])->save();

        return $m;
    }
}
