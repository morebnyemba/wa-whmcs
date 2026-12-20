<?php

namespace App\Domain\Webhooks;

use App\Domain\Conversations\ConversationService;
use App\Domain\Conversations\Media;
use App\Domain\Conversations\MediaPresenter;
use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use App\Domain\WhatsApp\WhatsappNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Stores inbound customer messages from a `messages` change (ARCHITECTURE.md §6.2, ADR-007, ADR-012).
 *
 * Per value.messages[] item: dedupe by wamid, route by metadata.phone_number_id, find or create the WA
 * contact and conversation, run contact matching (T-16, when present), store the message as 'received',
 * update the window anchor and unread count, record pending media for MediaFetcher, and apply STOP.
 *
 * Tolerant reader: unknown fields are ignored and unknown message types are stored as 'unsupported'.
 * Called inside WebhookProcessor's transaction; it makes no network calls (media is fetched afterwards).
 */
class InboundMessageHandler
{
    public const MEDIA_TYPES = ['image', 'document', 'audio', 'video', 'sticker'];

    private const LABELS = [
        'image' => 'Image', 'document' => 'Document', 'audio' => 'Audio', 'video' => 'Video', 'sticker' => 'Sticker',
        'location' => 'Location', 'reaction' => 'Reaction', 'unsupported' => 'Unsupported message',
    ];

    public function __construct(private readonly ConversationService $conversations) {}

