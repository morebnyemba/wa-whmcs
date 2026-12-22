{{--
    Shell for every signed-in screen: a sidebar from 1024 px (full or collapsed to an icon rail, remembered in
    the wagw_sidebar cookie via POST /ui/sidebar), a top bar plus bottom tab bar below that.
    Sections: title, body (extra <body> attributes, e.g. data-page), content. Stacks: head (extra CSS/JS).
    Variables: $active (dashboard|inbox|contacts|notifications|monitoring|settings), $section (settings page), $unreadTotal (optional).
    No inline script or style (CSP). Every page loads /assets/ui.js (loading bar and busy buttons) unless it
    passes noScript => true: pages that show one-time secrets (installations, WhatsApp settings) load no script. The unread badges carry
    data-unread-total so app.js updates them live; the sidebar one keeps id="unread-total".
--}}
@php
    $me = auth()->user();
    $active ??= '';
    $section ??= '';
    $unreadTotal ??= app(\App\Domain\Conversations\Inbox::class)->unreadTotal($me);
    $canManage = \Illuminate\Support\Facades\Gate::allows('manage-settings');
    $collapsed = \App\Http\Controllers\Dashboard\SidebarController::collapsed(request());
    $health = \App\Domain\Monitoring\AlertEvaluator::banner($me);
    $healthBad = collect($health)->contains(fn ($a) => strtolower((string) ($a['severity'] ?? '')) === 'page');
    $mainNav = [
        'dashboard' => [route('dashboard'), 'Dashboard', 'dashboard'],
        'inbox' => [route('inbox'), 'Inbox', 'inbox'],
        'contacts' => [route('contacts'), 'Contacts', 'contact'],
        'notifications' => [route('notifications'), 'Notifications', 'bell'],
        'monitoring' => [route('monitoring'), 'Monitoring', 'activity'],
    ];
    $settingsNav = [
        'whatsapp' => [route('settings.whatsapp'), 'WhatsApp', 'whatsapp'],
        'installations' => [route('settings.installations'), 'Installations', 'server'],
        'rules' => [route('settings.rules'), 'Rules', 'zap'],
        'templates' => [route('settings.templates'), 'Templates', 'file-text'],
        'admins' => [route('settings.admins'), 'Admins', 'users'],
    ];
    $initials = \App\Domain\Conversations\Inbox::initials((string) $me->name);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
    <meta name="robots" content="noindex, nofollow">
    <meta name="author" content="Slyker Tech Web Services, https://slykertech.net">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#2563eb">
    <title>@yield('title') · {{ config('app.name') }}</title>
    <link rel="stylesheet" href="{{ \App\Support\Asset::url('assets/app.css') }}">
    @unless ($noScript ?? false)<script src="{{ \App\Support\Asset::url('assets/ui.js') }}" defer></script>@endunless
    @stack('head')
</head>
<body class="app{{ $collapsed ? ' is-collapsed' : '' }}" @yield('body')>
@include('partials.icons')
<div class="page-progress" aria-hidden="true" hidden><span class="page-progress-bar"></span><span class="page-progress-note"></span></div>
<a href="#main" class="skip-link">Skip to content</a>

