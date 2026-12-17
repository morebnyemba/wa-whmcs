<?php

namespace App\Domain\Contacts;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Conversations\Conversation;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\WhmcsApiClient;
use App\Domain\Integrations\WhmcsApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Contacts module service: who is this WhatsApp sender, per installation (FR-9, §6.2, §7.3, ADR-007, ADR-008).
 *
 * Automatic matching (match()), called by ConversationService for unmatched/ambiguous conversations:
 * the contact's wa_id (as E.164) is looked up in whmcs_clients (phone_e164 or whatsapp_e164) in every
 * installation for the shared number, or only in the number's own installation for a dedicated number.
 * - no client                              -> unmatched; installation_id = the number's (NULL for the shared number)
 * - one installation, one client           -> matched;   installation_id + whmcs_client_ref_id set
 * - one installation, several clients      -> ambiguous; installation_id set, no client (never auto-picked)
 * - several installations                  -> cross-installation thread: installation_id NULL, no client;
 *                                             matched when each installation has exactly one client, else ambiguous
 * The UPDATE is conditional on match_status <> 'manual', so a manual link is never overwritten, even by a
 * matcher run racing with the admin.
 *
 * Manual link (link(), linkByWhmcsId()) sets installation_id to the client's installation, the client and
 * match_status 'manual', and is audited (contact_linked). unlink() is only for manual links: it audits
 * (contact_unlinked) and hands the conversation back to automatic matching, which runs straight away.
 *
 * search() is the client search for linking: the directory snapshot first, then the WHMCS External API
 * (GetClients) when the directory has nothing, always limited to installations the admin can see.
 *
 * Authorization (ConversationPolicy::link) is the caller's job; this service trusts its arguments.
 */
class ContactMatcher
{
    public const STATUS_MATCHED = 'matched';

    public const STATUS_UNMATCHED = 'unmatched';

    public const STATUS_AMBIGUOUS = 'ambiguous';

    public const STATUS_MANUAL = 'manual';

    public const SEARCH_MIN_LENGTH = 2;

    public const SEARCH_MAX_LENGTH = 100;

    public const SEARCH_LIMIT = 25;

    /** synced_at given to a directory row created from the External API at link time: any addon push (newer) wins. */
    public const API_SNAPSHOT_AS_OF = '2000-01-01 00:00:00';

    public function __construct(
        private readonly PhoneNormalizer $phones,
        private readonly WhmcsApiClient $whmcs,
        private readonly DirectoryUpserter $directory,
    ) {}

    /**
     * Automatic matching. Updates the conversation row (unless it is 'manual') and refreshes the model.
     *
     * @return array{applied: bool, match_status: string, installation_id: ?int, whmcs_client_ref_id: ?int, client_ids: list<int>}
     */
    public function match(Conversation $conversation): array
    {
        $clients = $this->candidates($conversation);
        $decision = self::decide($clients, $this->numberInstallationId($conversation));
        $result = $decision + ['applied' => false, 'client_ids' => $clients->pluck('id')->map(fn ($id) => (int) $id)->all()];

        if ($conversation->match_status === self::STATUS_MANUAL) {
            return $result;
        }

        $unchanged = $conversation->match_status === $decision['match_status']
            && self::intOrNull($conversation->installation_id) === $decision['installation_id']
            && self::intOrNull($conversation->whmcs_client_ref_id) === $decision['whmcs_client_ref_id'];
        if (! $unchanged) {
            $result['applied'] = DB::table('conversations')
                ->where('id', $conversation->id)
                ->where('match_status', '<>', self::STATUS_MANUAL)
                ->update($decision + ['updated_at' => Carbon::now()->format('Y-m-d H:i:s')]) === 1;
        }
        $conversation->refresh();

        return $result;
    }

