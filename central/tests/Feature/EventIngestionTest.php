<?php

namespace Tests\Feature;

use App\Domain\Events\EventIngestor;
use App\Domain\Events\EventSchema;
use App\Domain\Events\WhmcsEvent;
use App\Domain\Integrations\HmacSigner;
use App\Domain\Integrations\Installation;
use App\Domain\Integrations\InstallationRegistry;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/** T-09: POST /api/v1/events — batch limit, per-type schema validation, dedupe, per-event transactions. */
class EventIngestionTest extends TestCase
{
    use RefreshDatabase;

    private Installation $inst;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $created = app(InstallationRegistry::class)->create('WHMCS-1', 'https://billing.example.test');
        $this->inst = $created['installation'];
        $this->secret = $created['signing_secret'];
    }

    // --- happy path ---------------------------------------------------------------------------------

    public function test_valid_events_are_accepted_and_stored_as_received(): void
    {
        $events = [
            $this->envelope('invoice.paid', 'invoice.paid:1001', ['invoice' => $this->invoice(1001)]),
            $this->envelope('client.upserted', 'client.upserted:7:'.sha1('x'), []),
            $this->envelope('service.suspended', 'service.suspended:55:2026-12-16', [
                'service' => ['id' => 55, 'product_name' => 'Starter Hosting', 'domain' => 'example.test', 'next_due_date' => null],
            ]),
            $this->envelope('ticket.replied', 'ticket.replied:9:12', [
                'ticket' => ['id' => 9, 'tid' => 'ABC-123', 'subject' => 'Help', 'department' => 'Support'],
            ]),
            $this->envelope('payment.failed', 'payment.failed:1001:2026-12-16', [
                'payment' => ['invoice_id' => 1001, 'reference' => null, 'amount' => $this->money(1050)],
            ]),
        ];

        $response = $this->postEvents(['events' => $events])->assertOk();

        $this->assertSame(
            array_map(fn ($e) => ['event_key' => $e['event_key'], 'result' => 'accepted'], $events),
            $response->json('results'),
        );
        $this->assertSame(5, WhmcsEvent::query()->count());

        $row = WhmcsEvent::query()->where('event_key', 'invoice.paid:1001')->firstOrFail();
        $this->assertSame($this->inst->id, $row->installation_id);
        $this->assertSame('invoice.paid', $row->event_type);
        $this->assertSame(1, (int) $row->schema_version);
        $this->assertSame('received', $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNotNull($row->next_attempt_at);
        $this->assertNotNull($row->received_at);
        // occurred_at "2026-12-16T10:00:00+02:00" is stored in UTC.
        $this->assertSame('2026-12-16 08:00:00', $row->occurred_at->format('Y-m-d H:i:s'));
        $this->assertSame(1050, $row->payload['subject']['invoice']['total']['minor']);
        $this->assertSame('Jane', $row->payload['client']['first_name']);
    }

    public function test_a_batch_of_exactly_50_is_accepted(): void
    {
        $events = [];
        for ($i = 1; $i <= 50; $i++) {
            $events[] = $this->envelope('invoice.created', "invoice.created:{$i}", ['invoice' => $this->invoice($i)]);
        }

        $this->postEvents(['events' => $events])->assertOk()->assertJsonCount(50, 'results');
        $this->assertSame(50, WhmcsEvent::query()->count());
    }

    // --- batch size and body shape ------------------------------------------------------------------

    public function test_a_batch_above_50_gives_413_and_stores_nothing(): void
    {
        $events = [];
        for ($i = 1; $i <= 51; $i++) {
            $events[] = $this->envelope('invoice.created', "invoice.created:{$i}", ['invoice' => $this->invoice($i)]);
        }

        $this->postEvents(['events' => $events])
            ->assertStatus(413)
            ->assertJsonPath('error.code', 'batch_too_large')
            ->assertJsonPath('error.max_batch', 50)
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
        $this->assertSame(0, WhmcsEvent::query()->count());
    }

    public function test_missing_empty_or_malformed_events_field_gives_422(): void
    {
        foreach (['{}', '{"events":[]}', '{"events":{"a":1}}', '{"events":"x"}', '[1,2]', 'not json'] as $body) {
            $this->postRaw($body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
        $this->assertSame(0, WhmcsEvent::query()->count());
    }

    public function test_unsigned_requests_are_refused(): void
    {
        $this->call('POST', '/api/v1/events', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            json_encode(['events' => [$this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)])]]))
            ->assertStatus(401);
        $this->assertSame(0, WhmcsEvent::query()->count());
    }

    // --- duplicates ---------------------------------------------------------------------------------

    public function test_duplicates_return_duplicate_and_are_not_stored_twice(): void
    {
        $event = $this->envelope('invoice.paid', 'invoice.paid:1001', ['invoice' => $this->invoice(1001)]);

        $this->postEvents(['events' => [$event]])->assertOk()->assertJsonPath('results.0.result', 'accepted');

        // Redelivery of the same batch (addon retry after a timeout).
        $this->postEvents(['events' => [$event]])->assertOk()
            ->assertJsonPath('results.0.event_key', 'invoice.paid:1001')
            ->assertJsonPath('results.0.result', 'duplicate');

        // The same key twice inside one batch.
        $other = $this->envelope('invoice.paid', 'invoice.paid:2002', ['invoice' => $this->invoice(2002)]);
        $this->postEvents(['events' => [$other, $other]])->assertOk()
            ->assertJsonPath('results.0.result', 'accepted')
            ->assertJsonPath('results.1.result', 'duplicate');

        $this->assertSame(1, WhmcsEvent::query()->where('event_key', 'invoice.paid:1001')->count());
        $this->assertSame(2, WhmcsEvent::query()->count());
    }

    public function test_dedupe_is_per_installation(): void
    {
        $event = $this->envelope('invoice.paid', 'invoice.paid:1001', ['invoice' => $this->invoice(1001)]);
        $this->postEvents(['events' => [$event]])->assertJsonPath('results.0.result', 'accepted');

        $second = app(InstallationRegistry::class)->create('WHMCS-2', 'https://billing2.example.test');
        $this->postEvents(['events' => [$event]], $second['installation'], $second['signing_secret'])
            ->assertOk()->assertJsonPath('results.0.result', 'accepted');

        $this->assertSame(2, WhmcsEvent::query()->where('event_key', 'invoice.paid:1001')->count());
    }

    // --- validation: invalid events rejected, the rest accepted --------------------------------------

    public function test_invalid_events_are_rejected_with_a_reason_while_the_rest_are_accepted(): void
    {
        $good1 = $this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)]);
        $good2 = $this->envelope('domain.renewed', 'domain.renewed:4:2027-12-16', [
            'domain' => ['id' => 4, 'name' => 'example.test', 'expiry_date' => '2027-12-16'],
        ]);

        $invalid = [
            'unknown type' => array_merge($good1, ['event_type' => 'invoice.refunded', 'event_key' => 'invoice.refunded:1']),
            'bad version' => array_merge($good1, ['event_key' => 'invoice.paid:v2', 'schema_version' => 2]),
            'string version' => array_merge($good1, ['event_key' => 'invoice.paid:v3', 'schema_version' => '1']),
            'bad date' => array_merge($good1, ['event_key' => 'invoice.paid:d', 'occurred_at' => '16/12/2026']),
            'no offset' => array_merge($good1, ['event_key' => 'invoice.paid:o', 'occurred_at' => '2026-12-16T10:00:00']),
            'key prefix' => array_merge($good1, ['event_key' => 'service.activated:1']),
            'long key' => array_merge($good1, ['event_key' => 'invoice.paid:'.str_repeat('x', 200)]),
            'extra prop' => array_merge($good1, ['event_key' => 'invoice.paid:e', 'debug' => true]),
            'no client email' => $this->without($this->envelope('invoice.paid', 'invoice.paid:m', ['invoice' => $this->invoice(1)]), 'client', 'email'),
            'client extra' => $this->withClient('invoice.paid:p', ['password' => 'hunter2']),
            'client id string' => $this->withClient('invoice.paid:i', ['id' => '7']),
            'bad consent' => $this->withClient('invoice.paid:c', ['whatsapp_consent' => 'yes']),
            'long country' => $this->withClient('invoice.paid:co', ['country' => 'ZWE']),
            'missing section' => $this->envelope('invoice.paid', 'invoice.paid:s', []),
            'wrong section' => $this->envelope('service.activated', 'service.activated:1', ['invoice' => $this->invoice(1)]),
            'section id' => $this->envelope('invoice.paid', 'invoice.paid:n', ['invoice' => ['number' => 'INV-1']]),
            'bad currency' => $this->envelope('invoice.paid', 'invoice.paid:cur', [
                'invoice' => ['id' => 1, 'total' => ['minor' => 100, 'currency' => 'usd', 'formatted' => '$1.00']],
            ]),
            'float money' => $this->envelope('invoice.paid', 'invoice.paid:f', [
                'invoice' => ['id' => 1, 'total' => ['minor' => 1.5, 'currency' => 'USD', 'formatted' => '$0.02']],
            ]),
            'bad due date' => $this->envelope('invoice.paid', 'invoice.paid:dd', ['invoice' => ['id' => 1, 'due_date' => '2026-02-30']]),
            'subject list' => array_merge($good1, ['event_key' => 'invoice.paid:l', 'subject' => [1, 2]]),
            'not an object' => 'just a string',
            'missing key' => $this->without($good1, 'event_key'),
        ];

        $events = array_merge([$good1], array_values($invalid), [$good2]);
        $results = $this->postEvents(['events' => $events])->assertOk()->json('results');

        $this->assertCount(count($events), $results);
        $this->assertSame(['event_key' => 'invoice.paid:1', 'result' => 'accepted'], $results[0]);
        $this->assertSame(['event_key' => 'domain.renewed:4:2027-12-16', 'result' => 'accepted'], $results[count($events) - 1]);

        foreach (array_keys($invalid) as $i => $label) {
            $result = $results[$i + 1];
            $this->assertSame('rejected', $result['result'], "case '{$label}' should be rejected");
            $this->assertIsString($result['reason'] ?? null, "case '{$label}' needs a reason");
            $this->assertNotSame('', $result['reason']);
        }

        $this->assertSame('', $results[count($invalid)]['event_key'], 'an envelope without a key reports an empty key');
        $this->assertSame(2, WhmcsEvent::query()->count());
    }

    public function test_rejection_reasons_name_the_failing_field(): void
    {
        $cases = [
            [$this->without($this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)]), 'client', 'email'), 'client.email: required'],
            [$this->envelope('invoice.paid', 'invoice.paid:2', []), 'subject.invoice: required for invoice.paid'],
            [array_merge($this->envelope('invoice.paid', 'invoice.paid:3', ['invoice' => $this->invoice(3)]), ['schema_version' => 9]), 'schema_version: unsupported'],
        ];
        foreach ($cases as [$envelope, $expected]) {
            $result = EventSchema::validate($envelope);
            $this->assertFalse($result['ok']);
            $this->assertStringStartsWith($expected, $result['reason']);
        }
    }

    public function test_each_event_type_has_its_own_schema(): void
    {
        $this->assertCount(15, EventSchema::eventTypes());

        $sections = [
            'invoice' => $this->invoice(1),
            'service' => ['id' => 1],
            'domain' => ['id' => 1],
            'ticket' => ['id' => 1],
            'payment' => ['invoice_id' => 1],
        ];
        foreach (EventSchema::TYPES as $type => $spec) {
            $subject = array_intersect_key($sections, array_flip($spec['required']));
            $this->assertTrue(EventSchema::validate($this->envelope($type, "{$type}:1", $subject))['ok'], "{$type} minimal envelope");

            foreach (array_diff(array_keys($sections), $spec['allowed']) as $foreign) {
                $bad = $this->envelope($type, "{$type}:1", $subject + [$foreign => $sections[$foreign]]);
                $this->assertFalse(EventSchema::validate($bad)['ok'], "{$type} must not accept subject.{$foreign}");
            }
        }
    }

    public function test_fields_outside_the_subject_allowlist_are_never_stored(): void
    {
        $invoice = $this->invoice(1) + ['password' => 'secret', 'card_number' => '4111111111111111'];
        $invoice['total']['extra'] = 'x';
        $event = $this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $invoice]);

        $this->postEvents(['events' => [$event]])->assertOk()->assertJsonPath('results.0.result', 'accepted');

        $row = WhmcsEvent::query()->firstOrFail();
        $this->assertArrayNotHasKey('password', $row->payload['subject']['invoice']);
        $this->assertArrayNotHasKey('card_number', $row->payload['subject']['invoice']);
        $this->assertSame(['minor', 'currency', 'formatted'], array_keys($row->payload['subject']['invoice']['total']));
        $this->assertStringNotContainsString('4111111111111111', json_encode($row->getAttributes()));
    }

    // --- one transaction per event ------------------------------------------------------------------

    public function test_each_stored_event_gets_its_own_transaction(): void
    {
        $began = 0;
        Event::listen(TransactionBeginning::class, function () use (&$began) {
            $began++;
        });

        $events = [
            $this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)]),
            $this->envelope('invoice.paid', 'invoice.paid:2', ['invoice' => $this->invoice(2)]),
            $this->envelope('invoice.paid', 'invoice.paid:bad', []),           // rejected before any transaction
            $this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)]), // duplicate
            $this->envelope('invoice.paid', 'invoice.paid:3', ['invoice' => $this->invoice(3)]),
        ];

        $results = app(EventIngestor::class)->ingest($this->inst, $events);

        $this->assertSame(['accepted', 'accepted', 'rejected', 'duplicate', 'accepted'], array_column($results, 'result'));
        $this->assertSame(4, $began, 'one transaction per valid event, none for the batch');
    }

    public function test_a_failure_mid_batch_keeps_earlier_events_and_the_retry_dedupes_them(): void
    {
        $this->app->instance(EventIngestor::class, new class extends EventIngestor
        {
            protected function afterStore(Installation $installation, WhmcsEvent $event, array $envelope): void
            {
                if ($event->event_key === 'invoice.paid:2') {
                    throw new RuntimeException('simulated database failure');
                }
            }
        });

        $events = [
            $this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)]),
            $this->envelope('invoice.paid', 'invoice.paid:2', ['invoice' => $this->invoice(2)]),
            $this->envelope('invoice.paid', 'invoice.paid:3', ['invoice' => $this->invoice(3)]),
        ];

        $this->postEvents(['events' => $events])
            ->assertStatus(503)
            ->assertHeader('Retry-After')
            ->assertJsonPath('error.code', 'ingest_failed');

        // Event 1 was committed in its own transaction; event 2 was rolled back; event 3 never ran.
        $this->assertSame(['invoice.paid:1'], WhmcsEvent::query()->pluck('event_key')->all());

        // The addon retries the whole batch once central is healthy again.
        $this->app->forgetInstance(EventIngestor::class);
        $this->app->offsetUnset(EventIngestor::class);

        $this->postEvents(['events' => $events])->assertOk()
            ->assertJsonPath('results.0.result', 'duplicate')
            ->assertJsonPath('results.1.result', 'accepted')
            ->assertJsonPath('results.2.result', 'accepted');
        $this->assertSame(3, WhmcsEvent::query()->count());
    }

    public function test_occurred_at_outside_the_storable_range_is_rejected(): void
    {
        $base = $this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)]);
        foreach (['9999-12-31T23:00:00-05:00', '1969-12-31T23:59:59Z', '0001-01-01T00:00:00Z'] as $value) {
            $result = EventSchema::validate(array_merge($base, ['occurred_at' => $value]));
            $this->assertFalse($result['ok'], $value);
            $this->assertStringStartsWith('occurred_at:', $result['reason']);
        }
        $this->assertTrue(EventSchema::validate(array_merge($base, ['occurred_at' => '1970-01-01T00:00:00Z']))['ok']);
    }

    public function test_ingest_failure_log_never_contains_payload_data(): void
    {
        Log::spy();
        $this->app->instance(EventIngestor::class, new class extends EventIngestor
        {
            protected function afterStore(Installation $installation, WhmcsEvent $event, array $envelope): void
            {
                throw new RuntimeException('insert into whmcs_events values (jane@example.test, +263 77 123 4123, Jane Doe)');
            }
        });

        $this->postEvents(['events' => [$this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)])]])
            ->assertStatus(503);

        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
            $flat = json_encode($context);

            return $message === 'wagw.event.ingest_failed'
                && ! str_contains($flat, 'jane@example.test')
                && ! str_contains($flat, '4123')
                && ! str_contains($flat, 'Jane');
        })->once();
    }

    public function test_an_ignored_insert_without_an_existing_row_is_not_reported_as_duplicate(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Simulates MySQL INSERT IGNORE swallowing a non-unique error with an SQLite trigger.');
        }
        // RAISE(IGNORE) drops the row silently, like INSERT IGNORE downgrading e.g. a foreign-key error.
        DB::statement("CREATE TRIGGER t09_ghost BEFORE INSERT ON whmcs_events WHEN NEW.event_key = 'invoice.paid:ghost' BEGIN SELECT RAISE(IGNORE); END");

        $this->postEvents(['events' => [
            $this->envelope('invoice.paid', 'invoice.paid:1', ['invoice' => $this->invoice(1)]),
            $this->envelope('invoice.paid', 'invoice.paid:ghost', ['invoice' => $this->invoice(2)]),
        ]])->assertStatus(503)->assertJsonPath('error.code', 'ingest_failed');

        $this->assertSame(['invoice.paid:1'], WhmcsEvent::query()->pluck('event_key')->all());
    }

    // --- helpers ------------------------------------------------------------------------------------

    /** @param array<string, mixed> $subject */
    private function envelope(string $type, string $key, array $subject): array
    {
        return [
            'event_key' => $key,
            'event_type' => $type,
            'schema_version' => 1,
            'occurred_at' => '2026-12-16T10:00:00+02:00',
            'client' => [
                'id' => 7,
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'company' => null,
                'email' => 'jane@example.test',
                'country' => 'ZW',
                'phone_raw' => '+263 77 123 4123',
                'whatsapp_raw' => null,
                'whatsapp_consent' => 'unknown',
                'status' => 'Active',
            ],
            'subject' => $subject === [] ? new \stdClass : $subject,
        ];
    }

    private function invoice(int $id): array
    {
        return [
            'id' => $id,
            'number' => "INV-{$id}",
            'total' => $this->money(1050),
            'balance' => $this->money(0),
            'due_date' => '2026-12-31',
        ];
    }

    private function money(int $minor): array
    {
        return ['minor' => $minor, 'currency' => 'USD', 'formatted' => '$'.number_format($minor / 100, 2)];
    }

    private function withClient(string $key, array $overrides): array
    {
        $envelope = $this->envelope('invoice.paid', $key, ['invoice' => $this->invoice(1)]);
        $envelope['client'] = array_merge($envelope['client'], $overrides);

        return $envelope;
    }

    private function without(array $envelope, string ...$path): array
    {
        if (count($path) === 1) {
            unset($envelope[$path[0]]);
        } else {
            unset($envelope[$path[0]][$path[1]]);
        }

        return $envelope;
    }

    private function postEvents(array $payload, ?Installation $inst = null, ?string $secret = null): TestResponse
    {
        return $this->postRaw(json_encode($payload, JSON_THROW_ON_ERROR), $inst, $secret);
    }

    private function postRaw(string $body, ?Installation $inst = null, ?string $secret = null): TestResponse
    {
        $headers = HmacSigner::headers(($inst ?? $this->inst)->public_id, $secret ?? $this->secret, 'POST', '/api/v1/events', $body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/api/v1/events', [], [], [], $server, $body);
    }
}
