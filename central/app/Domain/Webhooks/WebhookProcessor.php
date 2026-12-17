<?php

namespace App\Domain\Webhooks;

use App\Domain\Outbound\Lease;
use App\Logging\RedactSensitiveData;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Processes stored Meta webhook deliveries (ARCHITECTURE.md §5.4 central.webhooks, §6.2, §6.3, §7.2, ADR-003).
 *
 * State machine (webhook_events): received -> processing -> processed | failed; failed -> processing while
 * attempts are below MAX_ATTEMPTS, then dead. An expired lease makes a 'processing' row claimable again:
 * processing is idempotent (wamid, (wamid, status) and rank guards), so a crashed run is simply redone.
 *
 * Entry points:
 *  - process(WebhookEvent): inline-after-ack (InlineAfterAck, T-14). Claims that one row itself, because
 *    the cron runner can race it.
 *  - processBatch(): the runner (wagw:run, T-13). Claims due rows through Lease, then retries due media.
 *
 * Each delivery is handled in ONE transaction together with its lease release, so its messages, statuses
 * and template changes commit with the 'processed' mark or not at all. Media downloads (network) happen
 * after the commit, never inside it (§14).
 */
class WebhookProcessor
{
    public const BATCH_SIZE = 200;

    public const MAX_ATTEMPTS = 5;

    public const LEASE_SECONDS = 120;

    /** Retry delay in minutes after the Nth failed attempt. */
    public const BACKOFF_MINUTES = [1 => 1, 2 => 2, 3 => 4, 4 => 8];

    private const CLAIMABLE = ['received', 'failed', 'processing'];

    public function __construct(
        private readonly InboundMessageHandler $inbound,
        private readonly StatusHandler $statuses,
        private readonly TemplateStatusHandler $templates,
        private readonly MediaFetcher $media,
    ) {}

    /** Inline entry point: claim this delivery and process it (no-op if another worker holds or finished it). */
    public function process(WebhookEvent $event): void
    {
        $token = $this->claimOne((int) $event->id);
        if ($token === null) {
            return;
        }
        $result = $this->processOne((int) $event->id, $token);
        if ($result['media'] !== []) {
            $this->media->fetchMany($result['media']);
        }
    }

