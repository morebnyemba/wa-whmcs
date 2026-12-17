<?php

namespace App\Domain\Operations;

use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * `wagw:replay --from=DUMP_TIME` after a restore (§10.6 "Disaster: WHMCS-1 account lost", R-3).
 *
 * Run it with the runner stopped (it takes the runner lock), after Meta has redelivered webhooks:
 *
 *  1. Evidence: every Meta status webhook stored since --from (sent/delivered/read) that carries
 *     biz_opaque_callback_data = message.uuid proves that message was accepted before the crash.
 *  2. Restored outbound rows still in queued/deferred/sending/unknown whose uuid has such evidence are
 *     resolved to 'accepted' with the wamid, through MessageStatusMachine (queued/deferred go via 'sending',
 *     both allowed transitions). The runner will therefore NOT send them again.
 *  3. WHMCS events received or occurred since --from: an event with an accepted (or delivered/read) message is
 *     skipped; a failed/dead event without one is reset to 'received' so the runner plans it again (planning
 *     is idempotent per (whmcs_event_id, rule_id)). Other events are left as they are.
 *
 * Duplicates remain possible when Meta accepted a send but no status webhook arrived (accepted risk R-3).
 */
class EventReplayer
{
    private const BATCH = 500;

    /** Meta statuses that prove the send was accepted ('failed' does not). */
    private const ACCEPTED_EVIDENCE = ['sent', 'delivered', 'read'];

    private const UNSENT = ['queued', 'deferred', 'sending', 'unknown'];

    /** Exception code that rolls back a half-done resolution in resolveInTransaction(). */
    private const ROLLBACK = 7301;

    /**
     * @return array{from: string, dry_run: bool, webhooks_scanned: int, callbacks_found: int, messages_resolved: int,
     *               messages_conflict: int, events_in_window: int, events_skipped_accepted: int, events_requeued: int, events_left: int}
     */
    public function replay(Carbon $from, bool $dryRun = false): array
    {
        $stats = ['from' => $from->toIso8601String(), 'dry_run' => $dryRun, 'webhooks_scanned' => 0, 'callbacks_found' => 0,
            'messages_resolved' => 0, 'messages_conflict' => 0, 'events_in_window' => 0, 'events_skipped_accepted' => 0,
            'events_requeued' => 0, 'events_left' => 0];

        $evidence = $this->collectEvidence($from, $stats);
        $stats['callbacks_found'] = count($evidence);
        $this->resolveMessages($evidence, $dryRun, $stats);
        $this->replayEvents($from, $dryRun, $stats);

        Log::info('wagw.replay.finished', $stats);

        return $stats;
    }

    /**
     * uuid => [wamid, occurred_at] from status webhooks received since $from.
     *
     * @param  array<string, mixed>  $stats
     * @return array<string, array{wamid: string, at: Carbon}>
     */
    private function collectEvidence(Carbon $from, array &$stats): array
    {
        $evidence = [];
        $lastId = 0;
        do {
            $rows = DB::table('webhook_events')->where('id', '>', $lastId)
                ->where('received_at', '>=', $from->format('Y-m-d H:i:s'))
                ->orderBy('id')->limit(self::BATCH)->get(['id', 'payload']);
            foreach ($rows as $row) {
                $lastId = (int) $row->id;
                $stats['webhooks_scanned']++;
                $payload = is_string($row->payload) ? json_decode($row->payload, true) : (array) $row->payload;
                foreach ((array) ($payload['entry'] ?? []) as $entry) {
                    foreach ((array) ($entry['changes'] ?? []) as $change) {
                        foreach ((array) ($change['value']['statuses'] ?? []) as $status) {
                            $uuid = $status['biz_opaque_callback_data'] ?? null;
                            $wamid = $status['id'] ?? null;
                            if (! is_string($uuid) || $uuid === '' || ! is_string($wamid) || $wamid === ''
                                || ! in_array($status['status'] ?? null, self::ACCEPTED_EVIDENCE, true)) {
                                continue;
                            }
                            $at = is_numeric($status['timestamp'] ?? null) ? Carbon::createFromTimestamp((int) $status['timestamp']) : now();
                            if (! isset($evidence[$uuid]) || $at < $evidence[$uuid]['at']) {
                                $evidence[$uuid] = ['wamid' => $wamid, 'at' => $at];
                            }
                        }
                    }
                }
            }
        } while ($rows->count() === self::BATCH);

        return $evidence;
    }

