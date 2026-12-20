@extends('layouts.app', ['active' => 'notifications'])
@section('title', 'Notifications')
@section('content')
<div class="container">
    <x-page-header title="Notifications" icon="bell" eyebrow="Workspace">
        Every WhatsApp message sent to customers, with its delivery progress. Failed and deferred messages can be retried.
        <x-slot:meta>
            <span class="meta-chip is-blue"><x-icon name="send" /> <strong>{{ $messages->total() }}</strong> {{ $messages->total() === 1 ? 'message' : 'messages' }}</span>
            @if ($filters['status'])<span class="meta-chip"><x-icon name="filter" /> Status: {{ $filters['status'] }}</span>@endif
            @if ($filters['installation'])<span class="meta-chip"><x-icon name="server" /> {{ $installations[$filters['installation']] ?? 'Installation' }}</span>@endif
        </x-slot:meta>
    </x-page-header>

    @include('partials.alerts')
    @include('partials.flash')

    <nav class="filters contact-tabs" aria-label="Notification views">
        <a class="chip" href="{{ route('notifications') }}" aria-current="true"><x-icon name="send" /> Messages</a>
        <a class="chip" href="{{ route('notifications.events') }}"><x-icon name="zap" /> WHMCS events</a>
    </nav>

    <form method="GET" action="{{ route('notifications') }}" class="filter-bar" aria-label="Filter messages">
        <label>Status
            <select name="status">
                <option value="">All</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ ucfirst($status) }}</option>
                @endforeach
            </select>
        </label>
        <label>Kind
            <select name="kind">
                <option value="notification" @selected($filters['kind'] === 'notification')>Notifications</option>
                <option value="reply" @selected($filters['kind'] === 'reply')>Replies</option>
                <option value="all" @selected($filters['kind'] === 'all')>All outbound</option>
            </select>
        </label>
        <label>Installation
            <select name="installation">
                <option value="">All visible</option>
                @foreach ($installations as $id => $name)
                    <option value="{{ $id }}" @selected((int) $filters['installation'] === (int) $id)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit"><x-icon name="filter" /> Filter</button>
    </form>

    <div class="table-wrap">
        <table class="grid table-rich">
            <thead>
            <tr><th>Message</th><th>Recipient</th><th>Status</th><th>Delivery</th><th>Attempts</th><th>Created</th><th><span class="sr-only">Actions</span></th></tr>
            </thead>
            <tbody>
            @forelse ($messages as $m)
                @php($waId = (string) ($m->conversation?->waContact?->wa_id ?? ''))
                @php($eventType = $m->whmcsEvent?->event_type)
                @php($template = $templates[$m->template_id] ?? ($m->type === 'template' ? null : $m->type))
                <tr data-message="{{ $m->id }}">
                    <td>
                        <span class="cell-strong">{{ $eventType ? \App\Domain\Notifications\NotificationRule::labelFor($eventType) : ucfirst($m->kind) }}</span>
                        <span class="cell-sub"><span class="mono">{{ $eventType ?? $m->kind }}</span>@if ($template) · <span class="mono">{{ $template }}</span>@endif · #{{ $m->id }}</span>
                    </td>
                    <td class="nowrap">
                        <span class="num">{{ $waId !== '' ? '•••'.substr($waId, -4) : '–' }}</span>
                        <span class="cell-sub">{{ $installations[$m->installation_id] ?? ($m->installation_id ? '#'.$m->installation_id : 'Shared') }}</span>
                    </td>
                    <td>
                        <x-status :value="$m->status" />
                        @if ($m->skip_reason)<span class="cell-sub">{{ str_replace('_', ' ', $m->skip_reason) }}</span>@endif
                        @if ($m->error_code !== null || $m->error_title)<span class="cell-sub msg-error">{{ $m->error_code }} {{ $m->error_title }}</span>@endif
                    </td>
                    <td>
                        <ol class="steps" aria-label="Delivery progress">
                            @foreach (['Accepted' => $m->accepted_at, 'Delivered' => $m->delivered_at, 'Read' => $m->read_at] as $step => $at)
                                <li class="{{ $at ? 'is-done' : '' }}" title="{{ $step }}{{ $at ? ': '.$at : ': not yet' }}"><span class="sr-only">{{ $step }} {{ $at ?? 'not yet' }}</span></li>
                            @endforeach
                        </ol>
                        <span class="cell-sub">{{ $m->read_at ? 'Read' : ($m->delivered_at ? 'Delivered' : ($m->accepted_at ? 'Accepted by Meta' : 'Not sent')) }}</span>
                    </td>
                    <td class="num">{{ $m->attempts }}</td>
                    <td class="nowrap small num">{{ $m->created_at?->format('Y-m-d') }}<span class="cell-sub">{{ $m->created_at?->format('H:i') }}</span></td>
                    <td>
                        @if ($retryable[$m->id] ?? false)
                            <form method="POST" action="{{ route('notifications.retry', $m->id) }}">
                                @csrf
                                <button type="submit" class="secondary btn-sm"><x-icon name="rotate" /> Retry</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr class="empty-row"><td colspan="7"><div class="empty"><x-icon name="bell" /><strong>No messages match.</strong><span>Change the filters to see more.</span></div></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <nav class="pager" aria-label="Pages">
        @if ($messages->previousPageUrl())<a class="btn btn-secondary btn-sm" href="{{ $messages->previousPageUrl() }}" rel="prev">Previous</a>@endif
        <span class="muted small">Page {{ $messages->currentPage() }} of {{ $messages->lastPage() }} ({{ $messages->total() }} messages)</span>
        @if ($messages->nextPageUrl())<a class="btn btn-secondary btn-sm" href="{{ $messages->nextPageUrl() }}" rel="next">Next</a>@endif
    </nav>
</div>
@endsection
