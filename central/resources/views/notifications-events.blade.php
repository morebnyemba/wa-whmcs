{{-- 0.2.12: every WHMCS event the dashboard received and what happened to it, with Send now / Resend. --}}
@extends('layouts.app', ['active' => 'notifications'])
@section('title', 'WHMCS events')
@section('content')
<div class="container">
    <x-page-header title="Notifications" icon="bell" eyebrow="Workspace">
        Every event your WHMCS sites sent, and whether it became a WhatsApp message. When one was not sent, the reason is shown: fix it (for example switch the rule on), then use Send now.
        <x-slot:meta>
            <span class="meta-chip is-blue"><x-icon name="zap" /> <strong>{{ $events->total() }}</strong> {{ $events->total() === 1 ? 'event' : 'events' }}</span>
        </x-slot:meta>
    </x-page-header>

    @include('partials.alerts')
    @include('partials.flash')

    <nav class="filters contact-tabs" aria-label="Notification views">
        <a class="chip" href="{{ route('notifications') }}"><x-icon name="send" /> Messages</a>
        <a class="chip" href="{{ route('notifications.events') }}" aria-current="true"><x-icon name="zap" /> WHMCS events</a>
    </nav>

    <form method="GET" action="{{ route('notifications.events') }}" class="filter-bar" aria-label="Filter events">
        <label>Show
            <select name="outcome">
                <option value="all" @selected($filters['outcome'] === 'all')>All events</option>
                <option value="not_sent" @selected($filters['outcome'] === 'not_sent')>Not sent</option>
                <option value="sent" @selected($filters['outcome'] === 'sent')>Sent</option>
            </select>
        </label>
        <label>Event
            <select name="type">
                <option value="">All types</option>
                @foreach ($types as $type)
                    <option value="{{ $type }}" @selected($filters['type'] === $type)>{{ \App\Domain\Notifications\NotificationRule::labelFor($type) }}</option>
                @endforeach
            </select>
        </label>
        @if ($installations->count() > 1)
            <label>Installation
                <select name="installation">
                    <option value="">All visible</option>
                    @foreach ($installations as $id => $name)
                        <option value="{{ $id }}" @selected((int) $filters['installation'] === (int) $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit"><x-icon name="filter" /> Filter</button>
    </form>

    <div class="table-wrap">
        <table class="grid table-rich">
            <thead>
            <tr><th>Event</th><th>Client</th><th>Installation</th><th>Received</th><th>WhatsApp</th></tr>
            </thead>
            <tbody>
            @forelse ($events as $event)
                @php($c = (array) ($event->payload['client'] ?? []))
                <tr>
                    <td><span class="cell-strong">{{ \App\Domain\Notifications\NotificationRule::labelFor($event->event_type) }}</span><span class="cell-sub mono">{{ $event->event_type }} · #{{ $event->id }}</span></td>
                    <td><span class="cell-strong">{{ trim(($c['first_name'] ?? '').' '.($c['last_name'] ?? '')) ?: 'Client' }}</span><span class="cell-sub">#{{ $c['id'] ?? '?' }}</span></td>
                    <td>{{ $event->installation?->name }}</td>
                    <td class="nowrap"><time datetime="{{ $event->received_at?->toIso8601String() }}">{{ $event->received_at?->format('Y-m-d H:i') }}</time></td>
                    <td>@include('partials.event-outcome', ['event' => $event])</td>
                </tr>
            @empty
                <tr class="empty-row"><td colspan="5"><div class="empty"><x-icon name="zap" /><strong>No events match.</strong><span>Events appear here as soon as the WHMCS addon sends them.</span></div></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if ($events->lastPage() > 1)
        <nav class="pager" aria-label="Pages">
            @if ($events->previousPageUrl())<a class="btn btn-secondary btn-sm" href="{{ $events->previousPageUrl() }}" rel="prev">Previous</a>@endif
            <span class="muted small">Page {{ $events->currentPage() }} of {{ $events->lastPage() }}</span>
            @if ($events->nextPageUrl())<a class="btn btn-secondary btn-sm" href="{{ $events->nextPageUrl() }}" rel="next">Next</a>@endif
        </nav>
    @endif
</div>
@endsection
