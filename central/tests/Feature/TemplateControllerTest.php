<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\WhatsApp\ErrorClassifier;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\GatewayFixtures;
use Tests\Support\MetaFixtures;
use Tests\TestCase;

class TemplateControllerTest extends TestCase
{
    use GatewayFixtures, MetaFixtures, RefreshDatabase;

    private FakeGateway $fake;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['wagw.meta.waba_id' => '1234567890']);
        $this->fake = (new FakeGateway)->setTemplates('1234567890', $this->metaFixture('templates_page1')['data']);
        $this->app->instance(WhatsAppGateway::class, $this->fake);
    }

    public function test_guests_and_agents_are_kept_out(): void
    {
        $this->get('/settings/templates')->assertRedirect('/login');
        $this->post('/settings/templates/sync')->assertRedirect('/login');

        $agent = $this->admin('agent');
        $this->actingAs($agent)->get('/settings/templates')->assertForbidden();
        $this->actingAs($agent)->post('/settings/templates/sync')->assertForbidden();
        $this->assertSame(0, MessageTemplate::query()->count());
    }

    public function test_super_admin_syncs_and_sees_templates(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/settings/templates/sync')
            ->assertRedirect(route('settings.templates'))
            ->assertSessionHas('status');

        $this->assertSame(2, MessageTemplate::query()->count());
        $this->actingAs($admin)->get('/settings/templates')
            ->assertOk()
            ->assertSee('invoice_paid')
            ->assertSee('PAUSED')
            ->assertDontSee('<script>', false)
            ->assertDontSee('style="', false);
    }

    public function test_sync_failure_is_shown_not_thrown(): void
    {
        $this->fake->failNextCall(ErrorClassifier::CLASS_AUTH, 190, 'Token expired');

        $this->actingAs($this->admin())->post('/settings/templates/sync')
            ->assertRedirect(route('settings.templates'))
            ->assertSessionHasErrors('sync');
    }

    public function test_param_map_save_and_preview(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/settings/templates/sync');
        $paid = MessageTemplate::query()->where('name', 'invoice_paid')->firstOrFail();
        $rule = NotificationRule::create([
            'installation_id' => $this->makeInstallation()->id, 'event_type' => 'invoice.paid',
            'template_id' => $paid->id, 'param_map' => [],
        ]);

        $this->actingAs($admin)->post("/settings/templates/{$paid->id}", [
            'rule_id' => $rule->id,
            'param_map' => ['client.first_name', 'invoice.number', 'invoice.id'],
        ])->assertRedirect(route('settings.templates'))->assertSessionHasNoErrors();

        $this->assertSame(['client.first_name', 'invoice.number', 'invoice.id'], $rule->refresh()->param_map);
        $this->assertSame($admin->id, (int) $rule->updated_by);
        $this->actingAs($admin)->get('/settings/templates')
            ->assertSee('Hi [client.first_name], we received your payment for invoice #[invoice.number]', false);

        $this->actingAs($admin)->post("/settings/templates/{$paid->id}", [
            'rule_id' => $rule->id, 'param_map' => ['client.first_name'],
        ])->assertSessionHasErrors('param_map');
    }

    public function test_sync_command(): void
    {
        $this->artisan('wagw:sync-templates')->expectsOutputToContain('2 created')->assertExitCode(0);

        $this->fake->failNextCall(ErrorClassifier::CLASS_AUTH, 190, 'Token expired');
        $this->artisan('wagw:sync-templates')->expectsOutputToContain('Token expired')->assertExitCode(1);
    }

    private function admin(string $role = 'super_admin'): Admin
    {
        return Admin::create([
            'email' => $role.'@example.test', 'name' => ucfirst($role), 'role' => $role, 'status' => 'active',
        ]);
    }
}
