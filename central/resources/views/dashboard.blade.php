{{--
    Dashboard home (GET /): KPI tiles that open the matching filtered page, 14-day activity, 7-day notification
    outcome and the latest conversations. Figures come from DashboardStats, scoped to the admin's installations.
    Server-rendered SVG only: no inline script or style (CSP).
--}}
@extends('layouts.app', ['active' => 'dashboard'])
@section('title', 'Dashboard')
@php
    $k = $stats['kpis'];
    $o = $stats['outcomes'];
    $me = auth()->user();
    $hour = (int) now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    $pct = fn (?int $bp) => $bp === null ? '–' : intdiv($bp, 100).'.'.intdiv($bp % 100, 10).'%';
    $tiles = [
        ['Unread messages', $k['unread'], 'unread', route('inbox', ['filter' => 'unread']), $k['unread'] > 0 ? 'is-blue' : '', 'Waiting for a reply'],
        ['Open conversations', $k['open'], 'inbox', route('inbox'), '', 'Not archived'],
        ['Unmatched contacts', $k['unmatched'], 'link', route('inbox', ['filter' => 'unmatched']), $k['unmatched'] > 0 ? 'is-warn' : '', 'Not linked to a WHMCS client'],
        ['Incoming today', $k['inbound_today'], 'message', route('inbox'), '', 'Messages from customers'],
        ['Notifications', $k['notifications_7d'], 'bell', route('notifications'), '', 'Last 7 days'],
        ['Delivery rate', $pct($k['delivery_bp']), 'percent', route('notifications'), $k['delivery_bp'] !== null && $k['delivery_bp'] < 9000 ? 'is-warn' : '', 'Delivered or read, last 7 days'],
        ['Failed', $k['failed_7d'], 'x-circle', route('notifications', ['status' => 'failed']), $k['failed_7d'] > 0 ? 'is-bad' : 'is-ok', 'Notifications, last 7 days'],
        ['Active alerts', $k['alerts'], $k['alerts'] > 0 ? 'alert-triangle' : 'check-circle', route('monitoring'), $k['alerts'] > 0 ? 'is-bad' : 'is-ok', $k['alerts'] > 0 ? 'Open monitoring' : 'All systems normal'],
    ];
    $outcomeMeta = [
        'read' => ['Read', 'check-circle', 'o-read'],
        'delivered' => ['Delivered', 'check-circle', 'o-delivered'],
        'sent' => ['Sent, not yet delivered', 'send', 'o-sent'],
        'pending' => ['Waiting to send', 'clock', 'o-pending'],
        'failed' => ['Failed', 'x-circle', 'o-failed'],
        'skipped' => ['Skipped', 'info', 'o-skipped'],
    ];
    $oTotal = array_sum($o);
@endphp
@section('content')
<div class="container dashboard">
    <x-page-header title="Dashboard" icon="dashboard" eyebrow="{{ $greeting }}, {{ \Illuminate\Support\Str::before((string) $me->name, ' ') }}">
        WhatsApp activity across your WHMCS installations at a glance. Select a figure to open the matching list.
        <x-slot:actions>
            <a class="btn" href="{{ route('inbox') }}" data-loading><x-icon name="inbox" /> Open inbox</a>
        </x-slot:actions>
    </x-page-header>

    @include('partials.alerts')

    <section class="kpi-grid" aria-label="Key figures">
        @foreach ($tiles as [$label, $value, $icon, $href, $tone, $sub])
            <a class="kpi {{ $tone }}" href="{{ $href }}" data-loading>
                <span class="kpi-icon" aria-hidden="true"><x-icon :name="$icon" /></span>
                <span class="kpi-label">{{ $label }}</span>
                <span class="kpi-value">{{ $value }}</span>
                <span class="kpi-sub">{{ $sub }} <x-icon name="chevron-right" /></span>
            </a>
        @endforeach
    </section>

    <div class="dash-grid">
        <section class="card dash-activity" aria-labelledby="activity-h">
            <div class="card-body">
                <div class="section-head"><h2 id="activity-h"><x-icon name="bar-chart" /> Activity, last {{ count($stats['series']) }} days</h2></div>
                <x-chart-activity :days="$stats['series']" />
            </div>
        </section>

        <section class="card dash-outcomes" aria-labelledby="outcome-h">
            <div class="card-body">
                <div class="section-head"><h2 id="outcome-h"><x-icon name="bell" /> Notification outcome, last 7 days</h2></div>
                @if ($oTotal === 0)
                    <p class="muted">No notifications in the last 7 days.</p>
                @else
                    @php $acc = 0; @endphp
                    <svg class="outcome-bar" viewBox="0 0 1000 24" preserveAspectRatio="none" role="img" aria-label="{{ $oTotal }} notifications; the breakdown is listed below">
                        @foreach ($outcomeMeta as $key => [$label, $icon, $cls])
                            @if ($o[$key] > 0)
                                @php $w = $o[$key] / $oTotal * 1000; @endphp
                                <rect class="{{ $cls }}" x="{{ round($acc, 1) }}" y="0" width="{{ round(max(1, $w - 3), 1) }}" height="24"><title>{{ $label }}: {{ $o[$key] }}</title></rect>
                                @php $acc += $w; @endphp
                            @endif
                        @endforeach
                    </svg>
                    <ul class="outcome-list">
                        @foreach ($outcomeMeta as $key => [$label, $icon, $cls])
                            <li>
                                <span class="legend-swatch {{ $cls }}" aria-hidden="true"></span>
                                <a href="{{ route('notifications', $key === 'failed' ? ['status' => 'failed'] : []) }}" data-loading>{{ $label }}</a>
                                <span class="outcome-num">{{ $o[$key] }} <span class="muted">· {{ intdiv($o[$key] * 100, $oTotal) }}%</span></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    </div>

    <section class="card dash-recent" aria-labelledby="recent-h">
        <div class="card-body">
            <div class="section-head">
                <h2 id="recent-h"><x-icon name="inbox" /> Latest conversations</h2>
                <a class="btn btn-secondary btn-sm" href="{{ route('inbox') }}" data-loading>View all <x-icon name="chevron-right" /></a>
            </div>
            @if ($stats['recent'] === [])
                <p class="muted">No conversations yet. They appear here when customers message your WhatsApp number.</p>
            @else
                <ul class="recent-list">
                    @foreach ($stats['recent'] as $c)
                        <li>
                            <a href="{{ $c['url'] }}" class="recent-item{{ $c['unread_count'] > 0 ? ' is-unread' : '' }}" data-loading>
                                <span class="avatar avatar-sm" aria-hidden="true">{{ \App\Domain\Conversations\Inbox::initials($c['name']) }}</span>
                                <span class="recent-main">
                                    <span class="recent-top"><strong>{{ $c['name'] }}</strong>
                                        @if ($c['installation'])<span class="tag tag-inst">{{ $c['installation'] }}</span>@endif</span>
                                    <span class="recent-preview">{{ $c['preview'] ?? 'No messages yet' }}</span>
                                </span>
                                <span class="recent-meta">
                                    @if ($c['last_message_at'])<time datetime="{{ $c['last_message_at'] }}">{{ \Illuminate\Support\Carbon::parse($c['last_message_at'])->diffForHumans(short: true) }}</time>@endif
                                    @if ($c['unread_count'] > 0)<span class="badge" aria-label="{{ $c['unread_count'] }} unread">{{ $c['unread_count'] }}</span>@endif
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
</div>
@endsection
