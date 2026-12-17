<?php

namespace App\Domain\Monitoring;

use App\Domain\Admin\Admin;
use App\Domain\Admin\ConversationPolicy;
use App\Domain\Conversations\Conversation;
use App\Domain\Conversations\Inbox;
use App\Domain\Conversations\Message;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Figures for the dashboard home: KPI tiles, a 14-day activity series and the 7-day notification outcome.
 * Every count goes through the same scopes as the inbox and notification history, so an agent only sees
 * figures for installations they may see (Admin::visibleInstallationIds / ConversationPolicy, §14).
 */
class DashboardStats
{
    public const DAYS = 14;

    public const OUTCOME_DAYS = 7;

    /** Notification statuses grouped into what the outcome bar shows, in display order. */
    public const OUTCOMES = [
        'read' => ['read'],
        'delivered' => ['delivered'],
        'sent' => ['accepted'],
        'pending' => ['queued', 'deferred', 'sending', 'unknown'],
        'failed' => ['failed'],
        'skipped' => ['skipped'],
    ];

    public function __construct(
        private readonly Inbox $inbox,
        private readonly NotificationHistory $history,
    ) {}

    /** @return array<string, mixed> */
    public function build(Admin $admin, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $today = $now->copy()->startOfDay();
        $weekAgo = $now->copy()->subDays(self::OUTCOME_DAYS);

        $outcomes = $this->outcomes($admin, $weekAgo);
        $finished = $outcomes['read'] + $outcomes['delivered'] + $outcomes['sent'] + $outcomes['failed'];
        $reached = $outcomes['read'] + $outcomes['delivered'];

        return [
            'kpis' => [
                'unread' => $this->inbox->unreadTotal($admin),
                'open' => $this->inbox->listQuery($admin, ['filter' => 'all'])->count(),
                'unmatched' => $this->inbox->listQuery($admin, ['filter' => 'unmatched'])->count(),
                'inbound_today' => $this->inbound($admin)->where('messages.created_at', '>=', $today)->count(),
                'notifications_7d' => array_sum($outcomes),
                'failed_7d' => $outcomes['failed'],
                // Basis points (integer), so no floats reach the view; null when nothing has finished yet.
                'delivery_bp' => $finished > 0 ? intdiv($reached * 10000, $finished) : null,
                'alerts' => count(AlertEvaluator::banner($admin)),
            ],
            'series' => $this->series($admin, $now),
            'outcomes' => $outcomes,
            'recent' => $this->inbox->listQuery($admin, ['filter' => 'all'])
                ->orderByDesc('conversations.last_message_at')->orderByDesc('conversations.id')
                ->limit(5)->get()
                ->map(fn (Conversation $c) => $this->inbox->conversationRow($c, $admin))->all(),
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * One row per day, oldest first: incoming messages, notifications and replies sent.
     *
     * @return list<array{date: string, label: string, in: int, notification: int, reply: int}>
     */
    private function series(Admin $admin, Carbon $now): array
    {
        $start = $now->copy()->startOfDay()->subDays(self::DAYS - 1);
        $days = [];
        for ($d = $start->copy(); $d->lte($now); $d->addDay()) {
            $days[$d->toDateString()] = ['date' => $d->toDateString(), 'label' => $d->format('j M'), 'in' => 0, 'notification' => 0, 'reply' => 0];
        }

        $in = $this->inbound($admin)->where('messages.created_at', '>=', $start)
            ->selectRaw('DATE(messages.created_at) as d, COUNT(*) as n')->groupBy('d')->pluck('n', 'd');
        foreach ($in as $date => $n) {
            if (isset($days[$date])) {
                $days[$date]['in'] = (int) $n;
            }
        }

        $out = $this->history->visible($admin)->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, kind, COUNT(*) as n')->groupBy('d', 'kind')->get();
        foreach ($out as $row) {
            if (isset($days[$row->d]) && in_array($row->kind, ['notification', 'reply'], true)) {
                $days[$row->d][$row->kind] = (int) $row->n;
            }
        }

        return array_values($days);
    }

    /** @return array<string, int> notifications created since $since, grouped by OUTCOMES */
    private function outcomes(Admin $admin, Carbon $since): array
    {
        $byStatus = $this->history->visible($admin)->where('kind', 'notification')->where('created_at', '>=', $since)
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        $out = [];
        foreach (self::OUTCOMES as $key => $statuses) {
            $out[$key] = (int) collect($statuses)->sum(fn (string $s) => (int) ($byStatus[$s] ?? 0));
        }

        return $out;
    }

    /** Incoming messages the admin may read: their conversation is visible and the message is too (Q-11). */
    private function inbound(Admin $admin): Builder
    {
        $query = Message::query()->where('messages.direction', 'in')
            ->whereHas('conversation', fn (Builder $c) => ConversationPolicy::scopeVisible($c, $admin));

        return ConversationPolicy::scopeVisibleMessages($query, $admin);
    }
}
