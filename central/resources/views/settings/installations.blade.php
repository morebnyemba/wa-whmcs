@extends('layouts.app', ['active' => 'settings', 'section' => 'installations', 'noScript' => true])
@section('title', 'Installations')
@php($ago = fn ($at) => $at === null ? 'never' : $at->diffForHumans())
@section('content')
<div class="container">
    @include('partials.settings-nav', ['section' => 'installations'])
    <x-page-header title="Installations" icon="server" eyebrow="Settings">
        The WHMCS sites connected to this gateway, and the WhatsApp numbers they send from.
        <x-slot:meta>
            <span class="meta-chip is-blue"><x-icon name="server" /> <strong>{{ $installations->count() }}</strong> {{ $installations->count() === 1 ? 'installation' : 'installations' }}</span>
            <span class="meta-chip"><x-icon name="phone" /> <strong>{{ $numbers->count() }}</strong> WhatsApp {{ $numbers->count() === 1 ? 'number' : 'numbers' }}</span>
        </x-slot:meta>
        <x-slot:actions><a class="btn" href="#add-installation"><x-icon name="plus" /> Add installation</a></x-slot:actions>
    </x-page-header>

    @include('partials.flash')

    @if ($revealed)
        <div class="secret" role="status" id="revealed-secret">
            <p><strong><x-icon name="key" /> Copy these values now. They are shown only once.</strong></p>
            <p>Installation: {{ $revealed['installation']->name }}<br>
                Installation ID (X-WAGW-Installation): <code>{{ $revealed['installation']->public_id }}</code></p>
            <p>Signing secret: <code>{{ $revealed['signing_secret'] }}</code></p>
            @if ($revealed['sso_secret'])
                <p>SSO secret: <code>{{ $revealed['sso_secret'] }}</code></p>
            @else
                <p class="muted">The previous signing secret keeps working for {{ $previousSecretHours }} hours. Update the WHMCS addon settings before then.</p>
            @endif
        </div>
    @endif

    @if ($installations->isEmpty())
        <div class="card"><div class="empty"><x-icon name="server" /><strong>No installations yet.</strong><span>Add your first WHMCS installation below.</span></div></div>
    @else
        <div class="card-grid">
            @foreach ($installations as $installation)
                @php($fresh = $installation->last_heartbeat_at && $installation->last_heartbeat_at->gt(now()->subMinutes(15)))
                <article class="card entity-card">
                    <header class="entity-head">
                        <span class="entity-icon"><x-icon name="server" /></span>
                        <div class="entity-title">
                            <h2>{{ $installation->name }}</h2>
                            <a href="{{ $installation->whmcs_base_url }}" target="_blank" rel="noopener noreferrer" class="small">{{ $installation->whmcs_base_url }} <x-icon name="external" /></a>
                        </div>
                        <x-status :value="$installation->status" />
                    </header>
                    <dl class="entity-facts">
                        <div><dt>Installation ID</dt><dd><code>{{ $installation->public_id }}</code></dd></div>
                        <div><dt>Addon version</dt><dd>{{ $installation->addon_version ?? 'unknown' }}</dd></div>
                        <div><dt>Last heartbeat</dt><dd><span class="dot {{ $fresh ? 'dot-ok' : 'dot-warn' }}" aria-hidden="true"></span>{{ $installation->last_heartbeat_at?->toDateTimeString() ?? 'never' }} <span class="muted small">({{ $ago($installation->last_heartbeat_at) }})</span></dd></div>
                        <div><dt>Outbox backlog</dt><dd class="num">{{ $installation->outbox_backlog ?? 'unknown' }}</dd></div>
                        <div><dt>WHMCS API</dt><dd>{{ $installation->whmcs_api_identifier_enc ? 'Configured' : 'Not configured' }}
                            @if ($installation->whmcs_api_identifier_enc)
                                <form method="POST" action="{{ route('settings.installations.test-api', $installation) }}" class="inline">
                                    @csrf
                                    <button type="submit" class="secondary btn-sm"><x-icon name="zap" /> Test API</button>
                                </form>
                            @endif
                        </dd></div>
                        <div><dt>Previous secret valid until</dt><dd>
                            @if ($installation->prev_secret_expires_at?->isFuture())
                                {{ $installation->prev_secret_expires_at->toDateTimeString() }}
                            @else
                                <span class="muted">none</span>
                            @endif
                        </dd></div>
                    </dl>
                    <details class="entity-edit">
                        <summary><x-icon name="settings" /> Edit {{ $installation->name }}</summary>
                        <form method="POST" action="{{ route('settings.installations.update', $installation) }}">
                            @csrf
                            <div class="form-grid">
                                <label>Name <input name="name" value="{{ $installation->name }}" required maxlength="100"></label>
                                <label>Status
                                    <select name="status">
                                        @foreach (['active', 'disabled'] as $status)
                                            <option value="{{ $status }}" @selected($installation->status === $status)>{{ $status }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="span-2">WHMCS URL (https) <input name="whmcs_base_url" type="url" value="{{ $installation->whmcs_base_url }}" required maxlength="255"></label>
                                <label>WHMCS API identifier ({{ $installation->whmcs_api_identifier_enc ? 'set; leave empty to keep' : 'not set' }})
                                    <input name="whmcs_api_identifier" autocomplete="off" maxlength="255">
                                </label>
                                <label>WHMCS API secret ({{ $installation->whmcs_api_secret_enc ? 'set; leave empty to keep' : 'not set' }})
                                    <input name="whmcs_api_secret" type="password" autocomplete="new-password" maxlength="255">
                                </label>
                            </div>
                            <div class="form-actions"><button type="submit">Save changes</button></div>
                        </form>
                        <form method="POST" action="{{ route('settings.installations.rotate', $installation) }}" class="danger-zone">
                            @csrf
                            <div>
                                <strong>Rotate signing secret</strong>
                                <p class="hint">The new secret is shown once; the current one stays valid for {{ $previousSecretHours }} hours so you can update the WHMCS addon.</p>
                            </div>
                            <button type="submit" class="danger"><x-icon name="rotate" /> Rotate secret</button>
                        </form>
                        <form method="POST" action="{{ route('settings.installations.delete', $installation) }}" class="danger-zone danger-zone-delete">
                            @csrf
                            <div>
                                <strong>Delete this installation</strong>
                                <p class="hint">For a WHMCS site that no longer works or was added by mistake. Its conversations and messages are kept and move to Unassigned; its rules, client directory and received events are deleted; unsent notifications are cancelled; its WhatsApp numbers become shared. The WHMCS addon on that site stops working. This cannot be undone.</p>
                                <label>Type <strong>{{ $installation->name }}</strong> to confirm
                                    <input name="confirm_name" required maxlength="100" autocomplete="off">
                                </label>
                            </div>
                            <button type="submit" class="danger"><x-icon name="trash" /> Delete installation</button>
                        </form>
                    </details>
                </article>
            @endforeach
        </div>
    @endif

    <section class="section">
        <details class="card" id="add-installation" @if ($installations->isEmpty()) open @endif>
            <summary><x-icon name="plus" /> Add an installation</summary>
            <form method="POST" action="{{ route('settings.installations.store') }}">
                @csrf
                <div class="form-grid">
                    <label>Name <input name="name" required maxlength="100" placeholder="e.g. Acme Hosting"></label>
                    <label>WHMCS URL (https) <input name="whmcs_base_url" type="url" required maxlength="255" placeholder="https://billing.example.com"></label>
                </div>
                <p class="hint">The installation ID and signing secret are shown once after you create it. Paste them into the WHMCS addon settings.</p>
                <div class="form-actions"><button type="submit"><x-icon name="plus" /> Create installation</button></div>
            </form>
        </details>
    </section>

    <section class="section">
        <div class="section-head"><div><h2><x-icon name="phone" /> WhatsApp numbers</h2><p>Numbers registered with the Meta Cloud API. A shared number serves every installation.</p></div></div>
        <div class="table-wrap stack-wrap">
            <table class="grid stack">
                <thead>
                <tr><th>Label</th><th>Number</th><th>Phone number ID</th><th>WABA</th><th>Installation</th><th>Quality</th><th>Status</th></tr>
                </thead>
                <tbody>
                @forelse ($numbers as $number)
                    <tr>
                        <td class="cell-strong" data-label="Label">{{ $number->label }}</td>
                        <td class="num nowrap" data-label="Number">{{ $number->display_phone_number }}</td>
                        <td class="mono" data-label="Phone number ID">{{ $number->phone_number_id }}</td>
                        <td class="mono" data-label="WABA">{{ $number->waba_id }}</td>
                        <td data-label="Installation">{{ $number->installation?->name ?? 'shared (all installations)' }}</td>
                        <td data-label="Quality"><x-status :value="$number->quality_rating ?? 'unknown'" /></td>
                        <td data-label="Status"><x-status :value="$number->status" /></td>
                    </tr>
                @empty
                    <tr class="empty-row"><td colspan="7">No numbers registered.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
