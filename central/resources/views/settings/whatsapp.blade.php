{{--
    Settings > WhatsApp (ADR-013): Meta credentials (encrypted, write-only), webhook verify token (shown once),
    connection test and phone numbers. Loads no script (noScript), like the other page that shows secrets.
--}}
@extends('layouts.app', ['active' => 'settings', 'section' => 'whatsapp', 'noScript' => true])
@section('title', 'WhatsApp')
@php
    $sourceText = fn (array $f) => match ($f['source']) {
        'dashboard' => 'Saved here'.($f['updated_at'] ? ' · '.$f['updated_at']->diffForHumans() : '').($f['updated_by'] ? ' by '.$f['updated_by'] : ''),
        'env' => 'From the .env file ('.$f['env'].')',
        default => 'Not set',
    };
    $hints = [
        'access_token' => 'A permanent System User token from Meta Business Settings > System users, with whatsapp_business_messaging and whatsapp_business_management.',
        'app_secret' => 'Meta for Developers > your app > App settings > Basic > App secret. Used to check that webhooks really come from Meta.',
        'verify_token' => 'Any long random text; Meta sends it back once when you set up the webhook. Easiest: use “Generate a new verify token” below.',
        'waba_id' => 'WhatsApp Manager > Account tools > Phone numbers, or the WhatsApp Business Account ID shown in Business Settings.',
        'app_id' => 'Optional. Only needed to submit the invoice templates that attach a PDF. Meta for Developers > your app > App settings > Basic > App ID.',
    ];
    $allSet = collect($status)->every(fn ($f) => $f['source'] !== null);
