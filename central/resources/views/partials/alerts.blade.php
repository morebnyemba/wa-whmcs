{{-- Alert banner for every dashboard page (§9.3). @include('partials.alerts') or pass ['alerts' => [...]] for live values. --}}
@php($bannerAlerts = $alerts ?? \App\Domain\Monitoring\AlertEvaluator::banner(auth()->user()))
@if (! empty($bannerAlerts))
    @php($worst = collect($bannerAlerts)->contains(fn ($a) => strtolower((string) $a['severity']) === 'page') ? 'alert' : 'callout callout-warning')
    <div class="{{ $worst }}" role="alert" data-alerts="{{ count($bannerAlerts) }}">
        <x-icon name="alert-triangle" />
        <ul class="alert-list">
            @foreach ($bannerAlerts as $alert)
                <li>
                    <strong>{{ strtoupper($alert['severity']) }} · {{ $alert['title'] }}:</strong> {{ $alert['detail'] }}
                    <span class="runbook">{{ $alert['runbook'] }}</span>
                </li>
            @endforeach
        </ul>
    </div>
@endif
