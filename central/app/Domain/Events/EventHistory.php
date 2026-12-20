<?php

namespace App\Domain\Events;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Conversations\Message;
use App\Domain\Notifications\NotificationPlanner;
use App\Domain\Notifications\NotificationRule;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What happened to each WHMCS event (0.2.12): sent, waiting, or why no WhatsApp message went out, so no
 * event is dropped silently. Scoped by Admin::visibleInstallationIds(). Also "Send now" / "Resend":
 *
 * - an event that produced no message (rule off, no consent at the time, ...) is planned again, now;
 * - an event whose notification exists (sent, failed or skipped) gets a fresh copy (NotificationPlanner
 *   resend mode: every check runs again, the copy has rule_id NULL).
 *
 * Planning makes no network call (the runner sends), so this runs in the request inside a transaction.
 */
class EventHistory
{
    public const PER_PAGE = 50;

    /** client.upserted only feeds the directory; it never notifies. */
    public const HIDDEN_TYPES = ['client.upserted'];

    public const REASONS = [
        NotificationPlanner::SKIP_RULE_DISABLED => 'The rule for this event is off (Settings > Rules).',
        'no_rule' => 'There is no rule for this event yet (open Settings > Rules).',
        NotificationPlanner::SKIP_TEMPLATE_NOT_APPROVED => 'The rule has no approved template.',
        NotificationPlanner::SKIP_NO_CONSENT => 'The client has not given WhatsApp consent.',
        NotificationPlanner::SKIP_NO_RECIPIENT => 'The client has no WhatsApp or phone number.',
        NotificationPlanner::SKIP_INVALID_NUMBER => 'The client\'s phone number is not a valid mobile number.',
        NotificationPlanner::SKIP_OPTED_OUT => 'The client opted out of WhatsApp messages (STOP).',
        NotificationPlanner::SKIP_MISSING_PARAM => 'The event lacks a field the template needs.',
    ];

    private const SENT = ['accepted', 'delivered', 'read'];

    private const WAITING = ['queued', 'deferred', 'sending', 'unknown'];

    public function __construct(private readonly NotificationPlanner $planner) {}

    /**
     * @param  array{installation?: ?int, outcome?: ?string, type?: ?string}  $filters
     */
    public function paginate(Admin $admin, array $filters = []): LengthAwarePaginator
    {
        $query = $this->visible($admin)->with(['messages', 'installation'])->orderByDesc('id');
        if (! empty($filters['installation'])) {
            $query->where('installation_id', (int) $filters['installation']);
        }
        if (! empty($filters['type'])) {
            $query->where('event_type', (string) $filters['type']);
        }
        match ($filters['outcome'] ?? null) {
            'sent' => $query->whereHas('messages', fn (Builder $q) => $q->whereIn('status', self::SENT)),
            'not_sent' => $query->whereIn('status', ['processed', 'ignored', 'failed', 'dead'])
                ->whereDoesntHave('messages', fn (Builder $q) => $q->whereIn('status', array_merge(self::SENT, self::WAITING))),
            default => null,
        };

        return $query->paginate(self::PER_PAGE)->withQueryString();
    }

    /** @return Collection<int, WhmcsEvent> the newest events about one client */
    public function forClient(Admin $admin, int $installationId, int $whmcsClientId, int $limit = 20): Collection
    {
        return $this->visible($admin)->with('messages')->where('installation_id', $installationId)
            ->where('payload->client->id', $whmcsClientId)->orderByDesc('id')->limit($limit)->get();
    }

    public function visible(Admin $admin): Builder
    {
        $ids = $admin->visibleInstallationIds();

        return WhmcsEvent::query()->whereIn('installation_id', $ids === [] ? [0] : $ids)
            ->whereNotIn('event_type', self::HIDDEN_TYPES);
    }