<aside class="sidebar" aria-label="Main navigation">
    <div class="sidebar-head">
        <a href="{{ route('dashboard') }}" class="brand" title="{{ config('app.name') }}">
            <span class="brand-mark"><x-icon name="message" /></span>
            <span class="brand-text">{{ config('app.name') }}<small>WHMCS messaging</small></span>
        </a>
        <form method="POST" action="{{ route('ui.sidebar') }}" class="inline sidebar-toggle">
            @csrf
            <input type="hidden" name="state" value="{{ $collapsed ? 'expanded' : 'collapsed' }}">
            <button type="submit" class="ghost btn-icon" title="{{ $collapsed ? 'Expand sidebar' : 'Collapse sidebar' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">
                <x-icon :name="$collapsed ? 'panel-open' : 'panel-close'" :label="$collapsed ? 'Expand sidebar' : 'Collapse sidebar'" />
            </button>
        </form>
    </div>

    <a href="{{ route('monitoring') }}" class="health {{ $health === [] ? 'is-ok' : ($healthBad ? 'is-bad' : 'is-warn') }}" data-tip="{{ $health === [] ? 'All systems normal' : count($health).' active alert'.(count($health) === 1 ? '' : 's') }}">
        <span class="health-dot" aria-hidden="true"></span>
        <span class="nav-label">{{ $health === [] ? 'All systems normal' : count($health).' active alert'.(count($health) === 1 ? '' : 's') }}</span>
    </a>

    <p class="nav-section"><span class="nav-label">Workspace</span></p>
    <nav class="nav" aria-label="Main">
        @foreach ($mainNav as $key => [$href, $label, $icon])
            <a href="{{ $href }}" data-tip="{{ $label }}" @if ($active === $key) aria-current="page" @endif>
                <x-icon :name="$icon" /> <span class="nav-label">{{ $label }}</span>
                @if ($key === 'inbox')<span class="badge" id="unread-total" data-count="{{ $unreadTotal }}" data-unread-total>{{ $unreadTotal }}</span>@endif
            </a>
        @endforeach
    </nav>
    @if ($canManage)
        <p class="nav-section"><span class="nav-label">Settings</span></p>
        <nav class="nav" aria-label="Settings">
            @foreach ($settingsNav as $key => [$href, $label, $icon])
                <a href="{{ $href }}" data-tip="{{ $label }}" @if ($active === 'settings' && $section === $key) aria-current="page" @endif><x-icon :name="$icon" /> <span class="nav-label">{{ $label }}</span></a>
            @endforeach
        </nav>
    @endif

    <div class="sidebar-foot">
        <div class="user-card">
            <span class="avatar avatar-sm" aria-hidden="true" title="{{ $me->name }}">{{ $initials }}</span>
            <span class="who nav-label"><strong>{{ $me->name }}</strong><span>{{ $me->isSuperAdmin() ? 'Super admin' : 'Agent' }}</span></span>
            <form method="POST" action="{{ route('logout') }}" class="inline">
                @csrf
                <button type="submit" class="ghost btn-icon" title="Sign out"><x-icon name="log-out" label="Sign out" /></button>
            </form>
        </div>
    </div>
</aside>

<header class="mobilebar">
    <a href="{{ route('dashboard') }}" class="brand"><span class="brand-mark"><x-icon name="message" /></span> {{ config('app.name') }}</a>
    <a href="{{ route('monitoring') }}" class="health health-compact {{ $health === [] ? 'is-ok' : ($healthBad ? 'is-bad' : 'is-warn') }}" title="{{ $health === [] ? 'All systems normal' : count($health).' active alerts' }}"><span class="health-dot" aria-hidden="true"></span><span class="sr-only">{{ $health === [] ? 'All systems normal' : count($health).' active alerts' }}</span></a>
    <form method="POST" action="{{ route('logout') }}" class="inline">
        @csrf
        <button type="submit" class="ghost btn-icon" title="Sign out"><x-icon name="log-out" label="Sign out" /></button>
    </form>
</header>

<main class="main" id="main" tabindex="-1">
    @yield('content')
    <footer class="app-footer">@include('partials.credit')</footer>
</main>

<nav class="tabbar" aria-label="Main">
    @foreach ($mainNav as $key => [$href, $label, $icon])
        <a href="{{ $href }}" @if ($active === $key) aria-current="page" @endif>
            <x-icon :name="$icon" /> {{ $label }}
            @if ($key === 'inbox')<span class="badge" data-count="{{ $unreadTotal }}" data-unread-total>{{ $unreadTotal }}</span>@endif
        </a>
    @endforeach
    @if ($canManage)
        <a href="{{ route('settings.installations') }}" @if ($active === 'settings') aria-current="page" @endif><x-icon name="settings" /> Settings</a>
    @endif
</nav>
</body>
</html>
