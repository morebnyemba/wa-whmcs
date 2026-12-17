<?php

namespace App\Domain\Events;

use App\Domain\Contacts\DirectoryUpserter;
use App\Domain\Integrations\Installation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Validates, dedupes and stores WHMCS event envelopes (§5.4 central.events, §8.2, FR-2, T-09).
 *
 * - Each envelope is checked against EventSchema; an invalid one is "rejected" with a reason while the
 *   rest of the batch is still processed.
 * - Each valid envelope is stored in its OWN transaction (never one per batch) with an insert-ignore on
 *   UNIQUE (installation_id, event_key): a row that already exists gives "duplicate", so the addon's
 *   at-least-once delivery becomes effectively-once here.
 * - If storing one event fails unexpectedly (database error), the exception propagates: the events
 *   before it are already committed and the addon retries the whole batch, where they come back as
 *   "duplicate". A transient fault is never reported as "rejected" (that would be permanent).
 * - Stored rows start as status "received", due now, for the runner's EventProcessor (T-12).
 */
class EventIngestor
{
    public const MAX_BATCH = 50;

    public const RESULT_ACCEPTED = 'accepted';

    public const RESULT_DUPLICATE = 'duplicate';

    public const RESULT_REJECTED = 'rejected';

    private readonly DirectoryUpserter $directory;

    public function __construct(?DirectoryUpserter $directory = null)
    {
        $this->directory = $directory ?? app(DirectoryUpserter::class);
    }

    /**
     * @param  list<mixed>  $envelopes  decoded JSON envelopes, at most MAX_BATCH (the controller enforces it)
     * @return list<array{event_key: string, result: string, reason?: string}> one result per envelope, same order
     */
    public function ingest(Installation $installation, array $envelopes): array
    {
        $results = [];
        foreach (array_values($envelopes) as $envelope) {
            $results[] = $this->ingestOne($installation, $envelope);
        }

        return $results;
    }

    /**
     * @return array{event_key: string, result: string, reason?: string}
     */
    public function ingestOne(Installation $installation, mixed $envelope): array
    {
        $eventKey = EventSchema::eventKeyOf($envelope);
        $checked = EventSchema::validate($envelope);

        if (! $checked['ok']) {
            Log::warning('wagw.event.rejected', [
                'installation_id' => $installation->id,
                'event_key' => $eventKey,
                'reason' => $checked['reason'],
            ]);

            return ['event_key' => $eventKey, 'result' => self::RESULT_REJECTED, 'reason' => $checked['reason']];
        }

        $normalised = $checked['envelope'];
        $now = Carbon::now()->utc()->format('Y-m-d H:i:s');

        $inserted = DB::transaction(function () use ($installation, $normalised, $checked, $now): bool {
            $affected = DB::table('whmcs_events')->insertOrIgnore([
                'installation_id' => $installation->id,
                'event_key' => $normalised['event_key'],
                'event_type' => $normalised['event_type'],
                'schema_version' => $normalised['schema_version'],
                'occurred_at' => $checked['occurred_at']->format('Y-m-d H:i:s'),
                'payload' => json_encode($normalised, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'status' => 'received',
                'attempts' => 0,
                'next_attempt_at' => $now,
                'received_at' => $now,
            ]);
            if ($affected < 1) {
                // MySQL INSERT IGNORE also swallows non-unique errors (e.g. a foreign-key failure) as
                // warnings. Only report "duplicate" (which the addon treats as delivered) when the row
                // really exists; otherwise fail so the batch is retried instead of the event being lost.
                $exists = DB::table('whmcs_events')
                    ->where('installation_id', $installation->id)
                    ->where('event_key', $normalised['event_key'])
                    ->exists();
                if (! $exists) {
                    throw new \RuntimeException('whmcs_events insert was ignored but no existing row was found');
                }

                return false;
            }

            $event = WhmcsEvent::query()
                ->where('installation_id', $installation->id)
                ->where('event_key', $normalised['event_key'])
                ->firstOrFail();
            $this->afterStore($installation, $event, $normalised);

            return true;
        });

        return [
            'event_key' => $normalised['event_key'],
            'result' => $inserted ? self::RESULT_ACCEPTED : self::RESULT_DUPLICATE,
        ];
    }

    /**
     * Runs inside the event's transaction, only for newly stored events. Extension point for the contact
     * directory upsert from the client snapshot (§5.7 EventIngestor "directory upsert"; DirectoryUpserter
     * is built in T-10). An exception here rolls back this event only.
     *
     * Upserts the client snapshot into whmcs_clients (T-10); the snapshot time is the event's occurred_at,
     * so a late-delivered older event never overwrites a newer snapshot.
     *
     * @param  array<string, mixed>  $envelope  the normalised envelope (as stored in payload)
     */
    protected function afterStore(Installation $installation, WhmcsEvent $event, array $envelope): void
    {
        $this->directory->upsert($installation, (array) $envelope['client'], $event->occurred_at);
    }
}
