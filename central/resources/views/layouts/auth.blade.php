{{-- Shell for the sign-in screens: a brand panel (from 1024 px) beside the form. No inline script or style (CSP). --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="author" content="Slyker Tech Web Services, https://slykertech.net">
    <meta name="theme-color" content="#2563eb">
    <title>@yield('title') · {{ config('app.name') }}</title>
    <link rel="stylesheet" href="{{ \App\Support\Asset::url('assets/app.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\Asset::url('assets/auth.css') }}">
    <script src="{{ \App\Support\Asset::url('assets/auth.js') }}" defer></script>
</head>
<body class="auth">
@include('partials.icons')
<aside class="auth-aside" aria-hidden="true">
    <span class="brand"><span class="brand-mark"><x-icon name="message" /></span> {{ config('app.name') }}</span>
    <div>
        <h2>Every WHMCS customer conversation in one inbox.</h2>
        <p>Invoice, service and ticket notifications go out on WhatsApp automatically, and replies land here for your team.</p>
        <ul class="auth-features">
            <li><x-icon name="bell" /><span><strong>Automatic notifications</strong>Invoices, payments, services and tickets.</span></li>
            <li><x-icon name="inbox" /><span><strong>Shared team inbox</strong>Reply within the 24-hour window or with a template.</span></li>
            <li><x-icon name="shield" /><span><strong>Separated by installation</strong>Agents see only the customers they look after.</span></li>
        </ul>
    </div>
    <small>WhatsApp Cloud API · WHMCS · Developed by Slyker Tech Web Services</small>
</aside>
<main class="auth-main">
    <div class="auth-card">
        <span class="brand"><span class="brand-mark"><x-icon name="message" /></span> {{ config('app.name') }}</span>
        @yield('content')
        <p class="auth-foot"><x-icon name="lock" /> Secure connection. Sessions end after 8 hours of inactivity.</p>
        @include('partials.credit')
    </div>
</main>
</body>
</html>
