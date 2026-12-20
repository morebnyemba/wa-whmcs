<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateLibrary;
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

    public function test_agents_cannot_submit_recommended_templates(): void
    {
        $this->post('/settings/templates/submit-recommended')->assertRedirect('/login');
        $this->actingAs($this->admin('agent'))->post('/settings/templates/submit-recommended')->assertForbidden();
        $this->assertSame([], $this->fake->created);
    }

    public function test_other_requests_do_not_use_up_the_submit_limit(): void
    {
        $admin = $this->admin();
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($admin)->get('/dashboard/poll')->assertOk();
        }

        $this->actingAs($admin)->post('/settings/templates/submit-recommended')
            ->assertRedirect(route('settings.templates'));
    }

    public function test_page_offers_the_recommended_templates_that_are_missing(): void
    {
        $count = count(TemplateLibrary::all());

        $this->actingAs($this->admin())->get('/settings/templates')
            ->assertOk()
            ->assertSee("Submit {$count} recommended to Meta")
            ->assertDontSee('style="', false);
    }

    public function test_submit_creates_each_missing_library_template_once_and_syncs_them_back(): void
    {
        config(['wagw.meta.app_id' => '1234567890123', 'app.url' => 'https://wagw.example.test']);
        $admin = $this->admin();
        $library = TemplateLibrary::all();

        $this->actingAs($admin)->post('/settings/templates/submit-recommended')
            ->assertRedirect(route('settings.templates'))
            ->assertSessionHas('status')
            ->assertSessionHasNoErrors();

        $this->assertCount(count($library), $this->fake->created);
        $first = $this->fake->created[0];
        $this->assertSame('1234567890', $first['waba_id']);
        $this->assertSame($library[0]['name'], $first['name']);
        $this->assertSame('UTILITY', $first['category']);
        $this->assertSame('positional', $first['parameter_format']);
        // The first entry is an ADR-015 PDF template: document header with the sample handle, URL button.
        $types = array_column($first['components'], 'type');
        $this->assertSame(['HEADER', 'BODY', 'FOOTER', 'BUTTONS'], $types);
        $this->assertSame('DOCUMENT', $first['components'][0]['format']);
        $this->assertSame(['4::fake-handle-1'], $first['components'][0]['example']['header_handle']);
        $this->assertSame(['sample-invoice.pdf'], $this->fake->sampleHandles, 'one sample upload per submit');
        $button = $first['components'][3]['buttons'][0];
        $this->assertSame(['type' => 'URL', 'text' => 'View invoice', 'url' => 'https://wagw.example.test/i/{{1}}',
            'example' => ['https://wagw.example.test/i/AAEAAAQSSampleInvoiceLnk']], $button);
        $body = $first['components'][1];
        $this->assertCount(count($library[0]['params']), $body['example']['body_text'][0]);
        $text = collect($this->fake->created)->firstWhere('name', 'invoice_created');
        $this->assertSame(['HEADER', 'BODY', 'FOOTER'], array_column($text['components'], 'type'));

        // Pulled back by the sync with Meta's status.
        $this->assertSame('PENDING', MessageTemplate::query()->where('name', $library[0]['name'])->value('meta_status'));
        $this->assertTrue(AuditLog::query()->where('action', 'templates_submitted')->exists());

        // A second press creates nothing new and the button is gone.
        $this->actingAs($admin)->post('/settings/templates/submit-recommended')->assertSessionHas('status');
        $this->assertCount(count($library), $this->fake->created);
        $this->actingAs($admin)->get('/settings/templates')->assertDontSee('recommended to Meta</button>', false);
    }

    public function test_submit_reports_templates_meta_refuses_and_keeps_going(): void
    {
        config(['wagw.meta.app_id' => '1234567890123']);
        $library = TemplateLibrary::all();
        $this->fake->refuseTemplates[$library[0]['name']] = 'Invalid parameter';

        $this->actingAs($this->admin())->post('/settings/templates/submit-recommended')
            ->assertRedirect(route('settings.templates'))
            ->assertSessionHas('status')
            ->assertSessionHasErrors('submit');
        $this->assertCount(count($library) - 1, $this->fake->created);
        $this->assertSame($library[1]['name'], $this->fake->created[0]['name']);
    }

    public function test_submit_shows_an_error_when_meta_cannot_be_reached(): void
    {
        $this->fake->failNextCall(ErrorClassifier::CLASS_AUTH, 190, 'Token expired');

        $this->actingAs($this->admin())->post('/settings/templates/submit-recommended')
            ->assertRedirect(route('settings.templates'))
            ->assertSessionHasErrors('submit');
        $this->assertSame([], $this->fake->created);
    }

    public function test_submit_without_a_business_account_explains_what_to_do(): void
    {
        config(['wagw.meta.waba_id' => null]);

        $this->actingAs($this->admin())->post('/settings/templates/submit-recommended')
            ->assertSessionHasErrors('submit');
        $this->assertSame([], $this->fake->created);
    }

    public function test_pdf_templates_need_the_meta_app_id_and_the_rest_still_go(): void
    {
        config(['wagw.meta.app_id' => null]);
        $pdf = array_filter(TemplateLibrary::all(), fn ($e) => TemplateLibrary::hasDocumentHeader($e));

        $this->actingAs($this->admin())->post('/settings/templates/submit-recommended')->assertSessionHasErrors('submit');
        $this->assertCount(count(TemplateLibrary::all()) - count($pdf), $this->fake->created);
        $this->assertSame([], $this->fake->sampleHandles);
    }

    public function test_every_library_template_fits_meta_limits(): void
    {
        foreach (TemplateLibrary::all() as $entry) {
            $payload = TemplateLibrary::toMetaPayload($entry, '4::handle');
            $this->assertMatchesRegularExpression('/^[a-z0-9_]{1,512}$/', $payload['name']);
            foreach ($payload['components'] as $c) {
                if (! isset($c['text'])) {
                    continue; // document header, buttons
                }
                $max = $c['type'] === 'BODY' ? 1024 : 60;
                $this->assertLessThanOrEqual($max, mb_strlen($c['text']), "{$payload['name']} {$c['type']} is too long");
            }
            preg_match_all('/\{\{(\d+)\}\}/', $entry['body'], $m);
            $positions = array_values(array_unique(array_map('intval', $m[1])));
            sort($positions);
            $this->assertSame($positions === [] ? [] : range(1, count($positions)), $positions, "{$payload['name']} placeholders");
        }
    }

    private function admin(string $role = 'super_admin'): Admin
    {
        return Admin::create([
            'email' => $role.'@example.test', 'name' => ucfirst($role), 'role' => $role, 'status' => 'active',
        ]);
    }
}
