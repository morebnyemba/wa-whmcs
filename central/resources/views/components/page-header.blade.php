{{--
    Page title row: <x-page-header title="Inbox" icon="inbox" eyebrow="Workspace">Description…<x-slot:actions>…</x-slot:actions></x-page-header>
    The default slot is the description (may contain links); "meta" is an optional line of stats under it.
--}}
@props(['title', 'icon' => null, 'eyebrow' => null])
<header {{ $attributes->merge(['class' => 'page-header']) }}>
    <div class="page-title">
        @if ($icon)<span class="page-icon" aria-hidden="true"><x-icon :name="$icon" /></span>@endif
        <div class="page-title-text">
            @if ($eyebrow)<p class="eyebrow">{{ $eyebrow }}</p>@endif
            <h1>{{ $title }}</h1>
            @if (trim((string) $slot) !== '')<p class="page-desc">{{ $slot }}</p>@endif
            @isset($meta)<div class="page-meta">{{ $meta }}</div>@endisset
        </div>
    </div>
    @isset($actions)<div class="page-actions">{{ $actions }}</div>@endisset
</header>
