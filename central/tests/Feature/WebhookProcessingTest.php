<?php

namespace Tests\Feature;

use App\Domain\Contacts\WaContact;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\ConversationService;
use App\Domain\Conversations\CustomerServiceWindow;
use App\Domain\Conversations\Media;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusEvent;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Webhooks\InlineAfterAck;
use App\Domain\Webhooks\MediaFetcher;
use App\Domain\Webhooks\TemplateStatusHandler;
use App\Domain\Webhooks\WebhookEvent;
use App\Domain\Webhooks\WebhookIntake;
use App\Domain\Webhooks\WebhookProcessor;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\GatewayFixtures;
use Tests\Support\MetaFixtures;
use Tests\TestCase;

/** T-15: webhook processing (inbound, statuses, templates, media), FR-7, FR-8, FR-14, §6.2, §6.3, §7.2. */
class WebhookProcessingTest extends TestCase
{
    use GatewayFixtures, MetaFixtures, RefreshDatabase;

    private const PHONE_NUMBER_ID = '200000000000001';

    private const WA_ID = '15551230001';

    private WhatsappNumber $number;

    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 12:00:00');
        Http::preventStrayRequests();
        $this->mediaRoot = storage_path('framework/testing/media-'.Str::lower((string) Str::ulid()));
        config(['wagw.media.path' => $this->mediaRoot]);
        $this->app->instance(WhatsAppGateway::class, new FakeGateway);

