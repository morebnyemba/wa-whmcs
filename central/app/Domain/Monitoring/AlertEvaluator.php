<?php

namespace App\Domain\Monitoring;

use App\Domain\Admin\Admin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Evaluates the §9.3 alerts from a global HealthSnapshot and emails ops (WAGW_ALERT_EMAIL) through the host
 * mail, at most once an hour per alert. Per-installation alerts (silent, outbox backlog) are keyed per
 * installation, so a second installation going silent is not hidden by the first.
 *
 * run() is called by `wagw:alerts` (scheduled every five minutes, separate from wagw:run so that a stalled
 * runner can still be reported). It stores the active alerts in system_status 'alerts.active' for the banner
 * shown on every dashboard page (banner()) and the last email time per alert key in 'alerts.sent'.
 *
 * Alert texts carry installation names, counts and Meta error codes only: no phone numbers, emails or bodies.
 */
class AlertEvaluator
{
    public const DEDUPE_MINUTES = 60;

    public const ACTIVE_KEY = 'alerts.active';

    public const SENT_KEY = 'alerts.sent';

    public const SEVERITY_PAGE = 'page';

    public const SEVERITY_WARN = 'warn';

    /** alert type => [title, severity, runbook] (§9.3). */
    public const ALERTS = [
        'runner_stalled' => ['Runner stalled', self::SEVERITY_PAGE,
            'Check the cPanel cron entry and storage/logs; run `php artisan wagw:run -v` manually.'],
        'installation_silent' => ['Installation silent', self::SEVERITY_PAGE,
            'Check the addon cron on that WHMCS; use Test Connection on the addon page.'],
        'meta_auth_failure' => ['Meta auth failure', self::SEVERITY_PAGE,
            'Regenerate the system-user token, update .env, run `php artisan wagw:doctor`.'],
        'failure_spike' => ['Failure spike', self::SEVERITY_WARN,
            'Open /notifications filtered by failed; check template status.'],
        'template_paused' => ['Template paused or disabled', self::SEVERITY_WARN,
            'Rules using it are auto-disabled; fix it in WhatsApp Manager, then re-enable the rule.'],
        'messaging_limit' => ['Messaging limit', self::SEVERITY_WARN,
            'Check the tier in WhatsApp Manager; low-priority messages are deferred.'],
        'webhook_silence' => ['Webhook silence', self::SEVERITY_PAGE,
            'Check the Meta app webhook subscription and the URL; check the signature secret.'],
        'dead_letters' => ['Dead letters', self::SEVERITY_WARN,
            'Inspect last_error on /monitoring; fix the cause; requeue (wagw:replay for WHMCS events).'],
        'outbox_backlog' => ['Outbox backlog', self::SEVERITY_WARN,
            'Is the central app reachable from that WHMCS? Look for signature errors in the addon log.'],
    ];

    public function __construct(private readonly HealthSnapshot $snapshot) {}

