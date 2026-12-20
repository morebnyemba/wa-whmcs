{{-- 0.2.7 Client profile: directory data, live WHMCS data (services, domains, unpaid invoices), conversations, and Sync now. --}}
@extends('layouts.app', ['active' => 'contacts', 'unreadTotal' => $unreadTotal])
@php
    $p = $profile;
    $w = $p['whmcs'];
    $name = $p['name'] !== '' ? $p['name'] : 'Client #'.$p['whmcs_client_id'];
    $synced = $client->lastSyncedAt();
@endphp
@section('title', $name)
@section('content')
<div class="container">
    <p class="crumbs"><a href="{{ route('contacts') }}"><x-icon name="arrow-left" /> Contacts</a></p>
    <x-page-header :title="$name" icon="user" eyebrow="Client profile">
        @if ($p['company']){{ $p['company'] }} · @endif WHMCS client #{{ $p['whmcs_client_id'] }} on {{ $p['installation']['name'] }}.
        <x-slot:meta>
            <x-status :value="strtolower((string) $p['status'])" :label="$p['status'] ?: 'unknown'" />
            <span class="meta-chip"><x-icon name="whatsapp" /> Consent: {{ $p['whatsapp_consent'] }}</span>
            <span class="meta-chip"><x-icon name="refresh" /> Synced {{ $synced?->diffForHumans() ?? 'never' }}</span>
        </x-slot:meta>
        <x-slot:actions>
            <form method="POST" action="{{ $p['sync_url'] }}" class="inline">
                @csrf
                <button type="submit"><x-icon name="refresh" /> Sync now</button>
            </form>
            @if ($p['profile_url'])
                <a class="btn btn-secondary" href="{{ $p['profile_url'] }}" target="_blank" rel="noopener noreferrer"><x-icon name="external" /> Open in WHMCS</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @include('partials.alerts')
    @include('partials.flash')

    <div class="profile-grid">
        <section class="card">
            <h2 class="card-title"><x-icon name="user" /> Details</h2>
            <dl class="entity-facts">
                <div><dt>Email</dt><dd>{{ $p['email'] ?: '–' }}</dd></div>
                <div><dt>Phone</dt><dd class="num">{{ $client->phone_e164 ?: ($client->phone_raw ?: '–') }}</dd></div>
                <div><dt>WhatsApp number</dt><dd class="num">{{ $client->whatsapp_e164 ?: '–' }}</dd></div>
                <div><dt>WhatsApp consent</dt><dd><x-status :value="$p['whatsapp_consent']" />@if ($client->consent_updated_at) <span class="muted small">since {{ $client->consent_updated_at->toDateString() }}</span>@endif</dd></div>
                <div><dt>Country</dt><dd>{{ $client->country ?: '–' }}</dd></div>
                <div><dt>Installation</dt><dd>{{ $p['installation']['name'] }}</dd></div>
                <div><dt>Last addon update</dt><dd>{{ $client->synced_at && $client->synced_at->year > 2000 ? $client->synced_at->toDateTimeString() : 'none yet' }}</dd></div>
                <div><dt>Last Sync now</dt><dd>{{ $client->api_synced_at?->toDateTimeString() ?? 'never' }}</dd></div>
            </dl>
            <p class="hint">Sync now reads name, email, phone and status from the WHMCS API. The WhatsApp number and consent come from the WHMCS addon, which sends them whenever the client changes.</p>
        </section>

        <section class="card">
            <h2 class="card-title"><x-icon name="message" /> Conversations</h2>
            @forelse ($conversations as $conv)
                <a class="list-link" href="{{ route('conversations.show', $conv->id) }}">
                    <x-icon name="whatsapp" />
                    <span><span class="cell-strong">{{ $inbox::phone($conv) }}</span>
                    <span class="cell-sub">{{ $conv->last_message_at?->diffForHumans() ?? 'no messages yet' }}@if ($conv->unread_count) · {{ $conv->unread_count }} unread @endif</span></span>
                </a>
            @empty
                <p class="muted">No WhatsApp conversation is linked to this client yet.</p>
            @endforelse
        </section>
    </div>

    <section class="card profile-events">
        <h2 class="card-title"><x-icon name="bell" /> WhatsApp notifications</h2>
        @forelse ($events as $event)
            <div class="list-row">
                <span><span class="cell-strong">{{ \App\Domain\Notifications\NotificationRule::labelFor($event->event_type) }}</span>
                    <span class="cell-sub">{{ $event->received_at?->format('Y-m-d H:i') }} · #{{ $event->id }}</span></span>
                <span class="list-row-end">@include('partials.event-outcome', ['event' => $event])</span>
            </div>
        @empty
            <p class="muted">No WHMCS events for this client yet.</p>
        @endforelse
        @if ($events->count() >= 20)<p class="muted small"><a href="{{ route('notifications.events') }}">See all events</a></p>@endif
    </section>

    @if ($w && ! $w['available'])
        <div class="callout callout-warning" role="status"><x-icon name="alert-triangle" /><div>{{ $w['notice'] }}</div></div>
    @elseif ($w)
        <div class="profile-grid">
            <section class="card">
                <h2 class="card-title"><x-icon name="box" /> Services</h2>
                @forelse ($w['services'] as $s)
                    <div class="list-row">
                        <span><span class="cell-strong">{{ $s['product'] }}</span>@if ($s['domain'])<span class="cell-sub">{{ $s['domain'] }}</span>@endif</span>
                        <span class="list-row-end">@if ($s['status'])<x-status :value="strtolower($s['status'])" :label="$s['status']" />@endif @if ($s['next_due_date'])<span class="muted small">due {{ $s['next_due_date'] }}</span>@endif</span>
                    </div>
                @empty
                    <p class="muted">No services.</p>
                @endforelse
                @if ($w['services_more'])<p class="muted small">More services in WHMCS.</p>@endif
            </section>
            <section class="card">
                <h2 class="card-title"><x-icon name="globe" /> Domains</h2>
                @forelse ($w['domains'] as $d)
                    <div class="list-row">
                        <span class="cell-strong">{{ $d['domain'] }}</span>
                        <span class="list-row-end">@if ($d['status'])<x-status :value="strtolower($d['status'])" :label="$d['status']" />@endif @if ($d['expiry_date'])<span class="muted small">expires {{ $d['expiry_date'] }}</span>@endif</span>
                    </div>
                @empty
                    <p class="muted">No domains.</p>
                @endforelse
                @if ($w['domains_more'])<p class="muted small">More domains in WHMCS.</p>@endif
            </section>
            <section class="card">
                <h2 class="card-title"><x-icon name="receipt" /> Unpaid invoices</h2>
                @forelse ($w['invoices'] as $inv)
                    <div class="list-row">
                        <span class="cell-strong">#{{ $inv['number'] }}</span>
                        <span class="list-row-end"><span class="num">{{ $inv['total']['formatted'] ?? '' }}</span> @if ($inv['due_date'])<span class="muted small">due {{ $inv['due_date'] }}</span>@endif</span>
                    </div>
                @empty
                    <p class="muted">No unpaid invoices.</p>
                @endforelse
                @if ($w['unpaid_totals'])
                    <p><strong>Total unpaid:</strong> {{ collect($w['unpaid_totals'])->pluck('formatted')->join(', ') }}</p>
                @endif
            </section>
        </div>
        <p class="muted small">From WHMCS at {{ $w['fetched_at'] }}{{ $w['cached'] ? ' (cached)' : '' }}. <a href="{{ route('contacts.show', ['client' => $client->id, 'refresh' => 1]) }}">Reload from WHMCS</a></p>
    @endif
</div>
@endsection
