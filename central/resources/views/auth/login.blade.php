@extends('layouts.auth')
@section('title', 'Sign in')
@section('content')
    <h1>Welcome back</h1>
    <p class="lead">Sign in to the WhatsApp inbox.</p>

    @if ($errors->any())
        <div class="alert" role="alert"><x-icon name="x-circle" /><div>{{ $errors->first() }}</div></div>
    @endif

    <form method="POST" action="{{ route('login.attempt') }}" autocomplete="on">
        @csrf
        <label for="email">Email</label>
        <div class="input-icon">
            <x-icon name="mail" />
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username" maxlength="190"
                   placeholder="you@company.com" @if ($errors->any()) aria-invalid="true" @endif>
        </div>

        <label for="password">Password</label>
        <div class="input-icon password-field">
            <x-icon name="lock" />
            <input id="password" name="password" type="password" required autocomplete="current-password">
            <button type="button" class="toggle" data-toggle-password="password" aria-controls="password" aria-pressed="false" hidden>
                <x-icon name="eye" label="Show password" />
            </button>
        </div>

        <button type="submit"><x-icon name="log-out" class="flip" /> Sign in</button>
    </form>
@endsection
