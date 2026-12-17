{{-- T-17 conversation view (FR-11, FR-13). T-18 composer (FR-11, FR-14); T-19 adds the customer panel. No inline script or style (CSP).
     Wide screens show three panes: the inbox list (partials.conv-list-pane), the chat and the customer panel. --}}
@extends('layouts.app', ['active' => 'inbox', 'unreadTotal' => $unreadTotal])
@section('title', $inbox::displayName($conversation))
@push('head')
    <script src="{{ asset('assets/app.js') }}" defer></script>
    <script src="{{ asset('assets/customer-panel.js') }}" defer></script>
@endpush
@section('body')
      data-page="conversation"
      data-conversation-id="{{ $conversation->id }}"
      data-live="{{ request()->has('before') ? '0' : '1' }}"
      data-last-message-id="{{ $lastMessageId }}"
      data-poll-url="{{ route('dashboard.poll') }}"
      data-poll-cursor="{{ $pollCursor }}"
      data-poll-interval="{{ (int) config('wagw.dashboard.poll_interval_ms', 10000) }}"
      data-poll-hidden-interval="{{ (int) config('wagw.dashboard.poll_hidden_interval_ms', 60000) }}"
      data-poll-idle-ms="{{ (int) config('wagw.dashboard.poll_idle_pause_ms', 1800000) }}"
      data-filter="{{ $filters['filter'] }}"
      data-installation="{{ $filters['installation'] ?? '' }}"
      data-search="{{ $filters['q'] !== '' ? '1' : '0' }}"
      data-first-page="1"
