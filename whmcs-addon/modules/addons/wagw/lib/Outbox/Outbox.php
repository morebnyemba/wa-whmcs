<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Outbox;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use Throwable;
use WHMCS\Database\Capsule;

/**
 * Outbox and log repository for the WHMCS side (ARCHITECTURE.md §7.1, §7.2, §9.2, ADR-004).
 *
 * - mod_wagw_outbox: one row per captured event, unique by event_key (insert-ignore dedupe).
 *   pending -> accepted | rejected. A delivery failure keeps the row pending with next_attempt_at
 *   pushed back (1 min doubling to a 60 min cap, never gives up).
 * - mod_wagw_log: integration log shown on the addon page; context holds no PII beyond IDs.
 *
 * All timestamps are stored as UTC 'Y-m-d H:i:s'. Every method takes an optional $now for tests.
 * Only basic Capsule calls are used so it runs on the Illuminate version WHMCS bundles.
 */
final class Outbox
{
    public const TABLE = 'mod_wagw_outbox';

    public const LOG_TABLE = 'mod_wagw_log';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const LEVELS = ['debug', 'info', 'warning', 'error'];

    public const BACKOFF_BASE_MINUTES = 1;

    public const BACKOFF_CAP_MINUTES = 60;

    public const ACCEPTED_RETENTION_DAYS = 30;

    public const LOG_RETENTION_DAYS = 90;

    /** Pending rows older than this are flagged on the addon page (§9.2: alert after 24 h pending). */
    public const STALE_PENDING_HOURS = 24;

    public const EVENT_KEY_MAX = 191;

    public const EVENT_TYPE_MAX = 48;

    /** Keys whose values are dropped from log context. */
    private const SENSITIVE_KEY = '/pass|secret|token|signature|api_?key|private_?key|authorization|cookie|card|cvv|email|phone|body/i';

    private function __construct()
    {
    }