    /**
     * Directory clients whose phone or WhatsApp number equals the contact's wa_id, in the installations in
     * scope (all for the shared number, the number's own otherwise). Also what the panel shows for a
     * cross-installation thread ("each matched client", ADR-007).
     *
     * @return Collection<int, WhmcsClient>
     */
    public function candidates(Conversation $conversation): Collection
    {
        $e164 = $this->contactE164($conversation);
        if ($e164 === null) {
            return new Collection;
        }

        $numberInstallation = $this->numberInstallationId($conversation);
        $installations = $numberInstallation !== null
            ? [$numberInstallation]
            : Installation::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($installations === []) {
            return new Collection;
        }

        return WhmcsClient::query()
            ->whereIn('installation_id', $installations)
            ->where(fn (Builder $q) => $q->where('phone_e164', $e164)->orWhere('whatsapp_e164', $e164))
            ->orderBy('installation_id')->orderBy('whmcs_client_id')
            ->get();
    }

    /**
     * Pure routing rule (ADR-007 rule 3) for a set of matching clients.
     *
     * @param  iterable<WhmcsClient>  $clients
     * @return array{match_status: string, installation_id: ?int, whmcs_client_ref_id: ?int}
     */
    public static function decide(iterable $clients, ?int $numberInstallationId = null): array
    {
        $byInstallation = [];
        foreach ($clients as $client) {
            $byInstallation[(int) $client->installation_id][] = (int) $client->id;
        }

        if ($byInstallation === []) {
            return ['match_status' => self::STATUS_UNMATCHED, 'installation_id' => $numberInstallationId, 'whmcs_client_ref_id' => null];
        }

        if (count($byInstallation) === 1) {
            $installationId = (int) array_key_first($byInstallation);
            $ids = $byInstallation[$installationId];

            return count($ids) === 1
                ? ['match_status' => self::STATUS_MATCHED, 'installation_id' => $installationId, 'whmcs_client_ref_id' => $ids[0]]
                : ['match_status' => self::STATUS_AMBIGUOUS, 'installation_id' => $installationId, 'whmcs_client_ref_id' => null];
        }

        $everyOneClient = array_filter($byInstallation, fn (array $ids) => count($ids) !== 1) === [];

        return [
            'match_status' => $everyOneClient ? self::STATUS_MATCHED : self::STATUS_AMBIGUOUS,
            'installation_id' => null,
            'whmcs_client_ref_id' => null,
        ];
    }

    /**
     * Whether a conversation may be linked to a client of this installation: any installation for the shared
     * number, only the number's own installation for a dedicated number (a thread never moves to another
     * installation than the number it runs on).
     */
    public function canLinkToInstallation(Conversation $conversation, int $installationId): bool
    {
        $numberInstallation = $this->numberInstallationId($conversation);

        return $numberInstallation === null || $numberInstallation === $installationId;
    }

