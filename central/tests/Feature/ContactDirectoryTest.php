<?php

namespace Tests\Feature;

use App\Domain\Contacts\DirectoryUpserter;
use App\Domain\Contacts\PhoneNormalizer;
use App\Domain\Contacts\WhmcsClient;
use App\Domain\Integrations\HmacSigner;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** T-10: whmcs_clients directory upsert from client snapshots, and E.164 normalisation. */
class ContactDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private Installation $inst;

    private string $secret;

    private DirectoryUpserter $upserter;

    protected function setUp(): void
    {
        parent::setUp();
        $created = app(InstallationRegistry::class)->create('WHMCS-1', 'https://billing.example.test');
        $this->inst = $created['installation'];
        $this->secret = $created['signing_secret'];
        $this->upserter = app(DirectoryUpserter::class);
    }

    // --- PhoneNormalizer ----------------------------------------------------------------------------

    public function test_normalizer_uses_the_clients_country_for_national_numbers(): void
    {
        $n = new PhoneNormalizer;

        $this->assertSame('+263771234123', $n->toE164('077 123 4123', 'ZW'));
        $this->assertSame('+263771234123', $n->toE164('0771234123', 'zw'));
        $this->assertSame('+447911123456', $n->toE164('07911 123456', 'GB'));
        $this->assertSame('+12025550143', $n->toE164('(202) 555-0143', 'US'));
        // Same digits, different country, different number.
        $this->assertNotSame($n->toE164('0771234123', 'ZW'), $n->toE164('0771234123', 'GB'));
    }

    public function test_normalizer_accepts_international_forms_including_whmcs_dot_format(): void
    {
        $n = new PhoneNormalizer;

        $this->assertSame('+263771234123', $n->toE164('+263 77 123 4123', 'ZW'));
        $this->assertSame('+263771234123', $n->toE164('+263.771234123', 'ZW'));   // WHMCS stores "+CC.number"
        $this->assertSame('+263771234123', $n->toE164('+263.771234123', 'GB'));   // explicit +CC wins over the country
        $this->assertSame('+263771234123', $n->toE164('00263771234123', 'GB'));   // GB international prefix
        $this->assertSame('+263771234123', $n->toE164('+263771234123', null));    // no country: + form still works
    }

    public function test_normalizer_returns_null_for_invalid_or_empty_numbers(): void
    {
        $n = new PhoneNormalizer;

        $this->assertNull($n->toE164(null, 'ZW'));
        $this->assertNull($n->toE164('   ', 'ZW'));
        $this->assertNull($n->toE164('not a phone', 'ZW'));
        $this->assertNull($n->toE164('12', 'ZW'));
        $this->assertNull($n->toE164('+999 1234 5678', 'ZW'));     // no such country code
        $this->assertNull($n->toE164('0771234123', null));          // national form without a country
        $this->assertNull($n->toE164('0771234123', 'XX'));          // unknown country
        $this->assertNull($n->toE164(str_repeat('1', 100), 'ZW'));  // too long to be a phone
    }

    public function test_normalizer_converts_to_and_from_wa_id(): void
    {
        $n = new PhoneNormalizer;

        $this->assertSame('263771234123', $n->toWaId('+263771234123'));
        $this->assertNull($n->toWaId('0771234123'));
        $this->assertNull($n->toWaId(null));
        $this->assertSame('+263771234123', $n->fromWaId('263771234123'));
        $this->assertNull($n->fromWaId('+263771234123'));
        $this->assertNull($n->fromWaId('abc'));
        $this->assertTrue(PhoneNormalizer::isE164('+263771234123'));
        $this->assertFalse(PhoneNormalizer::isE164('263771234123'));
    }

    // --- DirectoryUpserter --------------------------------------------------------------------------

    public function test_first_snapshot_creates_the_directory_row_with_e164_and_hash(): void
    {
        $at = Carbon::parse('2026-12-16 08:00:00', 'UTC');
        $result = $this->upserter->upsert($this->inst, $this->client(), $at);

        $this->assertSame(DirectoryUpserter::RESULT_CREATED, $result);
        $row = $this->row(7);
        $this->assertSame('Jane', $row->first_name);
        $this->assertSame('Doe', $row->last_name);
        $this->assertSame('Acme', $row->company);
        $this->assertSame('jane@example.test', $row->email);
        $this->assertSame('ZW', $row->country);
        $this->assertSame('077 123 4123', $row->phone_raw);
        $this->assertSame('+263771234123', $row->phone_e164);
        $this->assertSame('+263712000111', $row->whatsapp_e164);
        $this->assertSame('granted', $row->whatsapp_consent);
        $this->assertSame('2026-12-16 08:00:00', $row->consent_updated_at->format('Y-m-d H:i:s'));
        $this->assertSame('Active', $row->client_status);
        $this->assertSame(DirectoryUpserter::hash($this->client()), $row->snapshot_hash);
        $this->assertSame(40, strlen($row->snapshot_hash));
        $this->assertSame('2026-12-16 08:00:00', $row->synced_at->format('Y-m-d H:i:s'));
    }

    public function test_unchanged_snapshot_hash_writes_nothing(): void
    {
        $this->upserter->upsert($this->inst, $this->client(), Carbon::parse('2026-12-16 08:00:00', 'UTC'));

        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        // Same content, keys in a different order, later time: still no write (not even synced_at).
        $reordered = array_reverse($this->client(), true);
        $result = $this->upserter->upsert($this->inst, $reordered, Carbon::parse('2026-12-16 09:00:00', 'UTC'));

        $this->assertSame(DirectoryUpserter::RESULT_UNCHANGED, $result);
        $this->assertSame([], $writes);
        $this->assertSame('2026-12-16 08:00:00', $this->row(7)->synced_at->format('Y-m-d H:i:s'));
    }

    public function test_changed_snapshot_updates_the_row_and_hash(): void
    {
        $this->upserter->upsert($this->inst, $this->client(), Carbon::parse('2026-12-16 08:00:00', 'UTC'));
        $oldHash = $this->row(7)->snapshot_hash;

        $changed = $this->client(['phone_raw' => '+44 7911 123456', 'status' => 'Inactive']);
        $result = $this->upserter->upsert($this->inst, $changed, Carbon::parse('2026-12-16 09:00:00', 'UTC'));

        $this->assertSame(DirectoryUpserter::RESULT_UPDATED, $result);
        $row = $this->row(7);
        $this->assertNotSame($oldHash, $row->snapshot_hash);
        $this->assertSame(DirectoryUpserter::hash($changed), $row->snapshot_hash);
        $this->assertSame('+447911123456', $row->phone_e164);
        $this->assertSame('Inactive', $row->client_status);
        $this->assertSame('2026-12-16 09:00:00', $row->synced_at->format('Y-m-d H:i:s'));
        // Consent did not change, so its timestamp did not move.
        $this->assertSame('2026-12-16 08:00:00', $row->consent_updated_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, WhmcsClient::query()->count());
    }

    public function test_invalid_numbers_are_stored_raw_with_null_e164(): void
    {
        $this->upserter->upsert($this->inst, $this->client([
            'phone_raw' => '12345',
            'whatsapp_raw' => 'call me',
        ]));

        $row = $this->row(7);
        $this->assertSame('12345', $row->phone_raw);
        $this->assertNull($row->phone_e164);
        $this->assertNull($row->whatsapp_e164);
    }

    public function test_missing_country_only_normalises_international_numbers(): void
    {
        $this->upserter->upsert($this->inst, $this->client([
            'country' => null, 'phone_raw' => '0771234123', 'whatsapp_raw' => '+263 71 200 0111',
        ]));

        $row = $this->row(7);
        $this->assertNull($row->country);
        $this->assertSame('0771234123', $row->phone_raw);
        $this->assertNull($row->phone_e164);
        $this->assertSame('+263712000111', $row->whatsapp_e164);
    }

    public function test_consent_field_is_mapped_and_its_change_time_recorded(): void
    {
        $this->assertSame('granted', DirectoryUpserter::mapConsent('granted'));
        $this->assertSame('granted', DirectoryUpserter::mapConsent('Yes'));
        $this->assertSame('granted', DirectoryUpserter::mapConsent('on'));
        $this->assertSame('granted', DirectoryUpserter::mapConsent(true));
        $this->assertSame('denied', DirectoryUpserter::mapConsent('denied'));
        $this->assertSame('denied', DirectoryUpserter::mapConsent('No'));
        $this->assertSame('denied', DirectoryUpserter::mapConsent(0));
        $this->assertSame('unknown', DirectoryUpserter::mapConsent(null));
        $this->assertSame('unknown', DirectoryUpserter::mapConsent(''));
        $this->assertSame('unknown', DirectoryUpserter::mapConsent('maybe'));
        $this->assertSame('unknown', DirectoryUpserter::mapConsent(['granted']));

        // Missing consent in the snapshot = unknown, no consent timestamp.
        $noConsent = $this->client();
        unset($noConsent['whatsapp_consent']);
        $this->upserter->upsert($this->inst, $noConsent, Carbon::parse('2026-12-16 08:00:00', 'UTC'));
        $this->assertSame('unknown', $this->row(7)->whatsapp_consent);
        $this->assertNull($this->row(7)->consent_updated_at);

        $this->upserter->upsert($this->inst, $this->client(['whatsapp_consent' => 'denied']), Carbon::parse('2026-12-16 09:00:00', 'UTC'));
        $this->assertSame('denied', $this->row(7)->whatsapp_consent);
        $this->assertSame('2026-12-16 09:00:00', $this->row(7)->consent_updated_at->format('Y-m-d H:i:s'));

        $this->upserter->upsert($this->inst, $this->client(['whatsapp_consent' => 'granted']), Carbon::parse('2026-12-16 10:00:00', 'UTC'));
        $this->assertSame('granted', $this->row(7)->whatsapp_consent);
        $this->assertSame('2026-12-16 10:00:00', $this->row(7)->consent_updated_at->format('Y-m-d H:i:s'));
    }

    public function test_an_older_snapshot_never_overwrites_a_newer_one(): void
    {
        $this->upserter->upsert($this->inst, $this->client(['whatsapp_consent' => 'denied']), Carbon::parse('2026-12-16 10:00:00', 'UTC'));

        $result = $this->upserter->upsert($this->inst, $this->client(['whatsapp_consent' => 'granted']), Carbon::parse('2026-12-16 09:00:00', 'UTC'));

        $this->assertSame(DirectoryUpserter::RESULT_STALE, $result);
        $this->assertSame('denied', $this->row(7)->whatsapp_consent);
    }

    public function test_a_future_snapshot_time_is_capped_at_now_so_later_snapshots_still_apply(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 08:00:00', 'UTC'));
        try {
            // Skewed WHMCS clock: the event claims to be from 2099.
            $this->upserter->upsert($this->inst, $this->client(), Carbon::parse('2099-01-01 00:00:00', 'UTC'));
            $this->assertSame('2026-12-16 08:00:00', $this->row(7)->synced_at->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-16 08:00:00', $this->row(7)->consent_updated_at->format('Y-m-d H:i:s'));

            // The client revokes consent later; the revocation must not be ignored as "stale".
            Carbon::setTestNow(Carbon::parse('2026-12-16 09:00:00', 'UTC'));
            $result = $this->upserter->upsert($this->inst, $this->client(['whatsapp_consent' => 'denied']), Carbon::parse('2026-12-16 09:00:00', 'UTC'));

            $this->assertSame(DirectoryUpserter::RESULT_UPDATED, $result);
            $this->assertSame('denied', $this->row(7)->whatsapp_consent);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_invalid_client_ids_are_rejected(): void
    {
        foreach ([0, -1, '7', null, DirectoryUpserter::MAX_CLIENT_ID + 1] as $id) {
            try {
                $this->upserter->upsert($this->inst, $this->client(['id' => $id]));
                $this->fail('expected InvalidArgumentException for id '.var_export($id, true));
            } catch (\InvalidArgumentException) {
                // expected
            }
        }
        $this->assertSame(0, WhmcsClient::query()->count());

        $this->assertSame(DirectoryUpserter::RESULT_CREATED, $this->upserter->upsert($this->inst, $this->client(['id' => DirectoryUpserter::MAX_CLIENT_ID])));
    }

    public function test_directory_rows_are_scoped_per_installation(): void
    {
        $other = app(InstallationRegistry::class)->create('WHMCS-2', 'https://billing2.example.test')['installation'];

        $this->upserter->upsert($this->inst, $this->client());
        $this->upserter->upsert($other, $this->client(['first_name' => 'Other']));

        $this->assertSame(2, WhmcsClient::query()->where('whmcs_client_id', 7)->count());
        $this->assertSame('Jane', $this->row(7)->first_name);
        $this->assertSame('Other', WhmcsClient::query()->where('installation_id', $other->id)->firstOrFail()->first_name);
    }

    public function test_overlong_values_are_clipped_to_the_column_widths(): void
    {
        $this->upserter->upsert($this->inst, $this->client([
            'first_name' => str_repeat('a', 150), 'status' => str_repeat('S', 40), 'phone_raw' => str_repeat('9', 80),
        ]));

        $row = $this->row(7);
        $this->assertSame(100, mb_strlen($row->first_name));
        $this->assertSame(16, mb_strlen($row->client_status));
        $this->assertSame(64, mb_strlen($row->phone_raw));
        $this->assertNull($row->phone_e164);
    }

    // --- Through the ingestion endpoint (T-09 hook) -------------------------------------------------

    public function test_ingested_events_upsert_the_directory_only_when_the_snapshot_changes(): void
    {
        $first = $this->envelope('invoice.paid:1', '2026-12-16T10:00:00+02:00', $this->client());
        $this->postEvents(['events' => [$first]])->assertOk()->assertJsonPath('results.0.result', 'accepted');

        $row = $this->row(7);
        $this->assertSame('+263771234123', $row->phone_e164);
        $this->assertSame('granted', $row->whatsapp_consent);
        $this->assertSame('2026-12-16 08:00:00', $row->synced_at->format('Y-m-d H:i:s')); // occurred_at in UTC

        // A later event with the same snapshot: accepted, directory untouched.
        $same = $this->envelope('invoice.paid:2', '2026-12-16T11:00:00+02:00', $this->client());
        $this->postEvents(['events' => [$same]])->assertOk()->assertJsonPath('results.0.result', 'accepted');
        $this->assertSame('2026-12-16 08:00:00', $this->row(7)->synced_at->format('Y-m-d H:i:s'));

        // A later event with a changed snapshot updates it.
        $changed = $this->envelope('invoice.paid:3', '2026-12-16T12:00:00+02:00', $this->client(['whatsapp_consent' => 'denied']));
        $this->postEvents(['events' => [$changed]])->assertOk()->assertJsonPath('results.0.result', 'accepted');
        $this->assertSame('denied', $this->row(7)->whatsapp_consent);
        $this->assertSame('2026-12-16 10:00:00', $this->row(7)->synced_at->format('Y-m-d H:i:s'));

        // A duplicate of an older event does not touch the directory.
        $this->postEvents(['events' => [$first]])->assertOk()->assertJsonPath('results.0.result', 'duplicate');
        $this->assertSame('denied', $this->row(7)->whatsapp_consent);
        $this->assertSame(1, WhmcsClient::query()->count());
    }

    // --- helpers ------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function client(array $overrides = []): array
    {
        return array_replace([
            'id' => 7,
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'company' => 'Acme',
            'email' => 'jane@example.test',
            'country' => 'ZW',
            'phone_raw' => '077 123 4123',
            'whatsapp_raw' => '+263 71 200 0111',
            'whatsapp_consent' => 'granted',
            'status' => 'Active',
        ], $overrides);
    }

    private function row(int $whmcsId): WhmcsClient
    {
        return WhmcsClient::query()
            ->where('installation_id', $this->inst->id)
            ->where('whmcs_client_id', $whmcsId)
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function envelope(string $key, string $occurredAt, array $client): array
    {
        return [
            'event_key' => $key,
            'event_type' => 'invoice.paid',
            'schema_version' => 1,
            'occurred_at' => $occurredAt,
            'client' => $client,
            'subject' => ['invoice' => ['id' => (int) substr($key, strrpos($key, ':') + 1), 'number' => 'INV-1']],
        ];
    }

    private function postEvents(array $payload): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $headers = HmacSigner::headers($this->inst->public_id, $this->secret, 'POST', '/api/v1/events', $body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/api/v1/events', [], [], [], $server, $body);
    }
}
