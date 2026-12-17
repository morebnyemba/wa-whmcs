<?php

namespace App\Domain\Outbound;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lease-based claiming of work rows (ARCHITECTURE.md §9.2, ADR-002/003). Works on MySQL 5.7+/8, MariaDB
 * and SQLite, without SELECT ... FOR UPDATE SKIP LOCKED.
 *
 *   1. UPDATE t SET claim_token = :tok, claimed_until = now + lease, status = :claimed
 *      WHERE id IN (SELECT id FROM (SELECT id ... eligible ... ORDER BY ... LIMIT n) pick)
 *        AND <eligibility re-checked on the locked row>
 *   2. SELECT ... WHERE claim_token = :tok
 *
 * The derived table avoids MySQL's "can't specify target table" and "LIMIT in IN subquery" errors.
 * The re-check in the outer WHERE is evaluated on the current row version under InnoDB's row lock,
 * so two concurrent claimers can never both win the same row.
 *
 * A row is eligible when its status is in $claimable, next_attempt_at is due (or NULL) and it has
 * no live lease. Expired leases are reclaimable ONLY if the caller lists the claimed status in $claimable:
 * do that for idempotent work (events, webhooks), never for `messages`, where an expired 'sending' lease
 * means an unknown outcome that the sender must sweep to 'unknown' instead (ADR-006).
 */
final class Lease
{
    /**
     * @param  list<string>  $claimable
     * @param  array<string, string>  $orderBy  column => direction
     * @param  array<string, mixed>  $extra  more columns to set on claim (e.g. ['status_rank' => 1])
     * @return array{token: string, ids: list<int>}
     */
    public static function claim(
        string $table,
        array $claimable,
        string $claimedStatus,
        int $limit,
        int $leaseSeconds = 120,
        array $orderBy = ['id' => 'asc'],
        array $extra = [],
    ): array {
        $now = now()->format('Y-m-d H:i:s');
        $token = (string) Str::ulid();

        $eligible = function (Builder $q) use ($claimable, $now): void {
            $q->whereIn('status', $claimable)
                ->where(fn (Builder $w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
                ->where(fn (Builder $w) => $w->whereNull('claimed_until')->orWhere('claimed_until', '<', $now));
        };

        $pick = DB::table($table)->select('id')->where($eligible)->limit($limit);
        foreach ($orderBy as $column => $direction) {
            $pick->orderBy($column, $direction);
        }

        DB::table($table)
            ->whereIn('id', fn (Builder $q) => $q->fromSub($pick, 'pick')->select('id'))
            ->where($eligible)
            ->update([
                'claim_token' => $token,
                'claimed_until' => now()->addSeconds($leaseSeconds)->format('Y-m-d H:i:s'),
                'status' => $claimedStatus,
            ] + $extra);

        $ids = DB::table($table)->where('claim_token', $token)->orderBy('id')->pluck('id')
            ->map(fn ($id) => (int) $id)->all();

        return ['token' => $token, 'ids' => $ids];
    }

    /**
     * Finish a claimed row: applies $values and clears the lease, but only while the caller still holds it.
     * Returns false if the lease expired and another claimer took the row (the caller must then drop its result).
     *
     * @param  array<string, mixed>  $values
     */
    public static function release(string $table, int $id, string $token, array $values): bool
    {
        return DB::table($table)
            ->where('id', $id)
            ->where('claim_token', $token)
            ->update(['claim_token' => null, 'claimed_until' => null] + $values) === 1;
    }
}
