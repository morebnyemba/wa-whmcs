<?php

namespace App\Domain\Notifications;

use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Message;
use App\Domain\Monitoring\SystemStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Messaging-limit guard (ARCHITECTURE.md §9.2, R-1).
 *
 * Meta limits how many DISTINCT users a business portfolio may start conversations with in a rolling 24 h
 * (WAGW_META_MESSAGING_LIMIT, shared by every number). The guard counts distinct business-initiated recipients
 * of the last 24 h and decides per message:
 *
 *   - free-form messages (replies inside the window) and templates to a recipient whose customer service
 *     window is open are not business-initiated [VERIFY]: always allowed, not counted;
 *   - a recipient already counted in the window adds no new user: allowed;
 *   - usage >= 90 %: priority 6-9 is deferred;
 *   - usage >= 100 %: everything except priority 1-2 is deferred.
 *
 * The recipient set is loaded once per drain (refresh()) and grown with record() after each accepted send,
 * so a burst does not run one 24 h aggregate per message.
 */
class MessagingLimitGuard
{
    public const ALLOW = 'allow';

    public const DEFER = 'defer';

    public const SOFT_RATIO = 0.9;

    /** At or above SOFT_RATIO, priorities >= this value are deferred. */
    public const SOFT_DEFER_FROM_PRIORITY = 6;

    /** At or above 100 %, only priorities <= this value still go out. */
    public const HARD_ALLOW_UP_TO_PRIORITY = 2;

    /** How long a deferred message waits before the guard looks at it again. */
    public const DEFER_MINUTES = 15;

    public const WINDOW_HOURS = 24;

    /** @var array<int, true>|null wa_contact_id => true */
    private ?array $recipients = null;

    private readonly int $limit;

    public function __construct(?int $limit = null)
    {
        $this->limit = max(1, $limit ?? (int) config('wagw.meta.messaging_limit', 250));
    }

    public function limit(): int
    {
        return $this->limit;
    }

    /** Reloads the distinct business-initiated recipients of the rolling window. */
    public function refresh(): void
    {
        $since = now()->subHours(self::WINDOW_HOURS);

        // Templates that left the building in the window: accepted (any later status) or in doubt ('unknown').
        // 'sending' rows are not counted: they are the claims being decided right now.
        $rows = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('m.direction', 'out')
            ->where('m.type', 'template')
            ->where(fn ($q) => $q->where('m.accepted_at', '>=', $since->format('Y-m-d H:i:s'))
                ->orWhere(fn ($w) => $w->where('m.status', 'unknown')
                    ->where('m.updated_at', '>=', $since->format('Y-m-d H:i:s'))))
            ->select('m.conversation_id', 'c.wa_contact_id', 'm.accepted_at', 'm.updated_at')
            ->get();

        // Inbound messages that could have opened a window for those sends (portable: compared in PHP).
        $inbound = [];
        $conversationIds = $rows->pluck('conversation_id')->unique()->values()->all();
        foreach (array_chunk($conversationIds, 500) as $chunk) {
            DB::table('messages')
                ->where('direction', 'in')
                ->whereIn('conversation_id', $chunk)
                ->where('created_at', '>=', $since->copy()->subHours(self::WINDOW_HOURS)->format('Y-m-d H:i:s'))
                ->select('conversation_id', 'created_at')
                ->orderBy('created_at')
                ->each(function ($row) use (&$inbound): void {
                    $inbound[(int) $row->conversation_id][] = Carbon::parse($row->created_at);
                });
        }

        $recipients = [];
        foreach ($rows as $row) {
            $sentAt = Carbon::parse($row->accepted_at ?? $row->updated_at);
            if (! $this->windowWasOpen($inbound[(int) $row->conversation_id] ?? [], $sentAt)) {
                $recipients[(int) $row->wa_contact_id] = true;
            }
        }

        $this->recipients = $recipients;
    }

    /** Distinct business-initiated recipients in the rolling window. */
    public function count(): int
    {
        return count($this->recipients());
    }

    public function ratio(): float
    {
        return $this->count() / $this->limit;
    }

    /** @return array{count: int, limit: int, ratio: float} */
    public function usage(): array
    {
        return ['count' => $this->count(), 'limit' => $this->limit, 'ratio' => round($this->ratio(), 4)];
    }

    /** Whether sending $message now would start a business-initiated conversation with a new user. */
    public function isBusinessInitiated(Message $message, Conversation $conversation): bool
    {
        if ($message->type !== 'template') {
            return false;
        }

        return ! $this->windowOpen($conversation);
    }

    /** self::ALLOW or self::DEFER for a message that is about to be sent. */
    public function check(Message $message, Conversation $conversation): string
    {
        if (! $this->isBusinessInitiated($message, $conversation)) {
            return self::ALLOW;
        }
        if (isset($this->recipients()[(int) $conversation->wa_contact_id])) {
            return self::ALLOW;
        }

        $ratio = $this->ratio();
        $priority = (int) $message->priority;
        if ($ratio >= 1.0) {
            return $priority <= self::HARD_ALLOW_UP_TO_PRIORITY ? self::ALLOW : self::DEFER;
        }
        if ($ratio >= self::SOFT_RATIO) {
            return $priority >= self::SOFT_DEFER_FROM_PRIORITY ? self::DEFER : self::ALLOW;
        }

        return self::ALLOW;
    }

    /** Counts the recipient after a send that Meta accepted (or that may have gone out). */
    public function record(Message $message, Conversation $conversation): void
    {
        if ($this->isBusinessInitiated($message, $conversation)) {
            $this->recipients();
            $this->recipients[(int) $conversation->wa_contact_id] = true;
        }
    }

    public function deferUntil(): Carbon
    {
        return now()->addMinutes(self::DEFER_MINUTES);
    }

    /** Publishes usage for the dashboard and the "Messaging limit" alert (§9.3). */
    public function publish(): void
    {
        SystemStatus::put('meta.messaging_limit', $this->usage() + ['at' => now()->toIso8601String()]);
    }

    private function windowOpen(Conversation $conversation): bool
    {
        $last = $conversation->last_inbound_at;

        return $last !== null && Carbon::parse($last)->gt(now()->subHours(self::WINDOW_HOURS));
    }

    /** @param list<Carbon> $inbound */
    private function windowWasOpen(array $inbound, Carbon $sentAt): bool
    {
        $opened = $sentAt->copy()->subHours(self::WINDOW_HOURS);
        foreach ($inbound as $at) {
            if ($at->gt($opened) && $at->lte($sentAt)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, true> */
    private function recipients(): array
    {
        if ($this->recipients === null) {
            $this->refresh();
        }

        return $this->recipients;
    }
}
