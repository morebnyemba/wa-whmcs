<?php

namespace App\Domain\Integrations;

use App\Domain\Admin\Admin;
use App\Domain\Contacts\ContactMatcher;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Conversations\Conversation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Customer information panel (FR-12, §7.4, ADR-008): the domain service behind CustomerPanelController.
 *
 * Which clients are shown:
 * - a linked client (whmcs_client_ref_id: matched or manual; a manual link always wins) -> that client;
 * - a cross-installation thread (installation_id NULL, matched) -> each matched client, one per installation
 *   (ADR-007 "the panel shows each matched client");
 * - ambiguous -> every candidate, directory data only, with a notice to link the right one;
 * - unmatched -> none, with a notice.
 * Clients of installations the admin cannot see are always dropped (the caller has already authorized
 * 'view' on the conversation through ConversationPolicy).
 *
 * Directory data (name, client id, email, phone, status, profile link) always shows. Services, domains and
 * unpaid invoices come from WhmcsApiClient::clientPanel (5 min cache). When WHMCS is down or not configured
 * the client keeps its directory data and gets a notice instead; nothing fails.
 *
 * Event invalidation (§7.4 "events for that client"): when the panel is fetched, the highest whmcs_events.id
 * is remembered next to the cache entry. A later event of the same installation whose client.id is this
 * client (a primary-key range read, so cheap) makes the next panel read skip the cache.
 */
class CustomerPanel
{
    /** At most this many clients get live WHMCS data per panel (each costs up to three API calls). */
    public const MAX_LIVE_CLIENTS = 4;

    /** At most this many candidates are listed for an ambiguous thread. */
    public const MAX_CANDIDATES = 10;

    public function __construct(
        private readonly WhmcsApiClient $whmcs,
        private readonly ContactMatcher $matcher,
    ) {}

    /**
     * @return array{conversation_id: int, match_status: string, notice: ?string, clients: list<array<string, mixed>>}
     */
    public function forConversation(Conversation $conversation, Admin $admin, bool $refresh = false): array
    {
        $conversation->loadMissing(['client.installation', 'waContact']);
        [$clients, $live, $notice] = $this->clientsFor($conversation);

        $clients = $clients
            ->filter(fn (WhmcsClient $c) => $admin->canSeeInstallation((int) $c->installation_id))
            ->values();

        $rows = [];
        foreach ($clients as $i => $client) {
            $rows[] = $this->clientRow($client, $live && $i < self::MAX_LIVE_CLIENTS, $refresh);
        }

        if ($rows === [] && $notice === null) {
            $notice = 'No WHMCS client is linked to this conversation. Link a client to see their details.';
        }

        return [
            'conversation_id' => (int) $conversation->id,
            'match_status' => (string) $conversation->match_status,
            'notice' => $notice,
            'clients' => $rows,
        ];
    }

    /**
     * One client's profile (Contacts page, 0.2.7): directory data plus live WHMCS data. The caller has
     * checked that the admin can see the client's installation.
     *
     * @return array<string, mixed>
     */
    public function forClient(WhmcsClient $client, bool $refresh = false): array
    {
        $client->loadMissing('installation');

        return $this->clientRow($client, true, $refresh);
    }

    /**
     * @return array{0: Collection<int, WhmcsClient>, 1: bool, 2: ?string}
     */
    private function clientsFor(Conversation $conversation): array
    {
        if ($conversation->client !== null) {
            return [collect([$conversation->client]), true, null];
        }

        $status = (string) $conversation->match_status;
        if ($status === ContactMatcher::STATUS_UNMATCHED) {
            return [collect(), false, null];
        }

        $candidates = $this->matcher->candidates($conversation);
        if ($conversation->installation_id !== null) {
            $candidates = $candidates->where('installation_id', (int) $conversation->installation_id);
        }
        $candidates = $candidates->take(self::MAX_CANDIDATES)->values();
        $candidates->load('installation');

        if ($status === ContactMatcher::STATUS_AMBIGUOUS) {
            return [$candidates, false, 'Several WHMCS clients match this number. Link the right one to see services, domains and invoices.'];
        }

        return [$candidates, true, null];
    }

    /** @return array<string, mixed> */
    private function clientRow(WhmcsClient $client, bool $live, bool $refresh): array
    {
        $installation = $client->installation;
        $whmcsId = (int) $client->whmcs_client_id;

        return [
            'id' => (int) $client->id,
            'contact_url' => route('contacts.show', $client->id),
            'sync_url' => route('contacts.sync', $client->id),
            'installation' => ['id' => (int) $client->installation_id, 'name' => (string) ($installation->name ?? '')],
            'whmcs_client_id' => $whmcsId,
            'name' => $client->fullName(),
            'company' => $client->company,
            'email' => (string) $client->email,
            'phone' => $client->whatsapp_e164 ?: ($client->phone_e164 ?: $client->phone_raw),
            'status' => (string) $client->client_status,
            'whatsapp_consent' => (string) $client->whatsapp_consent,
            'synced_at' => $client->lastSyncedAt()?->toIso8601String(),
            'profile_url' => $installation ? WhmcsApiClient::profileUrl($installation, $whmcsId) : null,
            'whmcs' => $live && $installation ? $this->live($installation, $whmcsId, $refresh) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function live(Installation $installation, int $whmcsId, bool $refresh): array
    {
        $markKey = WhmcsApiClient::panelCacheKey((int) $installation->id, $whmcsId).':event_mark';

        if (! $refresh) {
            $mark = Cache::get($markKey);
            if (is_int($mark) && $this->hasEventSince((int) $installation->id, $whmcsId, $mark)) {
                $refresh = true;
            }
        }

        $markNow = (int) DB::table('whmcs_events')->max('id');

        try {
            $panel = $this->whmcs->clientPanel($installation, $whmcsId, $refresh);
        } catch (WhmcsApiException $e) {
            return [
                'available' => false,
                'reason' => $e->reason,
                'notice' => WhmcsApiClient::explain($e->reason).' Showing directory data only.',
            ];
        }

        if (! $panel['cached']) {
            Cache::put($markKey, $markNow, WhmcsApiClient::PANEL_CACHE_SECONDS);
        }

        return ['available' => true, 'reason' => null, 'notice' => null] + $panel;
    }

    /** Read-only check on the events table: any event for this client stored after the panel was fetched. */
    private function hasEventSince(int $installationId, int $whmcsId, int $afterEventId): bool
    {
        return DB::table('whmcs_events')
            ->where('id', '>', $afterEventId)
            ->where('installation_id', $installationId)
            ->where('payload->client->id', $whmcsId)
            ->exists();
    }
}