    /**
     * Claim and process up to $limit due deliveries, stopping early once $deadline (unix time) has passed;
     * then fetch the new media and retry due pending media within the remaining budget.
     *
     * @return array{claimed: int, processed: int, failed: int, dead: int, lost: int, deferred: int, media_stored: int, media_pending: int, media_failed: int}
     */
    public function processBatch(int $limit = self::BATCH_SIZE, ?float $deadline = null): array
    {
        $stats = ['claimed' => 0, 'processed' => 0, 'failed' => 0, 'dead' => 0, 'lost' => 0, 'deferred' => 0,
            'media_stored' => 0, 'media_pending' => 0, 'media_failed' => 0];

        $claim = Lease::claim('webhook_events', self::CLAIMABLE, 'processing', $limit, self::LEASE_SECONDS,
            ['id' => 'asc'], ['attempts' => DB::raw('attempts + 1')]);
        $stats['claimed'] = count($claim['ids']);

        $media = [];
        foreach ($claim['ids'] as $id) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                $this->handBack($id, $claim['token']);
                $stats['deferred']++;

                continue;
            }
            $result = $this->processOne($id, $claim['token']);
            $stats[$result['outcome']]++;
            array_push($media, ...$result['media']);
        }

        $fetched = $this->media->fetchMany($media, $deadline);
        if ($deadline === null || microtime(true) < $deadline) {
            $retried = $this->media->fetchPending(MediaFetcher::BATCH_SIZE, $deadline);
            foreach ($retried as $key => $value) {
                $fetched[$key] += $value;
            }
        }
        $stats['media_stored'] = $fetched['stored'];
        $stats['media_pending'] = $fetched['pending'];
        $stats['media_failed'] = $fetched['failed'] + $fetched['too_large'];

        return $stats;
    }

    /**
     * @return array{outcome: string, media: list<int>} outcome: processed|failed|dead|lost
     */
    private function processOne(int $id, string $token): array
    {
        $event = WebhookEvent::query()->find($id);
        if ($event === null || $event->claim_token !== $token) {
            return ['outcome' => 'lost', 'media' => []];
        }
        if ((int) $event->attempts > self::MAX_ATTEMPTS) {
            // Claimed again after MAX_ATTEMPTS without a recorded failure (e.g. the process died mid-delivery).
            return ['outcome' => $this->fail($event, $token, new RuntimeException('Gave up after '.self::MAX_ATTEMPTS.' attempts.')), 'media' => []];
        }

        $lost = false;
        try {
            return DB::transaction(function () use ($event, $id, $token, &$lost): array {
                $media = $this->dispatch($event);

                $released = Lease::release('webhook_events', $id, $token, [
                    'status' => 'processed',
                    'last_error' => null,
                    'processed_at' => now()->format('Y-m-d H:i:s'),
                ]);
                if (! $released) {
                    $lost = true;
                    throw new RuntimeException('Lease lost while processing webhook '.$id.'.');
                }

                return ['outcome' => 'processed', 'media' => $media];
            });
        } catch (Throwable $e) {
            return ['outcome' => $lost ? 'lost' : $this->fail($event, $token, $e), 'media' => []];
        }
    }

    /**
     * Fans a delivery out to the handlers by change field (tolerant reader: unknown fields are ignored).
     *
     * @return list<int> ids of media rows created
     */
    private function dispatch(WebhookEvent $event): array
    {
        $payload = $event->payload;
        if (! is_array($payload)) {
            throw new RuntimeException('Stored webhook payload is not a JSON object.');
        }

        $media = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $wabaId = is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : null;
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (! is_array($change) || ! is_array($change['value'] ?? null)) {
                    continue;
                }
                $field = (string) ($change['field'] ?? '');
                $value = $change['value'];

                if ($field === 'messages') {
                    // Statuses first: they never depend on inbound rows, and an in-flight send retries early.
                    $this->statuses->handle($value, $event);
                    array_push($media, ...$this->inbound->handle($value, $event)['media']);
                } elseif (in_array($field, TemplateStatusHandler::FIELDS, true)) {
                    $this->templates->handle($field, $value, $wabaId);
                }
            }
        }

        return $media;
    }

    /** Single-row claim with the same eligibility rules as Lease::claim (status, due, no live lease). */
    private function claimOne(int $id): ?string
    {
        $now = now()->format('Y-m-d H:i:s');
        $token = (string) Str::ulid();

        $claimed = DB::table('webhook_events')
            ->where('id', $id)
            ->whereIn('status', self::CLAIMABLE)
            ->where('next_attempt_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('claimed_until')->orWhere('claimed_until', '<', $now))
            ->update([
                'claim_token' => $token,
                'claimed_until' => now()->addSeconds(self::LEASE_SECONDS)->format('Y-m-d H:i:s'),
                'status' => 'processing',
                'attempts' => DB::raw('attempts + 1'),
            ]) === 1;

        return $claimed ? $token : null;
    }

    private function handBack(int $id, string $token): void
    {
        // Out of budget: hand the row back untouched (attempt not counted).
        Lease::release('webhook_events', $id, $token, [
            'status' => 'received',
            'attempts' => DB::raw('CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END'),
        ]);
    }

    private function fail(WebhookEvent $event, string $token, Throwable $e): string
    {
        $attempts = (int) DB::table('webhook_events')->where('id', $event->id)->value('attempts');
        $dead = $attempts >= self::MAX_ATTEMPTS;
        $delay = self::BACKOFF_MINUTES[$attempts] ?? 8;
        // SQL errors carry bindings (message text, phone numbers): keep only their SQLSTATE.
        $error = $e instanceof QueryException
            ? 'QueryException: SQLSTATE '.$e->getCode()
            : Str::limit(class_basename($e).': '.RedactSensitiveData::maskString($e->getMessage()), 250, '');

        Log::warning('wagw.webhook.failed', ['webhook_event_id' => $event->id, 'attempts' => $attempts, 'dead' => $dead,
            'error' => class_basename($e)]);

        Lease::release('webhook_events', (int) $event->id, $token, [
            'status' => $dead ? 'dead' : 'failed',
            'next_attempt_at' => now()->addMinutes($delay)->format('Y-m-d H:i:s'),
            'last_error' => $error,
        ]);

        return $dead ? 'dead' : 'failed';
    }
}
