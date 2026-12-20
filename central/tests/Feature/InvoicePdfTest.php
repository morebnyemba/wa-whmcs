<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditLog;
use App\Domain\Conversations\Message;
use App\Domain\Documents\InvoiceDocument;
use App\Domain\Documents\InvoiceDocuments;
use App\Domain\Documents\InvoiceLink;
use App\Domain\Events\EventIngestor;
use App\Domain\Events\WhmcsEvent;
use App\Domain\Integrations\HmacSigner;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use App\Domain\Notifications\NotificationPlanner;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Notifications\RuleAutoLinker;
use App\Domain\Outbound\OutboundSender;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateLibrary;
use App\Domain\Templates\TemplateSync;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GatewayFixtures;
use Tests\TestCase;

/** ADR-015: invoice PDFs from the addon attached to invoice notifications, and the View invoice link. */
class InvoicePdfTest extends TestCase
{
    use GatewayFixtures, RefreshDatabase;

    private Installation $inst;

    private string $secret;

    private WhatsappNumber $number;

    private FakeGateway $fake;

    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->mediaRoot = storage_path('framework/testing/docs-'.Str::lower((string) Str::ulid()));
        config(['wagw.media.path' => $this->mediaRoot, 'app.url' => 'https://wagw.example.test']);
        $this->fake = new FakeGateway;
        $this->app->instance(WhatsAppGateway::class, $this->fake);
        $created = app(InstallationRegistry::class)->create('WHMCS-1', 'https://billing.example.test');
        $this->inst = $created['installation'];
        $this->secret = $created['signing_secret'];
        $this->number = $this->makeSharedNumber();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->mediaRoot);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- the addon's upload ------------------------------------------------------------------------

    public function test_addon_uploads_an_invoice_pdf_once_and_bad_uploads_are_refused(): void
    {
        $pdf = self::pdf('one');
        $this->postDocument(['kind' => 'invoice_pdf', 'invoice_id' => 1042, 'invoice_number' => 'INV/1042', 'content_base64' => base64_encode($pdf)])
            ->assertOk()->assertJsonPath('duplicate', false);
        $this->postDocument(['kind' => 'invoice_pdf', 'invoice_id' => 1042, 'content_base64' => base64_encode($pdf)])
            ->assertOk()->assertJsonPath('duplicate', true);

        $doc = InvoiceDocument::query()->sole();
        $this->assertSame([1042, 'INV-1042', strlen($pdf)], [$doc->whmcs_invoice_id, $doc->invoice_number, $doc->file_size]);
        $this->assertSame($pdf, file_get_contents(InvoiceDocuments::filePath($doc)));
        $this->assertStringStartsNotWith(str_replace('\\', '/', public_path()), str_replace('\\', '/', InvoiceDocuments::filePath($doc)));

        $this->postDocument(['kind' => 'invoice_pdf', 'invoice_id' => 1042, 'content_base64' => base64_encode('<html>not a pdf</html>'.str_repeat('x', 80))])
            ->assertStatus(422);
        $this->postDocument(['kind' => 'invoice_pdf', 'invoice_id' => 1042, 'content_base64' => '%%%'])->assertStatus(422);
        $this->postDocument(['kind' => 'other', 'invoice_id' => 1042, 'content_base64' => base64_encode($pdf)])->assertStatus(422);
        $this->call('POST', '/api/v1/documents', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(401);

        // A 2 MB PDF fits the documents route even though other /api/v1 bodies stop at 1 MB.
        $big = '%PDF-1.4'.str_repeat('A', 2 * 1048576);
        $this->postDocument(['kind' => 'invoice_pdf', 'invoice_id' => 7, 'content_base64' => base64_encode($big)])->assertOk();
        $this->assertSame(2, InvoiceDocument::query()->count());
    }

    // ---- View invoice link -------------------------------------------------------------------------

    public function test_view_invoice_link_redirects_only_for_a_valid_token(): void
    {
        $token = InvoiceLink::token($this->inst->id, 1042);
        $this->assertSame(24, strlen($token));
        $this->assertSame(['installation_id' => $this->inst->id, 'invoice_id' => 1042], InvoiceLink::parse($token));

        $this->get('/i/'.$token)->assertRedirect('https://billing.example.test/viewinvoice.php?id=1042');

        $tampered = InvoiceLink::token($this->inst->id, 1043);
        $forged = substr($tampered, 0, 8).substr($token, 8);
        $this->get('/i/'.$forged)->assertNotFound();
        $this->get('/i/short')->assertNotFound();

        $this->inst->forceFill(['status' => 'disabled'])->save();
        $this->get('/i/'.$token)->assertNotFound();
    }

    // ---- planning and sending ------------------------------------------------------------------------

    public function test_invoice_notification_waits_for_the_pdf_then_attaches_it_with_the_view_invoice_button(): void
    {
        [$pdfTpl] = $this->templates();
        $this->rule('invoice.created', $pdfTpl);
        $message = $this->plan('invoice.created');

        $p = $message->template_params;
        $this->assertSame('invoice_created_pdf', $p['name']);
        $this->assertSame(['kind' => 'invoice_pdf', 'installation_id' => $this->inst->id, 'invoice_id' => 1042, 'filename' => 'Invoice-INV-1042.pdf'], $p['document']);
        $this->assertSame('invoice_created', $p['fallback']['name']);
        $button = collect($p['components'])->firstWhere('type', 'button');
        $this->assertSame(InvoiceLink::token($this->inst->id, 1042), $button['parameters'][0]['text']);

        // No PDF yet: the message waits, attempt not counted.
        app(OutboundSender::class)->drain();
        $message->refresh();
        $this->assertSame(['deferred', 'Waiting for the invoice PDF from WHMCS', 0], [$message->status, $message->error_title, (int) $message->attempts]);
        $this->assertSame([], $this->fake->sent);

        app(InvoiceDocuments::class)->store($this->inst->id, 1042, 'INV-1042', self::pdf('a'));
        Carbon::setTestNow(now()->addMinutes(2));
        app(OutboundSender::class)->drain();

        $this->assertSame('accepted', $message->refresh()->status);
        $sent = $this->fake->sent[0]['payload']['template'];
        $this->assertSame('invoice_created_pdf', $sent['name']);
        $this->assertSame(['type' => 'header', 'parameters' => [['type' => 'document', 'document' => [
            'id' => 'fake-media-1', 'filename' => 'Invoice-INV-1042.pdf']]]], $sent['components'][0]);
        $this->assertSame('fake-media-1', InvoiceDocument::query()->sole()->meta_media_id, 'uploaded to Meta once, id kept');
    }

    public function test_without_the_pdf_it_falls_back_to_the_text_template_after_the_wait(): void
    {
        [$pdfTpl] = $this->templates();
        $this->rule('invoice.created', $pdfTpl);
        $message = $this->plan('invoice.created');

        Carbon::setTestNow(now()->addMinutes(11));
        app(OutboundSender::class)->drain();

        $this->assertSame('accepted', $message->refresh()->status);
        $sent = $this->fake->sent[0]['payload']['template'];
        $this->assertSame('invoice_created', $sent['name']);
        $this->assertNotContains('header', array_column($sent['components'], 'type'));
    }

    public function test_rules_on_the_text_template_move_to_the_approved_pdf_version(): void
    {
        [$pdfTpl, $textTpl] = $this->templates();
        $rule = $this->rule('invoice.created', $textTpl);
        $this->assertSame(['linked' => 1, 'mapped' => 0], app(RuleAutoLinker::class)->run($this->inst->id));
        $rule->refresh();
        $this->assertSame($pdfTpl->id, (int) $rule->template_id);
        $this->assertTrue($rule->enabled, 'enabled stays as it was');
        $this->assertSame(['client.first_name', 'invoice.number', 'invoice.total', 'invoice.due_date', 'invoice.link'], array_values($rule->param_map));

        // A customised rule is left alone.
        $rule->forceFill(['template_id' => $textTpl->id, 'param_map' => ['client.company', 'invoice.number', 'invoice.total', 'invoice.due_date']])->save();
        app(RuleAutoLinker::class)->run($this->inst->id);
        $this->assertSame($textTpl->id, (int) $rule->refresh()->template_id);
    }

    public function test_old_pdfs_are_pruned_and_deleting_the_installation_removes_its_pdfs(): void
    {
        $docs = app(InvoiceDocuments::class);
        $old = $docs->store($this->inst->id, 1, null, self::pdf('old'))['document'];
        $old->forceFill(['created_at' => now()->subDays(40)])->save();
        $new = $docs->store($this->inst->id, 2, null, self::pdf('new'))['document'];
        $oldPath = InvoiceDocuments::filePath($old);

        $this->assertSame(1, $docs->prune());
        $this->assertFileDoesNotExist($oldPath);
        $this->assertNotNull(InvoiceDocument::query()->find($new->id));

        $newPath = InvoiceDocuments::filePath($new);
        app(InstallationRegistry::class)->delete($this->inst);
        $this->assertSame(0, InvoiceDocument::query()->count());
        $this->assertFileDoesNotExist($newPath);
    }

    public function test_a_paused_pdf_template_moves_its_rules_back_to_text_and_they_stay_on(): void
    {
        [$pdfTpl, $textTpl] = $this->templates();
        $rule = $this->rule('invoice.created', $pdfTpl);

        app(TemplateSync::class)->applyStatus((string) $pdfTpl->meta_template_id, 'PAUSED');

        $rule->refresh();
        $this->assertTrue($rule->enabled, 'the rule keeps sending');
        $this->assertSame($textTpl->id, (int) $rule->template_id);
        $this->assertSame(['client.first_name', 'invoice.number', 'invoice.total', 'invoice.due_date'], array_values($rule->param_map));
        $this->assertTrue(AuditLog::query()->where('action', 'rule_fell_back')->exists());

        // Approved again: the rule moves back to the PDF version by itself.
        app(TemplateSync::class)->applyStatus((string) $pdfTpl->meta_template_id, 'APPROVED');
        $this->assertSame($pdfTpl->id, (int) $rule->refresh()->template_id);
        $this->assertTrue($rule->enabled);
    }

    public function test_without_an_approved_text_version_the_rule_is_switched_off_as_before(): void
    {
        [$pdfTpl, $textTpl] = $this->templates();
        $textTpl->forceFill(['meta_status' => 'REJECTED'])->save();
        $rule = $this->rule('invoice.created', $pdfTpl);

        app(TemplateSync::class)->applyStatus((string) $pdfTpl->meta_template_id, 'DISABLED');

        $rule->refresh();
        $this->assertFalse($rule->enabled);
        $this->assertSame($pdfTpl->id, (int) $rule->template_id);
    }

    // ---- helpers -------------------------------------------------------------------------------------

    /** @return array{0: MessageTemplate, 1: MessageTemplate} the approved PDF and text library templates for invoice.created */
    private function templates(): array
    {
        $out = [];
        foreach (['invoice_created_pdf', 'invoice_created'] as $i => $name) {
            $e = TemplateLibrary::find($name, 'en_US');
            $payload = TemplateLibrary::toMetaPayload($e, '4::h');
            $out[] = MessageTemplate::create([
                'waba_id' => $this->number->waba_id, 'meta_template_id' => (string) (900 + $i), 'name' => $name, 'language' => 'en_US',
                'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'positional',
                'components_json' => $payload['components'], 'synced_at' => now(),
            ]);
        }

        return $out;
    }

    private function rule(string $eventType, MessageTemplate $template): NotificationRule
    {
        return NotificationRule::create([
            'installation_id' => $this->inst->id, 'event_type' => $eventType, 'enabled' => true,
            'template_id' => $template->id, 'param_map' => TemplateLibrary::suggestedMap($template),
            'recipient_policy' => 'whatsapp_field_then_phone', 'consent_required' => true, 'priority' => 5,
        ]);
    }

    private function plan(string $type): Message
    {
        $money = ['minor' => 2500, 'currency' => 'USD', 'formatted' => '$25.00'];
        $envelope = [
            'event_key' => $type.':1042', 'event_type' => $type, 'schema_version' => 1, 'occurred_at' => now()->toIso8601ZuluString(),
            'client' => ['id' => 1, 'first_name' => 'Jane', 'last_name' => 'Doe', 'company' => null, 'email' => 'jane@example.test',
                'country' => 'ZW', 'phone_raw' => '+263771234567', 'whatsapp_raw' => '+263772345678',
                'whatsapp_consent' => 'granted', 'status' => 'Active'],
            'subject' => ['invoice' => ['id' => 1042, 'number' => 'INV-1042', 'total' => $money, 'balance' => $money, 'due_date' => '2026-12-31']],
        ];
        $this->assertSame('accepted', app(EventIngestor::class)->ingestOne($this->inst, $envelope)['result']);
        $event = WhmcsEvent::query()->where('event_key', $envelope['event_key'])->firstOrFail();
        $result = app(NotificationPlanner::class)->plan($event);
        $this->assertSame(NotificationPlanner::OUTCOME_QUEUED, $result['outcome'], json_encode($result));

        return Message::query()->findOrFail($result['message_id']);
    }

    private static function pdf(string $marker): string
    {
        return "%PDF-1.4\n% invoice ".$marker."\n".str_repeat('0', 100)."\n%%EOF\n";
    }

    private function postDocument(array $payload): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $headers = HmacSigner::headers($this->inst->public_id, $this->secret, 'POST', '/api/v1/documents', $body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/api/v1/documents', [], [], [], $server, $body);
    }
}