    /**
     * The alerts that are active now.
     *
     * @param  array<string, mixed>|null  $snapshot  a global HealthSnapshot::build(null); built when omitted
     * @return list<array{key: string, type: string, title: string, severity: string, detail: string, runbook: string, installation_ids: list<int>}>
     */
    public function evaluate(?array $snapshot = null): array
    {
        $s = $snapshot ?? $this->snapshot->build(null);
        $alerts = [];

        $runner = $s['runner'];
        if ($runner['stalled']) {
            $alerts[] = $this->alert('runner_stalled', $runner['last_success_at'] === null
                ? 'The runner has never completed a run.'
                : sprintf('Last successful run %s (%d min ago).', $runner['last_success_at'], intdiv((int) $runner['last_success_age_s'], 60)));
        }

        foreach ($s['installations'] as $inst) {
            if ($inst['silent']) {
                $alerts[] = $this->alert('installation_silent', $inst['last_heartbeat_at'] === null
                    ? "{$inst['name']}: no heartbeat received yet."
                    : sprintf('%s: last heartbeat %s (%d min ago).', $inst['name'], $inst['last_heartbeat_at'], intdiv((int) $inst['heartbeat_age_s'], 60)),
                    [$inst['id']], 'installation_silent:'.$inst['id']);
            }
            if ($inst['backlog_alert']) {
                $alerts[] = $this->alert('outbox_backlog', sprintf('%s: %d event(s) pending in the addon outbox; last event received %s.',
                    $inst['name'], (int) $inst['outbox_backlog'], $inst['last_event_received_at'] ?? 'never'),
                    [$inst['id']], 'outbox_backlog:'.$inst['id']);
            }
        }

        $meta = $s['meta'];
        if ($meta['auth_failing']) {
            $alerts[] = $this->alert('meta_auth_failure', sprintf('Meta error %s (%s) at %s; sending %s.',
                $meta['token_error']['code'] ?? '?', $meta['token_error']['title'] ?? 'auth', $meta['token_error']['at'] ?? '?',
                $meta['paused_until'] !== null ? 'paused until '.$meta['paused_until'] : 'resumes after the pause'));
        }

        $failures = $s['failures'];
        if ($failures['spike']) {
            $alerts[] = $this->alert('failure_spike', sprintf('%d of %d sends failed in the last %d min (%s%%).',
                $failures['failed'], $failures['sends'], $failures['window_minutes'], self::percent($failures['ratio_bp'])));
        }

        $templates = $s['templates'];
        if ($templates['recent_alert'] || $templates['problems'] !== []) {
            $parts = array_map(fn ($t) => "{$t['name']} ({$t['language']}) is {$t['status']}, used by {$t['rules']} rule(s)", $templates['problems']);
            if ($templates['recent_alert'] && $templates['last_alert'] !== null) {
                $last = $templates['last_alert'];
                $parts[] = "last change: {$last['name']} ({$last['language']}) -> {$last['status']} at {$last['at']}, {$last['rules_disabled']} rule(s) disabled";
            }
            $alerts[] = $this->alert('template_paused', ucfirst(implode('; ', $parts)).'.');
        }

        $limit = $meta['messaging_limit'];
        $limitHitAt = $meta['messaging_limit_hit_at'] !== null ? Carbon::parse($meta['messaging_limit_hit_at']) : null;
        $recentHit = $limitHitAt !== null && $limitHitAt->gte(Carbon::now()->subHour());
        if ($limit['count'] * 10 > $limit['limit'] * 9 || $recentHit) {
            $alerts[] = $this->alert('messaging_limit', sprintf('%d of %d business-initiated recipients used in 24 h.%s',
                $limit['count'], $limit['limit'], $recentHit ? ' Meta returned a messaging-limit error at '.$meta['messaging_limit_hit_at'].'.' : ''));
        }

        $webhooks = $s['webhooks'];
        if ($webhooks !== null && $webhooks['silent']) {
            $alerts[] = $this->alert('webhook_silence', sprintf('%d send(s) accepted in the last %d h but no webhook received; last webhook %s.',
                $webhooks['accepted_last_2h'], HealthSnapshot::WEBHOOK_SILENCE_HOURS, $webhooks['last_received_at'] ?? 'never'));
        }

        $deadEvents = (int) $s['events']['dead'];
        $deadHooks = (int) ($webhooks['dead'] ?? 0);
        if ($deadEvents + $deadHooks > 0) {
            $alerts[] = $this->alert('dead_letters', sprintf('%d dead WHMCS event(s), %d dead webhook delivery(ies).', $deadEvents, $deadHooks),
                $s['events']['dead_installation_ids'] ?? []);
        }

        return $alerts;
    }