    /** Manual link to a directory client. Audited; wins over automatic matching from now on. */
    public function link(Conversation $conversation, WhmcsClient $client, ?Admin $admin = null, string $source = 'directory'): Conversation
    {
        if (! $this->canLinkToInstallation($conversation, (int) $client->installation_id)) {
            throw new InvalidArgumentException('The client belongs to another installation than the conversation\'s number.');
        }

        DB::transaction(function () use ($conversation, $client, $admin, $source) {
            $row = DB::table('conversations')->where('id', $conversation->id)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Conversation not found.');
            }

            DB::table('conversations')->where('id', $conversation->id)->update([
                'installation_id' => (int) $client->installation_id,
                'whmcs_client_ref_id' => (int) $client->id,
                'match_status' => self::STATUS_MANUAL,
                'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);
            $conversation->refresh();

            Audit::record('contact_linked', $conversation, [
                'whmcs_client_id' => (int) $client->whmcs_client_id,
                'client_ref_id' => (int) $client->id,
                'source' => $source,
                'previous' => [
                    'installation_id' => self::intOrNull($row->installation_id),
                    'whmcs_client_ref_id' => self::intOrNull($row->whmcs_client_ref_id),
                    'match_status' => $row->match_status,
                ],
            ], (int) $client->installation_id, $admin);
        });

        return $conversation;
    }

    /**
     * Manual link by WHMCS client id (a result of the External API fallback). Uses the directory row when
     * it exists; otherwise fetches the client with GetClientsDetails and adds it to the directory first
     * (the composite FK needs the row). The caller must already have checked the admin can see the
     * installation. Null when WHMCS does not know the client.
     *
     * @throws WhmcsApiException
     */
    public function linkByWhmcsId(Conversation $conversation, Installation $installation, int $whmcsClientId, ?Admin $admin = null): ?Conversation
    {
        if (! $this->canLinkToInstallation($conversation, (int) $installation->id)) {
            throw new InvalidArgumentException('The installation is not the conversation\'s number installation.');
        }
        $client = $this->directoryClient($installation, $whmcsClientId);
        $source = 'directory';
        if ($client === null) {
            $snapshot = $this->whmcs->getClient($installation, $whmcsClientId);
            if ($snapshot === null) {
                return null;
            }
            DB::transaction(fn () => $this->directory->upsert($installation, $snapshot, Carbon::parse(self::API_SNAPSHOT_AS_OF, 'UTC')));
            $client = $this->directoryClient($installation, $whmcsClientId);
            if ($client === null) {
                return null;
            }
            $source = 'whmcs_api';
        }

        return $this->link($conversation, $client, $admin, $source);
    }

    /** Removes a manual link (audited) and runs automatic matching again. Returns false when not manual. */
    public function unlink(Conversation $conversation, ?Admin $admin = null): bool
    {
        $done = DB::transaction(function () use ($conversation, $admin) {
            $row = DB::table('conversations')->where('id', $conversation->id)->lockForUpdate()->first();
            if ($row === null || $row->match_status !== self::STATUS_MANUAL) {
                return false;
            }

            DB::table('conversations')->where('id', $conversation->id)->update([
                'installation_id' => $this->numberInstallationId($conversation),
                'whmcs_client_ref_id' => null,
                'match_status' => self::STATUS_UNMATCHED,
                'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);

            Audit::record('contact_unlinked', $conversation, [
                'previous' => [
                    'installation_id' => self::intOrNull($row->installation_id),
                    'whmcs_client_ref_id' => self::intOrNull($row->whmcs_client_ref_id),
                ],
            ], self::intOrNull($row->installation_id), $admin);

            return true;
        });

        $conversation->refresh();
        if ($done) {
            $this->match($conversation);
        }

        return $done;
    }

    /**
     * Client search for linking, limited to installations the admin can see (optionally one of them).
     * Directory first (name words, email, company, phone digits, WHMCS client id); when it finds nothing,
     * the WHMCS External API of each installation in scope that has credentials.
     *
     * @return array{results: list<array<string, mixed>>, fallback: bool, unavailable: list<int>}
     */
    public function search(Admin $admin, string $query, ?int $installationId = null): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        $scope = $admin->visibleInstallationIds();
        if ($installationId !== null) {
            $scope = in_array($installationId, $scope, true) ? [$installationId] : [];
        }
        $empty = ['results' => [], 'fallback' => false, 'unavailable' => []];
        if ($scope === [] || mb_strlen($query) < self::SEARCH_MIN_LENGTH) {
            return $empty;
        }
        $query = mb_substr($query, 0, self::SEARCH_MAX_LENGTH);
        $names = Installation::query()->whereIn('id', $scope)->pluck('name', 'id');

        $rows = $this->searchDirectory($scope, $query);
        if ($rows->isNotEmpty()) {
            return [
                'results' => $rows->map(fn (WhmcsClient $c) => self::directoryResult($c, $names))->values()->all(),
                'fallback' => false,
                'unavailable' => [],
            ];
        }

        $results = [];
        $unavailable = [];
        foreach (Installation::query()->whereIn('id', $scope)->orderBy('id')->get() as $installation) {
            if (! $this->whmcs->isConfigured($installation)) {
                continue;
            }
            try {
                $found = $this->whmcs->searchClients($installation, $query, self::SEARCH_LIMIT);
            } catch (WhmcsApiException) {
                $unavailable[] = (int) $installation->id;

                continue;
            }
            $known = WhmcsClient::query()->where('installation_id', $installation->id)
                ->whereIn('whmcs_client_id', array_column($found, 'whmcs_client_id'))
                ->pluck('id', 'whmcs_client_id');
            foreach ($found as $hit) {
                $results[] = [
                    'source' => 'whmcs',
                    'client_id' => isset($known[$hit['whmcs_client_id']]) ? (int) $known[$hit['whmcs_client_id']] : null,
                    'installation_id' => (int) $installation->id,
                    'installation_name' => (string) $installation->name,
                    'whmcs_client_id' => $hit['whmcs_client_id'],
                    'name' => trim($hit['first_name'].' '.$hit['last_name']),
                    'company' => $hit['company'],
                    'email' => $hit['email'],
                    'status' => $hit['status'],
                ];
            }
        }

        return ['results' => array_slice($results, 0, self::SEARCH_LIMIT), 'fallback' => true, 'unavailable' => $unavailable];
    }

    /**
     * @param  list<int>  $scope
     * @return Collection<int, WhmcsClient>
     */
    private function searchDirectory(array $scope, string $query): Collection
    {
        $q = WhmcsClient::query()->whereIn('installation_id', $scope);
        $digits = preg_replace('/\D+/', '', $query) ?? '';
        $isNumeric = preg_match('/^[\d\s+().\-]+$/', $query) === 1 && $digits !== '';

        if ($isNumeric) {
            $q->where(function (Builder $w) use ($digits) {
                if (strlen($digits) <= 10) {
                    $w->orWhere('whmcs_client_id', (int) $digits);
                }
                if (strlen($digits) >= 6) {
                    $like = '%'.$digits.'%';
                    $w->orWhere('phone_e164', 'like', $like)->orWhere('whatsapp_e164', 'like', $like);
                }
            });
        } else {
            foreach (array_slice(explode(' ', $query), 0, 5) as $word) {
                $like = '%'.self::escapeLike(mb_strtolower($word)).'%';
                $q->where(function (Builder $w) use ($like) {
                    foreach (['first_name', 'last_name', 'company', 'email'] as $column) {
                        $w->orWhereRaw('LOWER('.$column.") LIKE ? ESCAPE '!'", [$like]);
                    }
                });
            }
        }

        return $q->orderBy('installation_id')->orderBy('last_name')->orderBy('first_name')
            ->limit(self::SEARCH_LIMIT)->get();
    }

    /**
     * @param  Collection<int|string, mixed>  $names
     * @return array<string, mixed>
     */
    private static function directoryResult(WhmcsClient $c, Collection $names): array
    {
        return [
            'source' => 'directory',
            'client_id' => (int) $c->id,
            'installation_id' => (int) $c->installation_id,
            'installation_name' => (string) ($names[$c->installation_id] ?? ''),
            'whmcs_client_id' => (int) $c->whmcs_client_id,
            'name' => $c->fullName(),
            'company' => $c->company,
            'email' => $c->email,
            'status' => $c->client_status,
        ];
    }

    private function directoryClient(Installation $installation, int $whmcsClientId): ?WhmcsClient
    {
        return WhmcsClient::query()->where('installation_id', $installation->id)
            ->where('whmcs_client_id', $whmcsClientId)->first();
    }

    private function contactE164(Conversation $conversation): ?string
    {
        $waId = (string) DB::table('wa_contacts')->where('id', $conversation->wa_contact_id)->value('wa_id');
        if ($waId === '') {
            return null;
        }
        $e164 = $this->phones->fromWaId($waId);
        if ($e164 === null && PhoneNormalizer::isE164('+'.$waId)) {
            $e164 = '+'.$waId; // libphonenumber may lag new ranges; the directory holds validated numbers anyway
        }

        return $e164;
    }

    private function numberInstallationId(Conversation $conversation): ?int
    {
        return self::intOrNull(DB::table('whatsapp_numbers')->where('id', $conversation->whatsapp_number_id)->value('installation_id'));
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
