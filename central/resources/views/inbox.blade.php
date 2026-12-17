{{-- T-17 inbox (FR-10, §9.4, ADR-010). No inline script or style (CSP): behaviour lives in /assets/app.js. --}}
@extends('layouts.app', ['active' => 'inbox', 'unreadTotal' => $unreadTotal])
@php
    $base = array_filter(['filter' => $filters['filter'] !== 'all' ? $filters['filter'] : null, 'installation' => $filters['installation'], 'q' => $filters['q'] !== '' ? $filters['q'] : null]);
    $tabs = ['all' => ['All', 'inbox'], 'unread' => ['Unread', 'unread'], 'read' => ['Read', 'check-circle'], 'unmatched' => ['Unmatched', 'link']];
@endphp
@section('title', 'Inbox')
@push('head')<script src="{{ asset('assets/app.js') }}" defer></script>@endpush
@section('body')
      data-page="inbox"
      data-poll-url="{{ route('dashboard.poll') }}"
      data-poll-cursor="{{ $pollCursor }}"
      data-poll-interval="{{ (int) config('wagw.dashboard.poll_interval_ms', 10000) }}"
      data-poll-hidden-interval="{{ (int) config('wagw.dashboard.poll_hidden_interval_ms', 60000) }}"
      data-poll-idle-ms="{{ (int) config('wagw.dashboard.poll_idle_pause_ms', 1800000) }}"
      data-filter="{{ $filters['filter'] }}"
      data-installation="{{ $filters['installation'] ?? '' }}"
      data-search="{{ $filters['q'] !== '' ? '1' : '0' }}"
      data-first-page="{{ $filters['cursor'] ? '0' : '1' }}"
@endsection
@section('content')
<div class="container-narrow inbox">
    <x-page-header title="Inbox" icon="inbox" eyebrow="Workspace">
        WhatsApp conversations with your WHMCS customers. New messages appear here automatically.
        <x-slot:meta>
            <span class="meta-chip {{ $unreadTotal > 0 ? 'is-blue' : '' }}"><x-icon name="unread" /> <strong>{{ $unreadTotal }}</strong> unread {{ $unreadTotal === 1 ? 'message' : 'messages' }}</span>
            <span class="meta-chip is-green"><span class="live-dot" aria-hidden="true"></span> Live updates on</span>
            @if ($filters['q'] !== '')<span class="meta-chip"><x-icon name="search" /> Results for “{{ $filters['q'] }}”</span>@endif
        </x-slot:meta>
    </x-page-header>

    @include('partials.alerts')
    @include('partials.flash')

    <div class="toolbar">
        <form method="GET" action="{{ route('inbox') }}" class="search" role="search">
            @if ($filters['filter'] !== 'all')<input type="hidden" name="filter" value="{{ $filters['filter'] }}">@endif
            @if ($filters['installation'])<input type="hidden" name="installation" value="{{ $filters['installation'] }}">@endif
            <label for="q" class="sr-only">Search by name, phone or message</label>
            <div class="input-icon">
                <x-icon name="search" />
                <input type="search" id="q" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="Search name, phone or message">
            </div>
            <button type="submit">Search</button>
        </form>

        <nav class="filters" aria-label="Filters">
            @foreach ($tabs as $key => [$label, $icon])
                <a href="{{ route('inbox', array_filter(['filter' => $key === 'all' ? null : $key, 'installation' => $filters['installation'], 'q' => $base['q'] ?? null])) }}"
                   class="chip" @if ($filters['filter'] === $key) aria-current="true" @endif data-filter-link="{{ $key }}"><x-icon :name="$icon" /> {{ $label }}</a>
            @endforeach
            <a href="{{ route('inbox', array_filter(['filter' => 'archived', 'installation' => $filters['installation']])) }}"
               class="chip" @if ($filters['filter'] === 'archived') aria-current="true" @endif data-filter-link="archived"><x-icon name="archive" /> Archived</a>
            @if (count($installations) > 0)<span class="chip-sep" aria-hidden="true"></span>@endif
            @foreach ($installations as $id => $name)
                <a href="{{ route('inbox', array_filter(['filter' => $base['filter'] ?? null, 'installation' => (int) $filters['installation'] === (int) $id ? null : $id, 'q' => $base['q'] ?? null])) }}"
                   class="chip chip-inst" @if ((int) $filters['installation'] === (int) $id) aria-current="true" @endif data-installation-link="{{ $id }}"><x-icon name="server" /> {{ $name }}</a>
            @endforeach
        </nav>
    </div>

    <p id="poll-state" class="poll-state" aria-live="polite"></p>

    <ul class="conv-list" id="conversation-list">
        @forelse ($conversations as $c)
            @php($row = $inbox->conversationRow($c, auth()->user()))
            <li class="conv @if ($row['unread_count'] > 0) is-unread @endif" data-id="{{ $row['id'] }}" data-last="{{ $row['last_message_at'] }}">
                <a href="{{ $row['url'] }}">
                    <span class="avatar" aria-hidden="true">{{ $inbox::initials($row['name']) }}</span>
                    <span class="conv-main">
                        <span class="conv-top">
                            <span class="conv-name">{{ $row['name'] }}</span>
                            <time class="conv-time" datetime="{{ $row['last_message_at'] }}">{{ $c->last_message_at?->format('Y-m-d H:i') }}</time>
                        </span>
                        <span class="conv-mid">
                            <span class="conv-phone muted">{{ $row['phone'] }}</span>
                            <span class="tag tag-inst">{{ $row['installation'] ?? ($row['match_status'] === 'unmatched' ? 'Unassigned' : 'Both installations') }}</span>
                            @if (in_array($row['match_status'], ['unmatched', 'ambiguous'], true))
                                <span class="tag tag-warn" data-match>{{ $row['match_status'] === 'ambiguous' ? 'Ambiguous' : 'Unmatched' }}</span>
                            @endif
                            @if ($row['opted_out'])<span class="tag tag-danger">Opted out</span>@endif
                        </span>
                        <span class="conv-bottom">
                            <span class="conv-preview">{{ $row['preview'] ?? '' }}</span>
                            <span class="badge conv-unread" @if ($row['unread_count'] === 0) hidden @endif>{{ $row['unread_count'] }}</span>
                        </span>
                    </span>
                </a>
            </li>
        @empty
            <li class="conv-empty" id="conversation-empty">
                <div class="empty"><x-icon name="inbox" />
                    <strong>No conversations match.</strong>
                    <span>{{ $filters['q'] !== '' || $filters['filter'] !== 'all' || $filters['installation'] ? 'Try another filter or clear the search.' : 'Customer messages will appear here.' }}</span>
                </div>
            </li>
        @endforelse
    </ul>

    @if ($nextCursor || $filters['cursor'])
        <p class="pager">
            @if ($filters['cursor'])<a class="btn btn-secondary" href="{{ route('inbox', $base) }}">Back to newest</a>@endif
            @if ($nextCursor)<a class="btn btn-secondary" href="{{ route('inbox', $base + ['cursor' => $nextCursor]) }}" rel="next" id="next-page">Older conversations <x-icon name="chevron-right" /></a>@endif
        </p>
    @endif
</div>
@endsection
