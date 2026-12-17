{{-- <x-status :value="$status" /> : a status pill. Colour carries meaning together with the text, never alone. --}}
@props(['value', 'label' => null])
@php
    $v = strtolower((string) $value);
    $tone = match (true) {
        in_array($v, ['active', 'enabled', 'approved', 'delivered', 'read', 'ok', 'green', 'processed', 'matched', 'required', 'granted'], true) => 'success',
        in_array($v, ['failed', 'dead', 'rejected', 'disabled', 'paused', 'red', 'error', 'failing', 'opted out', 'stalled', 'silent', 'page'], true) => 'danger',
        in_array($v, ['pending', 'deferred', 'unknown', 'ambiguous', 'unmatched', 'yellow', 'in_appeal', 'skipped', 'warn', 'warning', 'backlog'], true) => 'warning',
        in_array($v, ['accepted', 'sending', 'queued', 'super_admin', 'manual'], true) => 'info',
        default => 'neutral',
    };
@endphp
<span {{ $attributes->merge(['class' => 'pill pill-'.$tone]) }}>{{ $label ?? str_replace('_', ' ', (string) $value) }}</span>
