{{-- 0.2.7 Contacts: WHMCS clients (directory) and WhatsApp contacts (one per visible conversation). No inline script or style (CSP). --}}
@extends('layouts.app', ['active' => 'contacts', 'unreadTotal' => $unreadTotal])
@section('title', 'Contacts')
@php
    $tab = $filters['tab'];
    $base = array_filter(['installation' => $filters['installation'], 'q' => $filters['q'] !== '' ? $filters['q'] : null]);
    $chips = ['all' => 'All clients', 'whatsapp' => 'Has WhatsApp number', 'consent' => 'WhatsApp consent', 'no_consent' => 'No consent', 'conversations' => 'Has conversations'];
    $list = $tab === 'clients' ? $clients : $contacts;
@endphp
@section('content')
<div class="container">
    <x-page-header title="Contacts" icon="contact" eyebrow="Workspace">
        WHMCS clients from every installation you can see, and the people who have written on WhatsApp. Open a client for their full profile, and use Sync now to read the latest details from WHMCS.
        <x-slot:meta>
            <span class="meta-chip is-blue"><x-icon name="users" /> <strong>{{ $list->total() }}</strong> {{ $tab === 'clients' ? ($list->total() === 1 ? 'client' : 'clients') : ($list->total() === 1 ? 'WhatsApp contact' : 'WhatsApp contacts') }}</span>
        </x-slot:meta>
    </x-page-header>

    @include('partials.alerts')
    @include('partials.flash')

    <nav class="filters contact-tabs" aria-label="Contact lists">
        <a class="chip" href="{{ route('contacts', $base) }}" @if ($tab === 'clients') aria-current="true" @endif><x-icon name="users" /> WHMCS clients</a>
        <a class="chip" href="{{ route('contacts', $base + ['tab' => 'whatsapp']) }}" @if ($tab === 'whatsapp') aria-current="true" @endif><x-icon name="whatsapp" /> WhatsApp contacts</a>
    </nav>

    <form method="GET" action="{{ route('contacts') }}" class="filter-bar" aria-label="Search contacts">
        @if ($tab === 'whatsapp')<input type="hidden" name="tab" value="whatsapp">@endif
        <label class="grow">Search
            <input type="search" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="{{ $tab === 'clients' ? 'Name, company, email, phone or client ID' : 'Name or phone' }}">
        </label>
        @if ($installations->count() > 1)
            <label>Installation
                <select name="installation">
                    <option value="">All visible</option>
                    @foreach ($installations as $inst)
                        <option value="{{ $inst->id }}" @selected((int) $filters['installation'] === (int) $inst->id)>{{ $inst->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        @if ($tab === 'clients')
            <label>Show
                <select name="filter">
                    @foreach ($chips as $key => $label)
                        <option value="{{ $key }}" @selected($filters['filter'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit"><x-icon name="search" /> Search</button>
    </form>

    <div class="table-wrap">
        @if ($tab === 'clients')
            <table class="grid table-rich contacts-table">
                <thead>
                <tr><th>Client</th><th>Email</th><th>WhatsApp</th><th>Consent</th><th>Status</th><th>Installation</th><th class="num">Chats</th></tr>
                </thead>
                <tbody>
                @forelse ($clients as $c)
                    <tr>
                        <td>
                            <a class="cell-link" href="{{ route('contacts.show', $c->id) }}">
                                <span class="avatar avatar-sm" aria-hidden="true">{{ $inbox::initials($c->fullName() ?: (string) $c->email) }}</span>
                                <span><span class="cell-strong">{{ $c->fullName() ?: 'Client #'.$c->whmcs_client_id }}</span>
                                <span class="cell-sub">@if ($c->company){{ $c->company }} · @endif#{{ $c->whmcs_client_id }}</span></span>
                            </a>
                        </td>
                        <td class="truncate">{{ $c->email }}</td>
                        <td class="num nowrap">{{ $c->whatsapp_e164 ?: ($c->phone_e164 ? $c->phone_e164.' (phone)' : '–') }}</td>
                        <td><x-status :value="$c->whatsapp_consent" /></td>
                        <td><x-status :value="strtolower((string) $c->client_status)" :label="$c->client_status" /></td>
                        <td>{{ $c->installation?->name }}</td>
                        <td class="num">{{ $c->conversations_count ?: '–' }}</td>
                    </tr>
                @empty
                    <tr class="empty-row"><td colspan="7"><div class="empty"><x-icon name="users" /><strong>No clients match.</strong><span>Clients appear here when the WHMCS addon sends them (client events or the addon's backfill).</span></div></td></tr>
                @endforelse
                </tbody>
            </table>
        @else
            <table class="grid table-rich contacts-table">
                <thead>
                <tr><th>WhatsApp contact</th><th>Number</th><th>WHMCS client</th><th>Installation</th><th>Last message</th></tr>
                </thead>
                <tbody>
                @forelse ($contacts as $conv)
                    @php($name = $inbox::displayName($conv))
                    <tr>
                        <td>
                            <a class="cell-link" href="{{ route('conversations.show', $conv->id) }}">
                                <span class="avatar avatar-sm" aria-hidden="true">{{ $inbox::initials($name) }}</span>
                                <span><span class="cell-strong">{{ $name }}</span>
                                <span class="cell-sub">{{ $conv->waContact?->profile_name ? 'WhatsApp name: '.$conv->waContact->profile_name : 'Open conversation' }}</span></span>
                            </a>
                        </td>
                        <td class="num nowrap">{{ $inbox::phone($conv) }}</td>
                        <td>
                            @if ($conv->client)
                                <a href="{{ route('contacts.show', $conv->client->id) }}">{{ $conv->client->fullName() ?: 'Client #'.$conv->client->whmcs_client_id }}</a>
                            @else
                                <x-status :value="$conv->match_status" :label="ucfirst($conv->match_status)" />
                            @endif
                        </td>
                        <td>{{ $conv->installation?->name ?? ($conv->match_status === 'unmatched' ? 'Unassigned' : 'Both') }}</td>
                        <td class="nowrap"><time datetime="{{ $conv->last_message_at?->toIso8601String() }}">{{ $conv->last_message_at?->diffForHumans() ?? '–' }}</time></td>
                    </tr>
                @empty
                    <tr class="empty-row"><td colspan="5"><div class="empty"><x-icon name="whatsapp" /><strong>No WhatsApp contacts match.</strong><span>People appear here once they message your WhatsApp number.</span></div></td></tr>
                @endforelse
                </tbody>
            </table>
        @endif
    </div>

    @if ($list->lastPage() > 1)
        <nav class="pager" aria-label="Pages">
            @if ($list->previousPageUrl())<a class="btn btn-secondary btn-sm" href="{{ $list->previousPageUrl() }}" rel="prev">Previous</a>@endif
            <span class="muted small">Page {{ $list->currentPage() }} of {{ $list->lastPage() }}</span>
            @if ($list->nextPageUrl())<a class="btn btn-secondary btn-sm" href="{{ $list->nextPageUrl() }}" rel="next">Next</a>@endif
        </nav>
    @endif
</div>
@endsection
