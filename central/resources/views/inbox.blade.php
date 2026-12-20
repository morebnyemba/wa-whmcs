{{-- T-17 inbox (FR-10, §9.4, ADR-010): list pane plus, on wide screens, a placeholder for the chat.
     No inline script or style (CSP): behaviour lives in /assets/app.js (live updates, full-screen mode). --}}
@extends('layouts.app', ['active' => 'inbox', 'unreadTotal' => $unreadTotal])
@section('title', 'Inbox')
@push('head')<script src="{{ \App\Support\Asset::url('assets/app.js') }}" defer></script>@endpush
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
@include('partials.alerts')
@include('partials.flash')
<div class="workspace workspace-inbox">
    @include('partials.conv-list-pane')

    <section class="pane pane-chat pane-placeholder" aria-label="No conversation selected">
        <div class="empty">
            <span class="empty-art" aria-hidden="true"><x-icon name="message" /></span>
            <strong>Select a conversation</strong>
            <span>Pick a chat on the left to read it and reply. New messages appear in the list automatically.</span>
            @if ($unreadTotal > 0)
                <a class="btn btn-secondary btn-sm" href="{{ route('inbox', ['filter' => 'unread']) }}"><x-icon name="unread" /> Show {{ $unreadTotal }} unread</a>
            @endif
        </div>
    </section>
</div>
@endsection