    /**
     * Create both tables when missing. Safe to call repeatedly (activate and upgrade both call it).
     */
    public static function ensureSchema(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable(self::TABLE)) {
            $schema->create(self::TABLE, static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->string('event_key', self::EVENT_KEY_MAX)->unique();
                $t->string('event_type', self::EVENT_TYPE_MAX);
                $t->mediumText('payload');
                $t->enum('status', [self::STATUS_PENDING, self::STATUS_ACCEPTED, self::STATUS_REJECTED])->default(self::STATUS_PENDING);
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->dateTime('next_attempt_at');
                $t->string('last_error', 255)->nullable();
                $t->dateTime('created_at');
                $t->dateTime('accepted_at')->nullable();
                $t->index(['status', 'next_attempt_at'], 'ix_work');
            });
        }

        if (!$schema->hasTable(self::LOG_TABLE)) {
            $schema->create(self::LOG_TABLE, static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->enum('level', self::LEVELS);
                $t->string('message', 255);
                $t->text('context')->nullable();
                $t->dateTime('created_at');
                $t->index('created_at', 'ix_log');
            });
        }
    }

    public static function schemaExists(): bool
    {
        $schema = Capsule::schema();

        return $schema->hasTable(self::TABLE) && $schema->hasTable(self::LOG_TABLE);
    }

    /**
     * Insert an event unless its event_key is already present.
     *
     * @param array<string, mixed> $payload the allowlisted envelope (§8.2); floats are refused (money is minor units)
     *
     * @return bool true when a new row was inserted, false for a duplicate event_key
     *
     * @throws InvalidArgumentException for an empty/oversized key or type, or a float anywhere in the payload
     */
    public static function record(string $eventKey, string $eventType, array $payload, ?DateTimeImmutable $now = null): bool
    {
        if ($eventKey === '' || strlen($eventKey) > self::EVENT_KEY_MAX) {
            throw new InvalidArgumentException('event_key must be 1-'.self::EVENT_KEY_MAX.' bytes.');
        }
        if ($eventType === '' || strlen($eventType) > self::EVENT_TYPE_MAX) {
            throw new InvalidArgumentException('event_type must be 1-'.self::EVENT_TYPE_MAX.' bytes.');
        }
        self::assertNoFloats($payload, 'payload');

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $ts = self::fmt($now);
        $row = [
            'event_key' => $eventKey,
            'event_type' => $eventType,
            'payload' => $json,
            'status' => self::STATUS_PENDING,
            'attempts' => 0,
            'next_attempt_at' => $ts,
            'last_error' => null,
            'created_at' => $ts,
            'accepted_at' => null,
        ];

        $query = Capsule::table(self::TABLE);
        if (method_exists($query, 'insertOrIgnore')) {
            return $query->insertOrIgnore($row) > 0;
        }

        // Older Illuminate without insertOrIgnore: check, then rely on the UNIQUE index for races.
        if (Capsule::table(self::TABLE)->where('event_key', $eventKey)->exists()) {
            return false;
        }
        try {
            return (bool) Capsule::table(self::TABLE)->insert($row);
        } catch (Throwable $e) {
            if (Capsule::table(self::TABLE)->where('event_key', $eventKey)->exists()) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Pending rows that are due, oldest first. The dispatcher holds a GET_LOCK, so selection is enough.
     *
     * @return list<array{id:int, event_key:string, event_type:string, payload:array<string,mixed>, attempts:int}>
     */
    public static function claimBatch(int $limit = 50, ?DateTimeImmutable $now = null): array
    {
        $rows = Capsule::table(self::TABLE)
            ->where('status', self::STATUS_PENDING)
            ->where('next_attempt_at', '<=', self::fmt($now))
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get(['id', 'event_key', 'event_type', 'payload', 'attempts']);

        $out = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row->payload, true);
            $out[] = [
                'id' => (int) $row->id,
                'event_key' => (string) $row->event_key,
                'event_type' => (string) $row->event_type,
                'payload' => is_array($payload) ? $payload : [],
                'attempts' => (int) $row->attempts,
            ];
        }

        return $out;
    }

    /**
     * Mark rows accepted by central (result accepted or duplicate).
     *
     * @param list<string> $eventKeys
     */
    public static function markAccepted(array $eventKeys, ?DateTimeImmutable $now = null): int
    {
        if ($eventKeys === []) {
            return 0;
        }

        return Capsule::table(self::TABLE)
            ->whereIn('event_key', array_values($eventKeys))
            ->where('status', self::STATUS_PENDING)
            ->update(['status' => self::STATUS_ACCEPTED, 'accepted_at' => self::fmt($now), 'last_error' => null]);
    }

    /** Central rejected the event permanently; it is never retried. */
    public static function markRejected(string $eventKey, string $reason, ?DateTimeImmutable $now = null): int
    {
        return Capsule::table(self::TABLE)
            ->where('event_key', $eventKey)
            ->where('status', self::STATUS_PENDING)
            ->update(['status' => self::STATUS_REJECTED, 'last_error' => self::truncate($reason, 255), 'accepted_at' => self::fmt($now)]);
    }

    /**
     * Delivery failed (network, 5xx, 429, auth): keep pending and schedule the next attempt.
     *
     * @param list<string> $eventKeys
     */
    public static function markRetry(array $eventKeys, string $error, ?DateTimeImmutable $now = null): int
    {
        $now ??= self::now();
        $count = 0;
        foreach (array_values($eventKeys) as $key) {
            $row = Capsule::table(self::TABLE)->where('event_key', $key)->where('status', self::STATUS_PENDING)->first(['id', 'attempts']);
            if ($row === null) {
                continue;
            }
            $attempts = min(65535, (int) $row->attempts + 1);
            $count += Capsule::table(self::TABLE)->where('id', $row->id)->update([
                'attempts' => $attempts,
                'next_attempt_at' => self::fmt($now->modify('+'.self::backoffMinutes($attempts).' minutes')),
                'last_error' => self::truncate($error, 255),
            ]);
        }

        return $count;
    }

    /** Minutes to wait after the given number of failed attempts: 1, 2, 4, ... capped at 60. */
    public static function backoffMinutes(int $attempts): int
    {
        if ($attempts <= 1) {
            return self::BACKOFF_BASE_MINUTES;
        }
        $exp = min($attempts - 1, 10);

        return min(self::BACKOFF_CAP_MINUTES, self::BACKOFF_BASE_MINUTES * (2 ** $exp));
    }

    /** Pending rows (due or not); sent as outbox_backlog in the heartbeat. */
    public static function backlog(): int
    {
        return (int) Capsule::table(self::TABLE)->where('status', self::STATUS_PENDING)->count();
    }

    /** created_at of the oldest pending row, or null. */
    public static function oldestPendingAt(): ?string
    {
        $v = Capsule::table(self::TABLE)->where('status', self::STATUS_PENDING)->min('created_at');

        return $v === null ? null : (string) $v;
    }

    public static function stalePendingCount(?DateTimeImmutable $now = null): int
    {
        $cutoff = ($now ?? self::now())->modify('-'.self::STALE_PENDING_HOURS.' hours');

        return (int) Capsule::table(self::TABLE)
            ->where('status', self::STATUS_PENDING)
            ->where('created_at', '<', self::fmt($cutoff))
            ->count();
    }

    /** @return array{pending:int, accepted:int, rejected:int} */
    public static function counts(): array
    {
        $counts = [self::STATUS_PENDING => 0, self::STATUS_ACCEPTED => 0, self::STATUS_REJECTED => 0];
        $rows = Capsule::table(self::TABLE)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->get();
        foreach ($rows as $row) {
            if (isset($counts[$row->status])) {
                $counts[$row->status] = (int) $row->n;
            }
        }

        return $counts;
    }

    /**
     * Delete accepted/rejected outbox rows older than 30 days and log rows older than 90 days.
     *
     * @return array{outbox:int, log:int}
     */
    public static function prune(?DateTimeImmutable $now = null): array
    {
        $now ??= self::now();
        $outbox = Capsule::table(self::TABLE)
            ->whereIn('status', [self::STATUS_ACCEPTED, self::STATUS_REJECTED])
            ->where('accepted_at', '<', self::fmt($now->modify('-'.self::ACCEPTED_RETENTION_DAYS.' days')))
            ->delete();
        $log = Capsule::table(self::LOG_TABLE)
            ->where('created_at', '<', self::fmt($now->modify('-'.self::LOG_RETENTION_DAYS.' days')))
            ->delete();

        return ['outbox' => (int) $outbox, 'log' => (int) $log];
    }

    /**
     * Write a log row. Never throws: logging must not break a hook or the admin page.
     * Context keys that look sensitive (secrets, tokens, emails, phones, bodies) are dropped.
     *
     * @param array<string, mixed> $context
     */
    public static function log(string $level, string $message, array $context = [], ?DateTimeImmutable $now = null): void
    {
        try {
            $level = in_array($level, self::LEVELS, true) ? $level : 'info';
            $context = self::redact($context);
            $json = $context === [] ? null : json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            Capsule::table(self::LOG_TABLE)->insert([
                'level' => $level,
                'message' => self::truncate($message, 255),
                'context' => $json === false || $json === null ? null : self::truncate($json, 4000),
                'created_at' => self::fmt($now),
            ]);
        } catch (Throwable) {
            // Swallowed on purpose (ADR-004: nothing may be thrown into WHMCS).
        }
    }

    /**
     * One page of log rows, newest first.
     *
     * @return array{rows: list<array{id:int, level:string, message:string, context:?string, created_at:string}>, page:int, per_page:int, total:int, pages:int}
     */
    public static function logPage(int $page = 1, int $perPage = 25, ?string $level = null): array
    {
        $perPage = max(1, min(200, $perPage));
        $query = Capsule::table(self::LOG_TABLE);
        if ($level !== null && in_array($level, self::LEVELS, true)) {
            $query->where('level', $level);
        }
        $total = (int) (clone $query)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));

        $rows = [];
        foreach ($query->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage)->get() as $row) {
            $rows[] = [
                'id' => (int) $row->id,
                'level' => (string) $row->level,
                'message' => (string) $row->message,
                'context' => $row->context === null ? null : (string) $row->context,
                'created_at' => (string) $row->created_at,
            ];
        }

        return ['rows' => $rows, 'page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => $pages];
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function fmt(?DateTimeImmutable $at): string
    {
        return ($at ?? self::now())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @param array<mixed> $data */
    private static function assertNoFloats(array $data, string $path): void
    {
        foreach ($data as $k => $v) {
            if (is_float($v)) {
                throw new InvalidArgumentException("Float at {$path}.{$k}: money must be integer minor units and other numbers integers or strings.");
            }
            if (is_array($v)) {
                self::assertNoFloats($v, $path.'.'.$k);
            } elseif (is_object($v)) {
                throw new InvalidArgumentException("Object at {$path}.{$k}: the payload must contain only arrays and scalars.");
            }
        }
    }

    /**
     * @param array<mixed> $context
     *
     * @return array<mixed>
     */
    private static function redact(array $context): array
    {
        $out = [];
        foreach ($context as $k => $v) {
            if (is_string($k) && preg_match(self::SENSITIVE_KEY, $k) === 1) {
                continue;
            }
            if (is_array($v)) {
                $out[$k] = self::redact($v);
            } elseif (is_scalar($v) || $v === null) {
                $out[$k] = is_string($v) ? self::truncate($v, 500) : $v;
            }
        }

        return $out;
    }

    private static function truncate(string $s, int $max): string
    {
        if (strlen($s) <= $max) {
            return $s;
        }

        return function_exists('mb_strcut') ? mb_strcut($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }
}
