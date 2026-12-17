<?php

namespace App\Domain\Conversations;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only place message status changes (ARCHITECTURE.md §7.2, §14).
 *
 * Every transition is one conditional UPDATE (`WHERE id = ? AND status IN (allowed sources)`), so concurrent
 * writers (runner, webhook processor, dashboard) cannot regress a message: a late "delivered" after "read"
 * matches no row and changes nothing. `transition()` returns false in that case.
 */
final class MessageStatusMachine
{
    /** status => rank (higher = further along; 9 = final failure). */
    public const RANK = [
        'received' => 0,   // inbound, initial and final
        'queued' => 0,
        'deferred' => 0,
        'skipped' => 0,    // final: never sent (no consent, no recipient, ...)
        'sending' => 1,
        'unknown' => 1,
        'accepted' => 2,   // Meta returned a wamid: NOT delivered
        'delivered' => 3,
        'read' => 4,
        'failed' => 9,
    ];

    /** Statuses a message may be created in. */
    public const INITIAL = ['queued', 'skipped', 'received'];

    /** target => allowed source statuses. */
    public const FROM = [
        'sending' => ['queued', 'deferred'],                 // normally done by Lease::claim (see OutboundSender)
        'accepted' => ['sending', 'unknown'],
        'deferred' => ['sending'],
        'unknown' => ['sending'],
        'queued' => ['unknown', 'failed'],                   // unknown: single requeue (ADR-006); failed: manual retry only
        'skipped' => ['queued'],
        'delivered' => ['accepted'],
        'read' => ['accepted', 'delivered'],
        'failed' => ['queued', 'deferred', 'sending', 'unknown', 'accepted', 'delivered'],
    ];

    private const TIMESTAMP = [
        'accepted' => 'accepted_at',
        'delivered' => 'delivered_at',
        'read' => 'read_at',
        'failed' => 'failed_at',
    ];

    /** Attributes for a new message row. */
    public static function initial(string $status): array
    {
        if (! in_array($status, self::INITIAL, true)) {
            throw new InvalidArgumentException("A message cannot start as '$status'.");
        }

        return ['status' => $status, 'status_rank' => self::RANK[$status]];
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($from, self::FROM[$to] ?? [], true);
    }

    /**
     * Atomically move $message to $to if its current DB status allows it.
     *
     * @param  array<string, mixed>  $extra  additional columns to set in the same UPDATE (e.g. wamid, error_code)
     */
    public static function transition(Message $message, string $to, array $extra = []): bool
    {
        if (! isset(self::FROM[$to])) {
            throw new InvalidArgumentException("Unknown target status '$to'.");
        }

        $now = now();
        $values = ['status' => $to, 'status_rank' => self::RANK[$to], 'updated_at' => $now] + $extra;
        if (isset(self::TIMESTAMP[$to])) {
            $values[self::TIMESTAMP[$to]] = $extra[self::TIMESTAMP[$to]] ?? $now;
        }

        $affected = DB::table($message->getTable())
            ->where('id', $message->getKey())
            ->whereIn('status', self::FROM[$to])
            ->update($values);

        if ($affected === 1) {
            $message->setRawAttributes(array_merge($message->getAttributes(), $values), true);
            $message->syncOriginal();

            return true;
        }

        return false;
    }
}
