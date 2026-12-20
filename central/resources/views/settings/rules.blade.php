@extends('layouts.app', ['active' => 'settings', 'section' => 'rules'])
@section('title', 'Notification rules')
@section('content')
<div class="container">
    @include('partials.settings-nav', ['section' => 'rules'])
    @php($enabledCount = $rules->where('enabled', true)->count())
    <x-page-header title="Notification rules" icon="zap" eyebrow="Settings">
        One rule per installation and WHMCS event. Every rule ships disabled. A rule can be enabled only with an
        APPROVED template whose parameters are all mapped (map them here or in
        <a href="{{ route('settings.templates') }}">Templates</a>).
        Recipients without consent, without a valid number or who opted out are skipped and listed in Notifications.
        @if ($selected)
            <x-slot:meta>
                <span class="meta-chip is-blue"><x-icon name="server" /> {{ $selected->name }}</span>
                <span class="meta-chip {{ $enabledCount > 0 ? 'is-green' : '' }}"><x-icon name="check-circle" /> <strong>{{ $enabledCount }}</strong> of {{ $rules->count() }} rules enabled</span>
            </x-slot:meta>
            @if ($enabledCount < $rules->count())
                <x-slot:actions>
                    <form method="POST" action="{{ route('settings.rules.enable-linked') }}" class="inline">
                        @csrf
                        <input type="hidden" name="installation_id" value="{{ $selected->id }}">
                        <button type="submit" title="Switch on every rule that has an approved template"><x-icon name="check-circle" /> Enable all linked rules</button>
                    </form>
                </x-slot:actions>
            @endif
        @endif
    </x-page-header>

    @include('partials.flash')
    @if (($autoLinked['linked'] ?? 0) + ($autoLinked['mapped'] ?? 0) > 0)
        <div class="notice" role="status"><x-icon name="link" /><div>
            Linked {{ $autoLinked['linked'] + $autoLinked['mapped'] }} {{ $autoLinked['linked'] + $autoLinked['mapped'] === 1 ? 'rule' : 'rules' }} to their approved recommended templates, with every parameter mapped. They stay off until you enable them.
        </div></div>
    @endif

    @if ($installations->isEmpty())
        <div class="card"><div class="empty"><x-icon name="server" /><strong>No installations yet.</strong>
            <span>Add one in <a href="{{ route('settings.installations') }}">Installations</a>.</span></div></div>
    @else
        <form method="GET" action="{{ route('settings.rules') }}" class="filter-bar filter-bar-1">
            <label>Installation
                <select name="installation">
                    @foreach ($installations as $installation)
                        <option value="{{ $installation->id }}" @selected($selected && $selected->id === $installation->id)>{{ $installation->name }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit">Show</button>
        </form>

        @php($groups = $rules->groupBy(fn ($r) => \App\Domain\Notifications\NotificationRule::groupFor($r->event_type))->sortBy(fn ($g, $name) => array_search($name, array_keys(\App\Domain\Notifications\NotificationRule::GROUP_ICONS), true)))
        <div class="table-wrap">
            <table class="grid rules-table">
                <thead>
                <tr><th>Event</th><th>Enabled</th><th>Template</th><th>Recipient</th><th>Consent</th><th>Priority</th><th><span class="sr-only">Edit</span></th></tr>
                </thead>
                @foreach ($groups as $group => $groupRules)
                    <tbody>
                    <tr class="group-row"><th colspan="7"><x-icon :name="\App\Domain\Notifications\NotificationRule::GROUP_ICONS[$group] ?? 'zap'" /> {{ $group }} <span class="muted">· {{ $groupRules->where('enabled', true)->count() }} of {{ $groupRules->count() }} enabled</span></th></tr>
                    @foreach ($groupRules as $rule)
                        <tr>
                            <td><span class="cell-strong">{{ \App\Domain\Notifications\NotificationRule::labelFor($rule->event_type) }}</span><span class="cell-sub mono">{{ $rule->event_type }}</span></td>
                            <td><x-status :value="$rule->enabled ? 'enabled' : 'disabled'" :label="$rule->enabled ? 'enabled' : 'disabled'" class="{{ $rule->enabled ? '' : 'pill-off' }}" /></td>
                            <td>@if ($rule->template)<span class="mono">{{ $rule->template->name }}</span><span class="cell-sub">{{ $rule->template->language }} · {{ $rule->template->meta_status }}</span>@else<span class="muted">No template</span>@endif</td>
                            <td class="small">{{ str_replace('_', ' ', $rule->recipient_policy) }}</td>
                            <td class="small">{{ $rule->consent_required ? 'required' : 'not required' }}</td>
                            <td class="num">{{ $rule->priority }}</td>
                            <td><a class="btn btn-secondary btn-sm" href="{{ route('settings.rules', array_filter(['installation' => $selected?->id, 'edit' => $rule->id])) }}#rule-{{ $rule->id }}">Edit</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                @endforeach
            </table>
        </div>

        <section class="section">
            <div class="section-head"><h2><x-icon name="zap" /> Edit rules</h2></div>
            @foreach ($rules as $rule)
                @php($params = $rule->template ? \App\Domain\Templates\TemplateSync::parametersOf($rule->template) : [])
                @php($map = (array) $rule->param_map)
                @php($suggest = $map === [] && $rule->template ? \App\Domain\Templates\TemplateLibrary::suggestedMap($rule->template) : [])
                <details class="card" id="rule-{{ $rule->id }}" @if ((int) request('edit') === $rule->id) open @endif>
                    <summary>{{ \App\Domain\Notifications\NotificationRule::labelFor($rule->event_type) }} <span class="summary-meta"><span class="mono muted small">{{ $rule->event_type }}</span> <x-status :value="$rule->enabled ? 'enabled' : 'disabled'" :label="$rule->enabled ? 'enabled' : 'disabled'" class="{{ $rule->enabled ? '' : 'pill-off' }}" /></span></summary>
                    <form method="POST" action="{{ route('settings.rules.update', $rule) }}">
                        @csrf
                        <input type="hidden" name="enabled" value="0">
                        <label class="check"><input type="checkbox" name="enabled" value="1" @checked($rule->enabled)> Enabled</label>

                        <div class="form-grid">
                            <label>Template
                                <select name="template_id">
                                    <option value="">(none)</option>
                                    @foreach ($templates as $template)
                                        <option value="{{ $template->id }}" @selected((int) $rule->template_id === $template->id)>
                                            {{ $template->name }} ({{ $template->language }}) · {{ $template->meta_status }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>

                            <label>Recipient
                                <select name="recipient_policy">
                                    @foreach ($policies as $policy)
                                        <option value="{{ $policy }}" @selected($rule->recipient_policy === $policy)>{{ str_replace('_', ' ', $policy) }}</option>
                                    @endforeach
                                </select>
                            </label>

                            <label>Priority (1 highest, 9 lowest)
                                <input type="number" name="priority" min="1" max="9" value="{{ $rule->priority }}" required>
                            </label>
                        </div>

                        @if ($consentOverride)
                            <input type="hidden" name="consent_required" value="0">
                            <label class="check"><input type="checkbox" name="consent_required" value="1" @checked($rule->consent_required)> Require WhatsApp consent</label>
                        @else
                            <input type="hidden" name="consent_required" value="1">
                            <p class="hint"><x-icon name="shield" /> WhatsApp consent is required (the consent policy is not decided yet).</p>
                        @endif

                        @if ($params !== [])
                            <fieldset>
                                <legend>Template parameters</legend>
                                <p class="hint">Changing the template clears this map: save, then map the new template.</p>
                                @if ($suggest !== [])<p class="hint"><x-icon name="info" /> Filled in from the recommended template library. Saving or enabling the rule uses these fields.</p>@endif
                                <div class="form-grid">
                                    @foreach ($params as $i => $param)
                                        @php($field = $rule->template->param_style === 'named' ? $param['key'] : $i)
                                        <label>{{ $param['component'] }} &#123;&#123;{{ $param['key'] }}&#125;&#125;
                                            <input name="param_map[{{ $field }}]" value="{{ $map[$field] ?? ($suggest[$field] ?? '') }}"
                                                   placeholder="client.first_name" maxlength="120">
                                        </label>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endif

                        @if ($previews[$rule->id] !== null)
                            <p class="hint">Preview with a sample {{ $rule->event_type }} event:</p>
                            <p class="preview">{{ $previews[$rule->id] }}</p>
                        @endif

                        <div class="form-actions"><button type="submit">Save rule</button></div>
                    </form>
                </details>
            @endforeach
        </section>
    @endif
</div>
@endsection
