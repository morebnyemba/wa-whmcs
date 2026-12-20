<?php

namespace App\Domain\Conversations;

use App\Domain\Admin\Admin;
use App\Domain\Admin\ConversationPolicy;
use App\Domain\Audit\Audit;
use App\Domain\Contacts\PhoneNormalizer;
use App\Domain\Contacts\WhmcsClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Dashboard read side of the conversations module (FR-10, FR-11, FR-13, §9.4, ADR-010): the inbox list
 * (filters, search, keyset pagination), the thread, the poll payload and read / unread / archive.
 *
 * Every query is scoped through ConversationPolicy::scopeVisible() (installation_id IN visible, or no
 * filter for admins who see every installation). Single conversations are authorized by the caller
 * through the policy (Gate) before they reach this class.
 *
 * SQL stays portable (SQLite in tests, MySQL 8 in production): LIKE with an explicit ESCAPE, and MySQL
 * FULLTEXT on messages.body only when the driver is mysql.
 */
class Inbox
{
    public const PAGE_SIZE = 30;

    public const THREAD_PAGE_SIZE = 50;

    /** Poll caps keep the response well under 20 KB (§9.4); `more` tells the page to reload. */
    public const POLL_CONVERSATIONS = 50;

    public const POLL_MESSAGES = 30;

    /** Shown instead of the preview when the latest message belongs to an installation the admin cannot see. */
    public const HIDDEN_PREVIEW = 'Message for another installation';

    /**
     * The poll looks this many seconds behind the cursor: a webhook or event transaction can stamp
     * updated_at before the cursor second and commit after the poll read, and would otherwise be missed.
     * Repeats are harmless because the page upserts by id.
     */
    public const POLL_OVERLAP_SECONDS = 2;

    public const SEARCH_MIN_LENGTH = 2;

    public const SEARCH_MAX_LENGTH = 100;

    /** Cap on directory clients whose names match a search (their ids/phones feed the conversation filter). */
    public const SEARCH_CLIENT_LIMIT = 200;

    public const FILTERS = ['all', 'unread', 'read', 'unmatched', 'archived'];

    public const STATES = ['read', 'unread', 'archive', 'unarchive'];

    /** Statuses still waiting for Meta (clock icon). */
    private const PENDING = ['queued', 'deferred', 'sending'];

    public function __construct(private readonly PhoneNormalizer $phones) {}

    // ---- inbox list ----------------------------------------------------------------------------------

