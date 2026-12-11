@extends('admin.layout')
@section('title', 'Set up two-step sign-in')
@section('main-class', 'narrow')
@section('content')
    <h1>Set up two-step sign-in</h1>
    <div class="card">
        <p>Every admin account needs an authenticator app (Google Authenticator, 1Password, Authy or similar).</p>
        <ol>
            <li>In the app, add an account and choose <b>Enter a setup key</b>.</li>
            <li>Account name: <code>{{ config('admin.two_factor.issuer') }}</code>. Key (time based):</li>
        </ol>
        <p class="mono" id="secret"><b>{{ $secret }}</b></p>
        <p class="muted small">On a phone you can open this link instead: <a href="{{ $uri }}">add to authenticator</a>.</p>
    </div>
    <form method="post" action="{{ route('admin.two-factor.enrol') }}" class="card" autocomplete="off">
        @csrf
        <label for="code">6-digit code the app shows now</label>
        <input id="code" name="code" type="text" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" required autofocus autocomplete="one-time-code">
        <button type="submit">Confirm and continue</button>
    </form>
@endsection
