<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Message;
use App\Domain\Events\EventIngestor;
use App\Domain\Events\EventProcessor;
use App\Domain\Events\WhmcsEvent;
use App\Domain\Integrations\HmacSigner;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateLibrary;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** 0.2.12: every WHMCS event shows its outcome; Send now / Resend; Enable all linked rules. */
class EventHistoryTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private Installation $inst;

    private string $secret;

    private WhatsappNumber $number;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app->instance(WhatsAppGateway::class, new FakeGateway);
        $created = app(InstallationRegistry::class)->create('WHMCS-1', 'https://billing.example.test');
        $this->inst = $created['installation'];
        $this->secret = $created['signing_secret'];
        $this->number = $this->makeSharedNumber();
        NotificationRule::seedDefaults($this->inst);
        $tpl = TemplateLibrary::find('account_created_notice', 'en_US');
        $payload = TemplateLibrary::toMetaPayload($tpl);
        $template = MessageTemplate::create([
            'waba_id' => $this->number->waba_id, 'meta_template_id' => '501', 'name' => $tpl['name'], 'language' => 'en_US',
            'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'positional',
            'components_json' => $payload['components'], 'synced_at' => now(),
        ]);
        $this->rule()->forceFill(['template_id' => $template->id, 'param_map' => TemplateLibrary::suggestedMap($template)])->save();
    }

    public function test_an_event_whose_rule_is_off_says_so_and_send_now_works_once_it_is_on(): void
    {
        $event = $this->ingest(923, 'granted');
        app(EventProcessor::class)->processBatch();
        $this->assertSame(['ignored', 'ignored: rule_disabled'], [$event->fresh()->status, $event->fresh()->last_error]);

        $admin = $this->admin();
        $this->actingAs($admin)->get('/notifications/events')->assertOk()
            ->assertSee('Account created')->assertSee('The rule for this event is off')->assertSee('Send now');
        $this->actingAs($admin)->get('/notifications/events?outcome=not_sent')->assertSee('#'.$event->id);

        // Still off: Send now explains and creates nothing.
        $this->actingAs($admin)->post('/events/'.$event->id.'/send')->assertSessionHasErrors('send');
        $this->assertSame(0, Message::query()->count());

        // One click on Settings > Rules switches on every rule with an approved template.
        $this->actingAs($admin)->post('/settings/rules/enable-linked', ['installation_id' => $this->inst->id])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Switched on 1 rule: Account created.'));
        $this->assertTrue($this->rule()->enabled);

        $this->actingAs($admin)->post('/events/'.$event->id.'/send')->assertSessionHas('status');
        $first = Message::query()->sole();
        $this->assertSame(['queued', $event->id, (int) $this->rule()->id], [$first->status, (int) $first->whmcs_event_id, (int) $first->rule_id]);
        $this->assertSame('processed', $event->fresh()->status);

        // Resend sends a copy, linked to the event, outside the one-per-rule key.
        $first->forceFill(['status' => 'delivered'])->save();
        $this->actingAs($admin)->get('/notifications/events')->assertSee('Resend');
        $this->actingAs($admin)->post('/events/'.$event->id.'/send')->assertSessionHas('status');
        $copy = Message::query()->orderByDesc('id')->first();
        $this->assertSame([2, null, $event->id], [Message::query()->count(), $copy->rule_id, (int) $copy->whmcs_event_id]);
    }

    public function test_send_never_bypasses_consent(): void
    {
        $this->rule()->forceFill(['enabled' => true])->save();
        $event = $this->ingest(924, 'unknown');
        app(EventProcessor::class)->processBatch();
        $this->assertSame('skipped', Message::query()->sole()->status);

        $this->actingAs($this->admin())->post('/events/'.$event->id.'/send')
            ->assertSessionHasErrors(['send' => 'Not sent. The client has not given WhatsApp consent.']);
        $this->assertSame(1, Message::query()->count());
    }

    public function test_whmcs_addon_can_send_from_the_client_page_and_profiles_list_events(): void
    {
        $this->rule()->forceFill(['enabled' => true])->save();
        $event = $this->ingest(925, 'granted');
        app(EventProcessor::class)->processBatch();

        $body = json_encode(['event_key' => $event->event_key]);
        $headers = HmacSigner::headers($this->inst->public_id, $this->secret, 'POST', '/api/v1/events/resend', $body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $this->call('POST', '/api/v1/events/resend', [], [], [], $server, $body)->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(2, Message::query()->count());
        $this->call('POST', '/api/v1/events/resend', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(401);

        $client = WhmcsClient::query()->where('whmcs_client_id', 925)->sole();
        $this->actingAs($this->admin())->get('/contacts/'.$client->id)->assertOk()
            ->assertSee('WhatsApp notifications')->assertSee('Account created');
    }

    public function test_other_installations_events_are_not_shown_or_sendable(): void
    {
        $event = $this->ingest(926, 'granted');
        $other = $this->makeInstallation('Other');
        $agent = $this->admin('agent', [$other]);

        $this->actingAs($agent)->get('/notifications/events')->assertOk()->assertDontSee('#'.$event->id);
        $this->actingAs($agent)->post('/events/'.$event->id.'/send')->assertNotFound();
    }

    private function rule(): NotificationRule
    {
        return NotificationRule::query()->where('installation_id', $this->inst->id)->where('event_type', 'client.created')->sole();
    }

    private function ingest(int $clientId, string $consent): WhmcsEvent
    {
        $envelope = [
            'event_key' => 'client.created:'.$clientId, 'event_type' => 'client.created', 'schema_version' => 1,
            'occurred_at' => now()->toIso8601ZuluString(),
            'client' => ['id' => $clientId, 'first_name' => 'Jane', 'last_name' => 'Doe', 'company' => null, 'email' => "j{$clientId}@example.test",
                'country' => 'ZW', 'phone_raw' => '+263771234'.$clientId, 'whatsapp_raw' => null, 'whatsapp_consent' => $consent, 'status' => 'Active'],
            'subject' => [],
        ];
        $this->assertSame('accepted', app(EventIngestor::class)->ingestOne($this->inst, $envelope)['result']);

        return WhmcsEvent::query()->where('event_key', $envelope['event_key'])->firstOrFail();
    }

    private function admin(string $role = 'super_admin', array $installations = []): Admin
    {
        $admin = Admin::create(['email' => $role.Str::random(5).'@example.test', 'name' => ucfirst($role), 'role' => $role, 'status' => 'active']);
        if ($installations !== []) {
            $admin->installations()->attach(array_map(fn (Installation $i) => $i->id, $installations));
        }

        return $admin;
    }
}
