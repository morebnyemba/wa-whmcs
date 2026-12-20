{{-- One WHMCS event's outcome and its Send now / Resend button (0.2.12). $event is a WhmcsEvent with messages loaded. --}}
@php
    $o = \App\Domain\Events\EventHistory::outcome($event);
    $tone = ['sent' => 'delivered', 'waiting' => 'queued', 'failed' => 'failed', 'not_sent' => 'skipped', 'pending' => 'pending'][$o['state']];
@endphp
<div class="event-outcome">
    <x-status :value="$tone" :label="$o['label']" />
    @if ($o['detail'])<span class="cell-sub">{{ $o['detail'] }}</span>@endif
</div>
@if ($o['action'])
    <form method="POST" action="{{ route('events.send', $event->id) }}" class="inline event-send">
        @csrf
        <button type="submit" class="secondary btn-sm"><x-icon name="send" /> {{ $o['action'] === 'resend' ? 'Resend' : 'Send now' }}</button>
    </form>
@endif