    /**
     * @param  array<string, array{wamid: string, at: Carbon}>  $evidence
     * @param  array<string, mixed>  $stats
     */
    private function resolveMessages(array $evidence, bool $dryRun, array &$stats): void
    {
        foreach (array_chunk(array_keys($evidence), self::BATCH) as $uuids) {
            $messages = Message::query()->where('direction', 'out')->whereIn('status', self::UNSENT)
                ->whereIn('uuid', $uuids)->orderBy('id')->get();
            foreach ($messages as $message) {
                $proof = $evidence[$message->uuid];
                $taken = DB::table('messages')->where('wamid', $proof['wamid'])->where('id', '<>', $message->id)->exists();
                if ($taken) {
                    $stats['messages_conflict']++;
                    Log::warning('wagw.replay.wamid_conflict', ['message_id' => $message->id]);

                    continue;
                }
                if ($dryRun || $this->resolve($message, $proof)) {
                    $stats['messages_resolved']++;
                }
            }
        }
    }

    /** @param array{wamid: string, at: Carbon} $proof */
    private function resolve(Message $message, array $proof): bool
    {
        try {
            return $this->resolveInTransaction($message, $proof);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== self::ROLLBACK) {
                throw $e;
            }
            $message->refresh();
            Log::warning('wagw.replay.message_not_resolved', ['message_id' => $message->id, 'status' => $message->status]);

            return false;
        }
    }

    /** @param array{wamid: string, at: Carbon} $proof */
    private function resolveInTransaction(Message $message, array $proof): bool
    {
        return DB::transaction(function () use ($message, $proof): bool {
            if (in_array($message->status, ['queued', 'deferred'], true)
                && ! MessageStatusMachine::transition($message, 'sending', ['claim_token' => null, 'claimed_until' => null])) {
                return false;
            }
            $ok = MessageStatusMachine::transition($message, 'accepted', [
                'wamid' => $proof['wamid'],
                'accepted_at' => $proof['at']->format('Y-m-d H:i:s'),
                'claim_token' => null,
                'claimed_until' => null,
                'next_attempt_at' => null,
                'error_code' => null,
                'error_title' => null,
            ]);
            if (! $ok) {
                // Never commit a half-done resolution (a 'sending' row without a claim): roll back the whole step.
                throw new RuntimeException('Replay could not resolve the message.', self::ROLLBACK);
            }
            Log::info('wagw.replay.message_resolved', ['message_id' => $message->id, 'uuid' => $message->uuid]);

            return true;
        });
    }

    /** @param array<string, mixed> $stats */
    private function replayEvents(Carbon $from, bool $dryRun, array &$stats): void
    {
        $since = $from->format('Y-m-d H:i:s');
        $lastId = 0;
        do {
            $events = DB::table('whmcs_events')->where('id', '>', $lastId)
                ->where(fn ($q) => $q->where('received_at', '>=', $since)->orWhere('occurred_at', '>=', $since))
                ->orderBy('id')->limit(self::BATCH)->get(['id', 'status']);
            if ($events->isEmpty()) {
                break;
            }
            $lastId = (int) $events->last()->id;
            $ids = $events->pluck('id')->map(fn ($id) => (int) $id)->all();
            $accepted = DB::table('messages')->whereIn('whmcs_event_id', $ids)
                ->whereIn('status', ['accepted', 'delivered', 'read'])
                ->distinct()->pluck('whmcs_event_id')->map(fn ($id) => (int) $id)->flip();

            $requeue = [];
            foreach ($events as $event) {
                $stats['events_in_window']++;
                if ($accepted->has((int) $event->id)) {
                    $stats['events_skipped_accepted']++;
                } elseif (in_array($event->status, ['failed', 'dead'], true)) {
                    $requeue[] = (int) $event->id;
                } else {
                    $stats['events_left']++;
                }
            }

            if ($requeue !== []) {
                $stats['events_requeued'] += $dryRun ? count($requeue) : DB::table('whmcs_events')
                    ->whereIn('id', $requeue)->whereIn('status', ['failed', 'dead'])
                    ->update(['status' => 'received', 'attempts' => 0, 'next_attempt_at' => now()->format('Y-m-d H:i:s'),
                        'claim_token' => null, 'claimed_until' => null, 'last_error' => null]);
            }
        } while ($events->count() === self::BATCH);
    }
}