        $this->number = WhatsappNumber::create([
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'display_phone_number' => '15550000001',
            'waba_id' => '100000000000001',
            'installation_id' => null,
            'label' => 'Shared number',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->mediaRoot);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- inbound ---------------------------------------------------------------------------------------

    public function test_inbound_text_creates_contact_conversation_and_message_and_anchors_the_window(): void
    {
        $id = $this->storeRaw($this->fixtureRaw('webhook_inbound_text'));

        $this->processor()->process(WebhookEvent::query()->findOrFail($id));

        $event = WebhookEvent::query()->findOrFail($id);
        $this->assertSame('processed', $event->status);
        $this->assertNull($event->claim_token);
        $this->assertNotNull($event->processed_at);

        $contact = WaContact::query()->sole();
        $this->assertSame(self::WA_ID, $contact->wa_id);
        $this->assertSame('Test Customer', $contact->profile_name);

        $conversation = Conversation::query()->sole();
        $this->assertSame($this->number->id, (int) $conversation->whatsapp_number_id);
        $this->assertSame('unmatched', $conversation->match_status);
        $this->assertNull($conversation->installation_id);
        $this->assertSame(1, $conversation->unread_count);
        $this->assertSame('2025-12-16 00:00:00', $conversation->last_inbound_at->format('Y-m-d H:i:s'));
        $this->assertSame('Hello, I have a question about my invoice', $conversation->last_message_preview);

        $message = Message::query()->sole();
        $this->assertSame('wamid.TEST-INBOUND-0001', $message->wamid);
        $this->assertSame(['in', 'inbound', 'text', 'received', 0], [$message->direction, $message->kind, $message->type, $message->status, $message->status_rank]);
        $this->assertSame('Hello, I have a question about my invoice', $message->body);
    }

    public function test_duplicate_wamid_is_ignored_even_in_a_different_delivery(): void
    {
        $first = $this->storeRaw($this->fixtureRaw('webhook_inbound_text'));
        // Same message, different bytes (Meta redelivery with another envelope): a new webhook row, same wamid.
        $payload = $this->metaFixture('webhook_inbound_text');
        $payload['entry'][0]['changes'][0]['value']['contacts'][0]['profile']['name'] = 'Renamed';
        $second = $this->store($payload);
        $this->assertNotSame($first, $second);

        $stats = $this->processor()->processBatch();

        $this->assertSame(2, $stats['processed']);
        $this->assertSame(1, Message::query()->count());
        $this->assertSame(1, Conversation::query()->sole()->unread_count);
        $this->assertSame(['processed', 'processed'], WebhookEvent::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_window_anchor_only_moves_forward_and_window_state_follows_it(): void
    {
        $this->store($this->inbound(['id' => 'wamid.NEW', 'type' => 'text', 'text' => ['body' => 'new'], 'timestamp' => (string) now()->subHour()->timestamp]));
        $this->store($this->inbound(['id' => 'wamid.OLD', 'type' => 'text', 'text' => ['body' => 'old'], 'timestamp' => (string) now()->subHours(30)->timestamp]));
        $this->processor()->processBatch();

        $conversation = Conversation::query()->sole();
        $this->assertSame(now()->subHour()->format('Y-m-d H:i:s'), $conversation->last_inbound_at->format('Y-m-d H:i:s'));
        $this->assertSame('new', $conversation->last_message_preview);
        $this->assertSame(2, $conversation->unread_count);

        $this->assertTrue(CustomerServiceWindow::isOpen($conversation));
        $this->assertSame(23 * 3600, CustomerServiceWindow::secondsLeft($conversation));
        $this->assertSame(now()->addHours(23)->toIso8601String(), CustomerServiceWindow::state($conversation)['expires_at']);
        $this->assertFalse(CustomerServiceWindow::isOpen($conversation, now()->addHours(23)));
        $this->assertFalse(CustomerServiceWindow::isOpen(null));
        $this->assertSame(['open' => false, 'expires_at' => null, 'seconds_left' => 0], CustomerServiceWindow::state(null));
    }

    public function test_future_timestamps_are_clamped_to_now(): void
    {
        $this->store($this->inbound(['id' => 'wamid.F', 'type' => 'text', 'text' => ['body' => 'x'], 'timestamp' => (string) now()->addDay()->timestamp]));
        $this->processor()->processBatch();

        $this->assertSame(now()->format('Y-m-d H:i:s'), Conversation::query()->sole()->last_inbound_at->format('Y-m-d H:i:s'));
    }

    public function test_a_system_notice_does_not_open_the_customer_service_window(): void
    {
        $this->store($this->inbound(['id' => 'wamid.SYS', 'type' => 'system',
            'system' => ['body' => 'User changed number', 'type' => 'user_changed_number']]));
        $this->processor()->processBatch();

        $conversation = Conversation::query()->sole();
        $this->assertNull($conversation->last_inbound_at);
        $this->assertFalse(CustomerServiceWindow::isOpen($conversation));
        $this->assertSame(['unsupported', null], [Message::query()->sole()->type, Message::query()->sole()->body]);
    }

    public function test_stop_sets_opted_out_at_but_a_sentence_containing_stop_does_not(): void
    {
        $this->store($this->inbound(['id' => 'wamid.S1', 'type' => 'text', 'text' => ['body' => 'Please do not stop my service']]));
        $this->processor()->processBatch();
        $this->assertNull(Conversation::query()->sole()->opted_out_at);

        $this->store($this->inbound(['id' => 'wamid.S2', 'type' => 'text', 'text' => ['body' => '  stop! ']]));
        $this->processor()->processBatch();
        $optedOut = Conversation::query()->sole()->opted_out_at;
        $this->assertNotNull($optedOut);

        // A later UNSUBSCRIBE keeps the first opt-out time.
        Carbon::setTestNow(now()->addHour());
        $this->store($this->inbound(['id' => 'wamid.S3', 'type' => 'text', 'text' => ['body' => 'UNSUBSCRIBE']]));
        $this->processor()->processBatch();
        $this->assertEquals($optedOut, Conversation::query()->sole()->opted_out_at);

        $this->assertTrue(ConversationService::isStopKeyword('Stop all'));
        $this->assertFalse(ConversationService::isStopKeyword('stopped'));
    }

    public function test_unknown_message_types_are_stored_as_unsupported_and_other_types_are_mapped(): void
    {
        $this->store($this->inbound(
            ['id' => 'wamid.T1', 'type' => 'some_future_type', 'some_future_type' => ['x' => 1]],
            ['id' => 'wamid.T2', 'type' => 'location', 'location' => ['latitude' => -17.8, 'longitude' => 31.05, 'name' => 'Office']],
            ['id' => 'wamid.T3', 'type' => 'button', 'button' => ['text' => 'Yes', 'payload' => 'yes']],
            ['id' => 'wamid.T4', 'type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'a', 'title' => 'Billing']]],
            ['id' => 'wamid.T5', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.X', 'emoji' => "\u{1F44D}"]],
        ));
        $this->processor()->processBatch();

        $rows = Message::query()->orderBy('id')->get(['wamid', 'type', 'body'])->map(fn ($m) => [$m->wamid, $m->type, $m->body])->all();
        $this->assertSame([
            ['wamid.T1', 'unsupported', null],
            ['wamid.T2', 'location', 'Office (-17.8, 31.05)'],
            ['wamid.T3', 'interactive', 'Yes'],
            ['wamid.T4', 'interactive', 'Billing'],
            ['wamid.T5', 'reaction', "\u{1F44D}"],
        ], $rows);
    }

    public function test_messages_for_an_unknown_phone_number_id_are_skipped_without_failing(): void
    {
        $payload = $this->inbound(['id' => 'wamid.U', 'type' => 'text', 'text' => ['body' => 'hi']]);
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '999';
        $id = $this->store($payload);

        $this->processor()->processBatch();

        $this->assertSame('processed', WebhookEvent::query()->findOrFail($id)->status);
        $this->assertSame(0, Message::query()->count());
    }

    public function test_inbound_on_an_unassigned_thread_inherits_the_recent_outbound_installation(): void
    {
        $inst = $this->makeInstallation();
        $contact = WaContact::create(['wa_id' => self::WA_ID]);
        $conversation = Conversation::create(['whatsapp_number_id' => $this->number->id, 'wa_contact_id' => $contact->id,
            'installation_id' => null, 'match_status' => 'unmatched', 'last_message_at' => now()]);
        $out = $this->makeOutboundMessage($conversation, 'queued');
        $out->forceFill(['installation_id' => $inst->id])->save();

        $this->store($this->inbound(['id' => 'wamid.I1', 'type' => 'text', 'text' => ['body' => 'thanks']]));
        $this->processor()->processBatch();

        $this->assertSame($inst->id, (int) Message::query()->where('wamid', 'wamid.I1')->value('installation_id'));

        // Older than 7 days: no inheritance.
        $out->forceFill(['created_at' => now()->subDays(8)])->save();
        $this->store($this->inbound(['id' => 'wamid.I2', 'type' => 'text', 'text' => ['body' => 'again']]));
        $this->processor()->processBatch();
        $this->assertNull(Message::query()->where('wamid', 'wamid.I2')->value('installation_id'));
    }

    // ---- statuses --------------------------------------------------------------------------------------

    public function test_status_delivered_records_pricing_and_advances_the_message(): void
    {
        $message = $this->acceptedMessage('wamid.TEST-OUTBOUND-0001');
        $id = $this->storeRaw($this->fixtureRaw('webhook_status_delivered'));

        $this->processor()->processBatch();

        $message->refresh();
        $this->assertSame(['delivered', 3], [$message->status, $message->status_rank]);
        $this->assertSame('2025-12-16 00:01:00', $message->delivered_at->format('Y-m-d H:i:s'));

        $event = MessageStatusEvent::query()->sole();
        $this->assertSame([$message->id, 'delivered', 'utility', true, $id],
            [(int) $event->message_id, $event->status, $event->pricing_category, $event->billable, (int) $event->webhook_event_id]);
    }

    public function test_out_of_order_statuses_keep_the_highest_rank_and_duplicates_are_ignored(): void
    {
        $message = $this->acceptedMessage('wamid.OOO');
        $this->store($this->statuses(['id' => 'wamid.OOO', 'status' => 'read', 'timestamp' => (string) now()->subMinute()->timestamp]));
        $this->store($this->statuses(['id' => 'wamid.OOO', 'status' => 'delivered', 'timestamp' => (string) now()->subMinutes(2)->timestamp]));
        $this->store($this->statuses(['id' => 'wamid.OOO', 'status' => 'delivered', 'timestamp' => (string) now()->subMinutes(2)->timestamp, 'x' => 1]));
        $this->store($this->statuses(['id' => 'wamid.OOO', 'status' => 'sent', 'timestamp' => (string) now()->subMinutes(3)->timestamp]));

        $stats = $this->processor()->processBatch();

        $this->assertSame(4, $stats['processed']);
        $message->refresh();
        $this->assertSame(['read', 4], [$message->status, $message->status_rank]);
        $this->assertNull($message->delivered_at);
        $this->assertSame(['delivered', 'read', 'sent'], MessageStatusEvent::query()->orderBy('status')->pluck('status')->all());
    }

    public function test_failed_status_is_final_with_error_details(): void
    {
        $message = $this->acceptedMessage('wamid.FAIL');
        $this->store($this->statuses(['id' => 'wamid.FAIL', 'status' => 'failed', 'timestamp' => (string) now()->timestamp,
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]));
        $this->store($this->statuses(['id' => 'wamid.FAIL', 'status' => 'read', 'timestamp' => (string) now()->timestamp]));

        $this->processor()->processBatch();

        $message->refresh();
        $this->assertSame(['failed', 9, 131026, 'Message undeliverable'], [$message->status, $message->status_rank, $message->error_code, $message->error_title]);
        $this->assertSame(131026, (int) MessageStatusEvent::query()->where('status', 'failed')->value('error_code'));
    }

    public function test_unknown_outcome_is_resolved_by_callback_data(): void
    {
        $conversation = $this->makeConversation(null, $this->number);
        $message = $this->makeOutboundMessage($conversation, 'queued');
        $this->setStatus($message, 'unknown', ['next_attempt_at' => now()->addMinutes(15)]);
        $this->assertNull($message->wamid);

        $this->store($this->statuses(['id' => 'wamid.LATE', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp,
            'biz_opaque_callback_data' => $message->uuid]));
        $this->processor()->processBatch();

        $message->refresh();
        $this->assertSame('wamid.LATE', $message->wamid);
        $this->assertSame(['delivered', 3], [$message->status, $message->status_rank]);
        $this->assertNotNull($message->accepted_at);
        $this->assertNull($message->next_attempt_at);
        $this->assertSame($message->id, (int) MessageStatusEvent::query()->sole()->message_id);
    }

    public function test_status_for_a_message_still_sending_is_retried_later_without_recording(): void
    {
        $conversation = $this->makeConversation(null, $this->number);
        $message = $this->makeOutboundMessage($conversation, 'queued');
        $this->setStatus($message, 'sending', ['claimed_until' => now()->addMinute()]);

        $id = $this->store($this->statuses(['id' => 'wamid.RACE', 'status' => 'sent', 'timestamp' => (string) now()->timestamp,
            'biz_opaque_callback_data' => $message->uuid]));
        $this->processor()->processBatch();

        $event = WebhookEvent::query()->findOrFail($id);
        $this->assertSame('failed', $event->status);
        $this->assertSame(0, MessageStatusEvent::query()->count());
        $this->assertSame(now()->addMinute()->format('Y-m-d H:i:s'), $event->next_attempt_at->format('Y-m-d H:i:s'));

        // The sender times out meanwhile (unknown); the retry resolves it.
        $this->setStatus($message->refresh(), 'unknown', ['claimed_until' => null]);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->processor()->processBatch();

        $this->assertSame('processed', WebhookEvent::query()->findOrFail($id)->status);
        $this->assertSame(['accepted', 'wamid.RACE'], [$message->refresh()->status, $message->wamid]);
    }

    public function test_status_for_an_unknown_wamid_is_recorded_as_history_only(): void
    {
        $this->store($this->statuses(['id' => 'wamid.NOT-OURS', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp]));
        $this->processor()->processBatch();

        $event = MessageStatusEvent::query()->sole();
        $this->assertNull($event->message_id);
    }

    // ---- templates -------------------------------------------------------------------------------------

    public function test_template_pause_auto_disables_rules_and_raises_an_alert(): void
    {
        $inst = $this->makeInstallation();
        $template = $this->makeTemplate();
        $rule = NotificationRule::create(['installation_id' => $inst->id, 'event_type' => 'invoice.paid', 'enabled' => true,
            'template_id' => $template->id, 'param_map' => [], 'priority' => 1, 'updated_at' => now()]);

        $this->store($this->templateChange('message_template_status_update', [
            'event' => 'PAUSED', 'message_template_id' => 555001, 'message_template_name' => 'invoice_paid',
            'message_template_language' => 'en', 'reason' => 'LOW_QUALITY',
        ]));
        $this->processor()->processBatch();

        $this->assertSame('PAUSED', $template->refresh()->meta_status);
        $this->assertFalse($rule->refresh()->enabled);
        $this->assertDatabaseHas('audit_logs', ['action' => 'rule_auto_disabled', 'subject_id' => $rule->id]);
        $alert = SystemStatus::query()->findOrFail(TemplateStatusHandler::ALERT_KEY)->value;
        $this->assertSame(['PAUSED', 1, 'LOW_QUALITY'], [$alert['status'], $alert['rules_disabled'], $alert['reason']]);
    }

    public function test_template_quality_and_category_updates_and_lookup_by_name(): void
    {
        $template = $this->makeTemplate();

        $this->store($this->templateChange('message_template_quality_update', [
            'previous_quality_score' => 'GREEN', 'new_quality_score' => 'YELLOW', 'message_template_id' => 555001,
        ]));
        // Unknown id but known (waba, name, language).
        $this->store($this->templateChange('template_category_update', [
            'message_template_id' => 999, 'message_template_name' => 'invoice_paid', 'message_template_language' => 'en',
            'previous_category' => 'UTILITY', 'new_category' => 'MARKETING',
        ]));
        $this->processor()->processBatch();

        $template->refresh();
        $this->assertSame(['YELLOW', 'MARKETING'], [$template->quality, $template->category]);
        $this->assertSame('CATEGORY_MARKETING', SystemStatus::query()->findOrFail(TemplateStatusHandler::ALERT_KEY)->value['status']);
    }

    // ---- media -----------------------------------------------------------------------------------------

    public function test_inbound_media_is_downloaded_with_the_bearer_token_and_stored_outside_the_docroot(): void
    {
        $this->useCloudGateway();
        Http::fake([
            'graph.facebook.com/v27.0/987654321' => Http::response($this->metaFixture('media_info')),
            'lookaside.fbsbx.com/*' => Http::response('foo', 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $id = $this->store($this->inbound(['id' => 'wamid.IMG', 'type' => 'image',
            'image' => ['id' => '987654321', 'mime_type' => 'image/jpeg', 'caption' => 'Receipt']]));
        $this->processor()->process(WebhookEvent::query()->findOrFail($id));

        $media = Media::query()->sole();
        $this->assertSame('stored', $media->status);
        $this->assertSame(3, (int) $media->file_size);
        $this->assertSame(hash('sha256', 'foo'), $media->sha256);
        $this->assertMatchesRegularExpression('#^2026/12/\d+-[a-z0-9]{26}\.jpg$#', $media->storage_path);

        $path = ConversationService::mediaFilePath($media);
        $this->assertNotNull($path);
        $this->assertSame('foo', file_get_contents($path));
        $this->assertStringStartsNotWith(str_replace('\\', '/', public_path()), str_replace('\\', '/', $path));

        $message = Message::query()->sole();
        $this->assertSame(['image', 'Receipt'], [$message->type, $message->body]);
        $this->assertSame('[Image] Receipt', Conversation::query()->sole()->last_message_preview);

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://lookaside.fbsbx.com/')
            && $r->header('Authorization') === ['Bearer test-token']);
    }

    public function test_media_over_the_size_cap_is_not_stored(): void
    {
        config(['wagw.media.max_bytes' => 2]);
        $this->useCloudGateway();
        Http::fake(['graph.facebook.com/v27.0/987654321' => Http::response($this->metaFixture('media_info'))]);

        $this->store($this->inbound(['id' => 'wamid.BIG', 'type' => 'document', 'document' => ['id' => '987654321', 'filename' => '../../evil.php']]));
        $stats = $this->processor()->processBatch();

        $media = Media::query()->sole();
        $this->assertSame('too_large', $media->status);
        $this->assertNull($media->storage_path);
        $this->assertSame(1, $stats['media_failed']);
        $this->assertNull(ConversationService::mediaFilePath($media));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'lookaside'));
        $this->assertFalse(is_dir($this->mediaRoot) && count(File::allFiles($this->mediaRoot)) > 0);
    }

    public function test_media_download_failures_retry_with_backoff_then_fail(): void
    {
        $fake = new FakeGateway;
        $this->app->instance(WhatsAppGateway::class, $fake);
        $fake->failNextCall('retryable', null, 'Fake 500');

        $this->store($this->inbound(['id' => 'wamid.V', 'type' => 'video', 'video' => ['id' => 'vid-1', 'mime_type' => 'video/mp4']]));
        $this->processor()->processBatch();

        $media = Media::query()->sole();
        $this->assertSame(['pending', 1], [$media->status, (int) $media->attempts]);

        // Not due yet: nothing happens. After the backoff the media id is unknown at Meta: terminal, failed.
        $this->assertSame(0, app(MediaFetcher::class)->fetchPending()['failed']);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->processor()->processBatch();
        $this->assertSame(['failed', 2], [$media->refresh()->status, (int) $media->attempts]);

        // And a stored file is served once present.
        $fake->addMedia('vid-2', 'video-bytes', 'video/mp4');
        $this->store($this->inbound(['id' => 'wamid.V2', 'type' => 'video', 'video' => ['id' => 'vid-2']]));
        $this->processor()->processBatch();
        $stored = Media::query()->where('meta_media_id', 'vid-2')->sole();
        $this->assertSame('stored', $stored->status);
        $this->assertStringEndsWith('.mp4', $stored->storage_path);
    }

    // ---- pipeline --------------------------------------------------------------------------------------

    public function test_inline_after_ack_runs_the_processor_and_a_second_claim_is_a_no_op(): void
    {
        $id = $this->storeRaw($this->fixtureRaw('webhook_inbound_text'));

        (new InlineAfterAck($this->app))->run($id);
        $this->assertSame('processed', WebhookEvent::query()->findOrFail($id)->status);
        $this->assertSame(1, (int) WebhookEvent::query()->findOrFail($id)->attempts);

        $this->processor()->process(WebhookEvent::query()->findOrFail($id));
        $this->assertSame(0, $this->processor()->processBatch()['claimed']);
        $this->assertSame(1, Message::query()->count());
    }

    public function test_a_row_leased_by_another_worker_is_not_processed_inline(): void
    {
        $id = $this->storeRaw($this->fixtureRaw('webhook_inbound_text'));
        WebhookEvent::query()->whereKey($id)->update(['status' => 'processing', 'claim_token' => (string) Str::ulid(),
            'claimed_until' => now()->addMinute()]);

        $this->processor()->process(WebhookEvent::query()->findOrFail($id));

        $this->assertSame(0, Message::query()->count());
    }

    public function test_a_broken_payload_fails_with_backoff_then_goes_dead(): void
    {
        $id = $this->storeRaw('"just a string"');

        for ($i = 1; $i <= WebhookProcessor::MAX_ATTEMPTS; $i++) {
            $this->processor()->processBatch();
            $event = WebhookEvent::query()->findOrFail($id);
            $this->assertSame($i, (int) $event->attempts);
            Carbon::setTestNow(now()->addMinutes(10));
        }

        $this->assertSame('dead', $event->status);
        $this->assertStringContainsString('RuntimeException', (string) $event->last_error);
    }

    public function test_the_runner_drains_webhooks(): void
    {
        $this->storeRaw($this->fixtureRaw('webhook_inbound_text'));

        $this->artisan('wagw:run', ['--budget' => 10])->assertExitCode(0);

        $this->assertSame('processed', WebhookEvent::query()->sole()->status);
        $this->assertSame(1, Message::query()->count());
        $this->assertSame(1, SystemStatus::query()->findOrFail('runner.last_success')->value['webhooks']['processed']);
    }

    // ---- helpers ---------------------------------------------------------------------------------------

    private function processor(): WebhookProcessor
    {
        return $this->app->make(WebhookProcessor::class);
    }

    private function useCloudGateway(): void
    {
        $this->app->instance(WhatsAppGateway::class, $this->cloudGateway('test-token'));
    }

    private function fixtureRaw(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/meta/'.$name.'.json'));
    }

    private function storeRaw(string $raw): int
    {
        $decoded = json_decode($raw, true);

        return app(WebhookIntake::class)->store($raw, is_array($decoded) ? $decoded : [])['id'];
    }

    /** @param array<string, mixed> $payload */
    private function store(array $payload): int
    {
        return $this->storeRaw((string) json_encode($payload));
    }

    /** @param array<string, mixed> ...$messages */
    private function inbound(array ...$messages): array
    {
        $payload = $this->metaFixture('webhook_inbound_text');
        foreach ($messages as &$m) {
            $m += ['from' => self::WA_ID, 'timestamp' => (string) now()->subMinutes(5)->timestamp];
        }
        $payload['entry'][0]['changes'][0]['value']['messages'] = $messages;

        return $payload;
    }

    /** @param array<string, mixed> ...$statuses */
    private function statuses(array ...$statuses): array
    {
        $payload = $this->metaFixture('webhook_status_delivered');
        foreach ($statuses as &$s) {
            $s += ['recipient_id' => self::WA_ID];
        }
        $payload['entry'][0]['changes'][0]['value']['statuses'] = $statuses;

        return $payload;
    }

    /** @param array<string, mixed> $value */
    private function templateChange(string $field, array $value): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => '100000000000001', 'time' => now()->timestamp, 'changes' => [['field' => $field, 'value' => $value]],
        ]]];
    }

    private function makeTemplate(): MessageTemplate
    {
        return MessageTemplate::create([
            'waba_id' => '100000000000001', 'meta_template_id' => '555001', 'name' => 'invoice_paid', 'language' => 'en',
            'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'quality' => 'GREEN', 'param_style' => 'positional',
            'components_json' => [['type' => 'BODY', 'text' => 'Paid {{1}}']], 'synced_at' => now(),
        ]);
    }

    private function acceptedMessage(string $wamid): Message
    {
        $conversation = $this->makeConversation(null, $this->number);
        $message = $this->makeOutboundMessage($conversation, 'queued');
        $this->setStatus($message, 'sending');
        $this->assertTrue(MessageStatusMachine::transition($message, 'accepted', ['wamid' => $wamid]));

        return $message->refresh();
    }

    /** Test setup only: put a message into a state directly (production code uses MessageStatusMachine). */
    private function setStatus(Message $message, string $status, array $extra = []): void
    {
        $message->forceFill(['status' => $status, 'status_rank' => MessageStatusMachine::RANK[$status]] + $extra)->save();
        $message->refresh();
    }
}