    /**
     * Inbox filters from a request's query string, validated (shared by the inbox and the conversation view,
     * which shows the same list beside the open chat).
     *
     * @param  array<string, mixed>  $query
     * @return array{filter: string, installation: ?int, q: string, cursor: ?string}
     */
    public static function filtersFrom(array $query): array
    {
        $q = trim(is_string($query['q'] ?? null) ? $query['q'] : '');
        $installation = filter_var($query['installation'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return [
            'filter' => in_array($query['filter'] ?? null, self::FILTERS, true) ? (string) $query['filter'] : 'all',
            'installation' => $installation === false ? null : $installation,
            'q' => mb_strlen($q) >= self::SEARCH_MIN_LENGTH ? mb_substr($q, 0, self::SEARCH_MAX_LENGTH) : '',
            'cursor' => is_string($query['cursor'] ?? null) ? $query['cursor'] : null,
        ];
    }

    /** @param  array{filter: string, installation: ?int, q: string}  $filters  query parameters that keep the list as it is */
    public static function listQueryString(array $filters): array
    {
        return array_filter([
            'filter' => $filters['filter'] !== 'all' ? $filters['filter'] : null,
            'installation' => $filters['installation'],
            'q' => $filters['q'] !== '' ? $filters['q'] : null,
        ]);
    }

    /**
     * One page of the inbox, newest activity first, keyset-paginated on (last_message_at, id).
     *
     * $filters: filter (FILTERS, default all), installation (int|null, must be visible), q (search),
     * cursor (opaque string from a previous page's next_cursor).
     *
     * @param  array{filter?: ?string, installation?: ?int, q?: ?string, cursor?: ?string}  $filters
     * @return array{conversations: Collection<int, Conversation>, next_cursor: ?string}
     */
    public function page(Admin $admin, array $filters): array
    {
        $query = $this->listQuery($admin, $filters);

        $cursor = self::decodeCursor($filters['cursor'] ?? null);
        if ($cursor !== null) {
            [$at, $id] = $cursor;
            $query->where(fn (Builder $q) => $q->where('conversations.last_message_at', '<', $at)
                ->orWhere(fn (Builder $w) => $w->where('conversations.last_message_at', $at)->where('conversations.id', '<', $id)));
        }

        $rows = $query->orderByDesc('conversations.last_message_at')->orderByDesc('conversations.id')
            ->limit(self::PAGE_SIZE + 1)->get();

        $next = null;
        if ($rows->count() > self::PAGE_SIZE) {
            $rows = $rows->take(self::PAGE_SIZE);
            $last = $rows->last();
            $next = self::encodeCursor($last->last_message_at, (int) $last->id);
        }

        return ['conversations' => $rows->values(), 'next_cursor' => $next];
    }

    /**
     * @param  array{filter?: ?string, installation?: ?int, q?: ?string}  $filters
     * @return Builder<Conversation>
     */
    public function listQuery(Admin $admin, array $filters): Builder
    {
        $query = Conversation::query()->select('conversations.*')
            ->with(['waContact', 'client', 'installation']);
        ConversationPolicy::scopeVisible($query, $admin);

        $filter = in_array($filters['filter'] ?? null, self::FILTERS, true) ? $filters['filter'] : 'all';
        if ($filter === 'archived') {
            $query->whereNotNull('conversations.archived_at');
        } else {
            $query->whereNull('conversations.archived_at');
        }
        match ($filter) {
            'unread' => $query->where('conversations.unread_count', '>', 0),
            'read' => $query->where('conversations.unread_count', 0),
            'unmatched' => $query->whereIn('conversations.match_status', ['unmatched', 'ambiguous']),
            default => null,
        };

        $installation = $filters['installation'] ?? null;
        if ($installation !== null) {
            if (! $admin->canSeeInstallation((int) $installation)) {
                throw new InvalidArgumentException('installation_not_visible');
            }
            $query->where('conversations.installation_id', (int) $installation);
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $this->applySearch($query, $admin, mb_substr($q, 0, self::SEARCH_MAX_LENGTH));
        }

        return $query;
    }

    /**
     * Search by name (WhatsApp profile name and WHMCS directory name/company/email), phone (normalized to
     * E.164, exact match on wa_id; 6+ digits also match as a wa_id substring) and content (message body).
     *
     * @param  Builder<Conversation>  $query
     */
    private function applySearch(Builder $query, Admin $admin, string $q): void
    {
        $words = array_values(array_filter(preg_split('/\s+/u', mb_strtolower($q)) ?: [], fn ($w) => $w !== ''));
        $digits = preg_replace('/\D+/', '', $q) ?? '';
        $looksLikePhone = $digits !== '' && preg_match('/^[\d\s+()\-.]+$/', $q) === 1;

        // Directory clients matching the name (only installations the admin can see).
        $clients = WhmcsClient::query()->whereIn('installation_id', $admin->visibleInstallationIds())
            ->where(function (Builder $c) use ($words) {
                foreach ($words as $word) {
                    $like = '%'.self::escapeLike($word).'%';
                    $c->where(function (Builder $w) use ($like) {
                        foreach (['first_name', 'last_name', 'company', 'email'] as $column) {
                            $w->orWhereRaw('LOWER('.$column.") LIKE ? ESCAPE '!'", [$like]);
                        }
                    });
                }
            })
            ->limit(self::SEARCH_CLIENT_LIMIT)
            ->get(['id', 'phone_e164', 'whatsapp_e164']);

        $clientIds = $clients->pluck('id')->map(fn ($id) => (int) $id)->all();
        $waIds = $clients->flatMap(fn (WhmcsClient $c) => [$c->phone_e164, $c->whatsapp_e164])
            ->filter()->map(fn ($e164) => ltrim((string) $e164, '+'))->unique()->values()->all();

        if ($looksLikePhone && strlen($digits) >= 6) {
            $e164 = $this->phones->toE164(str_starts_with(trim($q), '+') ? '+'.$digits : $q)
                ?? $this->phones->toE164('+'.$digits);
            if ($e164 !== null) {
                $waIds[] = ltrim($e164, '+');
            }
            $waIds[] = $digits;
        }

        $query->where(function (Builder $w) use ($words, $clientIds, $waIds, $looksLikePhone, $digits, $admin) {
            // Name: WhatsApp profile name (every word must appear).
            $w->orWhereIn('conversations.wa_contact_id', function ($sub) use ($words) {
                $sub->select('id')->from('wa_contacts');
                foreach ($words as $word) {
                    $sub->whereRaw("LOWER(profile_name) LIKE ? ESCAPE '!'", ['%'.self::escapeLike($word).'%']);
                }
            });

            // Name: linked directory client, or a client whose phone is the contact's wa_id (cross-installation threads).
            if ($clientIds !== []) {
                $w->orWhereIn('conversations.whmcs_client_ref_id', $clientIds);
            }
            if ($waIds !== []) {
                $w->orWhereIn('conversations.wa_contact_id', fn ($sub) => $sub->select('id')->from('wa_contacts')->whereIn('wa_id', array_values(array_unique($waIds))));
            }
            if ($looksLikePhone && strlen($digits) >= 6) {
                $w->orWhereIn('conversations.wa_contact_id', fn ($sub) => $sub->select('id')->from('wa_contacts')
                    ->whereRaw("wa_id LIKE ? ESCAPE '!'", ['%'.self::escapeLike($digits).'%']));
            }

            // Content: message bodies.
            $w->orWhereIn('conversations.id', function ($sub) use ($words, $admin) {
                $sub->select('conversation_id')->from('messages');
                // Q-11: never match on the body of a message the admin may not read.
                if (! $admin->canSeeAllInstallations()) {
                    $visible = $admin->visibleInstallationIds();
                    $sub->where(fn ($v) => $visible === [] ? $v->whereNull('installation_id')
                        : $v->whereNull('installation_id')->orWhereIn('installation_id', $visible));
                }
                $boolean = self::fulltextQuery($words);
                if (DB::connection()->getDriverName() === 'mysql' && $boolean !== '') {
                    $sub->whereRaw('MATCH(body) AGAINST (? IN BOOLEAN MODE)', [$boolean]);
                } else {
                    foreach ($words as $word) {
                        $sub->whereRaw("LOWER(body) LIKE ? ESCAPE '!'", ['%'.self::escapeLike($word).'%']);
                    }
                }
            });
        });
    }

    // ---- thread --------------------------------------------------------------------------------------

    /**
     * Messages of a conversation the admin may read (Q-11), oldest first; $beforeId pages backwards (keyset on id).
     *
     * @return array{messages: Collection<int, Message>, older_cursor: ?int}
     */
    public function thread(Admin $admin, Conversation $conversation, ?int $beforeId = null): array
    {
        $query = Message::query()->with('media')->where('conversation_id', $conversation->id);
        ConversationPolicy::scopeVisibleMessages($query, $admin);
        if ($beforeId !== null) {
            $query->where('id', '<', $beforeId);
        }
        $rows = $query->orderByDesc('id')->limit(self::THREAD_PAGE_SIZE + 1)->get();

        $older = null;
        if ($rows->count() > self::THREAD_PAGE_SIZE) {
            $rows = $rows->take(self::THREAD_PAGE_SIZE);
            $older = (int) $rows->last()->id;
        }

        return ['messages' => $rows->reverse()->values(), 'older_cursor' => $older];
    }

    // ---- poll ------------------------------------------------------------------------------------------

    /**
     * Changes since $since (a cursor this method returned earlier): conversations whose updated_at moved,
     * the admin's unread total, and, for the open conversation ($conversation, already authorized), new
     * messages after $afterMessageId plus status changes of its messages. The cursor is inclusive
     * and overlaps by POLL_OVERLAP_SECONDS (updated_at >= since - overlap), so a change in the same second
     * as the previous poll, or one whose transaction committed just after it, is never missed; duplicates
     * are harmless because the page upserts by id.
     *
     * @return array<string, mixed>
     */
    public function poll(Admin $admin, ?string $since, ?Conversation $conversation = null, ?int $afterMessageId = null): array
    {
        $now = CarbonImmutable::now();
        $sinceAt = (self::parseSince($since) ?? $now->subSeconds(60))->subSeconds(self::POLL_OVERLAP_SECONDS);

        $conversations = Conversation::query()->select('conversations.*')->with(['waContact', 'client', 'installation']);
        ConversationPolicy::scopeVisible($conversations, $admin);
        $changed = $conversations->where('conversations.updated_at', '>=', $sinceAt->format('Y-m-d H:i:s'))
            ->orderByDesc('conversations.updated_at')->orderByDesc('conversations.id')
            ->limit(self::POLL_CONVERSATIONS + 1)->get();

        $payload = [
            'cursor' => $now->format('Y-m-d H:i:s'),
            'server_time' => $now->toIso8601String(),
            'unread_total' => $this->unreadTotal($admin),
            'more' => $changed->count() > self::POLL_CONVERSATIONS,
            'conversations' => $changed->take(self::POLL_CONVERSATIONS)->map(fn (Conversation $c) => $this->conversationRow($c, $admin))->values()->all(),
        ];

        if ($conversation !== null) {
            $new = ConversationPolicy::scopeVisibleMessages(Message::query()->with('media')->where('conversation_id', $conversation->id), $admin)
                ->where('id', '>', (int) $afterMessageId)->orderBy('id')->limit(self::POLL_MESSAGES + 1)->get();
            $statuses = ConversationPolicy::scopeVisibleMessages(Message::query()->where('conversation_id', $conversation->id), $admin)
                ->where('direction', 'out')
                ->where('id', '<=', (int) $afterMessageId)
                ->where('updated_at', '>=', $sinceAt->format('Y-m-d H:i:s'))
                ->orderByDesc('id')->limit(self::POLL_MESSAGES)->get();
            // 0.2.7: messages already on screen whose attachment changed (downloaded, failed, retried), so the
            // thread swaps "Downloading…" for the image, player or document card without a reload.
            $mediaChanged = ConversationPolicy::scopeVisibleMessages(Message::query()->with('media')->where('conversation_id', $conversation->id), $admin)
                ->where('id', '<=', (int) $afterMessageId)
                ->whereHas('media', fn (Builder $q) => $q->where('updated_at', '>=', $sinceAt->format('Y-m-d H:i:s')))
                ->orderByDesc('id')->limit(self::POLL_MESSAGES)->get();
            $conversation->refresh();

            $payload['more'] = $payload['more'] || $new->count() > self::POLL_MESSAGES;
            $payload['conversation'] = $this->conversationRow($conversation, $admin) + ['window' => CustomerServiceWindow::state($conversation)];
            $payload['messages'] = $new->take(self::POLL_MESSAGES)->map(fn (Message $m) => $this->messageRow($m))->values()->all();
            $payload['media'] = $mediaChanged->map(fn (Message $m) => ['id' => (int) $m->id, 'media' => $this->messageRow($m)['media']])->values()->all();
            $payload['statuses'] = $statuses->map(fn (Message $m) => ['id' => (int) $m->id] + self::tick($m->status))->values()->all();
        }

        return $payload;
    }

    public function unreadTotal(Admin $admin): int
    {
        $query = Conversation::query()->whereNull('archived_at')->where('unread_count', '>', 0);
        ConversationPolicy::scopeVisible($query, $admin);

        return (int) $query->sum('unread_count');
    }

    // ---- read / unread / archive ---------------------------------------------------------------------

    /**
     * Applies one of STATES. Returns whether anything changed. Archive and unarchive are audited; read and
     * unread are not (they are frequent and carry no risk).
     */
    public function setState(Conversation $conversation, string $state, ?Admin $admin = null): bool
    {
        if (! in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException("Unknown conversation state '$state'.");
        }

        $now = now()->format('Y-m-d H:i:s');
        $query = DB::table('conversations')->where('id', $conversation->id);
        $changed = match ($state) {
            'read' => $query->where('unread_count', '>', 0)->update(['unread_count' => 0, 'updated_at' => $now]),
            'unread' => $query->where('unread_count', 0)->update(['unread_count' => 1, 'updated_at' => $now]),
            'archive' => $query->whereNull('archived_at')->update(['archived_at' => $now, 'updated_at' => $now]),
            'unarchive' => $query->whereNotNull('archived_at')->update(['archived_at' => null, 'updated_at' => $now]),
        } === 1;

        $conversation->refresh();
        if ($changed && ($state === 'archive' || $state === 'unarchive')) {
            Audit::record('conversation_'.$state.'d', $conversation, [], null, $admin);
        }

        return $changed;
    }

    // ---- presentation ----------------------------------------------------------------------------------

    /**
     * Delivery tick for a message status: accepted = one tick, delivered = two ticks, read = two
     * highlighted ticks; pending, unknown and failed have their own marks. Inbound messages have none.
     *
     * @return array{status: string, tick: string, label: string}
     */
    public static function tick(string $status): array
    {
        return match (true) {
            $status === 'received' => ['status' => $status, 'tick' => 'none', 'label' => 'Received'],
            in_array($status, self::PENDING, true) => ['status' => $status, 'tick' => 'pending', 'label' => 'Waiting to send'],
            $status === 'unknown' => ['status' => $status, 'tick' => 'unknown', 'label' => 'Outcome unknown'],
            $status === 'accepted' => ['status' => $status, 'tick' => 'sent', 'label' => 'Sent (accepted by WhatsApp)'],
            $status === 'delivered' => ['status' => $status, 'tick' => 'delivered', 'label' => 'Delivered'],
            $status === 'read' => ['status' => $status, 'tick' => 'read', 'label' => 'Read'],
            $status === 'skipped' => ['status' => $status, 'tick' => 'skipped', 'label' => 'Not sent'],
            default => ['status' => $status, 'tick' => 'failed', 'label' => 'Failed'],
        };
    }

    /** Display name: linked WHMCS client, else the WhatsApp profile name, else the phone. */
    public static function displayName(Conversation $conversation): string
    {
        $client = $conversation->whmcs_client_ref_id !== null ? $conversation->client : null;
        if ($client !== null) {
            $name = trim($client->first_name.' '.$client->last_name);
            if ($name !== '') {
                return $name;
            }
        }
        $profile = trim((string) $conversation->waContact?->profile_name);

        return $profile !== '' ? $profile : self::phone($conversation);
    }

    /** Up to two initials for an avatar ('#' when the name has no letters, e.g. a bare phone number). Mirrors app.js. */
    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim((string) preg_replace('/[^\p{L}\s]/u', ' ', $name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return '#';
        }
        $first = mb_substr($words[0], 0, 1);
        $last = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }

    public static function phone(Conversation $conversation): string
    {
        $waId = (string) $conversation->waContact?->wa_id;

        return $waId !== '' ? '+'.$waId : '–';
    }

    /**
     * One inbox row. With $admin, the preview is replaced when the latest message belongs to an
     * installation the admin cannot see (Q-11); one indexed lookup, only for admins with limited scope.
     *
     * @return array<string, mixed>
     */
    public function conversationRow(Conversation $c, ?Admin $admin = null): array
    {
        $preview = $c->last_message_preview;
        if ($admin !== null && ! $admin->canSeeAllInstallations() && $preview !== null) {
            $latest = Message::query()->where('conversation_id', $c->id)->orderByDesc('id')->value('installation_id');
            if ($latest !== null && ! $admin->canSeeInstallation((int) $latest)) {
                $preview = self::HIDDEN_PREVIEW;
            }
        }

        return [
            'id' => (int) $c->id,
            'name' => self::displayName($c),
            'phone' => self::phone($c),
            'installation_id' => $c->installation_id === null ? null : (int) $c->installation_id,
            'installation' => $c->installation?->name,
            'match_status' => $c->match_status,
            'preview' => $preview === null ? null : self::plainPreview($preview),
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'unread_count' => (int) $c->unread_count,
            'archived' => $c->archived_at !== null,
            'opted_out' => $c->opted_out_at !== null,
            'url' => route('conversations.show', $c->id),
        ];
    }

    /** @return array<string, mixed> */
    /**
     * Message text as safe HTML with WhatsApp's *bold* shown as bold, as customers see it in WhatsApp.
     * Everything is escaped first; only <strong> is added. Mirrors richText() in app.js.
     */
    public static function plainPreview(string $text): string
    {
        // WhatsApp *bold* markers read as noise in a one-line preview; keep the words, drop the asterisks.
        return trim((string) preg_replace(['/(?<![\w*])\*(?=\S)([^*\n]*?\S)\*(?![\w*])/u', '/\s+/u'], ['$1', ' '], $text));
    }

    public static function whatsappHtml(?string $text): string
    {
        $escaped = e((string) $text);

        return (string) preg_replace('/(?<![\w*])\*(?=\S)([^*\n]*?\S)\*(?![\w*])/u', '<strong>$1</strong>', $escaped);
    }

    public function messageRow(Message $m): array
    {
        return [
            'id' => (int) $m->id,
            'direction' => $m->direction,
            'kind' => $m->kind,
            'type' => $m->type,
            'body' => $m->body,
            'created_at' => $m->created_at?->toIso8601String(),
            'error_title' => $m->status === 'failed' ? $m->error_title : null,
            'media' => $m->media->map(fn (Media $media) => MediaPresenter::row($media, $m->type, $m->direction))->values()->all(),
        ] + self::tick($m->status);
    }

    // ---- cursors ----------------------------------------------------------------------------------------

    public static function encodeCursor(mixed $lastMessageAt, int $id): string
    {
        $at = CarbonImmutable::parse($lastMessageAt)->format('Y-m-d H:i:s');

        return rtrim(strtr(base64_encode($at.'|'.$id), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: int}|null */
    public static function decodeCursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '' || strlen($cursor) > 64) {
            return null;
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($raw === false || ! preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d{1,19})$/', $raw, $m)) {
            return null;
        }

        return [$m[1], (int) $m[2]];
    }

    private static function parseSince(?string $since): ?CarbonImmutable
    {
        if ($since === null || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) {
            return null;
        }
        $at = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $since);

        return $at === false || $at === null ? null : $at;
    }

    /** @param  list<string>  $words */
    private static function fulltextQuery(array $words): string
    {
        $terms = [];
        foreach ($words as $word) {
            $clean = preg_replace('/[^\p{L}\p{N}]+/u', '', $word) ?? '';
            if (mb_strlen($clean) >= 3) {
                $terms[] = '+'.$clean.'*';
            }
        }

        return implode(' ', $terms);
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
