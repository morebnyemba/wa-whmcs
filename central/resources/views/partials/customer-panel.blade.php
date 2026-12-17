{{-- T-19 customer panel body (FR-12). Server-rendered fallback; /assets/customer-panel.js builds the same markup from JSON. --}}
@if ($panel['notice'])
    <p class="callout" role="status">{{ $panel['notice'] }}</p>
@endif
@foreach ($panel['clients'] as $c)
    <article class="cp-client" data-installation="{{ $c['installation']['id'] }}" data-client="{{ $c['whmcs_client_id'] }}">
        <h3>{{ $c['name'] !== '' ? $c['name'] : 'Client #'.$c['whmcs_client_id'] }}@if ($c['company']) <span class="muted">({{ $c['company'] }})</span>@endif</h3>
        <dl class="cp-facts">
            <dt>Installation</dt><dd>{{ $c['installation']['name'] }}</dd>
            <dt>Client ID</dt><dd>{{ $c['whmcs_client_id'] }}</dd>
            <dt>Email</dt><dd>{{ $c['email'] }}</dd>
            <dt>Phone</dt><dd>{{ $c['phone'] ?? '-' }}</dd>
            <dt>Status</dt><dd><x-status :value="$c['status']" /></dd>
        </dl>
        @if ($c['profile_url'])
            <p><a class="cp-profile" href="{{ $c['profile_url'] }}" target="_blank" rel="noopener noreferrer">Open profile in WHMCS <x-icon name="external" /></a></p>
        @endif
        @if ($c['whmcs'] !== null)
            @if (! $c['whmcs']['available'])
                <p class="notice cp-down" role="status">{{ $c['whmcs']['notice'] }}</p>
            @else
                <h4>Services</h4>
                @if ($c['whmcs']['services'] === [])<p class="muted">No services.</p>@else
                    <ul class="cp-list">@foreach ($c['whmcs']['services'] as $s)
                        <li>{{ $s['product'] }}@if ($s['domain']) <span class="muted">{{ $s['domain'] }}</span>@endif <span class="tag">{{ $s['status'] }}</span>@if ($s['next_due_date']) <span class="muted">due {{ $s['next_due_date'] }}</span>@endif</li>
                    @endforeach</ul>
                @endif
                <h4>Domains</h4>
                @if ($c['whmcs']['domains'] === [])<p class="muted">No domains.</p>@else
                    <ul class="cp-list">@foreach ($c['whmcs']['domains'] as $d)
                        <li>{{ $d['domain'] }} <span class="tag">{{ $d['status'] }}</span>@if ($d['expiry_date']) <span class="muted">expires {{ $d['expiry_date'] }}</span>@endif</li>
                    @endforeach</ul>
                @endif
                <h4>Unpaid invoices</h4>
                @if ($c['whmcs']['invoices'] === [])<p class="muted">No unpaid invoices.</p>@else
                    <ul class="cp-list">@foreach ($c['whmcs']['invoices'] as $inv)
                        <li>#{{ $inv['number'] }} {{ $inv['total']['formatted'] ?? '' }}@if ($inv['due_date']) <span class="muted">due {{ $inv['due_date'] }}</span>@endif</li>
                    @endforeach</ul>
                    @if ($c['whmcs']['unpaid_totals'] !== [])
                        <p><strong>Total unpaid:</strong> {{ implode(', ', array_column($c['whmcs']['unpaid_totals'], 'formatted')) }}</p>
                    @endif
                @endif
                <p class="muted small">From WHMCS at {{ $c['whmcs']['fetched_at'] }}.</p>
            @endif
        @endif
    </article>
@endforeach
