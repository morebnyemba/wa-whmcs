@extends('layouts.app', ['active' => 'settings', 'section' => 'templates'])
@section('title', 'Templates')
@section('content')
<div class="container">
    @include('partials.settings-nav', ['section' => 'templates'])
    @php($approved = $templates->where('meta_status', 'APPROVED')->count())
    <x-page-header title="Templates" icon="file-text" eyebrow="Settings">
        Templates are approved by Meta and mirrored here (daily at 03:00 and on template webhooks). Create your own in
        WhatsApp Manager, or submit the {{ count(\App\Domain\Templates\TemplateLibrary::all()) }} recommended ones for review with one click.
        <x-slot:meta>
            <span class="meta-chip is-blue"><x-icon name="file-text" /> <strong>{{ $templates->count() }}</strong> synced</span>
            <span class="meta-chip is-green"><x-icon name="check-circle" /> <strong>{{ $approved }}</strong> approved</span>
            @if ($templates->count() > $approved)<span class="meta-chip is-orange"><x-icon name="clock" /> <strong>{{ $templates->count() - $approved }}</strong> pending or paused</span>@endif
            @if ($lastSync)<span class="meta-chip"><x-icon name="refresh" /> Last sync: {{ $lastSync['at'] ?? 'unknown' }}</span>@endif
        </x-slot:meta>
        <x-slot:actions>
            @if ($libraryMissing)
                <form method="POST" action="{{ route('settings.templates.submit') }}" class="inline">
                    @csrf
                    <button type="submit"><x-icon name="send" /> Submit {{ $libraryMissing }} recommended to Meta</button>
                </form>
            @endif
            <form method="POST" action="{{ route('settings.templates.sync') }}" class="inline">
                @csrf
                <button type="submit"><x-icon name="refresh" /> Sync from Meta now</button>
            </form>
        </x-slot:actions>
    </x-page-header>

    @include('partials.flash')

    @if ($templates->isEmpty())
        <div class="card"><div class="empty"><x-icon name="file-text" /><strong>No templates yet.</strong><span>Use “Sync from Meta now”, or submit the recommended templates to Meta.</span></div></div>
    @else
        <div class="card-grid template-grid">
            @foreach ($templates as $template)
                @php($inLibrary = \App\Domain\Templates\TemplateLibrary::find((string) $template->name, (string) $template->language) !== null)
                <article class="card entity-card">
                    <header class="entity-head">
                        <span class="entity-icon"><x-icon name="file-text" /></span>
                        <div class="entity-title">
                            <h3 class="mono">{{ $template->name }}</h3>
                            <span class="small muted">{{ $template->language }} · {{ count(\App\Domain\Templates\TemplateSync::parametersOf($template)) }} {{ $template->param_style }} parameters</span>
                        </div>
                        <x-status :value="$template->meta_status" :label="$template->meta_status" />
                    </header>
                    <div class="template-preview"><p>{!! \App\Domain\Conversations\Inbox::whatsappHtml(\App\Domain\Templates\TemplateSync::bodyText($template)) !!}</p></div>
                    <footer class="entity-foot">
                        <span class="tag">{{ $template->category }}</span>
                        @if ($template->quality)<x-status :value="$template->quality" :label="'Quality '.$template->quality" />@endif
                        @if ($inLibrary)<span class="tag tag-inst"><x-icon name="check-circle" /> Recommended</span>@endif
                        <span class="muted small push-right">Synced {{ $template->synced_at?->toDateTimeString() }}</span>
                    </footer>
                </article>
            @endforeach
        </div>
    @endif

    <section class="section">
        @if ($templates->isNotEmpty())<div class="section-head"><h2><x-icon name="link" /> Parameter maps</h2></div>@endif
        @foreach ($templates as $template)
            @php($params = \App\Domain\Templates\TemplateSync::parametersOf($template))
            <details class="card">
                <summary><span class="mono">{{ $template->name }}</span> <span class="summary-meta"><span class="muted small">({{ $template->language }})</span> <x-status :value="$template->meta_status" :label="$template->meta_status" /></span></summary>
                <div class="card-body">
                    <p class="preview"><strong>Body:</strong> {{ \App\Domain\Templates\TemplateSync::bodyText($template) }}</p>

                    @forelse ($rulesByTemplate->get($template->id, collect()) as $rule)
                        @php($map = (array) $rule->param_map)
                        @php($suggest = $map === [] ? \App\Domain\Templates\TemplateLibrary::suggestedMap($template) : [])
                        <form method="POST" action="{{ route('settings.templates.update', $template) }}">
                            @csrf
                            <input type="hidden" name="rule_id" value="{{ $rule->id }}">
                            <fieldset>
                                <legend>{{ $rule->installation?->name }} · {{ $rule->event_type }} {{ $rule->enabled ? '(enabled)' : '(disabled)' }}</legend>
                                <div class="form-grid">
                                    @foreach ($params as $i => $param)
                                        @php($field = $template->param_style === 'named' ? $param['key'] : $i)
                                        <label>{{ $param['component'] }} &#123;&#123;{{ $param['key'] }}&#125;&#125;
                                            <input name="param_map[{{ $field }}]" value="{{ $map[$field] ?? ($suggest[$field] ?? '') }}"
                                                   placeholder="client.first_name" maxlength="120" required>
                                        </label>
                                    @endforeach
                                </div>
                                @if ($suggest !== [])<p class="hint"><x-icon name="info" /> Filled in from the recommended template library. Check the fields, then save.</p>@endif
                                <p class="hint">Preview: {{ \App\Domain\Templates\TemplateSync::preview($template, $map ?: $suggest) }}</p>
                                <div class="form-actions"><button type="submit">Save parameter map</button></div>
                            </fieldset>
                        </form>
                    @empty
                        <p class="muted">No notification rule uses this template yet (assign it in <a href="{{ route('settings.rules') }}">Rules</a>).</p>
                    @endforelse
                </div>
            </details>
        @endforeach
    </section>
</div>
@endsection