@endphp
@section('content')
<div class="container">
    @include('partials.settings-nav', ['section' => 'whatsapp'])
    <x-page-header title="WhatsApp" icon="whatsapp" eyebrow="Settings">
        The Meta WhatsApp Cloud API connection: credentials, webhook and the phone numbers that send messages.
        Secrets are stored encrypted and are never shown again after you save them.
        <x-slot:meta>
            <span class="meta-chip {{ $allSet ? 'is-green' : 'is-orange' }}"><x-icon :name="$allSet ? 'check-circle' : 'alert-triangle'" /> {{ $allSet ? 'All credentials set' : 'Credentials missing' }}</span>
            <span class="meta-chip"><x-icon name="phone" /> <strong>{{ count($registered) }}</strong> {{ count($registered) === 1 ? 'number' : 'numbers' }} registered</span>
        </x-slot:meta>
    </x-page-header>

    @include('partials.flash')

    @if ($revealedToken)
        <div class="secret" role="status" id="revealed-secret">
            <p><strong><x-icon name="key" /> Copy this verify token now. It is shown only once.</strong></p>
            <p>Verify token: <code>{{ $revealedToken }}</code></p>
            <p>In Meta for Developers > your app > WhatsApp > Configuration, set the callback URL to <code>{{ $webhookUrl }}</code>,
               paste this token as the verify token, click <strong>Verify and save</strong>, then subscribe to <strong>messages</strong> and <strong>message_template_status_update</strong>.</p>
        </div>
    @endif

    @if ($result)
        <div class="{{ $result['ok'] ? 'notice' : 'alert' }}" role="status"><x-icon :name="$result['ok'] ? 'check-circle' : 'x-circle'" /><div>{{ $result['message'] }}</div></div>
    @endif

    @if ($test)
        <div class="{{ $test['ok'] ? 'notice' : 'alert' }}" role="status"><x-icon :name="$test['ok'] ? 'check-circle' : 'x-circle'" /><div>{{ $test['message'] }}</div></div>
    @endif

    <section class="section" aria-labelledby="creds-h">
        <div class="section-head"><h2 id="creds-h"><x-icon name="key" /> Meta credentials</h2>
            <p>Leave a field empty to keep its current value. Values saved here take priority over the .env file.</p></div>
        <form method="POST" action="{{ route('settings.whatsapp.update') }}" class="card" autocomplete="off">
            @csrf
            <div class="card-body cred-list">
                @foreach ($status as $field => $f)
                    <div class="cred">
                        <div class="cred-head">
                            <label for="f-{{ $field }}">{{ $f['label'] }}</label>
                            <span class="pill {{ $f['source'] === 'dashboard' ? 'pill-success' : ($f['source'] === 'env' ? 'pill-info' : 'pill-warning') }}">
                                {{ $f['source'] === null ? 'Not set' : ($f['source'] === 'dashboard' ? 'Set' : 'Set in .env') }}</span>
                        </div>
                        <input id="f-{{ $field }}" name="{{ $field }}" type="{{ $f['secret'] ? 'password' : 'text' }}"
                               @if ($field === 'waba_id' || $field === 'app_id') inputmode="numeric" @endif
                               autocomplete="off" spellcheck="false"
                               placeholder="{{ $f['source'] !== null ? ($f['secret'] ? '•••••••• (leave empty to keep)' : $f['value']) : 'Not set' }}">
                        <p class="hint">{{ $hints[$field] }}</p>
                        <p class="hint cred-source"><x-icon name="info" /> {{ $sourceText($f) }}</p>
                        @if ($f['unreadable'])
                            <p class="hint text-danger"><x-icon name="alert-triangle" /> The value saved here can no longer be read (the app key changed). Enter it again.</p>
                        @endif
                        @if ($f['source'] === 'dashboard')
                            <label class="check"><input type="checkbox" name="clear_{{ $field }}" value="1"> Remove the value saved here{{ $f['source'] === 'dashboard' ? ' (the .env value applies again, if there is one)' : '' }}</label>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="form-actions card-foot"><button type="submit"><x-icon name="check-circle" /> Save credentials</button></div>
        </form>
    </section>

    <section class="section" aria-labelledby="connect-h">
        <div class="section-head"><h2 id="connect-h"><x-icon name="zap" /> Register and connect</h2>
            <p>Meta only delivers messages when all four steps are green. Work through them in order.</p></div>
        <div class="steps-grid">
            <article class="card step-card">
                <div class="card-body">
                    <p class="step-no">Step 1</p>
                    <h3><x-icon name="key" /> Credentials</h3>
                    <p class="muted">{{ $allSet ? 'All four values are set.' : 'Fill in the credentials above and save.' }}</p>
                    <x-status :value="$allSet ? 'ok' : 'missing'" :label="$allSet ? 'Done' : 'To do'" />
                </div>
            </article>

            <article class="card step-card">
                <div class="card-body">
                    <p class="step-no">Step 2</p>
                    <h3><x-icon name="link" /> Webhook</h3>
                    <dl class="kv kv-flush">
                        <div><dt>Callback URL</dt><dd><code>{{ $webhookUrl }}</code></dd></div>
                        <div><dt>Verify token</dt><dd>{{ $sourceText($status['verify_token']) }}</dd></div>
                        <div><dt>Subscribe to</dt><dd><code>messages</code>, <code>message_template_status_update</code></dd></div>
                        <div><dt>Last webhook</dt><dd>{{ $lastWebhookAt ? \Illuminate\Support\Carbon::parse($lastWebhookAt)->diffForHumans() : 'Never received' }}</dd></div>
                    </dl>
                    <div class="step-actions">
                        <form method="POST" action="{{ route('settings.whatsapp.webhook-check') }}" class="inline">@csrf
                            <button type="submit"><x-icon name="activity" /> Run connection self-test</button></form>
                        <form method="POST" action="{{ route('settings.whatsapp.verify-token') }}" class="inline">@csrf
                            <button type="submit" class="secondary"><x-icon name="rotate" /> New verify token</button></form>
                    </div>
                    @if ($webhookCheck)
                        <ul class="check-list">
                            @foreach ($webhookCheck['checks'] as $c)
                                <li class="{{ $c['ok'] ? 'is-ok' : 'is-bad' }}"><x-icon :name="$c['ok'] ? 'check-circle' : 'x-circle'" />
                                    <div><strong>{{ $c['label'] }}</strong><span>{{ $c['detail'] }}</span></div></li>
                            @endforeach
                        </ul>
                        @if ($webhookCheck['blocked'])
                            <div class="callout callout-warning"><x-icon name="alert-triangle" /><div>
                                <strong>Your hosting is blocking calls to the app.</strong> A firewall or bot check in front of the app answers
                                instead of it, so Meta's webhooks and the WHMCS addon's events and heartbeat don't arrive (events are retried, not lost).
                                Ask your host to exclude these paths on <code>{{ parse_url($webhookUrl, PHP_URL_HOST) }}</code> from bot protection,
                                CAPTCHA and “browser verification” challenges, for GET and POST: <code>{{ parse_url($webhookUrl, PHP_URL_PATH) }}</code>
                                and <code>/api/v1/</code>, and to allow the user agent <code>facebookexternalua</code>. Then run the self-test again.
                            </div></div>
                        @endif
                    @endif
                </div>
            </article>

            <article class="card step-card">
                <div class="card-body">
                    <p class="step-no">Step 3</p>
                    <h3><x-icon name="bell" /> Subscribe the app</h3>
                    <p class="muted">Meta sends message webhooks only to apps subscribed to the WhatsApp Business Account, even when the callback URL is verified.</p>
                    @if ($subscription)
                        <p class="sub-state {{ $subscription['subscribed'] ? 'is-ok' : 'is-bad' }}"><x-icon :name="$subscription['subscribed'] ? 'check-circle' : 'x-circle'" /> {{ $subscription['message'] }}</p>
                    @endif
                    <div class="step-actions">
                        <form method="POST" action="{{ route('settings.whatsapp.subscription') }}" class="inline">@csrf
                            <button type="submit" class="secondary"><x-icon name="refresh" /> Check</button></form>
                        <form method="POST" action="{{ route('settings.whatsapp.subscribe') }}" class="inline">@csrf
                            <button type="submit"><x-icon name="bell" /> Subscribe this app</button></form>
                    </div>
                </div>
            </article>

            <article class="card step-card">
                <div class="card-body">
                    <p class="step-no">Step 4</p>
                    <h3><x-icon name="phone" /> Number</h3>
                    <p class="muted">List the account's numbers and add yours, then register it with the Cloud API below using its 6-digit PIN.</p>
                    <form method="POST" action="{{ route('settings.whatsapp.test') }}" class="inline">@csrf
                        <button type="submit"><x-icon name="refresh" /> Test and list numbers</button></form>
                </div>
            </article>
        </div>
    </section>

    @if ($test && $test['ok'])
        <section class="section" aria-labelledby="remote-h">
            <div class="section-head"><h2 id="remote-h"><x-icon name="phone" /> Numbers on this account</h2>
                <p>Add a number to send from it. A shared number serves every installation; a dedicated one serves just that installation.</p></div>
            <div class="table-wrap stack-wrap">
                <table class="grid stack">
                    <thead><tr><th>Number</th><th>Verified name</th><th>Quality</th><th>Add or update</th></tr></thead>
                    <tbody>
                    @forelse ($test['numbers'] as $n)
                        @php $id = (string) ($n['id'] ?? ''); $known = $registered[$id] ?? null; @endphp
                        <tr>
                            <td data-label="Number"><strong>{{ $n['display_phone_number'] ?? $id }}</strong><div class="cell-sub mono">{{ $id }}</div></td>
                            <td data-label="Verified name">{{ $n['verified_name'] ?? '' }}</td>
                            <td data-label="Quality">{{ $n['quality_rating'] ?? '–' }}</td>
                            <td data-label="Add or update">
                                <form method="POST" action="{{ route('settings.whatsapp.numbers') }}" class="number-add">
                                    @csrf
                                    <input type="hidden" name="phone_number_id" value="{{ $id }}">
                                    <label class="sr-only" for="inst-{{ $id }}">Installation</label>
                                    <select id="inst-{{ $id }}" name="installation">
                                        <option value="">Shared by all installations</option>
                                        @foreach ($installations as $iid => $iname)
                                            <option value="{{ $iid }}" @selected($known && (int) $known->installation_id === (int) $iid)>Only {{ $iname }}</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn-sm {{ $known ? 'secondary' : '' }}">{{ $known ? 'Update' : 'Add' }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty-row">No phone numbers on this account yet. Add one in WhatsApp Manager first.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="section" aria-labelledby="reg-h">
        <div class="section-head"><h2 id="reg-h"><x-icon name="whatsapp" /> Registered numbers</h2></div>
        @if ($registered === [])
            <div class="callout callout-warning"><x-icon name="alert-triangle" /><div>No number is registered, so nothing can be sent yet. Save the credentials, then use <strong>Test and list numbers</strong> and add one.</div></div>
        @else
            <div class="table-wrap stack-wrap">
                <table class="grid stack">
                    <thead><tr><th>Number</th><th>Label</th><th>Used by</th><th>Quality</th><th>Status</th><th>Register with Cloud API</th></tr></thead>
                    <tbody>
                    @foreach ($registered as $num)
                        <tr>
                            <td data-label="Number"><strong>{{ $num->display_phone_number }}</strong><div class="cell-sub mono">{{ $num->phone_number_id }}</div></td>
                            <td data-label="Label">{{ $num->label }}</td>
                            <td data-label="Used by">{{ $num->installation_id ? ($installations[$num->installation_id] ?? 'Installation '.$num->installation_id) : 'All installations' }}</td>
                            <td data-label="Quality">{{ $num->quality_rating ?? '–' }}</td>
                            <td data-label="Status"><x-status :value="$num->status" /></td>
                            <td data-label="Register with Cloud API">
                                <form method="POST" action="{{ route('settings.whatsapp.register', $num->id) }}" class="number-add" autocomplete="off">
                                    @csrf
                                    <label class="sr-only" for="pin-{{ $num->id }}">6-digit PIN for {{ $num->display_phone_number }}</label>
                                    <input id="pin-{{ $num->id }}" name="pin" type="password" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" minlength="6" required placeholder="6-digit PIN" class="pin-input" autocomplete="off">
                                    <button type="submit" class="btn-sm secondary">Register</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
@endsection