    /**
     * @param  array<string, mixed>  $value  entry[].changes[].value of a `messages` change
     * @return array{stored: int, duplicates: int, skipped: int, opted_out: int, media: list<int>}
     */
    public function handle(array $value, WebhookEvent $event): array
    {
        $stats = ['stored' => 0, 'duplicates' => 0, 'skipped' => 0, 'opted_out' => 0, 'media' => []];
        $items = array_values(array_filter((array) ($value['messages'] ?? []), 'is_array'));
        if ($items === []) {
            return $stats;
        }

        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        $number = $phoneNumberId === '' ? null : WhatsappNumber::query()->where('phone_number_id', $phoneNumberId)->first();
        if ($number === null) {
            Log::warning('wagw.webhook.unknown_number', ['webhook_event_id' => $event->id, 'phone_number_id' => $phoneNumberId]);
            $stats['skipped'] += count($items);

            return $stats;
        }

        $profiles = [];
        foreach ((array) ($value['contacts'] ?? []) as $contact) {
            if (is_array($contact) && isset($contact['wa_id']) && is_scalar($contact['wa_id'])) {
                $profiles[(string) $contact['wa_id']] = is_string($contact['profile']['name'] ?? null) ? $contact['profile']['name'] : null;
            }
        }

        foreach ($items as $item) {
            $this->storeOne($item, $number, $profiles, $stats);
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, ?string>  $profiles
     * @param  array<string, mixed>  $stats
     */
    private function storeOne(array $item, WhatsappNumber $number, array $profiles, array &$stats): void
    {
        $wamid = is_scalar($item['id'] ?? null) ? Str::limit((string) $item['id'], 128, '') : '';
        $from = is_scalar($item['from'] ?? null) ? preg_replace('/\D+/', '', (string) $item['from']) : '';
        if ($wamid === '' || $from === '' || strlen((string) $from) > 32) {
            $stats['skipped']++;

            return;
        }
        if (Message::query()->where('wamid', $wamid)->exists()) {
            $stats['duplicates']++; // Meta redelivery of a message already stored

            return;
        }

        $sentAt = is_numeric($item['timestamp'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $item['timestamp']) : CarbonImmutable::now();
        if ($sentAt->greaterThan(now())) {
            $sentAt = CarbonImmutable::now();
        }

        $contact = $this->conversations->contactFor((string) $from, $profiles[(string) $from] ?? null);
        $conversation = $this->conversations->findOrCreate($number, $contact, $sentAt)['conversation'];
        $this->conversations->match($conversation);

        [$type, $body, $mediaInfo] = self::parse($item);

        $message = new Message([
            'uuid' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'installation_id' => $this->conversations->inboundInstallationId($conversation),
            'direction' => 'in',
            'kind' => 'inbound',
            'type' => $type,
            'body' => $body,
            'wamid' => $wamid,
        ]);
        $message->forceFill(MessageStatusMachine::initial('received'));
        try {
            $message->save();
        } catch (UniqueConstraintViolationException) {
            $stats['duplicates']++; // stored concurrently by another processor

            return;
        }

        if ($mediaInfo !== null) {
            $media = Media::create([
                'message_id' => $message->id,
                'meta_media_id' => $mediaInfo['id'],
                'mime_type' => $mediaInfo['mime_type'],
                'sha256' => $mediaInfo['sha256'],
                'filename' => $mediaInfo['filename'] ?? null,
                'status' => 'pending',
                'attempts' => 0,
            ]);
            $stats['media'][] = (int) $media->id;
        }

        // Meta 'system' notices (e.g. user_changed_number) are not customer messages: they must not open the
        // 24-hour window, or the server-side free-form check would allow sends Meta rejects (§14).
        $opensWindow = ($item['type'] ?? null) !== 'system';
        $this->conversations->recordInbound($conversation, $sentAt, self::previewFor($type, $body), $opensWindow);

        if (in_array($type, ['text', 'interactive'], true) && ConversationService::isStopKeyword($body)) {
            if ($this->conversations->optOut($conversation, $sentAt)) {
                $stats['opted_out']++;
                Log::info('wagw.inbound.opted_out', ['conversation_id' => $conversation->id]);
            }
        }

        $stats['stored']++;
    }

    /**
     * Maps a Meta message object to [messages.type, body, media info].
     *
     * @param  array<string, mixed>  $item
     * @return array{0: string, 1: ?string, 2: ?array{id: string, mime_type: ?string, sha256: ?string, filename: ?string}}
     */
    public static function parse(array $item): array
    {
        $type = is_string($item['type'] ?? null) ? $item['type'] : 'unsupported';
        $part = is_array($item[$type] ?? null) ? $item[$type] : [];
        $str = static fn ($v): ?string => is_scalar($v) && trim((string) $v) !== '' ? (string) $v : null;

        switch ($type) {
            case 'text':
                return ['text', $str($part['body'] ?? null), null];

            case 'image':
            case 'document':
            case 'audio':
            case 'video':
            case 'sticker':
                $id = $str($part['id'] ?? null);
                if ($id === null || strlen($id) > 64) {
                    return [$type, $str($part['caption'] ?? null), null];
                }
                $sha = $str($part['sha256'] ?? null);

                return [$type, $str($part['caption'] ?? null), [
                    'id' => $id,
                    'mime_type' => ($mime = $str($part['mime_type'] ?? null)) !== null ? Str::limit($mime, 100, '') : null,
                    'sha256' => $sha !== null && preg_match('/^[a-f0-9]{64}$/i', $sha) ? strtolower($sha) : null,
                    'filename' => $type === 'document' ? MediaPresenter::cleanFilename($part['filename'] ?? null) : null,
                ]];

            case 'location':
                $text = trim(implode(' ', array_filter([$str($part['name'] ?? null), $str($part['address'] ?? null)])));
                if (is_numeric($part['latitude'] ?? null) && is_numeric($part['longitude'] ?? null)) {
                    $text = trim($text.' ('.$part['latitude'].', '.$part['longitude'].')');
                }

                return ['location', $text === '' ? null : $text, null];

            case 'interactive':
                $reply = $part['button_reply'] ?? $part['list_reply'] ?? null;

                return ['interactive', is_array($reply) ? $str($reply['title'] ?? null) : null, null];

            case 'button': // quick-reply button on a template
                return ['interactive', $str($part['text'] ?? null), null];

            case 'reaction':
                return ['reaction', $str($part['emoji'] ?? null), null];

            default:
                return ['unsupported', null, null];
        }
    }

    private static function previewFor(string $type, ?string $body): ?string
    {
        if (in_array($type, ['text', 'interactive'], true)) {
            return $body;
        }
        $label = '['.(self::LABELS[$type] ?? ucfirst($type)).']';

        return $body === null ? $label : $label.' '.$body;
    }
}
