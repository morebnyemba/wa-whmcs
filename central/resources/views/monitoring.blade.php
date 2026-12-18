@extends('layouts.app', ['active' => 'monitoring'])
@section('title', 'Monitoring')
@php($s = $snapshot)
@php($bp = fn ($v) => $v === null ? '–' : intdiv($v, 100).'.'.str_pad((string) ($v % 100), 2, '0', STR_PAD_LEFT).'%')
@php($ago = fn ($sec) => $sec === null ? 'never' : ($sec < 120 ? $sec.' s ago' : ($sec < 7200 ? intdiv($sec, 60).' min ago' : intdiv($sec, 3600).' h ago')))
@php($limit = $s['meta']['messaging_limit'])
@php($queueWaiting = array_sum(array_intersect_key($s['queue']['by_status'], array_flip(['queued', 'deferred', 'sending', 'unknown']))))
@section('content')
<div class="container">
    <x-page-header title="Monitoring" icon="activity" eyebrow="Workspace">
        Health of the background runner, the Meta connection and the WHMCS installations.
        @unless ($s['scope']['all']) Figures are limited to your installations. @endunless
        <x-slot:meta>
            <span class="meta-chip"><x-icon name="clock" /> Generated {{ $s['generated_at'] }}</span>
            <span class="meta-chip {{ empty($alerts) ? 'is-green' : 'is-orange' }}"><x-icon :name="empty($alerts) ? 'check-circle' : 'alert-triangle'" /> {{ empty($alerts) ? 'No active alerts' : count($alerts).' active '.(count($alerts) === 1 ? 'alert' : 'alerts') }}</span>
        </x-slot:meta>
        <x-slot:actions><a class="btn btn-secondary" href="{{ route('monitoring') }}"><x-icon name="refresh" /> Refresh</a></x-slot:actions>
    </x-page-header>

    @include('partials.alerts', ['alerts' => $alerts])
    @if (empty($alerts))
        <div class="notice" role="status"><x-icon name="check-circle" /><div>No active alerts.</div></div>
    @endif

    <div class="stats">
        <div class="stat {{ $s['runner']['stalled'] ? 'is-bad' : ($s['runner']['last_success_at'] ? 'is-ok' : 'is-warn') }}">
            <span class="stat-head"><x-icon name="clock" /> Background runner</span>
            <span class="stat-value">{{ $s['runner']['stalled'] ? 'Stalled' : ($s['runner']['last_success_at'] ? 'Running' : 'Not run yet') }}</span>
            <span class="stat-sub">Last success {{ $ago($s['runner']['last_success_age_s']) }}</span>
        </div>
        <div class="stat {{ $s['meta']['auth_failing'] ? 'is-bad' : ($s['meta']['paused_until'] ? 'is-warn' : 'is-ok') }}">
            <span class="stat-head"><x-icon name="key" /> Meta connection</span>
            <span class="stat-value">{{ $s['meta']['auth_failing'] ? 'Token failing' : ($s['meta']['paused_until'] ? 'Paused' : ($s['meta']['last_ok_at'] ? 'Connected' : 'Not used yet')) }}</span>
            <span class="stat-sub">Last OK {{ $s['meta']['last_ok_at'] ?? 'never' }}</span>
        </div>
        <div class="stat {{ $limit['limit'] > 0 && $limit['count'] * 100 >= $limit['limit'] * 80 ? 'is-warn' : 'is-ok' }}">
            <span class="stat-head"><x-icon name="gauge" /> Messaging limit (24 h)</span>
            <span class="stat-value">{{ $limit['count'] }} <span class="muted small">/ {{ $limit['limit'] }}</span></span>
            <meter min="0" max="{{ max(1, (int) $limit['limit']) }}" low="{{ (int) ($limit['limit'] * .8) }}" high="{{ (int) ($limit['limit'] * .95) }}" optimum="0" value="{{ $limit['count'] }}">{{ $limit['count'] }} of {{ $limit['limit'] }}</meter>
            <span class="stat-sub">Business-initiated recipients</span>
        </div>
        <div class="stat {{ $queueWaiting > 0 && ($s['queue']['oldest_queued_age_s'] ?? 0) > 900 ? 'is-warn' : 'is-ok' }}">
            <span class="stat-head"><x-icon name="layers" /> Outbound queue</span>
            <span class="stat-value">{{ $queueWaiting }}</span>
            <span class="stat-sub">Oldest waiting {{ $ago($s['queue']['oldest_queued_age_s']) }}</span>
        </div>
    </div>

    <section class="section">
        <div class="section-head"><h2><x-icon name="activity" /> Runner and Meta</h2></div>
        <div class="table-wrap">
            <table class="grid">
                <tbody>
                <tr><th>Runner last success</th>
                    <td>{{ $s['runner']['last_success_at'] ?? 'never' }} ({{ $ago($s['runner']['last_success_age_s']) }})
                        @if ($s['runner']['duration_ms'] !== null) · took {{ $s['runner']['duration_ms'] }} ms @endif
                        @if ($s['runner']['stalled']) <x-status value="stalled" /> @endif</td></tr>
                <tr><th>Runner last error</th>
                    <td>{{ $s['runner']['last_error_at'] ?? 'none' }}
                        @if ($s['runner']['last_error_stages']) (stages: {{ implode(', ', $s['runner']['last_error_stages']) }}) @endif</td></tr>
                <tr><th>Meta last OK</th><td>{{ $s['meta']['last_ok_at'] ?? 'never' }}</td></tr>
                <tr><th>Meta token</th>
                    <td>
                        @if ($s['meta']['auth_failing'])
                            <x-status value="failing" label="Failing" /> error {{ $s['meta']['token_error']['code'] ?? '?' }} {{ $s['meta']['token_error']['title'] ?? '' }} at {{ $s['meta']['token_error']['at'] ?? '?' }}
                        @else
                            <x-status value="ok" label="OK" />
                        @endif
                        @if ($s['meta']['paused_until']) · sending paused until {{ $s['meta']['paused_until'] }} @endif
                    </td></tr>
                <tr><th>Messaging limit (24 h)</th>
                    <td>{{ $limit['count'] }} / {{ $limit['limit'] }} business-initiated recipients
                        @if ($s['meta']['messaging_limit_hit_at']) · Meta limit error at {{ $s['meta']['messaging_limit_hit_at'] }} @endif</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2><x-icon name="server" /> Installations</h2></div>
        <div class="table-wrap">
            <table class="grid">
                <thead><tr><th>Installation</th><th>Status</th><th>Addon</th><th>Last heartbeat</th><th>Outbox backlog</th><th>Last event received</th></tr></thead>
                <tbody>
                @forelse ($s['installations'] as $inst)
                    <tr>
                        <td class="cell-strong">{{ $inst['name'] }}</td>
                        <td><x-status :value="$inst['status']" />@if ($inst['silent']) <x-status value="silent" />@endif</td>
                        <td>{{ $inst['addon_version'] ?? '–' }}</td>
                        <td>{{ $inst['last_heartbeat_at'] ?? 'never' }}<span class="cell-sub">{{ $ago($inst['heartbeat_age_s']) }}</span></td>
                        <td class="num">{{ $inst['outbox_backlog'] ?? '–' }}@if ($inst['backlog_alert']) <x-status value="backlog" />@endif</td>
                        <td>{{ $inst['last_event_received_at'] ?? 'never' }}</td>
                    </tr>
                @empty
                    <tr class="empty-row"><td colspan="6">No installations.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2><x-icon name="layers" /> Outbound queue</h2></div>
        <div class="table-wrap">
            <table class="grid">
                <thead><tr>@foreach ($s['queue']['by_status'] as $status => $n)<th>{{ ucfirst($status) }}</th>@endforeach<th>Oldest waiting</th></tr></thead>
                <tbody><tr>@foreach ($s['queue']['by_status'] as $status => $n)<td class="num">{{ $n }}</td>@endforeach
                    <td>{{ $s['queue']['oldest_queued_at'] ?? '–' }} ({{ $ago($s['queue']['oldest_queued_age_s']) }})</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><div><h2><x-icon name="send" /> Delivery</h2>
            <p>Messages accepted by Meta in the window, by where they are now. Accepted means Meta took the message; it is not delivered until the delivery receipt arrives.</p></div></div>
        <div class="table-wrap">
            <table class="grid">
                <thead><tr><th>Window</th><th>Accepted by Meta (total)</th><th>Accepted only</th><th>Delivered</th><th>Read</th><th>Failed after accept</th><th>Delivered rate</th><th>Read rate</th><th>Failed</th><th>Skipped</th></tr></thead>
                <tbody>
                @foreach ($s['delivery'] as $window => $d)
                    <tr data-window="{{ $window }}">
                        <td class="cell-strong">{{ $window }}</td>
                        <td>{{ $d['total_accepted'] }}</td>
                        <td data-metric="accepted">{{ $d['accepted'] }}</td>
                        <td data-metric="delivered">{{ $d['delivered'] }}</td>
                        <td data-metric="read">{{ $d['read'] }}</td>
                        <td>{{ $d['failed_after_accept'] }}</td>
                        <td>{{ $bp($d['delivered_rate_bp']) }}</td>
                        <td>{{ $bp($d['read_rate_bp']) }}</td>
                        <td>{{ $d['failed'] }}</td>
                        <td>{{ $d['skipped'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2><x-icon name="alert-triangle" /> Failures</h2></div>
        <div class="table-wrap">
            <table class="grid">
                <tbody>
                <tr><th>Last {{ $s['failures']['window_minutes'] }} min</th>
                    <td>{{ $s['failures']['failed'] }} failed of {{ $s['failures']['sends'] }} sends ({{ $bp($s['failures']['ratio_bp']) }})</td></tr>
                <tr><th>Meta errors (24 h) by class</th>
                    <td>@forelse ($s['errors_by_class'] as $class => $n)<span class="tag">{{ $class }}: {{ $n }}</span> @empty <span class="muted">none</span> @endforelse</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2><x-icon name="clock" /> Sends per hour (24 h)</h2></div>
        <div class="table-wrap">
            <table class="grid">
                <thead><tr><th>Hour</th><th>Accepted</th><th>Failed</th></tr></thead>
                <tbody>
                @php($hours = collect($s['sends_per_hour'])->reverse()->filter(fn ($r) => $r['accepted'] || $r['failed']))
                @forelse ($hours as $row)
                    <tr><td class="num">{{ $row['hour'] }}</td><td class="num">{{ $row['accepted'] }}</td><td class="num">{{ $row['failed'] }}</td></tr>
                @empty
                    <tr class="empty-row"><td colspan="3">No sends in the last 24 hours.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2><x-icon name="credit-card" /> Billing ({{ $s['billing']['month'] }})</h2></div>
        <div class="card card-body">
            <p data-billable="{{ $s['billing']['billable'] }}">Billable messages this month: <strong>{{ $s['billing']['billable'] }}</strong>
                @if ($s['billing']['by_category'])
                    ({{ collect($s['billing']['by_category'])->map(fn ($n, $c) => $c.': '.$n)->implode(', ') }})
                @endif
            </p>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2><x-icon name="inbox" /> Inbound and processing</h2></div>
        <div class="table-wrap">
            <table class="grid">
                <tbody>
                @if ($s['webhooks'] !== null)
                    <tr><th>Last webhook</th><td>{{ $s['webhooks']['last_received_at'] ?? 'never' }} · {{ $s['webhooks']['received_last_2h'] }} in the last 2 h</td></tr>
                    <tr><th>Webhook lag (1 h)</th><td>avg {{ $s['webhooks']['lag_avg_s'] ?? '–' }} s · max {{ $s['webhooks']['lag_max_s'] ?? '–' }} s · {{ $s['webhooks']['pending'] }} pending</td></tr>
                @endif
                <tr><th>WHMCS events</th><td>{{ $s['events']['pending'] }} pending · {{ $s['events']['dead'] }} dead</td></tr>
                @if ($s['unmatched_conversations'] !== null)
                    <tr><th>Unmatched conversations</th><td>{{ $s['unmatched_conversations'] }}</td></tr>
                @endif
                </tbody>
            </table>
        </div>
    </section>

    @if ($s['templates']['problems'])
        <section class="section">
            <div class="section-head"><h2><x-icon name="file-text" /> Templates needing attention</h2></div>
            <div class="table-wrap">
                <table class="grid">
                    <thead><tr><th>Template</th><th>Language</th><th>Status</th><th>Rules</th></tr></thead>
                    <tbody>
                    @foreach ($s['templates']['problems'] as $t)
                        <tr><td class="mono">{{ $t['name'] }}</td><td>{{ $t['language'] }}</td><td><x-status :value="$t['status']" :label="$t['status']" /></td><td>{{ $t['rules'] }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="section">
        <div class="section-head"><h2><x-icon name="x-circle" /> Dead letters</h2></div>
        <div class="table-wrap">
            <table class="grid">
                <thead><tr><th>Type</th><th>Id</th><th>What</th><th>Attempts</th><th>Last error</th><th>Received</th></tr></thead>
                <tbody>
                @forelse ($s['dead_letters'] as $d)
                    <tr><td>{{ $d['type'] }}</td><td class="num">{{ $d['id'] }}</td><td>{{ $d['label'] }}</td><td class="num">{{ $d['attempts'] }}</td><td>{{ $d['last_error'] ?? '–' }}</td><td>{{ $d['at'] }}</td></tr>
                @empty
                    <tr class="empty-row"><td colspan="6">None. Nothing is stuck.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
