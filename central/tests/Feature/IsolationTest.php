<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Contacts\WaContact;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Inbox;
use App\Domain\Conversations\Media;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusEvent;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Events\WhmcsEvent;
use App\Domain\Integrations\HmacSigner;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use App\Domain\Monitoring\HealthSnapshot;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Webhooks\WebhookEvent;
use App\Domain\Webhooks\WebhookProcessor;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/**
 * T-23 hardening suite, part 1 (FR-8, FR-9, FR-15, §9.1, §9.2, §15, ADR-007):
 *  - installation isolation over HTTP: an agent of installation 1 gets 403 on every installation 2 route;
 *  - shared-number threads matching both installations and unmatched threads (ADR-007 visibility);
 *  - webhook duplicate and out-of-order fixtures through the real endpoint;
 *  - failure injection: central down (backlog replay, stale signatures, heartbeat recovery) and WHMCS down.
 * Concurrency and the Meta timeout-after-write cases live in tests/Unit/OutboundSenderTest.php (same group).
 */
#[Group('hardening')]
class IsolationTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private const APP_SECRET = 'test-app-secret';

    private const PHONE_NUMBER_ID = '200000000000001';

    private const WABA_ID = '100000000000001';

    private Installation $one;

    private Installation $two;

    private string $secretOne;

    private WhatsappNumber $shared;

    private FakeGateway $fake;

    private bool $whmcsDown = false;

    /** @var array<string, int> */
    private array $whmcsCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 12:00:00');
        Http::preventStrayRequests();
        $this->fakeWhmcs();
        $this->fake = new FakeGateway;
        $this->app->instance(WhatsAppGateway::class, $this->fake);
        config(['wagw.meta.app_secret' => self::APP_SECRET, 'wagw.meta.verify_token' => 'verify-token-0123456789abcdef']);

        $registry = app(InstallationRegistry::class);
        $created = $registry->create('WHMCS-1', 'https://one.example.test');
        $this->one = $created['installation'];
        $this->secretOne = $created['signing_secret'];
        $this->two = $registry->create('WHMCS-2', 'https://two.example.test')['installation'];

        $this->shared = WhatsappNumber::create([
            'phone_number_id' => self::PHONE_NUMBER_ID, 'display_phone_number' => '15550000001',
            'waba_id' => self::WABA_ID, 'installation_id' => null, 'label' => 'Shared number',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- installation isolation ------------------------------------------------------------------------

    public function test_agent_of_installation_1_gets_403_on_every_installation_2_route(): void
    {
        $mine = $this->thread($this->one, 'Mine Person');
        $theirs = $this->thread($this->two, 'Other Person');
        $theirClient = $this->makeClient($this->two, 2, '+263773333333');
        $agent = $this->admin('agent', [$this->one]);
        $secretTwo = (string) $this->two->fresh()->signing_secret_enc;
        $c = $theirs['conversation']->id;
        $theirRule = NotificationRule::create([
            'installation_id' => $this->two->id, 'event_type' => 'invoice.created', 'enabled' => false,
            'param_map' => [], 'recipient_policy' => 'whatsapp_field_then_phone', 'consent_required' => true, 'priority' => 5,
        ]);
        $before = [Message::query()->count(), AuditLog::query()->count(), Admin::query()->count()];

        $routes = [
            'inbox filtered on installation 2' => fn () => $this->actingAs($agent)->get('/inbox?installation='.$this->two->id),
            'notification history filtered on installation 2' => fn () => $this->actingAs($agent)->get('/notifications?installation='.$this->two->id),
            'conversation view' => fn () => $this->actingAs($agent)->get("/conversations/{$c}"),
            'customer panel' => fn () => $this->actingAs($agent)->getJson("/conversations/{$c}/customer"),
            'poll of the open conversation' => fn () => $this->actingAs($agent)->getJson("/dashboard/poll?conversation={$c}"),
            'media' => fn () => $this->actingAs($agent)->get('/media/'.$theirs['media']->id),
            'mark read' => fn () => $this->actingAs($agent)->postJson("/conversations/{$c}/state", ['state' => 'read']),
            'mark unread' => fn () => $this->actingAs($agent)->postJson("/conversations/{$c}/state", ['state' => 'unread']),
            'archive' => fn () => $this->actingAs($agent)->postJson("/conversations/{$c}/state", ['state' => 'archive']),
            'reply' => fn () => $this->actingAs($agent)->postJson("/conversations/{$c}/messages", ['type' => 'text', 'body' => 'hello']),
            'link to their client' => fn () => $this->actingAs($agent)->postJson("/conversations/{$c}/link", ['client_id' => $theirClient->id]),
            'unlink' => fn () => $this->actingAs($agent)->postJson("/conversations/{$c}/link", ['action' => 'unlink']),
            'link own thread to an installation 2 client' => fn () => $this->actingAs($agent)
                ->postJson('/conversations/'.$mine['conversation']->id.'/link', ['client_id' => $theirClient->id]),
            'link own thread by installation 2 WHMCS id' => fn () => $this->actingAs($agent)
                ->postJson('/conversations/'.$mine['conversation']->id.'/link', ['installation_id' => $this->two->id, 'whmcs_client_id' => 2]),
            'retry an installation 2 notification' => fn () => $this->actingAs($agent)->postJson('/notifications/'.$theirs['outbound']->id.'/retry'),
            'installation 2 settings update' => fn () => $this->actingAs($agent)->postJson('/settings/installations/'.$this->two->id, ['name' => 'Hijacked']),
            'installation 2 secret rotation' => fn () => $this->actingAs($agent)->postJson('/settings/installations/'.$this->two->id.'/rotate-secret'),
            'installations settings' => fn () => $this->actingAs($agent)->get('/settings/installations'),
            'rules settings' => fn () => $this->actingAs($agent)->get('/settings/rules'),
            'templates settings' => fn () => $this->actingAs($agent)->get('/settings/templates'),
            'admins settings' => fn () => $this->actingAs($agent)->get('/settings/admins'),
            'installation 2 rule update' => fn () => $this->actingAs($agent)
                ->postJson('/settings/rules/'.$theirRule->id, ['enabled' => true, 'priority' => 1]),
            'template sync' => fn () => $this->actingAs($agent)->postJson('/settings/templates/sync'),
            'create an admin for installation 2' => fn () => $this->actingAs($agent)->postJson('/settings/admins', [
                'email' => 'intruder@example.test', 'name' => 'Intruder', 'role' => 'agent', 'installations' => [$this->two->id],
            ]),
        ];

        foreach ($routes as $label => $request) {
            $response = $request();
            $this->assertSame(403, $response->status(), "{$label}: expected 403, got {$response->status()}");
            $this->assertStringNotContainsString('Other Person', (string) $response->getContent(), $label);
            $this->assertStringNotContainsString('secret two body', (string) $response->getContent(), $label);
        }

        // Nothing changed behind the 403s.
        $conversation = $theirs['conversation']->fresh();
        $this->assertSame(2, $conversation->unread_count);
        $this->assertNull($conversation->archived_at);
        $this->assertNull($conversation->whmcs_client_ref_id);
        $this->assertNull($mine['conversation']->fresh()->whmcs_client_ref_id);
        $this->assertSame('failed', $theirs['outbound']->fresh()->status);
        $this->assertSame('WHMCS-2', $this->two->fresh()->name);
        $this->assertSame($secretTwo, (string) $this->two->fresh()->signing_secret_enc);
        $this->assertFalse((bool) $theirRule->fresh()->enabled);
        $this->assertSame(5, (int) $theirRule->fresh()->priority);
        $this->assertSame($before, [Message::query()->count(), AuditLog::query()->count(), Admin::query()->count()]);
        $this->fake->assertNothingSent();
        $this->assertSame([], $this->whmcsCalls);

        // The same routes on the agent's own installation work, so the 403s above come from scoping.
        $own = $mine['conversation']->id;
        $this->actingAs($agent)->get('/inbox?installation='.$this->one->id)->assertOk()->assertSee('Mine Person');
        $this->actingAs($agent)->get('/notifications?installation='.$this->one->id)->assertOk();
        $this->actingAs($agent)->get("/conversations/{$own}")->assertOk()->assertSee('secret one body');
        $this->actingAs($agent)->getJson("/conversations/{$own}/customer")->assertOk();
        $this->actingAs($agent)->getJson("/dashboard/poll?conversation={$own}")->assertOk();
        $this->actingAs($agent)->postJson("/conversations/{$own}/state", ['state' => 'archive'])->assertSuccessful();
    }

    public function test_listings_polls_search_and_monitoring_never_show_installation_2_data_to_agent_1(): void
    {
        $mine = $this->thread($this->one, 'Mine Person');
        $theirs = $this->thread($this->two, 'Other Person');
        $this->makeClient($this->one, 1, '+263772222222');
        $this->makeClient($this->two, 2, '+263773333333');
        $agent = $this->admin('agent', [$this->one]);

        $this->assertSame([$mine['conversation']->id], $this->listIds($agent));
        $this->assertSame([$mine['conversation']->id], $this->listIds($agent, ['filter' => 'unread']));
        $this->assertSame([], $this->listIds($agent, ['filter' => 'unmatched']));

        $this->actingAs($agent)->get('/inbox')->assertOk()->assertSee('Mine Person')->assertDontSee('Other Person')
            ->assertDontSee('data-installation-link="'.$this->two->id.'"', false);

        $poll = $this->actingAs($agent)->getJson('/dashboard/poll?since='.urlencode(now()->subDay()->format('Y-m-d H:i:s')))->assertOk();
        $this->assertSame([$mine['conversation']->id], array_map('intval', array_column($poll->json('conversations'), 'id')));
        $this->assertSame(2, $poll->json('unread_total'), 'only installation 1 unread messages are counted');

        $search = $this->actingAs($agent)->getJson('/clients/search?q=jane')->assertOk()->json('results');
        $this->assertSame([$this->one->id], array_values(array_unique(array_column($search, 'installation_id'))));
        $this->actingAs($agent)->getJson('/clients/search?q=jane&installation_id='.$this->two->id)
            ->assertOk()->assertJsonCount(0, 'results');

        $history = $this->actingAs($agent)->get('/notifications?kind=all&status=failed')->assertOk()->getContent();
        $this->assertStringContainsString('data-message="'.$mine['outbound']->id.'"', (string) $history);
        $this->assertStringNotContainsString('data-message="'.$theirs['outbound']->id.'"', (string) $history);
        $this->assertStringNotContainsString('WHMCS-2', (string) $history);

        $snapshot = HealthSnapshot::current($agent);
        $this->assertSame([$this->one->id], array_column($snapshot['installations'], 'id'));
        $this->assertNull($snapshot['webhooks']);
        $this->actingAs($agent)->get('/monitoring')->assertOk()->assertDontSee('WHMCS-2');

        // A super admin sees both.
        $this->assertEqualsCanonicalizing([$mine['conversation']->id, $theirs['conversation']->id], $this->listIds($this->admin()));
    }

    public function test_a_disabled_agent_is_denied_even_on_their_own_installation(): void
    {
        $mine = $this->thread($this->one, 'Mine Person');
        $agent = $this->admin('agent', [$this->one]);
        $agent->forceFill(['status' => 'disabled'])->save();

        $this->assertSame([], $this->listIds($agent));
        $this->assertFalse($agent->can('view', $mine['conversation']));
    }

    // ---- messages of another installation inside a visible thread (Q-11) ------------------------------

    public function test_messages_of_another_installation_are_hidden_inside_a_thread_linked_to_mine(): void
    {
        // A shared-number thread an admin linked to installation 1 still holds a notification sent for installation 2.
        $linked = $this->thread($this->one, 'Linked Customer', ['match_status' => 'manual']);
        $conv = $linked['conversation'];
        $foreign = $this->makeOutboundMessage($conv);
        $foreign->forceFill(['installation_id' => $this->two->id, 'body' => 'invoice two secret'])->save();
        $foreignMedia = Media::create(['message_id' => $foreign->id, 'meta_media_id' => '987654321', 'mime_type' => 'image/jpeg', 'status' => 'pending']);
        $conv->forceFill(['last_message_preview' => 'invoice two secret'])->save();

        $agentOne = $this->admin('agent', [$this->one]);
        $super = $this->admin();
        $since = urlencode(now()->subDay()->format('Y-m-d H:i:s'));

        // The thread itself stays visible to agent 1, without the installation 2 message.
        $this->actingAs($agentOne)->get("/conversations/{$conv->id}")->assertOk()
            ->assertSee('secret one body')->assertDontSee('invoice two secret');
        $thread = app(Inbox::class)->thread($agentOne, $conv);
        $this->assertNotContains($foreign->id, $thread['messages']->pluck('id')->all());
        $this->assertContains($linked['inbound']->id, $thread['messages']->pluck('id')->all());

        // Live updates, the media file, the list preview and body search do not reveal it either.
        $poll = $this->actingAs($agentOne)->getJson("/dashboard/poll?since={$since}&conversation={$conv->id}&after=0")->assertOk();
        $this->assertNotContains($foreign->id, array_map('intval', array_column($poll->json('messages'), 'id')));
        $this->assertNotContains($foreign->id, array_map('intval', array_column($poll->json('statuses'), 'id')));
        $this->assertSame(Inbox::HIDDEN_PREVIEW, $poll->json('conversation.preview'));
        $this->actingAs($agentOne)->get('/media/'.$foreignMedia->id)->assertNotFound();
        $this->actingAs($agentOne)->get('/inbox')->assertOk()->assertDontSee('invoice two secret');
        $this->assertNotContains($conv->id, $this->listIds($agentOne, ['q' => 'invoice two secret']));

        // Admins who see every installation get the whole thread.
        $this->actingAs($super)->get("/conversations/{$conv->id}")->assertOk()->assertSee('invoice two secret');
        $superPoll = $this->actingAs($super)->getJson("/dashboard/poll?since={$since}&conversation={$conv->id}&after=0")->assertOk();
        $this->assertContains($foreign->id, array_map('intval', array_column($superPoll->json('messages'), 'id')));
        $this->assertSame('invoice two secret', $superPoll->json('conversation.preview'));
    }

    // ---- shared-number and unmatched threads (ADR-007) --------------------------------------------------

    public function test_a_shared_number_thread_matching_both_installations_is_hidden_from_single_installation_agents(): void
    {
        $waId = '263771234999';
        $this->makeClient($this->one, 11, '+'.$waId);
        $this->makeClient($this->two, 22, '+'.$waId);
        $both = $this->thread(null, 'Shared Customer', ['wa_id' => $waId, 'match_status' => 'ambiguous']);

        // A second NULL thread whose messages carry both installations (a notification from each).
        $mixed = $this->thread(null, 'Mixed Customer', ['match_status' => 'matched']);
        foreach ([$this->one, $this->two] as $inst) {
            $this->makeOutboundMessage($mixed['conversation'])->forceFill(['installation_id' => $inst->id])->save();
        }

        $agentOne = $this->admin('agent', [$this->one]);
        $agentTwo = $this->admin('agent', [$this->two]);
        $agentBoth = $this->admin('agent', [$this->one, $this->two]);
        $super = $this->admin();

        foreach ([$both, $mixed] as $thread) {
            $id = $thread['conversation']->id;
            foreach (['agent 1' => $agentOne, 'agent 2' => $agentTwo] as $label => $agent) {
                $this->actingAs($agent)->get("/conversations/{$id}")->assertForbidden();
                $this->actingAs($agent)->getJson("/conversations/{$id}/customer")->assertForbidden();
                $this->actingAs($agent)->getJson("/dashboard/poll?conversation={$id}")->assertForbidden();
                $this->actingAs($agent)->postJson("/conversations/{$id}/messages", ['type' => 'text', 'body' => 'x'])->assertForbidden();
                $this->actingAs($agent)->get('/media/'.$thread['media']->id)->assertForbidden();
                $this->assertNotContains($id, $this->listIds($agent), $label);
                $poll = $this->actingAs($agent)->getJson('/dashboard/poll?since='.urlencode(now()->subDay()->format('Y-m-d H:i:s')))->json('conversations');
                $this->assertNotContains($id, array_map('intval', array_column($poll, 'id')), $label);
            }
            $this->actingAs($agentBoth)->get("/conversations/{$id}")->assertOk()->assertSee($thread['profile']);
            $this->actingAs($super)->get("/conversations/{$id}")->assertOk()->assertSee($thread['profile']);
            $this->assertContains($id, $this->listIds($super));
        }
        $this->fake->assertNothingSent();
    }

    public function test_unmatched_threads_are_visible_to_super_admins_only(): void
    {
        $unmatched = $this->thread(null, 'Unknown Sender');
        $id = $unmatched['conversation']->id;
        $agentOne = $this->admin('agent', [$this->one]);
        $agentTwo = $this->admin('agent', [$this->two]);
        $super = $this->admin();

        foreach ([$agentOne, $agentTwo] as $agent) {
            $this->actingAs($agent)->get("/conversations/{$id}")->assertForbidden();
            $this->actingAs($agent)->postJson("/conversations/{$id}/link", ['client_id' => $this->makeClient($this->one, random_int(100, 999))->id])
                ->assertForbidden();
            $this->assertSame([], $this->listIds($agent, ['filter' => 'unmatched']));
            $this->actingAs($agent)->get('/inbox?filter=unmatched')->assertOk()->assertDontSee('Unknown Sender');
        }
        $this->assertNull($unmatched['conversation']->fresh()->whmcs_client_ref_id);

        $this->actingAs($super)->get("/conversations/{$id}")->assertOk()->assertSee('Unknown Sender');
        $this->assertSame([$id], $this->listIds($super, ['filter' => 'unmatched']));
        $this->actingAs($super)->get('/inbox?filter=unmatched')->assertOk()->assertSee('Unknown Sender');

        // §9.1 / ADR-007: an agent granted EVERY installation counts as able to see everything, so the
        // unmatched queue opens for them too; any narrower grant keeps it closed.
        $agentAll = $this->admin('agent', [$this->one, $this->two]);
        $this->actingAs($agentAll)->get("/conversations/{$id}")->assertOk();
        $this->makeInstallation('WHMCS-3');
        $agentAll->forgetVisibleInstallations();
        $this->assertFalse($agentAll->fresh()->can('view', $unmatched['conversation']->fresh()));
    }

    // ---- webhook fixtures through the real endpoint ------------------------------------------------------

    public function test_duplicate_webhook_deliveries_are_stored_and_processed_once(): void
    {
        $raw = $this->metaRaw('webhook_inbound_text');

        $this->postWebhook($raw)->assertOk();
        $this->postWebhook($raw)->assertOk();                               // exact redelivery: same bytes
        $payload = json_decode($raw, true);
        $payload['entry'][0]['time'] = now()->timestamp;                   // redelivery in another envelope
        $this->postWebhook((string) json_encode($payload))->assertOk();

        $this->assertSame(2, WebhookEvent::query()->count());
        $this->assertSame(1, WebhookEvent::query()->where('payload_sha256', hash('sha256', $raw))->count());

        app(WebhookProcessor::class)->processBatch();
        app(WebhookProcessor::class)->processBatch();

        $this->assertSame(['processed', 'processed'], WebhookEvent::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(1, Message::query()->where('wamid', 'wamid.TEST-INBOUND-0001')->count());
        $this->assertSame(1, Conversation::query()->sole()->unread_count);

        // A forged copy is refused before anything is stored.
        $this->postWebhook($raw.' ', 'sha256='.str_repeat('0', 64))->assertUnauthorized();
        $this->assertSame(2, WebhookEvent::query()->count());
    }

    public function test_out_of_order_and_duplicate_status_fixtures_settle_on_the_highest_rank(): void
    {
        $conversation = $this->makeConversation($this->one, $this->shared);
        $message = $this->makeOutboundMessage($conversation);
        $message->forceFill(['status' => 'sending', 'status_rank' => 1])->save();
        $this->assertTrue(MessageStatusMachine::transition($message, 'accepted', ['wamid' => 'wamid.OOO']));

        $deliveredRaw = $this->statusRaw('delivered', 2);
        foreach ([$this->statusRaw('read', 1), $deliveredRaw, $deliveredRaw, $this->statusRaw('sent', 3), $this->statusRaw('delivered', 2, ['x' => 1])] as $raw) {
            $this->postWebhook($raw)->assertOk();
        }
        $this->assertSame(4, WebhookEvent::query()->count(), 'the identical redelivery collapsed at intake');

        app(WebhookProcessor::class)->processBatch();

        $message->refresh();
        $this->assertSame(['read', 4], [$message->status, $message->status_rank]);
        $this->assertSame(['delivered', 'read', 'sent'], MessageStatusEvent::query()->orderBy('status')->pluck('status')->all());
        $this->assertSame(4, WebhookEvent::query()->where('status', 'processed')->count());

        // A late 'delivered' after 'read' never moves the message back.
        $this->postWebhook($this->statusRaw('delivered', 0, ['y' => 2]))->assertOk();
        app(WebhookProcessor::class)->processBatch();
        $this->assertSame('read', $message->fresh()->status);
    }

    // ---- failure injection: central down ----------------------------------------------------------------

    public function test_central_down_backlog_is_replayed_and_each_event_notifies_exactly_once(): void
    {
        $this->enablePaidRule();
        app(InstallationRegistry::class)->recordHeartbeat($this->one, '1.0.0', 0);
        $batch = ['events' => array_map(fn (int $i) => $this->paidEnvelope(1000 + $i, now()->addMinutes($i)->toIso8601String()), range(1, 5))];
        $body = (string) json_encode($batch);

        // A request signed before the outage and delivered after it is refused (±300 s window) and stores nothing.
        $stale = HmacSigner::headers($this->one->public_id, $this->secretOne, 'POST', '/api/v1/events', $body);
        $this->travel(400)->seconds();
        $this->postSigned('/api/v1/events', $body, $stale)->assertUnauthorized();
        $this->assertSame(0, WhmcsEvent::query()->count());

        // Two hours down: the installation shows as silent.
        $this->travel(2)->hours();
        $silent = collect(HealthSnapshot::current()['installations'])->firstWhere('id', $this->one->id);
        $this->assertTrue($silent['silent']);

        // Recovery: the addon re-signs and sends the backlog; the response is lost, so it sends it again.
        $this->postEvents($body)->assertOk()->assertJsonPath('results.4.result', 'accepted');
        $this->postEvents($body)->assertOk()->assertJsonPath('results.0.result', 'duplicate')->assertJsonPath('results.4.result', 'duplicate');
        $this->postSigned('/api/v1/heartbeat', '{"addon_version":"1.0.0","outbox_backlog":0}')->assertOk();
        $this->assertSame(5, WhmcsEvent::query()->count());
        $back = collect(HealthSnapshot::current()['installations'])->firstWhere('id', $this->one->id);
        $this->assertFalse($back['silent']);

        $this->artisan('wagw:run')->assertSuccessful();
        $this->artisan('wagw:run')->assertSuccessful();

        $this->fake->assertSentCount(5);
        $uuids = array_column($this->fake->sent, 'biz_opaque_callback_data');
        $this->assertCount(5, array_unique($uuids));
        $this->assertSame(5, Message::query()->where('status', 'accepted')->count());
        $this->assertSame(5, WhmcsEvent::query()->where('status', 'processed')->count());
    }

    public function test_meta_webhooks_retried_after_a_central_outage_are_processed_once(): void
    {
        // Meta keeps retrying while central is down; on recovery several copies of each delivery arrive.
        $inbound = $this->metaRaw('webhook_inbound_text');
        $status = $this->metaRaw('webhook_status_delivered');
        $conversation = $this->makeConversation($this->one, $this->shared);
        $message = $this->makeOutboundMessage($conversation);
        $message->forceFill(['status' => 'sending', 'status_rank' => 1])->save();
        $this->assertTrue(MessageStatusMachine::transition($message, 'accepted', ['wamid' => 'wamid.TEST-OUTBOUND-0001']));

        foreach (range(1, 3) as $i) {
            $this->postWebhook($inbound)->assertOk();
            $this->postWebhook($status)->assertOk();
        }
        $this->artisan('wagw:run')->assertSuccessful();

        $this->assertSame(2, WebhookEvent::query()->where('status', 'processed')->count());
        $this->assertSame(1, Message::query()->where('direction', 'in')->count());
        $this->assertSame('delivered', $message->fresh()->status);
        $this->assertSame(1, MessageStatusEvent::query()->count());
    }

    // ---- failure injection: WHMCS down -------------------------------------------------------------------

    public function test_whmcs_down_degrades_to_directory_data_keeps_notifications_flowing_and_recovers(): void
    {
        $this->one->forceFill(['whmcs_api_identifier_enc' => 'api-identifier-1', 'whmcs_api_secret_enc' => 'api-secret-1'])->save();
        $client = $this->makeClient($this->one, 42, '+263771000042');
        $conversation = $this->makeConversation($this->one, $this->shared);
        $conversation->forceFill(['whmcs_client_ref_id' => $client->id])->save();
        $admin = $this->admin();
        $this->enablePaidRule();
        $this->whmcsDown = true;

        // Customer panel: directory data only, with a notice.
        $panel = $this->actingAs($admin)->getJson('/conversations/'.$conversation->id.'/customer')->assertOk();
        $this->assertSame('Jane Doe', $panel->json('clients.0.name'));
        $this->assertFalse($panel->json('clients.0.whmcs.available'));
        $this->assertSame('unreachable', $panel->json('clients.0.whmcs.reason'));

        // Client search: directory hits still work; the API fallback reports the installation as unavailable.
        $this->assertCount(1, $this->actingAs($admin)->getJson('/clients/search?q=jane')->assertOk()->json('results'));
        $this->actingAs($admin)->getJson('/clients/search?q=zelda')->assertOk()
            ->assertJsonPath('fallback', true)->assertJsonPath('unavailable', [$this->one->id])->assertJsonCount(0, 'results');

        // Notifications never call WHMCS: the event is planned and sent while WHMCS is down.
        $calls = array_sum($this->whmcsCalls);
        $this->postEvents((string) json_encode(['events' => [$this->paidEnvelope(77, now()->toIso8601String())]]))->assertOk();
        $this->artisan('wagw:run')->assertSuccessful();
        $this->fake->assertSentCount(1);
        $this->assertSame($calls, array_sum($this->whmcsCalls));

        // WHMCS back: live data again, nothing degraded was cached.
        $this->whmcsDown = false;
        $this->actingAs($admin)->getJson('/conversations/'.$conversation->id.'/customer')
            ->assertOk()->assertJsonPath('clients.0.whmcs.available', true);
        $this->actingAs($admin)->getJson('/clients/search?q=zelda')->assertOk()
            ->assertJsonPath('unavailable', [])->assertJsonPath('results.0.name', 'Zelda Moyo');
    }

    // ---- helpers -----------------------------------------------------------------------------------------

    /**
     * A conversation with two unread inbound messages (one carrying media) and a failed outbound notification.
     *
     * @param  array<string, mixed>  $o
     * @return array{conversation: Conversation, inbound: Message, media: Media, outbound: Message, profile: string}
     */
    private function thread(?Installation $inst, string $profile, array $o = []): array
    {
        $contact = WaContact::create(['wa_id' => $o['wa_id'] ?? (string) random_int(10 ** 11, 10 ** 12 - 1), 'profile_name' => $profile]);
        $conversation = Conversation::create([
            'whatsapp_number_id' => $this->shared->id,
            'wa_contact_id' => $contact->id,
            'installation_id' => $inst?->id,
            'match_status' => $o['match_status'] ?? ($inst ? 'matched' : 'unmatched'),
            'last_message_at' => now()->subMinutes(5),
            'last_inbound_at' => now()->subMinutes(5),
            'unread_count' => 2,
        ]);

        $inbound = null;
        foreach (['secret '.($inst?->id === $this->two->id ? 'two' : 'one').' body', 'photo'] as $body) {
            $inbound = new Message([
                'uuid' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'installation_id' => $inst?->id,
                'direction' => 'in', 'kind' => 'inbound', 'type' => $body === 'photo' ? 'image' : 'text', 'body' => $body,
                'priority' => 5, 'wamid' => 'wamid.IN-'.Str::random(12),
            ]);
            $inbound->forceFill(MessageStatusMachine::initial('received'));
            $inbound->save();
        }
        $media = Media::create(['message_id' => $inbound->id, 'meta_media_id' => (string) random_int(10 ** 9, 10 ** 10),
            'mime_type' => 'image/jpeg', 'status' => 'pending']);

        $outbound = $this->makeOutboundMessage($conversation);
        $outbound->forceFill(['status' => 'failed', 'status_rank' => 9, 'failed_at' => now(), 'error_code' => 131000,
            'error_title' => 'Something went wrong', 'attempts' => 1])->save();

        return ['conversation' => $conversation->refresh(), 'inbound' => $inbound, 'media' => $media,
            'outbound' => $outbound->refresh(), 'profile' => $profile];
    }

    /** @param  list<Installation>  $installations */
    private function admin(string $role = 'super_admin', array $installations = []): Admin
    {
        $admin = Admin::create([
            'email' => $role.Str::random(6).'@example.test', 'name' => ucfirst($role), 'role' => $role, 'status' => 'active',
        ]);
        if ($installations !== []) {
            $admin->installations()->attach(array_map(fn (Installation $i) => $i->id, $installations));
        }

        return $admin;
    }

    /** @return list<int> */
    private function listIds(Admin $admin, array $filters = []): array
    {
        return app(Inbox::class)->listQuery($admin, $filters)->pluck('conversations.id')
            ->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    private function enablePaidRule(): void
    {
        $template = MessageTemplate::create([
            'waba_id' => self::WABA_ID, 'meta_template_id' => '111', 'name' => 'invoice_paid', 'language' => 'en_US',
            'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'positional',
            'components_json' => [['type' => 'BODY', 'text' => 'Hi {{1}}, invoice #{{2}} is paid.']],
            'synced_at' => now(),
        ]);
        NotificationRule::create([
            'installation_id' => $this->one->id, 'event_type' => 'invoice.paid', 'enabled' => true,
            'template_id' => $template->id, 'param_map' => ['client.first_name', 'invoice.number'],
            'recipient_policy' => 'whatsapp_field_then_phone', 'consent_required' => true, 'priority' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private function paidEnvelope(int $invoiceId, string $occurredAt): array
    {
        return [
            'event_key' => 'invoice.paid:'.$invoiceId,
            'event_type' => 'invoice.paid',
            'schema_version' => 1,
            'occurred_at' => $occurredAt,
            'client' => [
                'id' => 7, 'first_name' => 'Jane', 'last_name' => 'Doe', 'company' => null, 'email' => 'jane@example.test',
                'country' => 'ZW', 'phone_raw' => '+263 77 123 4123', 'whatsapp_raw' => null,
                'whatsapp_consent' => 'granted', 'status' => 'Active',
            ],
            'subject' => ['invoice' => [
                'id' => $invoiceId, 'number' => 'INV-'.$invoiceId,
                'total' => ['minor' => 1050, 'currency' => 'USD', 'formatted' => '$10.50'],
                'balance' => ['minor' => 0, 'currency' => 'USD', 'formatted' => '$0.00'],
                'due_date' => '2026-12-31',
            ]],
        ];
    }

    private function postEvents(string $body): TestResponse
    {
        return $this->postSigned('/api/v1/events', $body);
    }

    /** @param  array<string, string>|null  $headers */
    private function postSigned(string $path, string $body, ?array $headers = null): TestResponse
    {
        $headers ??= HmacSigner::headers($this->one->public_id, $this->secretOne, 'POST', $path, $body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $path, [], [], [], $server, $body);
    }

    private function postWebhook(string $raw, ?string $signature = null): TestResponse
    {
        return $this->call('POST', '/webhooks/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $raw, self::APP_SECRET),
        ], $raw);
    }

    private function metaRaw(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/meta/'.$name.'.json'));
    }

    /** @param  array<string, mixed>  $extra */
    private function statusRaw(string $status, int $minutesAgo, array $extra = []): string
    {
        $payload = json_decode($this->metaRaw('webhook_status_delivered'), true);
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [[
            'id' => 'wamid.OOO', 'status' => $status, 'timestamp' => (string) now()->subMinutes($minutesAgo)->timestamp,
            'recipient_id' => '15551230001',
        ] + $extra];

        return (string) json_encode($payload);
    }

    private function fakeWhmcs(): void
    {
        Http::fake(function (HttpRequest $request) {
            $action = (string) ($request['action'] ?? '');
            $this->whmcsCalls[$action] = ($this->whmcsCalls[$action] ?? 0) + 1;
            if ($this->whmcsDown) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response(match ($action) {
                'GetClients' => ['result' => 'success', 'totalresults' => 1, 'clients' => ['client' => [[
                    'id' => 901, 'firstname' => 'Zelda', 'lastname' => 'Moyo', 'companyname' => '', 'email' => 'zelda@example.test', 'status' => 'Active',
                ]]]],
                'GetClientsProducts' => ['result' => 'success', 'totalresults' => 0, 'products' => ['product' => []]],
                'GetClientsDomains' => ['result' => 'success', 'totalresults' => 0, 'domains' => ['domain' => []]],
                'GetInvoices' => ['result' => 'success', 'totalresults' => 0, 'invoices' => ['invoice' => []]],
                default => ['result' => 'error', 'message' => 'unexpected'],
            });
        });
    }
}
