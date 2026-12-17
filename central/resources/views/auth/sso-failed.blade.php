@extends('layouts.auth')
@section('title', 'Sign-in link not accepted')
@section('content')
    <div id="sso-failed">
        <h1>Sign-in link not accepted</h1>
        <div class="alert" role="alert"><x-icon name="alert-triangle" /><div>This sign-in from WHMCS was not accepted.</div></div>
        <p class="lead">The link may have expired or already been used, or your WHMCS admin account is not linked to a dashboard account. Open the inbox again from WHMCS, or ask a super admin to link your account.</p>
        <a class="btn btn-block" href="{{ route('login') }}">Sign in with your dashboard account</a>
    </div>
@endsection
