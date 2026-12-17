<?php

namespace App\Domain\Conversations;

use App\Domain\Contacts\WaContact;
use App\Domain\WhatsApp\WhatsappNumber;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Conversations module service (ARCHITECTURE.md §5.4 central.conversations, §6.2, ADR-007).
 *
 * Conversation lifecycle used by the webhook pipeline and, later, the dashboard:
 * - one conversation per (number, WA contact) (uq_conv), found or created race-safely with INSERT IGNORE;
 * - inbound bookkeeping: window anchor (last_inbound_at), last message, preview, unread count;
 * - opt-out (STOP) per number, which with the shared number covers both installations (ADR-007 rule 6);
 * - media file location: storage/app/media (outside the docroot), served only through an authorised route.
 *
 * Every timestamp update is a conditional UPDATE, so a delayed or retried webhook never moves the window
 * anchor or the last-message time backwards.
 */
class ConversationService
{
    /** ContactMatcher (T-16) is used when present: match(Conversation $conversation). */
    public const MATCHER = 'App\\Domain\\Contacts\\ContactMatcher';

    /** Inbound messages on a NULL-installation thread inherit the latest outbound installation within this many days (ADR-007 rule 3). */
    public const INHERIT_INSTALLATION_DAYS = 7;

    /**
     * Whole-message opt-out keywords (ADR-012: "STOP or unsubscribe"). Compared after trimming, upper-casing
     * and removing trailing punctuation; a sentence that merely contains "stop" does not opt out.
     */
    public const STOP_KEYWORDS = ['STOP', 'STOP ALL', 'STOPALL', 'UNSUBSCRIBE', 'OPT OUT', 'OPTOUT', 'OPT-OUT'];

    public const PREVIEW_LENGTH = 160;

    public function __construct(private readonly Container $container) {}

