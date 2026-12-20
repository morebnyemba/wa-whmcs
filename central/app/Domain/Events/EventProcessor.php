<?php

namespace App\Domain\Events;

use App\Domain\Notifications\NotificationPlanner;
use App\Domain\Outbound\Lease;
use App\Logging\RedactSensitiveData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Claims stored WHMCS events and hands each to the NotificationPlanner (§5.4 central.events, §7.2).
 *
 * State machine: received -> processing -> processed | ignored | failed; failed -> processing while
 * attempts are below MAX_ATTEMPTS, then dead. An expired lease makes a `processing` row claimable again
 * (planning is idempotent, so a crashed run is simply redone).
 *
 * Each event is planned and released in ONE transaction: the message row and the event status commit
 * together. If the lease was lost meanwhile, the transaction is rolled back and the result dropped.
 */
class EventProcessor
{
    public const BATCH_SIZE = 100;

    public const MAX_ATTEMPTS = 5;

    public const LEASE_SECONDS = 120;

    /** Retry delay in minutes after the Nth failed attempt. */
    public const BACKOFF_MINUTES = [1 => 1, 2 => 2, 3 => 4, 4 => 8];

    public function __construct(private readonly NotificationPlanner $planner) {}

    /**
     * Claim and process up to $limit due events, stopping early once $deadline (unix time) has passed.
     * In the stats, lost = lease taken over by another run; deferred = handed back unprocessed (deadline).
     *
     * @return array{claimed: int, processed: int, ignored: int, failed: int, dead: int, lost: int, deferred: int}
     */
    public function processBatch(int $limit = self::BATCH_SIZE, ?float $deadline = null): array
    {
        $stats = ['claimed' => 0, 'processed' => 0, 'ignored' => 0, 'failed' => 0, 'dead' => 0, 'lost' => 0, 'deferred' => 0];
        $this->planner->forgetCache(); // rules and templates are read once per batch (§9.4)

        $claim = Lease::claim(
            'whmcs_events',
            ['received', 'failed', 'processing'],
            'processing',
            $limit,
            self::LEASE_SECONDS,
            ['id' => 'asc'],
            ['attempts' => DB::raw('attempts + 1')],
        );
        $stats['claimed'] = count($claim['ids']);

        foreach ($claim['ids'] as $id) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                // Out of budget: hand the rest back untouched (attempt not counted).
                Lease::release('whmcs_events', $id, $claim['token'], [
                    'status' => 'received', 'attempts' => DB::raw('CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END'),
                ]);
                $stats['deferred']++;

                continue;
            }
            $stats[$this->processOne($id, $claim['token'])]++;
        }

        return $stats;
    }

    /** @return string processed|ignored|failed|dead|lost */
    private function processOne(int $id, string $token): string
    {
        $event = WhmcsEvent::query()->find($id);
        if ($event === null || $event->claim_token !== $token) {
            return 'lost';
        }

        if ((int) $event->attempts > self::MAX_ATTEMPTS) {
            // Claimed again after MAX_ATTEMPTS without a recorded failure (e.g. the process died mid-event).
            return $this->fail($event, $token, new RuntimeException('Gave up after '.self::MAX_ATTEMPTS.' attempts.'));
        }

        $lost = false;
        try {
            return DB::transaction(function () use ($event, $id, $token, &$lost): string {
                $plan = $this->planner->plan($event);
                $status = $plan['outcome'] === NotificationPlanner::OUTCOME_IGNORED ? 'ignored' : 'processed';
                // Every event that produced no message keeps the reason (shown in Notifications > Events), so
                // nothing is dropped silently: "ignored: rule_disabled", "skipped: no_recipient", ...
                $note = $plan['message_id'] === null && $plan['reason'] !== null && $plan['reason'] !== 'directory_only'
                    ? ($plan['outcome'] === NotificationPlanner::OUTCOME_SKIPPED ? 'skipped: ' : 'ignored: ').$plan['reason']
                    : null;

                $released = Lease::release('whmcs_events', $id, $token, [
                    'status' => $status,
                    'last_error' => $note,
                    'processed_at' => now()->format('Y-m-d H:i:s'),
                ]);
                if (! $released) {
                    $lost = true;
                    throw new RuntimeException('Lease lost while processing event '.$id.'.');
                }

                return $status;
            });
        } catch (Throwable $e) {
            return $lost ? 'lost' : $this->fail($event, $token, $e);
        }
    }

    private function fail(WhmcsEvent $event, string $token, Throwable $e): string
    {
        $attempts = (int) DB::table('whmcs_events')->where('id', $event->id)->value('attempts');
        $dead = $attempts >= self::MAX_ATTEMPTS;
        $delay = self::BACKOFF_MINUTES[$attempts] ?? 8;

        Log::warning('wagw.event.failed', ['event_id' => $event->id, 'attempts' => $attempts, 'dead' => $dead,
            'error' => Str::limit(RedactSensitiveData::maskString($e->getMessage()), 200)]);

        Lease::release('whmcs_events', (int) $event->id, $token, [
            'status' => $dead ? 'dead' : 'failed',
            'next_attempt_at' => now()->addMinutes($delay)->format('Y-m-d H:i:s'),
            // Masked: a QueryException message carries SQL bindings (phone numbers, rendered text).
            'last_error' => Str::limit(class_basename($e).': '.RedactSensitiveData::maskString($e->getMessage()), 250, ''),
        ]);

        return $dead ? 'dead' : 'failed';
    }
}
