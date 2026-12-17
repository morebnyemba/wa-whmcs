{{-- <x-icon name="inbox" /> : an icon from partials/icons. Decorative by default; pass label="..." for a meaningful icon. --}}
@props(['name', 'label' => null])
<svg {{ $attributes->merge(['class' => 'icon']) }} @if ($label) role="img" aria-label="{{ $label }}" @else aria-hidden="true" focusable="false" @endif><use href="#i-{{ $name }}"></use></svg>