    /**
     * @return array{state: string, label: string, detail: ?string, message: ?Message, action: ?string}
     *                                                                                                  state sent|waiting|not_sent|failed|pending; action send|resend|null
     */
    public static function outcome(WhmcsEvent $event): array
    {
        /** @var Message|null $latest */
        $latest = $event->messages->sortByDesc('id')->first();
        if ($latest !== null && in_array($latest->status, self::SENT, true)) {
            return ['state' => 'sent', 'label' => 'Sent', 'detail' => ucfirst($latest->status), 'message' => $latest, 'action' => 'resend'];
        }
        if ($latest !== null && in_array($latest->status, self::WAITING, true)) {
            return ['state' => 'waiting', 'label' => 'Sending', 'detail' => ucfirst($latest->status), 'message' => $latest, 'action' => null];
        }
        if ($latest !== null && $latest->status === 'failed') {
            return ['state' => 'failed', 'label' => 'Failed', 'detail' => $latest->error_title, 'message' => $latest, 'action' => 'resend'];
        }
        if ($latest !== null && $latest->status === 'skipped') {
            return ['state' => 'not_sent', 'label' => 'Not sent', 'detail' => self::reasonText($latest->skip_reason), 'message' => $latest, 'action' => 'send'];
        }

        return match ($event->status) {
            'received', 'processing' => ['state' => 'pending', 'label' => 'Waiting', 'detail' => 'Not processed yet; the runner picks it up within a minute.', 'message' => null, 'action' => null],
            'failed', 'dead' => ['state' => 'failed', 'label' => 'Processing failed', 'detail' => $event->last_error, 'message' => null, 'action' => 'send'],
            default => ['state' => 'not_sent', 'label' => 'Not sent', 'detail' => self::reasonText(self::noteReason($event->last_error)) ?? 'No notification was planned for this event.', 'message' => null, 'action' => 'send'],
        };
    }

    public static function reasonText(?string $reason): ?string
    {
        return $reason === null ? null : (self::REASONS[$reason] ?? str_replace('_', ' ', ucfirst($reason)).'.');
    }

    /**
     * Send now (no notification yet) or Resend (a copy). Returns whether a message was queued and a
     * sentence for the admin.
     *
     * @return array{ok: bool, message: string, message_id: ?int}
     */
    public function send(WhmcsEvent $event, ?Admin $admin = null): array
    {
        if (in_array($event->event_type, self::HIDDEN_TYPES, true)) {
            return ['ok' => false, 'message' => 'This event never sends a notification.', 'message_id' => null];
        }

        try {
            $plan = DB::transaction(function () use ($event) {
                $plan = $this->planner->plan($event);
                if (! $plan['created'] && $plan['message_id'] !== null) {
                    $plan = $this->planner->plan($event, resend: true); // already has a notification: send a copy
                }

                return $plan;
            });
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => 'It could not be sent: '.$e->getMessage(), 'message_id' => null];
        }

        if ($plan['outcome'] === NotificationPlanner::OUTCOME_QUEUED && $plan['created']) {
            if ($event->status !== 'processed') {
                $event->forceFill(['status' => 'processed', 'last_error' => null, 'processed_at' => now()])->save();
            }
            Audit::record('notification_resent', $event, ['event_type' => $event->event_type, 'message_id' => $plan['message_id']], admin: $admin);

            return ['ok' => true, 'message' => NotificationRule::labelFor($event->event_type).': WhatsApp message queued. It goes out within a minute.', 'message_id' => $plan['message_id']];
        }

        $reason = self::reasonText($plan['reason']) ?? 'No notification could be planned.';

        return ['ok' => false, 'message' => 'Not sent. '.$reason, 'message_id' => null];
    }

    /** "ignored: rule_disabled" -> rule_disabled */
    private static function noteReason(?string $note): ?string
    {
        if ($note === null || ! preg_match('/^(?:skipped|ignored): ([a-z_]+)$/', $note, $m)) {
            return null;
        }

        return $m[1];
    }
}