    /**
     * Evaluates, stores the active list for the banner and emails every active alert not emailed within the
     * last hour.
     *
     * @return array{active: list<array<string, mixed>>, emailed: list<string>, suppressed: list<string>, failed: list<string>}
     */
    public function run(): array
    {
        $now = Carbon::now();
        $active = $this->evaluate();
        SystemStatus::put(self::ACTIVE_KEY, ['at' => $now->toIso8601String(), 'alerts' => $active]);

        $sent = SystemStatus::query()->find(self::SENT_KEY)?->value ?? [];
        $sent = is_array($sent) ? $sent : [];
        $recipient = trim((string) config('wagw.alerts.email', ''));
        $result = ['active' => $active, 'emailed' => [], 'suppressed' => [], 'failed' => []];

        foreach ($active as $alert) {
            $last = isset($sent[$alert['key']]) && is_string($sent[$alert['key']]) ? Carbon::parse($sent[$alert['key']]) : null;
            if ($last !== null && $last->gt($now->copy()->subMinutes(self::DEDUPE_MINUTES))) {
                $result['suppressed'][] = $alert['key'];

                continue;
            }
            if ($recipient === '') {
                $result['failed'][] = $alert['key'];

                continue;
            }

            try {
                Mail::raw($this->body($alert), function ($message) use ($recipient, $alert): void {
                    $message->to($recipient)->subject(sprintf('[%s][%s] %s', config('app.name'), strtoupper($alert['severity']), $alert['title']));
                });
                $sent[$alert['key']] = $now->toIso8601String();
                $result['emailed'][] = $alert['key'];
            } catch (Throwable $e) {
                $result['failed'][] = $alert['key'];
                Log::error('wagw.alerts.mail_failed', ['alert' => $alert['key'], 'error' => $e::class]);
            }
        }

        if ($recipient === '' && $result['failed'] !== []) {
            Log::warning('wagw.alerts.no_recipient', ['alerts' => $result['failed']]);
        }

        // Forget keys that have not fired for a day, so the map does not grow without bound.
        $sent = array_filter($sent, fn ($at) => is_string($at) && Carbon::parse($at)->gt($now->copy()->subDay()));
        SystemStatus::put(self::SENT_KEY, $sent);

        foreach ($active as $alert) {
            Log::warning('wagw.alert', ['alert' => $alert['key'], 'severity' => $alert['severity']]);
        }

        return $result;
    }

    /**
     * Active alerts for the dashboard banner, as stored by the last run(). Admins who cannot see every
     * installation only get system-wide alerts and alerts about installations they can see.
     *
     * @return list<array<string, mixed>>
     */
    public static function banner(?Admin $admin): array
    {
        if ($admin === null || ! $admin->isActive()) {
            return [];
        }
        $stored = SystemStatus::query()->find(self::ACTIVE_KEY)?->value;
        $alerts = is_array($stored['alerts'] ?? null) ? $stored['alerts'] : [];

        return self::visibleTo($admin, $alerts);
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @return list<array<string, mixed>>
     */
    public static function visibleTo(Admin $admin, array $alerts): array
    {
        if ($admin->canSeeAllInstallations()) {
            return array_values($alerts);
        }
        $visible = $admin->visibleInstallationIds();

        return array_values(array_filter($alerts, function ($alert) use ($visible) {
            $ids = (array) ($alert['installation_ids'] ?? []);
            // Installation-bound alerts. Dead webhook deliveries cannot be attributed to an installation, so a
            // dead_letters alert reaches a scoped admin only when one of their installations has dead events.
            if (in_array($alert['type'] ?? null, ['installation_silent', 'outbox_backlog', 'dead_letters'], true)) {
                return array_intersect($ids, $visible) !== [];
            }

            return $ids === [] || array_intersect($ids, $visible) !== [];
        }));
    }

    /** @param list<int> $installationIds */
    private function alert(string $type, string $detail, array $installationIds = [], ?string $key = null): array
    {
        [$title, $severity, $runbook] = self::ALERTS[$type];

        return [
            'key' => $key ?? $type,
            'type' => $type,
            'title' => $title,
            'severity' => $severity,
            'detail' => $detail,
            'runbook' => $runbook,
            'installation_ids' => array_values(array_map('intval', $installationIds)),
        ];
    }

    private function body(array $alert): string
    {
        return implode("\n", [
            "{$alert['title']} ({$alert['severity']})",
            '',
            $alert['detail'],
            '',
            'Runbook: '.$alert['runbook'],
            'Monitoring: '.url('/monitoring'),
            '',
            'This alert is sent at most once an hour while the condition lasts.',
        ]);
    }

    private static function percent(int $basisPoints): string
    {
        return intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT);
    }
}
