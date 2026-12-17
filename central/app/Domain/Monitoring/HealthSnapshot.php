<?php

namespace App\Domain\Monitoring;

use App\Domain\Admin\Admin;
use App\Domain\Integrations\Installation;
use App\Domain\Notifications\MessagingLimitGuard;
use App\Domain\Outbound\OutboundSender;
use App\Domain\Webhooks\TemplateStatusHandler;
use App\Domain\WhatsApp\ErrorClassifier;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Health snapshot (ARCHITECTURE.md §9.3, FR-17): the figures behind /monitoring and the AlertEvaluator.
 *
 * Everything is computed from domain tables and system_status, with portable SQL (dates are compared as
 * 'Y-m-d H:i:s' strings, time arithmetic happens in PHP). Nothing here changes data.
 *
 * Scope: build(null) or an admin who can see every installation gives the global picture. Any other admin
 * gets installation-scoped figures (heartbeats, queue, delivery, failures, billing, dead WHMCS events of their
 * installations); facts that cannot be attributed to an installation (webhook deliveries, unmatched
 * conversations) are left out (null) for them. Shared, system-wide facts (runner, Meta token, messaging limit)
 * are shown to everyone.
 */
class HealthSnapshot
{
    public const RUNNER_STALE_MINUTES = 10;

    public const HEARTBEAT_SILENT_MINUTES = 30;

    public const BACKLOG_LIMIT = 500;

    public const BACKLOG_STALE_MINUTES = 60;

    public const FAILURE_WINDOW_MINUTES = 60;

    public const FAILURE_MIN_SENDS = 20;

    public const FAILURE_RATIO = 0.05;

    public const WEBHOOK_SILENCE_HOURS = 2;

    /** Sends younger than this are not expected to have produced a status webhook yet. */
    public const WEBHOOK_GRACE_MINUTES = 10;

    public const MESSAGING_LIMIT_RATIO = 0.9;

    public const TEMPLATE_ALERT_HOURS = 24;

    /** Template statuses that stop sending (§8.4, R-4). */
    public const BAD_TEMPLATE_STATUSES = ['PAUSED', 'DISABLED', 'REJECTED', 'PENDING_DELETION', 'DELETED'];

    public const QUEUE_STATUSES = ['queued', 'deferred', 'sending', 'unknown'];

    public const DEAD_LETTER_LIST = 20;

    private const LAG_SAMPLE = 1000;

    public function __construct(private readonly ErrorClassifier $classifier) {}

