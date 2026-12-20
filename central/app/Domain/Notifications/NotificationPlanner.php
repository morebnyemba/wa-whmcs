<?php

namespace App\Domain\Notifications;

use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\Documents\InvoiceDocuments;
use App\Domain\Documents\InvoiceLink;
use App\Domain\Events\WhmcsEvent;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\MissingParameterException;
use App\Domain\Templates\TemplateLibrary;
use App\Domain\Templates\TemplateRenderer;
use App\Domain\Templates\TemplateSync;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Notification engine (§5.4 central.notifications, §6.1, FR-4/5/6, ADR-012): turns one stored WHMCS event
 * into at most one outbound message per (event, rule), either `queued` or `skipped` with a reason.
 *
 * Checks, in order: rule exists and is enabled (otherwise the event is "ignored", ADR-004) ->
 * template set and APPROVED (template_not_approved) -> recipient by policy, E.164 (no_recipient /
 * invalid_number) -> opt-out (opted_out) -> consent when required (no_consent) -> rendering
 * (missing_param) -> queued.
 *
 * Idempotency: messages has UNIQUE (whmcs_event_id, rule_id). plan() returns the existing row when one is
 * there, and inserts with insert-or-ignore, so a second run (or a concurrent one) never adds a message.
 *
 * A message row needs a conversation (messages.conversation_id NOT NULL), which needs a WhatsApp
 * identity. When no recipient can be resolved there is nothing to attach a row to: the skip reason is
 * then recorded on the event (whmcs_events.last_error = "skipped: <reason>") and in the log.
 *
 * The caller (EventProcessor) runs plan() inside the event's transaction. plan() opens none itself.
 */
class NotificationPlanner
{
    public const OUTCOME_QUEUED = 'queued';

    public const OUTCOME_SKIPPED = 'skipped';

    public const OUTCOME_IGNORED = 'ignored';

    public const SKIP_NO_CONSENT = 'no_consent';

    public const SKIP_NO_RECIPIENT = RecipientResolver::REASON_NO_RECIPIENT;

    public const SKIP_INVALID_NUMBER = RecipientResolver::REASON_INVALID_NUMBER;

    public const SKIP_RULE_DISABLED = 'rule_disabled';

    public const SKIP_TEMPLATE_NOT_APPROVED = 'template_not_approved';

    public const SKIP_MISSING_PARAM = 'missing_param';

    public const SKIP_OPTED_OUT = 'opted_out';

    /** Event types that never send (directory only, §8.2). */
    public const DIRECTORY_ONLY = ['client.upserted'];

    /** @var array<string, NotificationRule|null> per-batch memo: "installation:event_type" => rule */
    private array $rules = [];

    /** @var array<int, MessageTemplate|null> */
    private array $templates = [];

    /** @var array<int, WhatsappNumber|null> installation id => sender */
    private array $senders = [];

    public function __construct(
        private readonly RecipientResolver $recipients = new RecipientResolver,
        private readonly TemplateRenderer $renderer = new TemplateRenderer,
    ) {}

    /** Drop the per-batch memo of rules, templates and sender numbers (EventProcessor calls it per batch). */
    public function forgetCache(): void
    {
        $this->rules = $this->templates = $this->senders = [];
    }

