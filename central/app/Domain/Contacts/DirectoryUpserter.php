<?php

namespace App\Domain\Contacts;

use App\Domain\Integrations\Installation;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Keeps the whmcs_clients directory snapshot in step with the client block of each event and with the
 * backfill (§7.3, ADR-008, ADR-012, FR-6, FR-9, T-10).
 *
 * - snapshot_hash = sha1 of the canonical client snapshot (all §8.2 client fields, in a fixed order).
 *   A snapshot whose hash equals the stored one writes NOTHING (not even synced_at).
 * - Phones are normalised to E.164 with libphonenumber using the client's country. An invalid main phone
 *   is kept in phone_raw with phone_e164 NULL. An invalid WhatsApp number gives whatsapp_e164 NULL
 *   (the table has no whatsapp_raw column; the raw value still feeds the hash).
 * - whatsapp_consent maps to granted / denied / unknown (missing or unrecognised = unknown);
 *   consent_updated_at is set to the snapshot time whenever the mapped value changes.
 * - Out-of-order protection: synced_at holds the snapshot time ($asOf, the event's occurred_at). A snapshot
 *   older than the stored one is ignored ("stale"), so a late-delivered old event never overwrites newer data.
 * - Opens no transaction of its own: EventIngestor calls it inside the event's transaction; other callers
 *   (backfill) should wrap it in one. A concurrent insert of the same client is absorbed (insert-ignore,
 *   then the update path).
 */
class DirectoryUpserter
{
    public const RESULT_CREATED = 'created';

    public const RESULT_UPDATED = 'updated';

    public const RESULT_UNCHANGED = 'unchanged';

    public const RESULT_STALE = 'stale';

    public const CONSENT_GRANTED = 'granted';

    public const CONSENT_DENIED = 'denied';

    public const CONSENT_UNKNOWN = 'unknown';

    /** Largest whmcs_client_id the INT UNSIGNED column holds. */
    public const MAX_CLIENT_ID = 4294967295;

    /** The §8.2 client fields, in hash order. */
    public const SNAPSHOT_FIELDS = [
        'id', 'first_name', 'last_name', 'company', 'email', 'country',
        'phone_raw', 'whatsapp_raw', 'whatsapp_consent', 'status',
    ];

    /** Column widths of whmcs_clients (values are clipped so strict MySQL never rejects a snapshot). */
    private const WIDTHS = [
        'first_name' => 100, 'last_name' => 100, 'company' => 190, 'email' => 190,
        'phone_raw' => 64, 'client_status' => 16,
    ];

    private const GRANTED_WORDS = ['granted', 'yes', 'y', 'on', '1', 'true', 'opt-in', 'optin'];

    private const DENIED_WORDS = ['denied', 'no', 'n', 'off', '0', 'false', 'opt-out', 'optout'];

    public function __construct(private readonly PhoneNormalizer $phones = new PhoneNormalizer) {}

    /**
     * @param  array<string, mixed>|object  $client  the envelope's client block (§8.2); id is required
     * @param  DateTimeInterface|null  $asOf  when the snapshot was taken (event occurred_at); null = now
     * @return string one of the RESULT_* constants
     */
    public function upsert(Installation|int $installation, array|object $client, ?DateTimeInterface $asOf = null): string
    {
        $installationId = $installation instanceof Installation ? (int) $installation->getKey() : $installation;
        $snapshot = self::canonical((array) $client);
        $whmcsId = $snapshot['id'];
        // whmcs_client_id is INT UNSIGNED: MySQL INSERT IGNORE would silently clamp a larger id onto another client.
        if (! is_int($whmcsId) || $whmcsId < 1 || $whmcsId > self::MAX_CLIENT_ID) {
            throw new InvalidArgumentException('client.id must be a positive integer of at most '.self::MAX_CLIENT_ID);
        }

        // A snapshot time in the future (skewed WHMCS clock) is capped at now; otherwise one far-future event
        // would make every later snapshot "stale" and freeze the row, consent revocations included.
        $now = Carbon::now()->utc()->startOfSecond();
        $at = Carbon::instance($asOf ?? $now)->utc()->startOfSecond();
        if ($at->greaterThan($now)) {
            $at = $now;
        }
        $hash = self::hash($snapshot);

        $existing = DB::table('whmcs_clients')
            ->where('installation_id', $installationId)
            ->where('whmcs_client_id', $whmcsId)
            ->lockForUpdate()
            ->first();

        if ($existing === null) {
            $row = $this->columns($snapshot, $at, null) + [
                'installation_id' => $installationId,
                'whmcs_client_id' => $whmcsId,
                'snapshot_hash' => $hash,
            ];
            if (DB::table('whmcs_clients')->insertOrIgnore($row) > 0) {
                return self::RESULT_CREATED;
            }

            // Lost a race with a concurrent insert of the same client: continue as an update.
            $existing = DB::table('whmcs_clients')
                ->where('installation_id', $installationId)
                ->where('whmcs_client_id', $whmcsId)
                ->lockForUpdate()
                ->first();
            if ($existing === null) {
                throw new \RuntimeException('whmcs_clients insert was ignored but no existing row was found');
            }
        }

        if (hash_equals((string) $existing->snapshot_hash, $hash)) {
            return self::RESULT_UNCHANGED;
        }

        if (Carbon::parse($existing->synced_at, 'UTC')->greaterThan($at)) {
            return self::RESULT_STALE;
        }

        DB::table('whmcs_clients')
            ->where('id', $existing->id)
            ->update($this->columns($snapshot, $at, $existing) + ['snapshot_hash' => $hash]);

        return self::RESULT_UPDATED;
    }

    /** Maps any consent representation to granted / denied / unknown. */
    public static function mapConsent(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? self::CONSENT_GRANTED : self::CONSENT_DENIED;
        }
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (! is_string($value)) {
            return self::CONSENT_UNKNOWN;
        }
        $word = strtolower(trim($value));

        return match (true) {
            in_array($word, self::GRANTED_WORDS, true) => self::CONSENT_GRANTED,
            in_array($word, self::DENIED_WORDS, true) => self::CONSENT_DENIED,
            default => self::CONSENT_UNKNOWN,
        };
    }

    /**
     * The snapshot with every §8.2 field present, in a fixed order (missing = null; consent mapped).
     *
     * @param  array<string, mixed>  $client
     * @return array<string, mixed>
     */
    public static function canonical(array $client): array
    {
        $out = [];
        foreach (self::SNAPSHOT_FIELDS as $field) {
            $out[$field] = $client[$field] ?? null;
        }
        $out['whatsapp_consent'] = self::mapConsent($out['whatsapp_consent']);
        if (is_string($out['country'])) {
            $out['country'] = strtoupper(trim($out['country'])) ?: null;
        }

        return $out;
    }

    /** 40-char sha1 of the canonical snapshot (fits whmcs_clients.snapshot_hash). */
    public static function hash(array $client): string
    {
        return sha1(json_encode(self::canonical($client), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $s  canonical snapshot
     * @return array<string, mixed>
     */
    private function columns(array $s, Carbon $at, ?object $existing): array
    {
        $country = is_string($s['country']) && preg_match('/^[A-Z]{2}$/', $s['country']) ? $s['country'] : null;
        $phoneRaw = self::clip(self::str($s['phone_raw']), 'phone_raw');
        $consent = $s['whatsapp_consent'];

        if ($existing === null) {
            $consentAt = $consent === self::CONSENT_UNKNOWN ? null : $at->format('Y-m-d H:i:s');
        } elseif ($existing->whatsapp_consent !== $consent) {
            $consentAt = $at->format('Y-m-d H:i:s');
        } else {
            $consentAt = $existing->consent_updated_at;
        }

        return [
            'first_name' => (string) self::clip(self::str($s['first_name']), 'first_name'),
            'last_name' => (string) self::clip(self::str($s['last_name']), 'last_name'),
            'company' => self::clip(self::str($s['company']), 'company'),
            'email' => (string) self::clip(self::str($s['email']), 'email'),
            'country' => $country,
            'phone_raw' => $phoneRaw,
            'phone_e164' => $this->phones->toE164(self::str($s['phone_raw']), $country),
            'whatsapp_e164' => $this->phones->toE164(self::str($s['whatsapp_raw']), $country),
            'whatsapp_consent' => $consent,
            'consent_updated_at' => $consentAt,
            'client_status' => (string) self::clip(self::str($s['status']), 'client_status'),
            'synced_at' => $at->format('Y-m-d H:i:s'),
        ];
    }

    private static function str(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function clip(?string $value, string $column): ?string
    {
        return $value === null ? null : mb_substr($value, 0, self::WIDTHS[$column]);
    }
}
