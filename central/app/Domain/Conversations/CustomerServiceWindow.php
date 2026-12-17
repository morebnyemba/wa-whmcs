<?php

namespace App\Domain\Conversations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The 24-hour customer service window (ARCHITECTURE.md §6.4, §14, glossary "CSW").
 *
 * The window is anchored on conversations.last_inbound_at (the time of the customer's latest message, set
 * by ConversationService::recordInbound). Free-form messages are allowed only while it is open; outside it
 * only templates may be sent. With the shared number (ADR-007) the window is shared by both installations.
 *
 * Pure calculator: no DB access. Accepts a Conversation or the anchor timestamp itself.
 */
final class CustomerServiceWindow
{
    public const HOURS = 24;

    public static function isOpen(Conversation|CarbonInterface|null $anchor, ?CarbonInterface $at = null): bool
    {
        $expires = self::expiresAt($anchor);

        return $expires !== null && self::now($at)->lessThan($expires);
    }

    /** When the window closes, or null when the customer never wrote. */
    public static function expiresAt(Conversation|CarbonInterface|null $anchor): ?CarbonImmutable
    {
        $last = self::anchor($anchor);

        return $last?->addHours(self::HOURS);
    }

    /** Whole seconds until the window closes (0 when closed). */
    public static function secondsLeft(Conversation|CarbonInterface|null $anchor, ?CarbonInterface $at = null): int
    {
        $expires = self::expiresAt($anchor);
        if ($expires === null) {
            return 0;
        }

        return max(0, (int) floor(self::now($at)->diffInSeconds($expires, false)));
    }

    /**
     * Window state for the dashboard (T-17/T-18).
     *
     * @return array{open: bool, expires_at: ?string, seconds_left: int}
     */
    public static function state(Conversation|CarbonInterface|null $anchor, ?CarbonInterface $at = null): array
    {
        $expires = self::expiresAt($anchor);

        return [
            'open' => self::isOpen($anchor, $at),
            'expires_at' => $expires?->toIso8601String(),
            'seconds_left' => self::secondsLeft($anchor, $at),
        ];
    }

    private static function anchor(Conversation|CarbonInterface|null $anchor): ?CarbonImmutable
    {
        if ($anchor instanceof Conversation) {
            $anchor = $anchor->last_inbound_at;
        }

        return $anchor === null ? null : CarbonImmutable::instance($anchor);
    }

    private static function now(?CarbonInterface $at): CarbonImmutable
    {
        return $at === null ? CarbonImmutable::now() : CarbonImmutable::instance($at);
    }
}