    /**
     * Outcome queued|skipped|ignored; message_id null for ignored and for skips without a recipient.
     *
     * @return array{outcome: string, reason: ?string, message_id: ?int, rule_id: ?int, created: bool}
     *
     * @throws RuntimeException when no active WhatsApp number can send for the installation (retryable)
     */
    public function plan(WhmcsEvent $event, bool $resend = false): array
    {
        $installationId = (int) $event->installation_id;
        $envelope = self::withInvoiceLink((array) $event->payload, $installationId);
        $result = ['outcome' => self::OUTCOME_IGNORED, 'reason' => null, 'message_id' => null, 'rule_id' => null, 'created' => false];

        if (in_array($event->event_type, self::DIRECTORY_ONLY, true)) {
            return ['reason' => 'directory_only'] + $result;
        }

        $rule = $this->rule($installationId, (string) $event->event_type);
        if ($rule === null) {
            return ['reason' => 'no_rule'] + $result;
        }
        $result['rule_id'] = (int) $rule->id;
        if (! $rule->enabled) {
            return ['reason' => self::SKIP_RULE_DISABLED] + $result;
        }

        $existing = $resend ? null : DB::table('messages')->where('whmcs_event_id', $event->id)->where('rule_id', $rule->id)
            ->first(['id', 'status', 'skip_reason']);
        if ($existing !== null) {
            return ['outcome' => $existing->status === 'skipped' ? self::OUTCOME_SKIPPED : self::OUTCOME_QUEUED,
                'reason' => $existing->skip_reason, 'message_id' => (int) $existing->id] + $result;
        }

        $sender = $this->sender($installationId);
        if ($sender === null) {
            throw new RuntimeException('No active WhatsApp number can send for installation '.$installationId.'.');
        }

        $template = $rule->template_id !== null ? $this->template((int) $rule->template_id) : null;
        $reason = null;
        if ($template === null || ! $template->isSendable() || $template->waba_id !== $sender->waba_id) {
            $reason = self::SKIP_TEMPLATE_NOT_APPROVED;
        }

        $client = (array) ($envelope['client'] ?? []);
        $recipient = $this->recipients->resolve($installationId, $client, (string) $rule->recipient_policy);
        if ($recipient['wa_id'] === null) {
            $reason ??= (string) $recipient['reason'];
            Log::info('wagw.notification.skipped', ['event_id' => $event->id, 'rule_id' => $rule->id, 'reason' => $reason]);

            return ['outcome' => self::OUTCOME_SKIPPED, 'reason' => $reason] + $result;
        }

        if ($reason === null && $this->recipients->isOptedOut((int) $sender->id, $recipient['wa_id'])) {
            $reason = self::SKIP_OPTED_OUT;
        }
        if ($reason === null && $this->consentRequired($rule) && ! RecipientResolver::consentAllows($recipient['consent'])) {
            $reason = self::SKIP_NO_CONSENT;
        }

        $rendered = null;
        $document = null;
        if ($reason === null) {
            try {
                $rendered = $this->renderer->render($template, (array) $rule->param_map, $envelope);
                // ADR-015: a DOCUMENT header carries the invoice PDF, attached when the message is sent.
                if (TemplateSync::headerFormat($template) === 'DOCUMENT') {
                    $document = $this->documentFor($template, $envelope, $installationId);
                    if ($document === null) {
                        throw new MissingParameterException('header', 'document', 'invoice.id');
                    }
                }
            } catch (MissingParameterException $e) {
                $reason = self::SKIP_MISSING_PARAM;
                $rendered = null;
                Log::warning('wagw.notification.missing_param', ['event_id' => $event->id, 'rule_id' => $rule->id,
                    'component' => $e->component, 'key' => $e->key, 'path' => $e->path]);
            }
        }

        $status = $reason === null ? 'queued' : 'skipped';
        if ($resend && $status === 'skipped') {
            // A resend that still cannot go stores nothing; the caller shows the reason.
            return ['outcome' => self::OUTCOME_SKIPPED, 'reason' => $reason] + $result;
        }
        $conversation = $this->conversationFor($sender, $recipient['wa_id'], $recipient['e164']);
        $now = now()->format('Y-m-d H:i:s');

        $row = [
            'uuid' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'installation_id' => $installationId,
            'direction' => 'out',
            'kind' => 'notification',
            'type' => 'template',
            'body' => $rendered !== null ? $rendered['body'] : null,
            'template_id' => $template?->id,
            'template_params' => $rendered !== null ? json_encode([
                'name' => $template->name,
                'language' => $template->language,
                'components' => $rendered['components'],
            ] + ($document ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            'skip_reason' => $reason,
            'priority' => max(1, min(9, (int) $rule->priority)),
            'attempts' => 0,
            'next_attempt_at' => $status === 'queued' ? $now : null,
            'whmcs_event_id' => $event->id,
            'rule_id' => $rule->id,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($resend) {
            // Manual resend: a new message for the same event. rule_id stays NULL so the one-per-(event, rule)
            // key of automatic notifications is untouched; whmcs_event_id keeps the link to the event.
            $id = (int) DB::table('messages')->insertGetId(MessageStatusMachine::initial('queued') + ['rule_id' => null] + $row);
            $conversation->forceFill(['last_message_at' => $now, 'last_message_preview' => Str::limit((string) $rendered['body'], 157)])->save();

            return ['outcome' => self::OUTCOME_QUEUED, 'reason' => null, 'message_id' => $id, 'rule_id' => (int) $rule->id, 'created' => true];
        }

        $inserted = DB::table('messages')->insertOrIgnore(MessageStatusMachine::initial($status) + $row) === 1;

        $row = DB::table('messages')->where('whmcs_event_id', $event->id)->where('rule_id', $rule->id)
            ->first(['id', 'status', 'skip_reason']);
        if ($row === null) {
            throw new RuntimeException('messages insert was ignored but no row exists for this event and rule');
        }

        if ($inserted && $status === 'queued') {
            $conversation->forceFill([
                'last_message_at' => $now,
                'last_message_preview' => Str::limit((string) $rendered['body'], 157),
            ])->save();
        }
        if ($status === 'skipped') {
            Log::info('wagw.notification.skipped', ['event_id' => $event->id, 'rule_id' => $rule->id, 'reason' => $reason]);
        }

        return [
            'outcome' => $row->status === 'skipped' ? self::OUTCOME_SKIPPED : self::OUTCOME_QUEUED,
            'reason' => $row->skip_reason,
            'message_id' => (int) $row->id,
            'rule_id' => (int) $rule->id,
            'created' => $inserted,
        ];
    }

    /**
     * Consent is required when the rule says so. Turning it off is only honoured when the operator has
     * allowed it in config (Q-3 is open; default: consent always required, ADR-012).
     */
    public function consentRequired(NotificationRule $rule): bool
    {
        return $rule->consent_required || ! config('wagw.notifications.allow_consent_not_required', false);
    }

    private function rule(int $installationId, string $eventType): ?NotificationRule
    {
        $key = $installationId.':'.$eventType;
        if (! array_key_exists($key, $this->rules)) {
            $this->rules[$key] = NotificationRule::query()
                ->where('installation_id', $installationId)->where('event_type', $eventType)->first();
        }

        return $this->rules[$key];
    }

    private function template(int $id): ?MessageTemplate
    {
        if (! array_key_exists($id, $this->templates)) {
            $this->templates[$id] = MessageTemplate::query()->find($id);
        }

        return $this->templates[$id];
    }

    /**
     * ADR-015: adds subject.invoice.link, the signed token of the "View invoice" button, when the event names
     * an invoice (subject.invoice.id, or subject.payment.invoice_id).
     *
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    public static function withInvoiceLink(array $envelope, int $installationId): array
    {
        $invoiceId = self::invoiceId($envelope);
        if ($invoiceId === null || $installationId < 1 || $installationId > 65535) {
            return $envelope;
        }
        $subject = is_array($envelope['subject'] ?? null) ? $envelope['subject'] : [];
        $invoice = is_array($subject['invoice'] ?? null) ? $subject['invoice'] : ['id' => $invoiceId];
        $invoice['link'] = InvoiceLink::token($installationId, $invoiceId);
        $subject['invoice'] = $invoice;
        $envelope['subject'] = $subject;

        return $envelope;
    }

    /** @param array<string, mixed> $envelope */
    public static function invoiceId(array $envelope): ?int
    {
        $id = $envelope['subject']['invoice']['id'] ?? $envelope['subject']['payment']['invoice_id'] ?? null;

        return is_numeric($id) && (int) $id >= 1 && (int) $id <= 4294967295 ? (int) $id : null;
    }

    /**
     * What OutboundSender needs to attach the invoice PDF, plus the rendered text fallback (the library's
     * "fallback" template, if APPROVED on the same WABA) for when the PDF never arrives. Null without an invoice.
     *
     * @param  array<string, mixed>  $envelope
     * @return array{document: array<string, mixed>, fallback?: array<string, mixed>}|null
     */
    private function documentFor(MessageTemplate $template, array $envelope, int $installationId): ?array
    {
        $invoiceId = self::invoiceId($envelope);
        if ($invoiceId === null) {
            return null;
        }
        $number = $envelope['subject']['invoice']['number'] ?? null;
        $out = ['document' => [
            'kind' => 'invoice_pdf',
            'installation_id' => $installationId,
            'invoice_id' => $invoiceId,
            'filename' => InvoiceDocuments::filename(is_scalar($number) ? (string) $number : null, $invoiceId),
        ]];

        $entry = TemplateLibrary::find((string) $template->name, (string) $template->language);
        $fallbackEntry = $entry !== null ? TemplateLibrary::fallbackOf($entry) : null;
        if ($fallbackEntry !== null) {
            $fallback = MessageTemplate::query()->where('waba_id', $template->waba_id)->where('name', $fallbackEntry['name'])
                ->where('language', $fallbackEntry['language'])->where('meta_status', 'APPROVED')->first();
            $map = $fallback !== null ? TemplateLibrary::suggestedMap($fallback) : [];
            if ($fallback !== null && ($map !== [] || TemplateSync::parametersOf($fallback) === [])) {
                try {
                    $r = $this->renderer->render($fallback, $map, $envelope);
                    $out['fallback'] = ['name' => $fallback->name, 'language' => $fallback->language,
                        'components' => $r['components'], 'template_id' => (int) $fallback->id];
                } catch (MissingParameterException) {
                    // no fallback: the message waits for the PDF and fails if it never comes
                }
            }
        }

        return $out;
    }

    /** The installation's own active number if it has one, else the shared number (ADR-007). */
    private function sender(int $installationId): ?WhatsappNumber
    {
        if (! array_key_exists($installationId, $this->senders)) {
            $this->senders[$installationId] = WhatsappNumber::query()->where('status', 'active')
                ->where(fn ($q) => $q->where('installation_id', $installationId)->orWhereNull('installation_id'))
                ->orderByRaw('CASE WHEN installation_id IS NULL THEN 1 ELSE 0 END')->orderBy('id')
                ->first();
        }

        return $this->senders[$installationId];
    }

    /**
     * Find or create the WA contact and the (number, contact) conversation. Existing conversations are
     * never re-matched here (a manual link is never overwritten). A new one is matched by the ADR-007
     * rules against the directory of every installation.
     */
    private function conversationFor(WhatsappNumber $sender, string $waId, string $e164): Conversation
    {
        $now = now()->format('Y-m-d H:i:s');
        DB::table('wa_contacts')->insertOrIgnore(['wa_id' => $waId, 'created_at' => $now, 'updated_at' => $now]);
        $contactId = (int) DB::table('wa_contacts')->where('wa_id', $waId)->value('id');

        $conversation = Conversation::query()
            ->where('whatsapp_number_id', $sender->id)->where('wa_contact_id', $contactId)->first();
        if ($conversation !== null) {
            return $conversation;
        }

        $matches = WhmcsClient::query()
            ->where(fn ($q) => $q->where('whatsapp_e164', $e164)->orWhere('phone_e164', $e164))
            ->get(['id', 'installation_id']);
        $byInstallation = $matches->groupBy('installation_id');

        $installationId = null;
        $clientRef = null;
        $status = 'unmatched';
        if ($byInstallation->count() === 1) {
            $installationId = (int) $byInstallation->keys()->first();
            $clients = $byInstallation->first();
            $status = $clients->count() === 1 ? 'matched' : 'ambiguous';
            $clientRef = $clients->count() === 1 ? (int) $clients->first()->id : null;
        } elseif ($byInstallation->count() > 1) {
            $status = $byInstallation->every(fn ($c) => $c->count() === 1) ? 'matched' : 'ambiguous';
        }

        DB::table('conversations')->insertOrIgnore([
            'whatsapp_number_id' => $sender->id,
            'wa_contact_id' => $contactId,
            'installation_id' => $installationId,
            'whmcs_client_ref_id' => $clientRef,
            'match_status' => $status,
            'last_message_at' => $now,
            'unread_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Conversation::query()
            ->where('whatsapp_number_id', $sender->id)->where('wa_contact_id', $contactId)->firstOrFail();
    }
}