@endsection
@section('content')
@php $name = $inbox::displayName($conversation); @endphp
@include('partials.alerts')
@include('partials.flash')
<div class="workspace workspace-conversation">
    @include('partials.conv-list-pane', ['activeId' => (int) $conversation->id])

    <section class="pane pane-chat conversation" aria-label="Conversation with {{ $name }}">
        <header class="conv-header">
            <a href="{{ route('inbox', $inbox::listQueryString($filters)) }}" class="btn btn-ghost btn-icon back-btn" title="Back to inbox"><x-icon name="arrow-left" label="Back to inbox" /></a>
            <div class="conv-ident">
                <span class="avatar" aria-hidden="true">{{ $inbox::initials($name) }}</span>
                <div class="conv-title">
                    <h2>{{ $name }}</h2>
                    <span class="conv-subline">
                        <span class="muted">{{ $inbox::phone($conversation) }}</span>
                        <span class="tag tag-inst"><x-icon name="server" /> {{ $conversation->installation?->name ?? ($conversation->match_status === 'unmatched' ? 'Unassigned' : 'Both installations') }}</span>
                        <x-status :value="$conversation->match_status" id="match-status" :label="ucfirst($conversation->match_status)" />
                        @if ($conversation->opted_out_at)<x-status value="opted out" label="Opted out" />@endif
                        @if ($conversation->archived_at)<span class="tag"><x-icon name="archive" /> Archived</span>@endif
                    </span>
                </div>
            </div>
            <div class="conv-actions" aria-label="Conversation actions">
                <form method="POST" action="{{ route('conversations.state', $conversation->id) }}" class="inline">
                    @csrf
                    <input type="hidden" name="state" value="unread">
                    <button type="submit" class="ghost btn-icon" title="Mark unread"><x-icon name="unread" label="Mark unread" /></button>
                </form>
                <form method="POST" action="{{ route('conversations.state', $conversation->id) }}" class="inline">
                    @csrf
                    <input type="hidden" name="state" value="{{ $conversation->archived_at ? 'unarchive' : 'archive' }}">
                    <button type="submit" class="ghost btn-icon" title="{{ $conversation->archived_at ? 'Unarchive' : 'Archive' }}"><x-icon name="archive" :label="$conversation->archived_at ? 'Unarchive' : 'Archive'" /></button>
                </form>
                <a href="#customer" class="btn btn-ghost btn-icon customer-jump" title="Customer information"><x-icon name="user" label="Customer information" /></a>
                <button type="button" class="ghost btn-icon" data-focus-toggle hidden title="Full screen" aria-pressed="false"><x-icon name="maximize" label="Full screen" /></button>
            </div>
        </header>

        <div class="chat">
            <div id="window" class="window {{ $window['open'] ? 'is-open' : 'is-closed' }}" role="status"
                 data-open="{{ $window['open'] ? '1' : '0' }}"
                 data-expires-at="{{ $window['expires_at'] ?? '' }}"
                 data-seconds-left="{{ $window['seconds_left'] }}">
                @if ($window['open'])
                    <span>Customer service window open: closes in
                    <span class="countdown" id="window-countdown">{{ sprintf('%02d:%02d:%02d', intdiv($window['seconds_left'], 3600), intdiv($window['seconds_left'] % 3600, 60), $window['seconds_left'] % 60) }}</span>.
                    Free-form replies are allowed.</span>
                @else
                    <span>Customer service window closed{{ $window['expires_at'] ? '' : ' (the customer has not written yet)' }}. Only approved templates can be sent.</span>
                @endif
            </div>

            <div class="thread-wrap">
                @if ($olderCursor || request()->has('before'))
                    <p class="pager">
                        @if ($olderCursor)<a class="btn btn-secondary btn-sm" href="{{ route('conversations.show', ['conversation' => $conversation->id, 'before' => $olderCursor]) }}" rel="prev">Older messages</a>@endif
                        @if (request()->has('before'))<a class="btn btn-secondary btn-sm" href="{{ route('conversations.show', $conversation->id) }}">Back to latest</a>@endif
                    </p>
                @endif

                <ol class="thread" id="thread">
                    @forelse ($messages as $m)
                        @php $row = $inbox->messageRow($m); @endphp
                        <li class="msg msg-{{ $row['direction'] }}" data-id="{{ $row['id'] }}">
                            @if ($row['body'] !== null && $row['body'] !== '')
                                <div class="msg-body">{!! $inbox::whatsappHtml($row['body']) !!}</div>
                            @elseif ($row['type'] !== 'text')
                                <div class="msg-body muted">[{{ $row['type'] }}]</div>
                            @endif
                            @foreach ($row['media'] as $media)
                                <div class="msg-media">
                                    @if ($media['url'])
                                        <a href="{{ $media['url'] }}" target="_blank" rel="noopener"><x-icon name="paperclip" /> {{ $media['mime_type'] ?? 'Attachment' }}</a>
                                    @else
                                        <span class="muted"><x-icon name="paperclip" /> Attachment {{ $media['status'] }}</span>
                                    @endif
                                </div>
                            @endforeach
                            <div class="msg-meta">
                                @if ($m->kind === 'notification')<span class="msg-kind">Notification</span>@endif
                                <time datetime="{{ $row['created_at'] }}">{{ $m->created_at?->format('Y-m-d H:i') }}</time>
                                @if ($row['direction'] === 'out')
                                    <span class="tick" data-tick="{{ $row['tick'] }}" data-status="{{ $row['status'] }}" title="{{ $row['label'] }}"><span class="sr-only">{{ $row['label'] }}</span></span>
                                @endif
                                @if ($row['error_title'])<span class="msg-error">{{ $row['error_title'] }}</span>@endif
                            </div>
                        </li>
                    @empty
                        <li class="muted" id="thread-empty">No messages yet.</li>
                    @endforelse
                </ol>
            </div>

            {{-- T-18 composer: free text and media only while the window is open (CSS hides them otherwise, the server
                 rejects them with 422 window_closed anyway); approved templates at any time. app.js posts the forms as JSON. --}}
            @inject('replies', 'App\Domain\Conversations\ReplyService')
            <section id="composer" class="composer" data-window-open="{{ $window['open'] ? '1' : '0' }}" aria-label="Reply">
                <p id="composer-status" class="composer-status" role="status" aria-live="polite"></p>
                @if ($conversation->opted_out_at)
                    <div class="callout callout-warning"><x-icon name="alert-triangle" /><div>This customer opted out of WhatsApp messages. Nothing can be sent.</div></div>
                @else
                    <form class="reply-text" method="POST" action="{{ route('conversations.reply', $conversation->id) }}" data-reply>
                        @csrf
                        <input type="hidden" name="type" value="text">
                        <label for="reply-text" class="sr-only">Message</label>
                        <textarea id="reply-text" name="text" rows="2" maxlength="{{ $replies::TEXT_MAX }}" required placeholder="Type a reply…">{{ old('type') === 'text' ? old('text') : '' }}</textarea>
                        <button type="submit" title="Send"><x-icon name="send" /> <span class="hide-sm">Send</span></button>
                    </form>
                    <p class="reply-closed-note"><x-icon name="clock" /> <span>The customer service window is closed, so free-form messages cannot be sent. Choose an approved template below.</span></p>

                    @if ($replies::mediaEnabled())
                        <form class="reply-media" method="POST" action="{{ route('conversations.reply', $conversation->id) }}" enctype="multipart/form-data" data-reply>
                            @csrf
                            <input type="hidden" name="type" value="media">
                            <label for="reply-file"><x-icon name="paperclip" /> Image (JPEG, PNG) or PDF</label>
                            <input id="reply-file" type="file" name="file" accept="image/jpeg,image/png,application/pdf" required>
                            <label for="reply-caption" class="sr-only">Caption</label>
                            <input id="reply-caption" type="text" name="caption" maxlength="{{ $replies::CAPTION_MAX }}" placeholder="Caption (optional)">
                            <button type="submit" class="secondary">Send file</button>
                        </form>
                    @endif

                    @php $templates = $replies->templates($conversation); @endphp
                    <details class="templates" id="template-picker"{{ $window['open'] ? '' : ' open' }}>
                        <summary><x-icon name="file-text" /> Send a template ({{ count($templates) }})</summary>
                        @forelse ($templates as $tpl)
                            <details class="tpl">
                                <summary>{{ $tpl['name'] }} <span class="muted">{{ $tpl['language'] }} &middot; {{ strtolower($tpl['category']) }}</span></summary>
                                <form method="POST" action="{{ route('conversations.reply', $conversation->id) }}" data-reply>
                                    @csrf
                                    <input type="hidden" name="type" value="template">
                                    <input type="hidden" name="template_id" value="{{ $tpl['id'] }}">
                                    <p class="tpl-body">{{ $tpl['body'] }}</p>
                                    @foreach ($tpl['params'] as $param)
                                        <label for="tpl-{{ $tpl['id'] }}-{{ $loop->index }}">{{ $param['label'] }}</label>
                                        <input id="tpl-{{ $tpl['id'] }}-{{ $loop->index }}" type="text" name="params[{{ $param['field'] }}]" maxlength="{{ $replies::PARAM_MAX }}" required>
                                    @endforeach
                                    <button type="submit"><x-icon name="send" /> Send template</button>
                                </form>
                            </details>
                        @empty
                            <p class="muted">No approved templates are synced for this number.</p>
                        @endforelse
                    </details>
                @endif
            </section>
        </div>
    </section>

    <aside id="customer" class="pane pane-aside conv-aside" aria-label="Customer">
        <a href="#close-customer" class="btn btn-ghost btn-icon aside-close" title="Close customer information"><x-icon name="x-circle" label="Close customer information" /></a>
            {{-- T-19: customer information panel, loaded by /assets/customer-panel.js (the link is the no-JS fallback). --}}
            <details id="customer-panel" class="customer-panel" open data-url="{{ route('conversations.customer', $conversation->id) }}">
                <summary><x-icon name="user" /> Customer information</summary>
                <div class="cp-toolbar"><button type="button" class="secondary btn-sm" data-panel-refresh hidden><x-icon name="refresh" /> Refresh</button></div>
                <div data-panel-content aria-live="polite"><p><a href="{{ route('conversations.customer', $conversation->id) }}">Show customer information</a></p></div>
            </details>
        </aside>
</div>
@endsection