    /** Find or create the WA contact for a wa_id; refreshes the profile name Meta reports. */
    public function contactFor(string $waId, ?string $profileName = null): WaContact
    {
        $now = now()->format('Y-m-d H:i:s');
        $profileName = $profileName !== null && trim($profileName) !== '' ? Str::limit(trim($profileName), 190, '') : null;

        DB::table('wa_contacts')->insertOrIgnore([
            'wa_id' => $waId, 'profile_name' => $profileName, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $contact = WaContact::query()->where('wa_id', $waId)->first();
        if ($contact === null) {
            throw new RuntimeException('WA contact could not be stored.');
        }
        if ($profileName !== null && $contact->profile_name !== $profileName) {
            $contact->forceFill(['profile_name' => $profileName])->save();
        }

        return $contact;
    }

    /**
     * The conversation for (number, contact), created as 'unmatched' when new. A dedicated number (not
     * the shared one) gives the conversation its installation straight away. $firstMessageAt seeds
     * last_message_at (default now), so the first message's own time becomes the thread's time.
     *
     * @return array{conversation: Conversation, created: bool}
     */
    public function findOrCreate(WhatsappNumber $number, WaContact $contact, ?CarbonInterface $firstMessageAt = null): array
    {
        $now = now()->format('Y-m-d H:i:s');
        $first = $firstMessageAt !== null && $firstMessageAt->lessThan(now()) ? $firstMessageAt->format('Y-m-d H:i:s') : $now;
        $created = DB::table('conversations')->insertOrIgnore([
            'whatsapp_number_id' => $number->id,
            'wa_contact_id' => $contact->id,
            'installation_id' => $number->installation_id,
            'match_status' => 'unmatched',
            'last_message_at' => $first,
            'unread_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;

        $conversation = Conversation::query()
            ->where('whatsapp_number_id', $number->id)->where('wa_contact_id', $contact->id)->first();
        if ($conversation === null) {
            throw new RuntimeException('Conversation could not be stored.');
        }

        return ['conversation' => $conversation, 'created' => $created];
    }

    /**
     * Runs automatic contact matching (T-16's ContactMatcher, when installed) for a new conversation or one
     * that is still unmatched or ambiguous. A 'manual' link is never re-matched. Returns whether it ran.
     */
    public function match(Conversation $conversation): bool
    {
        if ($conversation->match_status === 'manual' || $conversation->match_status === 'matched'
            || ! class_exists(self::MATCHER) || ! method_exists(self::MATCHER, 'match')) {
            return false;
        }

        $this->container->make(self::MATCHER)->match($conversation);
        $conversation->refresh();

        return true;
    }

    /**
     * Installation an inbound message belongs to (ADR-007 rule 3): the conversation's, otherwise that of
     * the latest outbound message in the thread within INHERIT_INSTALLATION_DAYS, otherwise NULL.
     */
    public function inboundInstallationId(Conversation $conversation): ?int
    {
        if ($conversation->installation_id !== null) {
            return (int) $conversation->installation_id;
        }

        $id = DB::table('messages')
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'out')
            ->whereNotNull('installation_id')
            ->where('created_at', '>=', now()->subDays(self::INHERIT_INSTALLATION_DAYS)->format('Y-m-d H:i:s'))
            ->orderByDesc('id')
            ->value('installation_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Inbound bookkeeping for a stored inbound message: window anchor, last message time and preview (only
     * ever moved forward), unread + 1, and un-archive. $sentAt is the customer's send time (clamped to now).
     */
    public function recordInbound(Conversation $conversation, CarbonInterface $sentAt, ?string $preview, bool $opensWindow = true): void
    {
        $at = ($sentAt->greaterThan(now()) ? now() : $sentAt)->format('Y-m-d H:i:s');
        $now = now()->format('Y-m-d H:i:s');
        $table = DB::table('conversations');

        if ($opensWindow) {
            (clone $table)->where('id', $conversation->id)
                ->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhere('last_inbound_at', '<', $at))
                ->update(['last_inbound_at' => $at]);
        }

        (clone $table)->where('id', $conversation->id)
            ->where('last_message_at', '<=', $at)
            ->update(['last_message_at' => $at, 'last_message_preview' => self::preview($preview)]);

        (clone $table)->where('id', $conversation->id)->update([
            'unread_count' => DB::raw('unread_count + 1'),
            'archived_at' => null,
            'updated_at' => $now,
        ]);

        $conversation->refresh();
    }

    /** STOP received: sets opted_out_at once (the first opt-out time is kept). Returns whether it changed. */
    public function optOut(Conversation $conversation, ?CarbonInterface $at = null): bool
    {
        $changed = DB::table('conversations')
            ->where('id', $conversation->id)
            ->whereNull('opted_out_at')
            ->update([
                'opted_out_at' => ($at ?? now())->format('Y-m-d H:i:s'),
                'updated_at' => now()->format('Y-m-d H:i:s'),
            ]) === 1;
        $conversation->refresh();

        return $changed;
    }

    public static function isStopKeyword(?string $text): bool
    {
        if ($text === null) {
            return false;
        }
        $normalized = strtoupper(trim(preg_replace('/\s+/u', ' ', $text) ?? ''));
        $normalized = rtrim($normalized, " \t.!?");

        return in_array($normalized, self::STOP_KEYWORDS, true);
    }

    public static function windowIsOpen(Conversation $conversation, ?CarbonInterface $at = null): bool
    {
        return CustomerServiceWindow::isOpen($conversation, $at);
    }

    // ---- media files -------------------------------------------------------------------------------

    /** Absolute media root (config wagw.media.path, default storage/app/media). Never inside public/. */
    public static function mediaRoot(): string
    {
        $root = rtrim((string) (config('wagw.media.path') ?: storage_path('app/media')), '/\\');
        $public = rtrim(str_replace('\\', '/', public_path()), '/');
        $normalized = str_replace('\\', '/', $root);
        if ($normalized === $public || str_starts_with($normalized.'/', $public.'/')) {
            throw new RuntimeException('The media directory must be outside the public docroot.');
        }

        return $root;
    }

    /** Absolute path of a stored media file, or null when it is not stored (or the path is unsafe). */
    public static function mediaFilePath(Media $media): ?string
    {
        $relative = (string) $media->storage_path;
        if ($media->status !== 'stored' || $relative === '' || str_contains($relative, '..')
            || ! preg_match('#^[A-Za-z0-9/_.\-]+$#', $relative)) {
            return null;
        }
        $path = self::mediaRoot().'/'.ltrim($relative, '/');

        return is_file($path) ? $path : null;
    }

    private static function preview(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return $text === '' ? null : Str::limit($text, self::PREVIEW_LENGTH - 3);
    }
}