    /** The snapshot for $admin (null = global, for the AlertEvaluator). */
    public static function current(?Admin $admin = null): array
    {
        return app(self::class)->build($admin);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(?Admin $admin = null): array
    {
        $ids = $this->scope($admin);
        $now = Carbon::now();

        return [
            'generated_at' => $now->toIso8601String(),
            'scope' => ['all' => $ids === null, 'installation_ids' => $ids],
            'runner' => $this->runner($now),
            'meta' => $this->meta(),
            'installations' => $this->installations($ids, $now),
            'queue' => $this->queue($ids, $now),
            'delivery' => [
                '24h' => $this->delivery($ids, $now->copy()->subDay()),
                '7d' => $this->delivery($ids, $now->copy()->subDays(7)),
            ],
            'sends_per_hour' => $this->sendsPerHour($ids, $now),
            'failures' => $this->failures($ids, $now),
            'errors_by_class' => $this->errorsByClass($ids, $now),
            'webhooks' => $ids === null ? $this->webhooks($now) : null,
            'events' => $this->events($ids),
            'dead_letters' => $this->deadLetters($ids),
            'unmatched_conversations' => $ids === null
                ? DB::table('conversations')->whereIn('match_status', ['unmatched', 'ambiguous'])->count()
                : null,
            'billing' => $this->billing($ids, $now),
            'templates' => $this->templates($now),
        ];
    }

    /** null = every installation; otherwise the admin's visible installation ids. */
    private function scope(?Admin $admin): ?array
    {
        if ($admin === null || $admin->canSeeAllInstallations()) {
            return null;
        }

        return $admin->visibleInstallationIds();
    }

    private function scoped(Builder $query, ?array $ids, string $column = 'installation_id'): Builder
    {
        if ($ids === null) {
            return $query;
        }

        return $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn($column, $ids);
    }

    private static function ts(Carbon $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }

    private static function status(string $key): ?array
    {
        $value = SystemStatus::query()->find($key)?->value;

        return is_array($value) ? $value : null;
    }

    private static function parse(mixed $at): ?Carbon
    {
        if (! is_string($at) || $at === '') {
            return null;
        }
        try {
            return Carbon::parse($at);
        } catch (Throwable) {
            return null;
        }
    }

    private static function age(?Carbon $at, Carbon $now): ?int
    {
        return $at === null ? null : max(0, (int) $at->diffInSeconds($now, true));
    }

    // ---- sections ----------------------------------------------------------------------------------------

    private function runner(Carbon $now): array
    {
        $success = self::status('runner.last_success');
        $error = self::status('runner.last_error');
        $successAt = self::parse($success['at'] ?? null);
        $errorAt = self::parse($error['at'] ?? null);

        return [
            'last_success_at' => $successAt?->toIso8601String(),
            'last_success_age_s' => self::age($successAt, $now),
            'duration_ms' => isset($success['duration_ms']) ? (int) $success['duration_ms'] : null,
            'last_error_at' => $errorAt?->toIso8601String(),
            'last_error_stages' => array_keys((array) ($error['errors'] ?? [])),
            'stalled' => $successAt === null || $successAt->lt($now->copy()->subMinutes(self::RUNNER_STALE_MINUTES)),
        ];
    }

    private function meta(): array
    {
        $lastOk = self::status('meta.last_ok');
        $tokenError = self::status(OutboundSender::TOKEN_ERROR_KEY);
        $paused = self::status(OutboundSender::PAUSE_KEY);
        $limitHit = self::status('meta.messaging_limit_hit');

        $lastOkAt = self::parse($lastOk['at'] ?? null);
        $tokenErrorAt = self::parse($tokenError['at'] ?? null);
        $pausedUntil = self::parse($paused['until'] ?? null);

        $guard = new MessagingLimitGuard;
        $guard->refresh();

        return [
            'last_ok_at' => $lastOkAt?->toIso8601String(),
            'token_error' => $tokenError === null ? null : [
                'at' => $tokenErrorAt?->toIso8601String(),
                'code' => $tokenError['code'] ?? null,
                'title' => $tokenError['title'] ?? null,
            ],
            // An auth error counts until a later send (or wagw:doctor) proves the token works again.
            'auth_failing' => $tokenErrorAt !== null && ($lastOkAt === null || $lastOkAt->lte($tokenErrorAt)),
            'paused_until' => $pausedUntil !== null && $pausedUntil->isFuture() ? $pausedUntil->toIso8601String() : null,
            'messaging_limit' => $guard->usage(),
            'messaging_limit_hit_at' => self::parse($limitHit['at'] ?? null)?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function installations(?array $ids, Carbon $now): array
    {
        $query = Installation::query()->orderBy('id');
        if ($ids !== null) {
            $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn('id', $ids);
        }

        $lastEvents = DB::table('whmcs_events')->groupBy('installation_id')
            ->select('installation_id', DB::raw('MAX(received_at) AS last_received'))
            ->pluck('last_received', 'installation_id');

        $silentBefore = $now->copy()->subMinutes(self::HEARTBEAT_SILENT_MINUTES);
        $staleBefore = $now->copy()->subMinutes(self::BACKLOG_STALE_MINUTES);

        return $query->get()->map(function (Installation $inst) use ($now, $lastEvents, $silentBefore, $staleBefore) {
            $heartbeat = $inst->last_heartbeat_at;
            $lastEvent = self::parse($lastEvents[$inst->id] ?? null);
            $backlog = $inst->outbox_backlog;
            $active = $inst->isActive();

            // A never-seen installation counts as silent once it is older than the silence threshold.
            $silent = $active && ($heartbeat === null
                ? $inst->created_at !== null && $inst->created_at->lt($silentBefore)
                : $heartbeat->lt($silentBefore));

            // The heartbeat reports the backlog size only. "Oldest pending above 1 h" is inferred: a backlog
            // is waiting and no event from this installation has reached us for an hour.
            $stale = $backlog !== null && $backlog > 0
                && ($lastEvent === null || $lastEvent->lt($staleBefore))
                && $inst->created_at !== null && $inst->created_at->lt($staleBefore);

            return [
                'id' => (int) $inst->id,
                'name' => (string) $inst->name,
                'status' => (string) $inst->status,
                'addon_version' => $inst->addon_version,
                'last_heartbeat_at' => $heartbeat?->toIso8601String(),
                'heartbeat_age_s' => self::age($heartbeat, $now),
                'silent' => $silent,
                'outbox_backlog' => $backlog,
                'last_event_received_at' => $lastEvent?->toIso8601String(),
                'backlog_alert' => $active && $backlog !== null && ($backlog > self::BACKLOG_LIMIT || $stale),
            ];
        })->values()->all();
    }

    private function outbound(?array $ids): Builder
    {
        return $this->scoped(DB::table('messages')->where('direction', 'out'), $ids);
    }

    private function queue(?array $ids, Carbon $now): array
    {
        $counts = $this->outbound($ids)->whereIn('status', self::QUEUE_STATUSES)
            ->groupBy('status')->select('status', DB::raw('COUNT(*) AS n'))->pluck('n', 'status');

        $oldest = self::parse($this->outbound($ids)->whereIn('status', ['queued', 'deferred'])->min('created_at'));
        $byStatus = [];
        foreach (self::QUEUE_STATUSES as $status) {
            $byStatus[$status] = (int) ($counts[$status] ?? 0);
        }

        return [
            'by_status' => $byStatus,
            'total' => array_sum($byStatus),
            'oldest_queued_at' => $oldest?->toIso8601String(),
            'oldest_queued_age_s' => self::age($oldest, $now),
        ];
    }

    /**
     * Messages Meta accepted since $since, split by where they are NOW: accepted only (no delivery receipt),
     * delivered, read, or failed after acceptance. An API 200 is never counted as delivered.
     */
    private function delivery(?array $ids, Carbon $since): array
    {
        $counts = $this->outbound($ids)->where('accepted_at', '>=', self::ts($since))
            ->groupBy('status')->select('status', DB::raw('COUNT(*) AS n'))->pluck('n', 'status');

        $accepted = (int) ($counts['accepted'] ?? 0);
        $delivered = (int) ($counts['delivered'] ?? 0);
        $read = (int) ($counts['read'] ?? 0);
        $failedAfter = (int) ($counts['failed'] ?? 0);
        $total = (int) $counts->sum();

        return [
            'total_accepted' => $total,
            'accepted' => $accepted,
            'delivered' => $delivered,
            'read' => $read,
            'failed_after_accept' => $failedAfter,
            'failed' => $this->outbound($ids)->where('status', 'failed')->where('failed_at', '>=', self::ts($since))->count(),
            'skipped' => $this->outbound($ids)->where('status', 'skipped')->where('created_at', '>=', self::ts($since))->count(),
            // Rates in basis points (integers: no floats in the payload).
            'delivered_rate_bp' => $total > 0 ? intdiv(($delivered + $read) * 10000, $total) : null,
            'read_rate_bp' => $total > 0 ? intdiv($read * 10000, $total) : null,
        ];
    }

    /** @return list<array{hour: string, accepted: int, failed: int}> */
    private function sendsPerHour(?array $ids, Carbon $now): array
    {
        $start = $now->copy()->subHours(23)->startOfHour();
        $buckets = [];
        for ($h = $start->copy(); $h->lte($now); $h->addHour()) {
            $buckets[$h->format('Y-m-d H:00')] = ['hour' => $h->format('Y-m-d H:00'), 'accepted' => 0, 'failed' => 0];
        }

        foreach (['accepted' => 'accepted_at', 'failed' => 'failed_at'] as $outcome => $column) {
            $query = $this->outbound($ids)->where($column, '>=', self::ts($start));
            if ($outcome === 'failed') {
                $query->where('status', 'failed');
            }
            foreach ($query->pluck($column) as $at) {
                $key = self::parse($at)?->format('Y-m-d H:00');
                if ($key !== null && isset($buckets[$key])) {
                    $buckets[$key][$outcome]++;
                }
            }
        }

        return array_values($buckets);
    }

    /** Sends that reached an outcome in the last hour: accepted by Meta or failed. */
    private function failures(?array $ids, Carbon $now): array
    {
        $since = self::ts($now->copy()->subMinutes(self::FAILURE_WINDOW_MINUTES));
        $sends = $this->outbound($ids)->where(fn (Builder $q) => $q->where('accepted_at', '>=', $since)
            ->orWhere(fn (Builder $w) => $w->where('status', 'failed')->where('failed_at', '>=', $since)))->count();
        $failed = $this->outbound($ids)->where('status', 'failed')->where('failed_at', '>=', $since)->count();

        return [
            'window_minutes' => self::FAILURE_WINDOW_MINUTES,
            'sends' => $sends,
            'failed' => $failed,
            'ratio_bp' => $sends > 0 ? intdiv($failed * 10000, $sends) : 0,
            'spike' => $sends >= self::FAILURE_MIN_SENDS && $failed * 10000 > (int) round(self::FAILURE_RATIO * 10000) * $sends,
        ];
    }

    /** Meta error counts by §8.4 class over 24 h, from failed, deferred and unknown messages. */
    private function errorsByClass(?array $ids, Carbon $now): array
    {
        $rows = $this->outbound($ids)->whereNotNull('error_code')
            ->whereIn('status', ['failed', 'deferred', 'unknown'])
            ->where('updated_at', '>=', self::ts($now->copy()->subDay()))
            ->groupBy('error_code')->select('error_code', DB::raw('COUNT(*) AS n'))->get();

        $classes = array_fill_keys([ErrorClassifier::CLASS_RETRYABLE, ErrorClassifier::CLASS_MESSAGING_LIMIT,
            ErrorClassifier::CLASS_AUTH, ErrorClassifier::CLASS_TERMINAL], 0);
        foreach ($rows as $row) {
            $class = $this->classifier->classifyCode((int) $row->error_code);
            $classes[$class] = ($classes[$class] ?? 0) + (int) $row->n;
        }

        return $classes;
    }

    private function webhooks(Carbon $now): array
    {
        $silenceSince = $now->copy()->subHours(self::WEBHOOK_SILENCE_HOURS);
        $lag = DB::table('webhook_events')->where('status', 'processed')
            ->where('processed_at', '>=', self::ts($now->copy()->subHour()))
            ->orderByDesc('id')->limit(self::LAG_SAMPLE)->get(['received_at', 'processed_at']);

        $lags = [];
        foreach ($lag as $row) {
            $received = self::parse($row->received_at);
            $processed = self::parse($row->processed_at);
            if ($received !== null && $processed !== null) {
                $lags[] = max(0, $processed->getTimestamp() - $received->getTimestamp());
            }
        }

        $receivedRecent = DB::table('webhook_events')->where('received_at', '>=', self::ts($silenceSince))->count();
        $acceptedSettled = DB::table('messages')->where('direction', 'out')
            ->where('accepted_at', '>=', self::ts($silenceSince))
            ->where('accepted_at', '<=', self::ts($now->copy()->subMinutes(self::WEBHOOK_GRACE_MINUTES)))
            ->count();

        return [
            'last_received_at' => self::parse(DB::table('webhook_events')->max('received_at'))?->toIso8601String(),
            'received_last_2h' => $receivedRecent,
            'accepted_last_2h' => $acceptedSettled,
            'pending' => DB::table('webhook_events')->whereIn('status', ['received', 'processing', 'failed'])->count(),
            'dead' => DB::table('webhook_events')->where('status', 'dead')->count(),
            'lag_avg_s' => $lags === [] ? null : intdiv(array_sum($lags), count($lags)),
            'lag_max_s' => $lags === [] ? null : max($lags),
            'silent' => $acceptedSettled > 0 && $receivedRecent === 0,
        ];
    }

    private function events(?array $ids): array
    {
        $counts = $this->scoped(DB::table('whmcs_events'), $ids)
            ->whereIn('status', ['received', 'processing', 'failed', 'dead'])
            ->groupBy('status')->select('status', DB::raw('COUNT(*) AS n'))->pluck('n', 'status');

        return [
            'pending' => (int) ($counts['received'] ?? 0) + (int) ($counts['processing'] ?? 0) + (int) ($counts['failed'] ?? 0),
            'dead' => (int) ($counts['dead'] ?? 0),
            // Every installation with a dead event (not only the listed ones), for alert visibility.
            'dead_installation_ids' => $this->scoped(DB::table('whmcs_events'), $ids)->where('status', 'dead')
                ->distinct()->orderBy('installation_id')->pluck('installation_id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    /** @return list<array{type: string, id: int, installation_id: ?int, label: string, attempts: int, last_error: ?string, at: ?string}> */
    private function deadLetters(?array $ids): array
    {
        $names = Installation::query()->pluck('name', 'id');
        $list = [];

        $events = $this->scoped(DB::table('whmcs_events'), $ids)->where('status', 'dead')
            ->orderByDesc('id')->limit(self::DEAD_LETTER_LIST)
            ->get(['id', 'installation_id', 'event_type', 'attempts', 'last_error', 'received_at']);
        foreach ($events as $row) {
            $list[] = [
                'type' => 'event',
                'id' => (int) $row->id,
                'installation_id' => (int) $row->installation_id,
                'label' => ($names[$row->installation_id] ?? '#'.$row->installation_id).' · '.$row->event_type,
                'attempts' => (int) $row->attempts,
                'last_error' => $row->last_error,
                'at' => self::parse($row->received_at)?->toIso8601String(),
            ];
        }

        if ($ids === null) {
            $hooks = DB::table('webhook_events')->where('status', 'dead')->orderByDesc('id')->limit(self::DEAD_LETTER_LIST)
                ->get(['id', 'phone_number_id', 'attempts', 'last_error', 'received_at']);
            foreach ($hooks as $row) {
                $list[] = [
                    'type' => 'webhook',
                    'id' => (int) $row->id,
                    'installation_id' => null,
                    'label' => 'Meta webhook'.($row->phone_number_id ? ' · number '.$row->phone_number_id : ''),
                    'attempts' => (int) $row->attempts,
                    'last_error' => $row->last_error,
                    'at' => self::parse($row->received_at)?->toIso8601String(),
                ];
            }
        }

        return $list;
    }

    /**
     * Billable conversations/messages this calendar month (R-10): distinct wamids with a status webhook that
     * carried pricing.billable = true, split by pricing category.
     */
    private function billing(?array $ids, Carbon $now): array
    {
        $start = $now->copy()->startOfMonth();
        $query = DB::table('message_status_events as e')
            ->where('e.billable', true)
            ->where('e.occurred_at', '>=', self::ts($start))
            ->where('e.occurred_at', '<', self::ts($start->copy()->addMonth()));
        if ($ids !== null) {
            $query->join('messages as m', 'm.id', '=', 'e.message_id');
            $this->scoped($query, $ids, 'm.installation_id');
        }

        $rows = $query->select('e.wamid', 'e.pricing_category')->get();
        $byWamid = [];
        foreach ($rows as $row) {
            $byWamid[$row->wamid] ??= $row->pricing_category ?? 'unknown';
        }
        $byCategory = [];
        foreach ($byWamid as $category) {
            $byCategory[$category] = ($byCategory[$category] ?? 0) + 1;
        }
        ksort($byCategory);

        return ['month' => $start->format('Y-m'), 'billable' => count($byWamid), 'by_category' => $byCategory];
    }

    private function templates(Carbon $now): array
    {
        $last = self::status(TemplateStatusHandler::ALERT_KEY);
        $lastAt = self::parse($last['at'] ?? null);

        $problems = DB::table('message_templates as t')
            ->join('notification_rules as r', 'r.template_id', '=', 't.id')
            ->whereIn('t.meta_status', self::BAD_TEMPLATE_STATUSES)
            ->select('t.id', 't.name', 't.language', 't.meta_status', DB::raw('COUNT(r.id) AS rules'))
            ->groupBy('t.id', 't.name', 't.language', 't.meta_status')
            ->orderBy('t.name')->get()
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => $row->name, 'language' => $row->language,
                'status' => $row->meta_status, 'rules' => (int) $row->rules])
            ->values()->all();

        $recent = $lastAt !== null && $lastAt->gte($now->copy()->subHours(self::TEMPLATE_ALERT_HOURS));

        return [
            'last_alert' => $last === null ? null : [
                'at' => $lastAt?->toIso8601String(),
                'name' => $last['name'] ?? null,
                'language' => $last['language'] ?? null,
                'status' => $last['status'] ?? null,
                'rules_disabled' => (int) ($last['rules_disabled'] ?? 0),
            ],
            'recent_alert' => $recent,
            'problems' => $problems,
        ];
    }
}
