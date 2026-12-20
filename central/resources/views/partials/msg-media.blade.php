{{-- One attachment in the thread (0.2.7). $media is MediaPresenter::row(). app.js builds the same markup for live updates (buildMedia). --}}
<div class="msg-media media-{{ $media['kind'] }}" data-media-id="{{ $media['id'] }}" data-media-status="{{ $media['status'] }}">
    @if ($media['url'])
        @switch($media['kind'])
            @case('image')
                <a href="{{ $media['url'] }}" target="_blank" rel="noopener" class="media-image" title="Open full size">
                    <img src="{{ $media['url'] }}" alt="{{ ucfirst($media['label']) }}" loading="lazy" decoding="async">
                </a>
                @break
            @case('audio')
                <audio controls preload="metadata" src="{{ $media['url'] }}" aria-label="{{ ucfirst($media['label']) }}"></audio>
                @break
            @case('video')
                <video controls preload="metadata" src="{{ $media['url'] }}" aria-label="Video"></video>
                @break
            @default
                <a href="{{ $media['download_url'] }}" class="media-doc" download>
                    <span class="media-doc-icon" aria-hidden="true"><x-icon name="file-text" /></span>
                    <span class="media-doc-text">
                        <span class="media-doc-name">{{ $media['filename'] }}</span>
                        <span class="media-doc-meta">{{ $media['type_label'] }}@if ($media['size']) &middot; {{ $media['size'] }}@endif</span>
                    </span>
                    <x-icon name="download" label="Download" />
                </a>
        @endswitch
        @if ($media['kind'] !== 'document')
            <a href="{{ $media['download_url'] }}" class="media-save" download><x-icon name="download" /> Download{{ $media['size'] ? ' ('.$media['size'].')' : '' }}</a>
        @elseif ($media['mime_type'] === 'application/pdf')
            <a href="{{ $media['url'] }}" class="media-save" target="_blank" rel="noopener"><x-icon name="eye-view" /> Open PDF</a>
        @endif
    @else
        <div class="media-pending is-{{ $media['status'] }}">
            <x-icon :name="$media['status'] === 'pending' && ! $media['retry_url'] ? 'clock' : 'alert-triangle'" />
            <span>{{ $media['note'] }}</span>
            @if ($media['retry_url'])
                <form method="POST" action="{{ $media['retry_url'] }}" class="inline" data-media-retry>
                    @csrf
                    <button type="submit" class="secondary btn-sm"><x-icon name="refresh" /> Try again</button>
                </form>
            @endif
        </div>
    @endif
</div>
