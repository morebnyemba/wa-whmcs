<?php

namespace Tests\Feature;

use App\Domain\Admin\Admin;
use App\Domain\Audit\AuditLog;
use App\Domain\Contacts\WaContact;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Media;
use App\Domain\Conversations\Message;
use App\Domain\Integrations\Installation;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Outbound\OutboundSender;
use App\Domain\Templates\MessageTemplate;
use App\Domain\WhatsApp\ErrorClassifier;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\SendResult;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** T-18: admin replies: text in the window, templates outside it, media (FR-11, FR-14, §6.4, §8.1). */
class ReplyTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private Installation $one;

    private Installation $two;

    private WhatsappNumber $shared;

    private FakeGateway $fake;

    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->fake = new FakeGateway;
        $this->app->instance(WhatsAppGateway::class, $this->fake);
        $this->mediaRoot = storage_path('framework/testing/media-t18');
        config(['wagw.media.path' => $this->mediaRoot, 'wagw.replies.media_enabled' => false]);
        $this->one = $this->makeInstallation('WHMCS-1');
        $this->two = $this->makeInstallation('WHMCS-2');
        $this->shared = $this->makeSharedNumber();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->mediaRoot);
        parent::tearDown();
    }

    // ---- free text ---------------------------------------------------------------------------------

    public function test_text_inside_the_window_is_persisted_sent_and_returns_201(): void
    {
        $conv = $this->conversation($this->one, open: true);
        $admin = $this->admin('agent', [$this->one]);

        $res = $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'text', 'text' => "  Hello, how can we help?\nThanks  "]);

        $res->assertCreated()->assertJsonPath('status', 'accepted')->assertJsonPath('message.tick', 'sent');
        $message = Message::query()->sole();
        $this->assertSame('out', $message->direction);
        $this->assertSame('reply', $message->kind);
        $this->assertSame('text', $message->type);
        $this->assertSame("Hello, how can we help?\nThanks", $message->body);
        $this->assertSame((int) $admin->id, (int) $message->sent_by_admin_id);
        $this->assertSame((int) $this->one->id, (int) $message->installation_id);
        $this->assertSame('accepted', $message->status, 'an API 200 is accepted, never delivered');
        $this->assertNotNull($message->wamid);
        $res->assertJsonPath('uuid', $message->uuid)->assertJsonPath('wamid', $message->wamid);

        $this->fake->assertSentCount(1);
        $this->fake->assertSentTo($conv->waContact->wa_id, 'text');
        $this->assertSame($message->uuid, $this->fake->sent[0]['biz_opaque_callback_data']);
        $this->assertSame("Hello, how can we help?\nThanks", $this->fake->sent[0]['payload']['text']['body']);

        $conv->refresh();
        $this->assertSame('Hello, how can we help? Thanks', $conv->last_message_preview);
        $audit = AuditLog::query()->where('action', 'conversation_reply')->sole();
        $this->assertSame((int) $message->id, (int) $audit->meta['message_id']);
        $this->assertArrayNotHasKey('text', $audit->meta, 'message bodies are never audited');
    }

    public function test_server_rejects_free_text_when_the_window_is_closed(): void
    {
        $this->template();
        $closed = $this->conversation($this->one, lastInbound: now()->subHours(25));
        $never = $this->conversation($this->one);
        $admin = $this->admin();

        foreach ([$closed, $never] as $conv) {
            $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'window_closed')
                ->assertJsonPath('templates.0.name', 'invoice_due');
        }

        // The no-JS form path (UI bypassed) is refused the same way.
        $this->actingAs($admin)->post($this->url($closed), ['type' => 'text', 'text' => 'Hi'])
            ->assertRedirect(route('conversations.show', $closed->id))
            ->assertSessionHasErrors('reply');

        $this->assertSame(0, Message::query()->count());
        $this->fake->assertNothingSent();
    }

    public function test_window_closing_between_persist_and_send_is_still_enforced_by_the_sender(): void
    {
        // Meta's own re-engagement error (131047) maps to window_closed too.
        $conv = $this->conversation($this->one, open: true);
        $this->fake->failNextSendWithCode(131047, 400, 'Re-engagement message');

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'window_closed')
            ->assertJsonPath('message.tick', 'failed');
        $this->assertSame('failed', Message::query()->sole()->status);
    }

    public function test_window_closing_after_persist_is_refused_locally_as_window_closed(): void
    {
        $conv = $this->conversation($this->one, open: true);
        // The window closes right after the reply is persisted: OutboundSender's own check must refuse it.
        Message::created(function (Message $m) use ($conv): void {
            DB::table('conversations')->where('id', $conv->id)
                ->update(['last_inbound_at' => now()->subHours(25)->format('Y-m-d H:i:s')]);
        });

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'window_closed')
            ->assertJsonPath('message.tick', 'failed');
        $this->assertSame('failed', Message::query()->sole()->status);
        $this->fake->assertNothingSent();
    }

    public function test_opted_out_conversation_returns_409(): void
    {
        $conv = $this->conversation($this->one, open: true);
        $conv->forceFill(['opted_out_at' => now()])->save();
        $tpl = $this->template();

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])
            ->assertStatus(409)->assertJsonPath('error.code', 'opted_out');
        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'template', 'template_id' => $tpl->id, 'params' => ['1' => 'a', '2' => 'b']])
            ->assertStatus(409);

        $this->assertSame(0, Message::query()->count());
        $this->fake->assertNothingSent();
    }

    public function test_access_is_scoped_by_conversation_policy(): void
    {
        $other = $this->conversation($this->two, open: true);
        $unassigned = $this->conversation(null, open: true);
        $agent = $this->admin('agent', [$this->one]);

        $this->post($this->url($other), ['type' => 'text', 'text' => 'Hi'])->assertRedirect('/login');
        $this->actingAs($agent)->postJson($this->url($other), ['type' => 'text', 'text' => 'Hi'])->assertForbidden();
        $this->actingAs($agent)->postJson($this->url($unassigned), ['type' => 'text', 'text' => 'Hi'])->assertForbidden();
        $this->actingAs($agent)->postJson('/conversations/999999/messages', ['type' => 'text', 'text' => 'Hi'])->assertNotFound();

        $disabled = $this->admin();
        $disabled->forceFill(['status' => 'disabled'])->save();
        $status = $this->actingAs($disabled)->postJson($this->url($other), ['type' => 'text', 'text' => 'Hi'])->status();
        $this->assertContains($status, [401, 403], 'a disabled admin cannot reply');

        $this->assertSame(0, Message::query()->count());
        $this->fake->assertNothingSent();
    }

    public function test_invalid_input_is_rejected(): void
    {
        $conv = $this->conversation($this->one, open: true);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'text', 'text' => str_repeat('a', 4097)])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_request');
        $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'text', 'text' => '   '])
            ->assertStatus(422);
        $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'sticker'])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_request');
        $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'template'])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_request');

        $this->assertSame(0, Message::query()->count());
    }

    // ---- persist before send, 201 / 202 ------------------------------------------------------------

    public function test_message_is_persisted_before_meta_is_called(): void
    {
        $conv = $this->conversation($this->one, open: true);
        $seen = [];
        $gateway = new class($seen) extends FakeGateway
        {
            public function __construct(private array &$seen)
            {
                parent::__construct();
            }

            public function sendText(string $phoneNumberId, string $to, string $body, string $callbackData, bool $previewUrl = false): SendResult
            {
                $this->seen[] = DB::table('messages')->where('uuid', $callbackData)->value('status');

                return parent::sendText($phoneNumberId, $to, $body, $callbackData, $previewUrl);
            }
        };
        $this->app->instance(WhatsAppGateway::class, $gateway);

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])->assertCreated();

        $this->assertSame(['sending'], $seen, 'the row exists (claimed) when the request goes to Meta');
    }

    public function test_unknown_outcome_returns_202_and_leaves_it_to_the_runner(): void
    {
        $conv = $this->conversation($this->one, open: true);
        $this->fake->timeoutAfterWrite();

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])
            ->assertStatus(202)->assertJsonPath('status', 'unknown')->assertJsonPath('wamid', null);

        $message = Message::query()->sole();
        $this->assertSame('unknown', $message->status);
        $this->assertNotNull($message->next_attempt_at, 'the unknown-outcome sweep decides, not a blind retry');
        $this->fake->assertSentCount(1);
    }

    public function test_slow_or_failing_meta_returns_202_queued(): void
    {
        $conv = $this->conversation($this->one, open: true);
        $this->fake->timeoutBeforeWrite();

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])
            ->assertStatus(202)->assertJsonPath('status', 'deferred');
        $this->assertSame('deferred', Message::query()->sole()->status);
    }

    public function test_paused_sender_queues_the_reply_with_202_and_no_send(): void
    {
        $conv = $this->conversation($this->one, open: true);
        SystemStatus::put(OutboundSender::PAUSE_KEY, ['until' => now()->addMinutes(10)->toIso8601String()]);

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])
            ->assertStatus(202)->assertJsonPath('status', 'queued');

        $this->assertSame('queued', Message::query()->sole()->status);
        $this->fake->assertNothingSent();
    }

    public function test_terminal_meta_error_returns_422_send_failed_with_the_failed_row(): void
    {
        $conv = $this->conversation($this->one, open: true);
        $this->fake->failNextSend(ErrorClassifier::CLASS_TERMINAL, 131026, 'Message undeliverable');

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])
            ->assertStatus(422)->assertJsonPath('error.code', 'send_failed')
            ->assertJsonPath('message.error_title', 'Message undeliverable');
    }

    // ---- templates -----------------------------------------------------------------------------------

    public function test_template_outside_the_window_is_rendered_and_sent(): void
    {
        $tpl = $this->template();
        $conv = $this->conversation($this->one, lastInbound: now()->subDays(3));

        $res = $this->actingAs($this->admin())->postJson($this->url($conv), [
            'type' => 'template', 'template_id' => $tpl->id, 'params' => ['1' => 'Jane', '2' => "INV-\n42"],
        ]);

        $res->assertCreated()->assertJsonPath('message.type', 'template');
        $message = Message::query()->sole();
        $this->assertSame('Hi Jane, invoice INV- 42 is due.', $message->body);
        $this->assertSame((int) $tpl->id, (int) $message->template_id);
        $this->assertSame('invoice_due', $message->template_params['name']);

        $sent = $this->fake->sent[0];
        $this->assertSame('template', $sent['type']);
        $this->assertSame('invoice_due', $sent['payload']['template']['name']);
        $this->assertSame('en_US', $sent['payload']['template']['language']['code']);
        $this->assertSame([['type' => 'body', 'parameters' => [
            ['type' => 'text', 'text' => 'Jane'], ['type' => 'text', 'text' => 'INV- 42'],
        ]]], $sent['payload']['template']['components']);
    }

    public function test_named_template_with_header_and_button(): void
    {
        $tpl = $this->template('order_ready', [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order {{order}}'],
            ['type' => 'BODY', 'text' => 'Hi {{name}}, order {{order}} is ready.'],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Track', 'url' => 'https://example.test/t/{{code}}']]],
        ], 'named');
        $conv = $this->conversation($this->one);

        $this->actingAs($this->admin())->postJson($this->url($conv), [
            'type' => 'template', 'template_id' => $tpl->id, 'params' => ['name' => 'Jane', 'order' => 'A1', 'code' => 'x y'],
        ])->assertCreated();

        $components = $this->fake->sent[0]['payload']['template']['components'];
        $this->assertSame(['type' => 'header', 'parameters' => [['type' => 'text', 'text' => 'A1', 'parameter_name' => 'order']]], $components[0]);
        $this->assertSame('x%20y', $components[2]['parameters'][0]['text']);
        $this->assertSame('Hi Jane, order A1 is ready.', Message::query()->sole()->body);
    }

    public function test_missing_template_param_returns_422_and_sends_nothing(): void
    {
        $tpl = $this->template();
        $conv = $this->conversation($this->one);

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'template', 'template_id' => $tpl->id, 'params' => ['1' => 'Jane', '2' => '  ']])
            ->assertStatus(422)->assertJsonPath('error.code', 'missing_param')->assertJsonPath('param', '2');
        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'template', 'template_id' => $tpl->id])
            ->assertStatus(422)->assertJsonPath('error.code', 'missing_param')->assertJsonPath('param', '1');

        $this->assertSame(0, Message::query()->count());
        $this->fake->assertNothingSent();
    }

    public function test_unapproved_foreign_or_media_header_templates_are_rejected(): void
    {
        $conv = $this->conversation($this->one);
        $paused = $this->template('paused_one', status: 'PAUSED');
        $foreign = $this->template('foreign_one', waba: '999');
        $media = $this->template('with_image', [
            ['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Look'],
        ]);
        $admin = $this->admin();

        foreach ([$paused, $foreign] as $tpl) {
            $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'template', 'template_id' => $tpl->id, 'params' => ['1' => 'a', '2' => 'b']])
                ->assertStatus(422)->assertJsonPath('error.code', 'template_not_approved');
        }
        $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'template', 'template_id' => $media->id])
            ->assertStatus(422)->assertJsonPath('error.code', 'template_not_supported');
        $this->actingAs($admin)->postJson($this->url($conv), ['type' => 'template', 'template_id' => 999999])
            ->assertStatus(422)->assertJsonPath('error.code', 'template_not_approved');

        $this->assertSame(0, Message::query()->count());
        $this->fake->assertNothingSent();
    }

    // ---- media (Later flag) -----------------------------------------------------------------------------

    public function test_media_is_refused_while_the_flag_is_off(): void
    {
        $conv = $this->conversation($this->one, open: true);

        $this->actingAs($this->admin())->postJson($this->url($conv), [
            'type' => 'media', 'file' => UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg'),
        ])->assertStatus(422)->assertJsonPath('error.code', 'media_disabled');
        $this->assertSame(0, Message::query()->count());
    }

    public function test_image_and_pdf_are_uploaded_to_meta_then_sent_by_media_id(): void
    {
        config(['wagw.replies.media_enabled' => true]);
        $conv = $this->conversation($this->one, open: true);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson($this->url($conv), [
            'type' => 'media', 'file' => UploadedFile::fake()->create('photo.png', 20, 'image/png'), 'caption' => 'Your receipt',
        ])->assertCreated()->assertJsonPath('message.type', 'image')->assertJsonPath('message.media.0.mime_type', 'image/png');

        $this->actingAs($admin)->postJson($this->url($conv), [
            'type' => 'media', 'file' => UploadedFile::fake()->create('invoice.pdf', 40, 'application/pdf'),
        ])->assertCreated()->assertJsonPath('message.type', 'document');

        $this->assertSame(['image', 'document'], array_column($this->fake->sent, 'type'));
        $this->assertSame('Your receipt', $this->fake->sent[0]['payload']['image']['caption']);
        $media = Media::query()->orderBy('id')->get();
        $this->assertCount(2, $media);
        foreach ($media as $i => $m) {
            $this->assertStringStartsWith('fake-media-', $m->meta_media_id);
            $this->assertSame($m->meta_media_id, $this->fake->sent[$i]['payload'][$this->fake->sent[$i]['type']]['id']);
            $this->assertSame('stored', $m->status);
            $this->assertFileExists($this->mediaRoot.'/'.$m->storage_path);
        }

        // The stored copy is viewable through the authorised media route.
        $this->actingAs($admin)->get(route('media.show', $media[0]->id))->assertOk();
    }

    public function test_media_rules(): void
    {
        config(['wagw.replies.media_enabled' => true]);
        $open = $this->conversation($this->one, open: true);
        $closed = $this->conversation($this->one, lastInbound: now()->subDays(2));
        $admin = $this->admin();

        $this->actingAs($admin)->postJson($this->url($open), [
            'type' => 'media', 'file' => UploadedFile::fake()->create('x.svg', 1, 'image/svg+xml'),
        ])->assertStatus(422)->assertJsonPath('error.code', 'invalid_media');
        $this->actingAs($admin)->postJson($this->url($open), [
            'type' => 'media', 'file' => UploadedFile::fake()->create('big.jpg', 6 * 1024, 'image/jpeg'),
        ])->assertStatus(422)->assertJsonPath('error.code', 'invalid_media');
        $this->actingAs($admin)->postJson($this->url($closed), [
            'type' => 'media', 'file' => UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg'),
        ])->assertStatus(422)->assertJsonPath('error.code', 'window_closed');

        $this->assertSame(0, Message::query()->count());
        $this->fake->assertNothingSent();
    }

    public function test_failed_upload_fails_the_persisted_message_and_sends_nothing(): void
    {
        config(['wagw.replies.media_enabled' => true]);
        $conv = $this->conversation($this->one, open: true);
        $this->fake->failNextCall(ErrorClassifier::CLASS_RETRYABLE, null, 'Upload timeout');

        $this->actingAs($this->admin())->postJson($this->url($conv), [
            'type' => 'media', 'file' => UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg'),
        ])->assertStatus(502)->assertJsonPath('error.code', 'media_upload_failed');

        $message = Message::query()->sole();
        $this->assertSame('failed', $message->status);
        $this->fake->assertNothingSent();
    }

    // ---- shared number and the view -------------------------------------------------------------------

    public function test_reply_on_a_cross_installation_thread_takes_the_latest_visible_installation(): void
    {
        $conv = $this->conversation(null, open: true, matchStatus: 'matched');
        $prior = $this->makeOutboundMessage($conv, 'queued');
        $prior->forceFill(['installation_id' => $this->two->id])->save();

        $this->actingAs($this->admin())->postJson($this->url($conv), ['type' => 'text', 'text' => 'Hi'])->assertCreated();

        $reply = Message::query()->where('kind', 'reply')->sole();
        $this->assertSame((int) $this->two->id, (int) $reply->installation_id);
    }

    public function test_conversation_view_has_the_composer_and_template_picker(): void
    {
        $this->template();
        $this->template('paused_one', status: 'PAUSED');
        $open = $this->conversation($this->one, open: true);
        $closed = $this->conversation($this->one);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('conversations.show', $open->id))->assertOk()
            ->assertSee('data-window-open="1"', false)
            ->assertSee('name="text"', false)
            ->assertSee(route('conversations.reply', $open->id), false)
            ->assertSee('invoice_due')
            ->assertDontSee('paused_one')
            ->assertSee('name="params[1]"', false)
            ->assertSee('name="params[2]"', false)
            ->assertDontSee('name="file"', false);

        config(['wagw.replies.media_enabled' => true]);
        $this->actingAs($admin)->get(route('conversations.show', $closed->id))->assertOk()
            ->assertSee('data-window-open="0"', false)
            ->assertSee('id="template-picker" data-composer-pop>', false) // opens over the chat on demand
            ->assertSee('name="file"', false);
    }

    // ---- helpers ---------------------------------------------------------------------------------------

    private function url(Conversation $conv): string
    {
        return '/conversations/'.$conv->id.'/messages';
    }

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

    private function conversation(?Installation $inst, bool $open = false, mixed $lastInbound = null, ?string $matchStatus = null): Conversation
    {
        $contact = WaContact::create(['wa_id' => (string) random_int(10 ** 11, 10 ** 12 - 1)]);

        return Conversation::create([
            'whatsapp_number_id' => $this->shared->id,
            'wa_contact_id' => $contact->id,
            'installation_id' => $inst?->id,
            'match_status' => $matchStatus ?? ($inst ? 'matched' : 'unmatched'),
            'last_message_at' => now()->subHour(),
            'last_inbound_at' => $open ? now()->subHour() : $lastInbound,
        ])->refresh()->load(['waContact', 'whatsappNumber']);
    }

    /** @param  list<array<string, mixed>>|null  $components */
    private function template(string $name = 'invoice_due', ?array $components = null, string $style = 'positional',
        string $status = 'APPROVED', ?string $waba = null): MessageTemplate
    {
        return MessageTemplate::create([
            'waba_id' => $waba ?? $this->shared->waba_id,
            'meta_template_id' => (string) random_int(1000, 999999),
            'name' => $name,
            'language' => 'en_US',
            'category' => 'UTILITY',
            'meta_status' => $status,
            'param_style' => $style,
            'components_json' => $components ?? [['type' => 'BODY', 'text' => 'Hi {{1}}, invoice {{2}} is due.']],
            'synced_at' => now(),
        ]);
    }
}
