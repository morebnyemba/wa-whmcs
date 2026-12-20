<?php

namespace App\Domain\Conversations;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Outbound\OutboundSender;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\MissingParameterException;
use App\Domain\Templates\TemplateRenderer;
use App\Domain\Templates\TemplateSync;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Admin replies (FR-11, FR-14, ARCHITECTURE.md §6.4, §8.1 POST /conversations/{id}/messages).
 *
 * 1. Rules first, on the server, whatever the UI did: opted out -> 409 opted_out; free text or media while
 *    the customer service window is closed -> 422 window_closed (with the templates on offer); a template
 *    must be APPROVED for the number's WABA (template_not_approved), have no media header
 *    (template_not_supported) and get every parameter (missing_param).
 * 2. The message is persisted as 'queued' (uuid = biz_opaque_callback_data) BEFORE any call to Meta, outside
 *    any transaction (§14). Media is stored locally, then uploaded to Meta (Later flag wagw.replies.media_enabled).
 * 3. OutboundSender::sendNow() sends it synchronously. accepted -> 201; anything that leaves the message in
 *    the queue (deferred, unknown outcome, limit guard, paused sender, already claimed by the runner) -> 202,
 *    and the runner carries on with the normal backoff and the unknown-outcome rule (ADR-006); a terminal
 *    failure -> 422 send_failed (or window_closed for Meta's re-engagement error 131047).
 */
class ReplyService
{
    public const TEXT_MAX = 4096;

    public const CAPTION_MAX = 1024;

    public const PARAM_MAX = TemplateRenderer::MAX_PARAM_LENGTH;

    /** Admin replies jump the notification queue (rules use 1-9; lower goes first). */
    public const PRIORITY = 1;

    /** A media reply is held back from the runner this long while its file is uploaded to Meta. */
    public const UPLOAD_HOLD_MINUTES = 10;

    /** Meta's own limit for images (5 MB); documents use wagw.media.max_bytes. */
    public const IMAGE_MAX_BYTES = 5 * 1024 * 1024;

    /** Upload MIME type => message type. SVG and other active content are never accepted. */
    public const MEDIA_TYPES = [
        'image/jpeg' => 'image',
        'image/png' => 'image',
        'application/pdf' => 'document',
    ];

    /** Meta error "Re-engagement message": more than 24 h since the customer last wrote. */
    public const META_WINDOW_CLOSED_CODE = 131047;

    public function __construct(
        private readonly OutboundSender $sender,
        private readonly WhatsAppGateway $gateway,
        private readonly TemplateRenderer $renderer,
        private readonly Inbox $inbox,
    ) {}

    public static function mediaEnabled(): bool
    {
        return (bool) config('wagw.replies.media_enabled', false);
    }

    public static function documentMaxBytes(): int
    {
        return max(1, (int) config('wagw.media.max_bytes', 26214400));
    }

    /**
     * Free text. The caller has authorized 'reply' on the conversation.
     *
     * @return array{http: int, outcome: ?string, message: Message, row: array<string, mixed>}
     *
     * @throws ReplyRejected
     */
    public function sendText(Admin $admin, Conversation $conversation, string $text): array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::TEXT_MAX) {
            throw new ReplyRejected('invalid_text', 'The message must be between 1 and '.self::TEXT_MAX.' characters.');
        }
        $this->assertCanMessage($conversation);
        $this->assertWindowOpen($conversation);

        $message = $this->persist($admin, $conversation, ['type' => 'text', 'body' => $text]);

        return $this->dispatch($admin, $conversation, $message);
    }

    /**
     * Approved template with admin-entered parameter values: params[key] for body placeholders,
     * params["header.key"] / params["button.key"] for the others in positional templates (a bare key is the
     * fallback); named templates use the bare name everywhere.
     *
     * @param  array<int|string, mixed>  $params
     * @return array{http: int, outcome: ?string, message: Message, row: array<string, mixed>}
     *
     * @throws ReplyRejected
     */
    public function sendTemplate(Admin $admin, Conversation $conversation, int $templateId, array $params): array
    {
        $this->assertCanMessage($conversation);
        $template = $this->templateFor($conversation, $templateId);
        $rendered = $this->render($template, $params);

        $message = $this->persist($admin, $conversation, [
            'type' => 'template',
            'body' => $rendered['body'],
            'template_id' => $template->id,
            'template_params' => [
                'name' => $template->name,
                'language' => $template->language,
                'components' => $rendered['components'],
            ],
        ]);

        return $this->dispatch($admin, $conversation, $message, ['template' => $template->name]);
    }

    /**
     * Image (JPEG/PNG) or PDF document with an optional caption (FR-14, Later flag). The file is kept under the
     * media root (outside the docroot), uploaded to Meta, then sent by media id.
     *
     * @return array{http: int, outcome: ?string, message: Message, row: array<string, mixed>}
     *
     * @throws ReplyRejected
     */
    public function sendMedia(Admin $admin, Conversation $conversation, UploadedFile $file, ?string $caption = null): array
    {
        if (! self::mediaEnabled()) {
            throw new ReplyRejected('media_disabled', 'Sending images and documents is not enabled.', 422);
        }
        $mime = strtolower((string) $file->getMimeType());
        $type = self::MEDIA_TYPES[$mime] ?? null;
        if ($type === null || ! $file->isValid()) {
            throw new ReplyRejected('invalid_media', 'Only JPEG or PNG images and PDF documents can be sent.');
        }
        $size = (int) $file->getSize();
        $max = $type === 'image' ? self::IMAGE_MAX_BYTES : self::documentMaxBytes();
        if ($size <= 0 || $size > $max) {
            throw new ReplyRejected('invalid_media', 'The file is empty or larger than '.intdiv($max, 1024 * 1024).' MB.');
        }
        $caption = $caption === null ? null : trim($caption);
        if ($caption !== null && mb_strlen($caption) > self::CAPTION_MAX) {
            throw new ReplyRejected('invalid_media', 'The caption must be at most '.self::CAPTION_MAX.' characters.');
        }
        $this->assertCanMessage($conversation);
        $this->assertWindowOpen($conversation);

        // Intent first, held back from the runner until the upload is done (sendNow ignores the hold).
        $message = $this->persist($admin, $conversation, [
            'type' => $type,
            'body' => $caption === '' ? null : $caption,
        ], now()->addMinutes(self::UPLOAD_HOLD_MINUTES));

        $ext = $type === 'image' ? ($mime === 'image/png' ? 'png' : 'jpg') : 'pdf';
        $filename = $type === 'document' ? MediaPresenter::cleanFilename($file->getClientOriginalName()) : null;
        $relative = 'out/'.now()->format('Y/m').'/'.$message->id.'-'.Str::lower((string) Str::ulid()).'.'.$ext;
        $path = ConversationService::mediaRoot().'/'.$relative;
        $dir = dirname($path);
        try {
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                throw new \RuntimeException('Media directory could not be created');
            }
            $file->move($dir, basename($path));
        } catch (Throwable $e) {
            $this->failBeforeSend($message, 'The file could not be stored');
            Log::warning('wagw.reply.media_store_failed', ['message_id' => $message->id, 'error' => class_basename($e)]);

            throw new ReplyRejected('media_upload_failed', 'The file could not be stored.', 500, ['message' => $this->row($message)]);
        }

        $media = Media::create([
            'message_id' => $message->id,
            'meta_media_id' => '',
            'mime_type' => $mime,
            'filename' => $filename,
            'file_size' => $size,
            'sha256' => (string) hash_file('sha256', $path),
            'storage_path' => $relative,
            'status' => 'stored',
        ]);

        $phoneNumberId = (string) $conversation->whatsappNumber?->phone_number_id;
        try {
            $mediaId = $this->gateway->uploadMedia($phoneNumberId, $path, $mime);
        } catch (Throwable $e) {
            $this->failBeforeSend($message, 'Upload to WhatsApp failed');
            Log::warning('wagw.reply.media_upload_failed', ['message_id' => $message->id, 'error' => class_basename($e)]);

            throw new ReplyRejected('media_upload_failed', 'The file could not be uploaded to WhatsApp. Try again later.', 502,
                ['message' => $this->row($message)]);
        }
        $media->forceFill(['meta_media_id' => Str::limit($mediaId, 64, '')])->save();

        return $this->dispatch($admin, $conversation, $message, ['mime_type' => $mime]);
    }

    /**
     * Approved templates the picker offers for this conversation's number (no media headers).
     *
     * @return list<array{id: int, name: string, language: string, category: string, body: string, params: list<array{field: string, component: string, key: string, label: string}>}>
     */
    public function templates(Conversation $conversation): array
    {
        $wabaId = $conversation->whatsappNumber?->waba_id;
        if ($wabaId === null) {
            return [];
        }

        return MessageTemplate::query()
            ->where('waba_id', $wabaId)
            ->where('meta_status', 'APPROVED')
            ->orderBy('name')->orderBy('language')
            ->get()
            ->filter(fn (MessageTemplate $t) => ! self::hasMediaHeader($t))
            ->map(fn (MessageTemplate $t) => [
                'id' => (int) $t->id,
                'name' => (string) $t->name,
                'language' => (string) $t->language,
                'category' => (string) $t->category,
                'body' => TemplateSync::bodyText($t),
                'params' => self::fieldsOf($t),
            ])
            ->values()
            ->all();
    }

    /**
     * Form fields of a template, deduplicated: body placeholders use the bare key, header and button ones
     * "header.key" / "button.key". Named templates share one value per name.
     *
     * @return list<array{field: string, component: string, key: string, label: string}>
     */
    public static function fieldsOf(MessageTemplate $template): array
    {
        $named = $template->param_style === 'named';
        $fields = [];
        foreach (TemplateSync::parametersOf($template) as $param) {
            $field = self::fieldName($param['component'], $param['key'], $named);
            if (isset($fields[$field])) {
                continue;
            }
            $label = match ($param['component']) {
                'header' => 'Header {{'.$param['key'].'}}',
                'button' => 'Button link {{'.$param['key'].'}}',
                default => '{{'.$param['key'].'}}',
            };
            $fields[$field] = ['field' => $field, 'component' => $param['component'], 'key' => $param['key'], 'label' => $label];
        }

        return array_values($fields);
    }

    // ---- rules -------------------------------------------------------------------------------------

    private function assertCanMessage(Conversation $conversation): void
    {
        if ($conversation->opted_out_at !== null) {
            throw new ReplyRejected('opted_out', 'This customer opted out of WhatsApp messages.', 409);
        }
        if ($conversation->whatsappNumber?->phone_number_id === null || $conversation->waContact?->wa_id === null) {
            throw new ReplyRejected('no_recipient', 'This conversation has no sender number or recipient.', 422);
        }
    }

    private function assertWindowOpen(Conversation $conversation): void
    {
        if (! CustomerServiceWindow::isOpen($conversation)) {
            throw new ReplyRejected('window_closed',
                'The customer service window is closed. Only an approved template can be sent.', 422,
                ['templates' => $this->templates($conversation)]);
        }
    }

    private function templateFor(Conversation $conversation, int $templateId): MessageTemplate
    {
        $template = MessageTemplate::query()->find($templateId);
        $wabaId = $conversation->whatsappNumber?->waba_id;
        if ($template === null || $wabaId === null || $template->waba_id !== $wabaId || ! $template->isSendable()) {
            throw new ReplyRejected('template_not_approved', 'This template is not approved for this WhatsApp number.', 422,
                ['templates' => $this->templates($conversation)]);
        }
        if (self::hasMediaHeader($template)) {
            throw new ReplyRejected('template_not_supported', 'Templates with an image, video or document header cannot be sent from the inbox.', 422);
        }

        return $template;
    }

    /**
     * @param  array<int|string, mixed>  $params
     * @return array{components: list<array<string, mixed>>, body: string}
     */
    private function render(MessageTemplate $template, array $params): array
    {
        $named = $template->param_style === 'named';
        $values = [];
        $map = [];
        foreach (TemplateSync::parametersOf($template) as $i => $param) {
            $field = self::fieldName($param['component'], $param['key'], $named);
            $raw = $params[$field] ?? $params[$param['key']] ?? null;
            $value = is_scalar($raw) ? trim((string) $raw) : '';
            if (mb_strlen($value) > self::PARAM_MAX) {
                throw new ReplyRejected('missing_param', 'Parameter '.$field.' is longer than '.self::PARAM_MAX.' characters.', 422,
                    ['param' => $field]);
            }
            $slot = $named ? $param['key'] : $i;
            $values[$slot] ??= $value;
            $map[$slot] = 'p.'.$slot;
        }

        try {
            $rendered = $this->renderer->render($template, $named ? $map : array_values($map), ['subject' => ['p' => $values]]);
        } catch (MissingParameterException $e) {
            $field = self::fieldName($e->component, $e->key, $named);
            throw new ReplyRejected('missing_param', 'Fill in template parameter '.$field.'.', 422, ['param' => $field]);
        }

        return ['components' => $rendered['components'], 'body' => $rendered['body']];
    }

    private static function fieldName(string $component, string $key, bool $named): string
    {
        // Named templates have one value per name (TemplateRenderer slots), so the bare name is the field.
        return $named || $component === 'body' ? $key : $component.'.'.$key;
    }

    private static function hasMediaHeader(MessageTemplate $template): bool
    {
        foreach ((array) $template->components_json as $component) {
            if (strtoupper((string) ($component['type'] ?? '')) === 'HEADER'
                && strtoupper((string) ($component['format'] ?? 'TEXT')) !== 'TEXT') {
                return true;
            }
        }

        return false;
    }

    // ---- persist and send --------------------------------------------------------------------------

    /**
     * Persists the outbound reply as 'queued' (no transaction is held across the send that follows).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function persist(Admin $admin, Conversation $conversation, array $attributes, ?\DateTimeInterface $hold = null): Message
    {
        $now = now();
        $message = new Message($attributes + [
            'uuid' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'installation_id' => $this->installationFor($admin, $conversation),
            'direction' => 'out',
            'kind' => 'reply',
            'priority' => self::PRIORITY,
            'attempts' => 0,
            'next_attempt_at' => $hold ?? $now,
            'sent_by_admin_id' => $admin->getKey(),
        ]);
        $message->forceFill(MessageStatusMachine::initial('queued'));
        $message->save();

        $preview = $attributes['body'] ?? null;
        $preview = $preview === null || $preview === '' ? '['.$attributes['type'].']' : $preview;
        $nowSql = $now->format('Y-m-d H:i:s');
        DB::table('conversations')->where('id', $conversation->id)
            ->where(fn ($q) => $q->whereNull('last_message_at')->orWhere('last_message_at', '<=', $nowSql))
            ->update([
                'last_message_at' => $nowSql,
                'last_message_preview' => Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $preview)), ConversationService::PREVIEW_LENGTH - 3),
                'updated_at' => $nowSql,
            ]);

        return $message->refresh();
    }

    /**
     * The installation a reply belongs to: the conversation's; on a NULL (shared or unmatched) thread, the
     * installation of the latest message within ConversationService::INHERIT_INSTALLATION_DAYS that the admin
     * can see; otherwise NULL (ADR-007).
     */
    private function installationFor(Admin $admin, Conversation $conversation): ?int
    {
        if ($conversation->installation_id !== null) {
            return (int) $conversation->installation_id;
        }
        $latest = Message::query()
            ->where('conversation_id', $conversation->id)
            ->whereNotNull('installation_id')
            ->where('created_at', '>=', now()->subDays(ConversationService::INHERIT_INSTALLATION_DAYS)->format('Y-m-d H:i:s'))
            ->orderByDesc('id')
            ->value('installation_id');

        return $latest !== null && $admin->canSeeInstallation((int) $latest) ? (int) $latest : null;
    }

    /**
     * @param  array<string, mixed>  $auditMeta
     * @return array{http: int, outcome: ?string, message: Message, row: array<string, mixed>}
     */
    private function dispatch(Admin $admin, Conversation $conversation, Message $message, array $auditMeta = []): array
    {
        Audit::record('conversation_reply', $conversation, ['message_id' => $message->id, 'type' => $message->type] + $auditMeta,
            $message->installation_id !== null ? (int) $message->installation_id : null, $admin);

        $outcome = $this->sender->sendNow($message);
        $message->refresh();

        if ($outcome === OutboundSender::RESULT_FAILED || $message->status === 'failed') {
            // Meta's re-engagement error, or OutboundSender's own window check when the window closed between
            // persist and send (it fails with error_title 'window_closed: ...' and no Meta code).
            $windowClosed = (int) $message->error_code === self::META_WINDOW_CLOSED_CODE
                || ($message->error_code === null && str_starts_with((string) $message->error_title, 'window_closed'));
            throw new ReplyRejected(
                $windowClosed ? 'window_closed' : 'send_failed',
                $windowClosed ? 'WhatsApp reports that the customer service window is closed. Send a template instead.'
                    : 'WhatsApp did not accept the message: '.($message->error_title ?? 'unknown error'),
                422,
                ['message' => $this->row($message)] + ($windowClosed ? ['templates' => $this->templates($conversation)] : []),
            );
        }

        return [
            'http' => $outcome === OutboundSender::RESULT_ACCEPTED ? 201 : 202,
            'outcome' => $outcome,
            'message' => $message,
            'row' => $this->row($message),
        ];
    }

    private function failBeforeSend(Message $message, string $title): void
    {
        MessageStatusMachine::transition($message, 'failed', ['next_attempt_at' => null, 'error_code' => null, 'error_title' => $title]);
    }

    /** @return array<string, mixed> */
    private function row(Message $message): array
    {
        return $this->inbox->messageRow($message->fresh(['media']) ?? $message);
    }
}
