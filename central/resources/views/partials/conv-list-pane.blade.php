{{--
    Conversation list pane, shared by the inbox and the conversation view (beside the open chat on wide screens).
    Needs: $conversations, $filters, $installations, $nextCursor, $inbox, $unreadTotal; optional $activeId.
    The list keeps id="conversation-list" so app.js live-updates it on both pages. No inline script or style.
--}}
@php
    $activeId ??= null;
    $keep = $inbox::listQueryString($filters);
    $tabs = ['all' => ['All', 'inbox'], 'unread' => ['Unread', 'unread'], 'unmatched' => ['Unmatched', 'link'], 'read' => ['Read', 'check-circle'], 'archived' => ['Archived', 'archive']];
    $suffix = $keep === [] ? '' : '?'.http_build_query($keep);
@endphp
<section class="pane pane-list" aria-label="Conversations">
    <header class="pane-head">
        <div class="pane-title">
            <h1>Inbox</h1>
            <span class="pane-sub"><span class="live-dot" aria-hidden="true"></span> <span><span data-unread-total data-count="{{ $unreadTotal }}" class="count-plain">{{ $unreadTotal }}</span> unread</span></span>
        </div>
        <div class="pane-actions">
            <button type="button" class="ghost btn-icon" data-focus-toggle hidden title="Full screen" aria-pressed="false">
                <x-icon name="maximize" label="Full screen" />
            </button>
        </div>
    </header>

    <form method="GET" action="{{ route('inbox') }}" class="pane-search" role="search">
        @if ($filters['filter'] !== 'all')<input type="hidden" name="filter" value="{{ $filters['filter'] }}">@endif
        @if ($filters['installation'])<input type="hidden" name="installation" value="{{ $filters['installation'] }}">@endif
        <label for="q" class="sr-only">Search by name, phone or message</label>
        <div class="input-icon">
            <x-icon name="search" />
            <input type="search" id="q" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="Search name, phone or message">
        </div>
    </form>

    <nav class="filters pane-filters" aria-label="Filters">
        @foreach ($tabs as $key => [$label, $icon])
            <a href="{{ route('inbox', array_filter(['filter' => $key === 'all' ? null : $key, 'installation' => $filters['installation'], 'q' => $key === 'archived' ? null : ($keep['q'] ?? null)])) }}"
               class="chip" @if ($filters['filter'] === $key) aria-current="true" @endif data-filter-link="{{ $key }}"><x-icon :name="$icon" /> {{ $label }}</a>
        @endforeach
        @if (count($installations) > 0)
            <span class="chip-sep" aria-hidden="true"></span>
            @foreach ($installations as $id => $name)
                <a href="{{ route('inbox', array_filter(['filter' => $keep['filter'] ?? null, 'installation' => (int) $filters['installation'] === (int) $id ? null : $id, 'q' => $keep['q'] ?? null])) }}"
                   class="chip chip-inst" @if ((int) $filters['installation'] === (int) $id) aria-current="true" @endif data-installation-link="{{ $id }}"><x-icon name="server" /> {{ $name }}</a>
            @endforeach
        @endif
    </nav>
    @if ($filters['q'] !== '')
        <p class="pane-note"><x-icon name="search" /> Results for “{{ $filters['q'] }}” · <a href="{{ route('inbox', array_filter(['filter' => $keep['filter'] ?? null, 'installation' => $filters['installation']])) }}">Clear</a></p>
    @endif

    <p id="poll-state" class="poll-state" aria-live="polite"></p>

    <ul class="conv-list" id="conversation-list">
        @forelse ($conversations as $c)
            @php $row = $inbox->conversationRow($c, auth()->user()); @endphp
            <li class="conv @if ($row['unread_count'] > 0) is-unread @endif" data-id="{{ $row['id'] }}" data-last="{{ $row['last_message_at'] }}">
                <a href="{{ $row['url'].$suffix }}" @if ($activeId === $row['id']) aria-current="page" @endif>
                    <span class="avatar" aria-hidden="true">{{ $inbox::initials($row['name']) }}</span>
                    <span class="conv-main">
                        <span class="conv-top">
                            <span class="conv-name">{{ $row['name'] }}</span>
                            <time class="conv-time" datetime="{{ $row['last_message_at'] }}">{{ $c->last_message_at === null ? '' : ($c->last_message_at->isToday() ? $c->last_message_at->format('H:i') : ($c->last_message_at->isYesterday() ? 'Yesterday' : $c->last_message_at->format($c->last_message_at->isCurrentYear() ? 'j M' : 'j M Y'))) }}</time>
                        </span>
                        <span class="conv-bottom">
                            <span class="conv-preview">{{ $row['preview'] ?? '' }}</span>
                            <span class="badge conv-unread" @if ($row['unread_count'] === 0) hidden @endif>{{ $row['unread_count'] }}</span>
                        </span>
                        <span class="conv-mid">
                            <span class="conv-phone muted">{{ $row['phone'] }}</span>
                            <span class="tag tag-inst">{{ $row['installation'] ?? ($row['match_status'] === 'unmatched' ? 'Unassigned' : 'Both installations') }}</span>
                            @if (in_array($row['match_status'], ['unmatched', 'ambiguous'], true))
                                <span class="tag tag-warn" data-match>{{ $row['match_status'] === 'ambiguous' ? 'Ambiguous' : 'Unmatched' }}</span>
                            @endif
                            @if ($row['opted_out'])<span class="tag tag-danger">Opted out</span>@endif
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
        <p class="pager pane-pager">
            @if ($filters['cursor'])<a class="btn btn-secondary btn-sm" href="{{ route('inbox', $keep) }}">Newest</a>@endif
            @if ($nextCursor)<a class="btn btn-secondary btn-sm" href="{{ route('inbox', $keep + ['cursor' => $nextCursor]) }}" rel="next" id="next-page">Older <x-icon name="chevron-right" /></a>@endif
        </p>
    @endif
</section>
