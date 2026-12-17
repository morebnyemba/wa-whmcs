<?php

namespace App\Domain\Webhooks;

use App\Domain\Conversations\Message;
use App\Domain\Conversations\MessageStatusMachine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Applies value.statuses[] of a `messages` change (ARCHITECTURE.md §6.3, §7.2, ADR-006).
 *
 * Per status item:
 *  1. Find the outbound message by wamid. If the wamid is unknown, biz_opaque_callback_data (= messages.uuid)
 *     identifies a send whose outcome was unknown: the wamid is attached and the message resolved to
 *     'accepted' (unknown -> accepted) before the status itself is applied.
 *  2. Record the event once: INSERT IGNORE message_status_events (wamid, status), with error code and
 *     pricing (category, billable). A duplicate changes nothing.
 *  3. Apply the status through MessageStatusMachine only. Its rank guard keeps the highest status when
 *     statuses arrive out of order (a late 'delivered' after 'read' only records the event).
 *
 * A callback-data status for a message still in 'sending' (in flight, or awaiting the unknown-outcome sweep) throws
 * StatusNotReadyException before anything is recorded, so WebhookProcessor retries the delivery shortly.
 */
class StatusHandler
{
    /** Meta status => message status. Other values (e.g. "deleted", "warning") are recorded only. */
    public const MAP = ['sent' => 'accepted', 'delivered' => 'delivered', 'read' => 'read', 'failed' => 'failed'];

    /**
     * @param  array<string, mixed>  $value
     * @return array{recorded: int, duplicates: int, applied: int, resolved: int, orphaned: int}
     */
    public function handle(array $value, WebhookEvent $event): array
    {
        $stats = ['recorded' => 0, 'duplicates' => 0, 'applied' => 0, 'resolved' => 0, 'orphaned' => 0];

        foreach ((array) ($value['statuses'] ?? []) as $item) {
            if (is_array($item)) {
                $this->applyOne($item, $event, $stats);
            }
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, int>  $stats
     */
    private function applyOne(array $item, WebhookEvent $event, array &$stats): void
    {
        $wamid = is_scalar($item['id'] ?? null) ? Str::limit((string) $item['id'], 128, '') : '';
        $status = is_string($item['status'] ?? null) ? strtolower(Str::limit($item['status'], 16, '')) : '';
        if ($wamid === '' || $status === '') {
            return;
        }
        $at = is_numeric($item['timestamp'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $item['timestamp']) : CarbonImmutable::now();
        if ($at->greaterThan(now())) {
            $at = CarbonImmutable::now();
        }
        $error = is_array($item['errors'][0] ?? null) ? $item['errors'][0] : [];
        $errorCode = is_numeric($error['code'] ?? null) ? (int) $error['code'] : null;

        $message = Message::query()->where('wamid', $wamid)->where('direction', 'out')->first();
        $resolve = false;
        if ($message === null) {
            $message = $this->byCallbackData($item['biz_opaque_callback_data'] ?? null);
            if ($message !== null) {
                if ($message->wamid !== null && $message->wamid !== $wamid) {
                    // Callback for an earlier send attempt of a message that has since got another wamid.
                    $message = null;
                } elseif ($message->status === 'sending') {
                    // In flight, or its sender died and the sweep has not marked it 'unknown' yet: retry later.
                    throw new StatusNotReadyException('Status for a message that is still being sent.');
                } else {
                    $resolve = $message->status === 'unknown';
                }
            }
        }

        $inserted = DB::table('message_status_events')->insertOrIgnore([
            'message_id' => $message?->id,
            'wamid' => $wamid,
            'status' => $status,
            'occurred_at' => $at->format('Y-m-d H:i:s'),
            'error_code' => $errorCode,
            'pricing_category' => self::pricingCategory($item),
            'billable' => self::billable($item),
            'webhook_event_id' => $event->id,
        ]) === 1;

        if (! $inserted) {
            $stats['duplicates']++;

            return;
        }
        $stats['recorded']++;

        if ($message === null) {
            $stats['orphaned']++; // not one of ours (or not stored yet): history only

            return;
        }

        if ($resolve && MessageStatusMachine::transition($message, 'accepted', [
            'wamid' => $wamid,
            'accepted_at' => $at->format('Y-m-d H:i:s'),
            'next_attempt_at' => null,
        ])) {
            $stats['resolved']++;
            Log::info('wagw.outbound.unknown_resolved', ['message_id' => $message->id, 'status' => $status]);
            // Older history rows for this wamid were recorded before the message was known.
            DB::table('message_status_events')->where('wamid', $wamid)->whereNull('message_id')->update(['message_id' => $message->id]);
        }

        $target = self::MAP[$status] ?? null;
        if ($target === null || $target === 'accepted') {
            return; // 'sent' only confirms acceptance, which the send (or the resolution above) recorded
        }

        $extra = match ($target) {
            'delivered' => ['delivered_at' => $at->format('Y-m-d H:i:s')],
            'read' => ['read_at' => $at->format('Y-m-d H:i:s')],
            'failed' => [
                'failed_at' => $at->format('Y-m-d H:i:s'),
                'error_code' => $errorCode,
                'error_title' => self::errorTitle($error),
            ],
        };

        if (MessageStatusMachine::transition($message, $target, $extra)) {
            $stats['applied']++;
        }
    }

    private function byCallbackData(mixed $callback): ?Message
    {
        if (! is_string($callback) || $callback === '' || strlen($callback) > 36) {
            return null;
        }

        return Message::query()->where('uuid', $callback)->where('direction', 'out')->first();
    }

    /** @param array<string, mixed> $item */
    private static function pricingCategory(array $item): ?string
    {
        $category = $item['pricing']['category'] ?? $item['conversation']['origin']['type'] ?? null;

        return is_string($category) && $category !== '' ? Str::limit(strtolower($category), 32, '') : null;
    }

    /** @param array<string, mixed> $item */
    private static function billable(array $item): ?bool
    {
        $billable = $item['pricing']['billable'] ?? null;

        return is_bool($billable) ? $billable : null;
    }

    /** @param array<string, mixed> $error */
    private static function errorTitle(array $error): ?string
    {
        $title = $error['title'] ?? $error['message'] ?? null;

        return is_string($title) && $title !== '' ? Str::limit($title, 255, '') : null;
    }
}
