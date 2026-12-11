@extends('admin.layout')
@section('title', 'Two-step sign-in')
@section('main-class', 'narrow')
@section('content')
    <h1>Enter your code</h1>
    <form method="post" action="{{ route('admin.two-factor.verify') }}" class="card" autocomplete="off">
        @csrf
        <label for="code">6-digit code from your authenticator app</label>
        <input id="code" name="code" type="text" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autofocus autocomplete="one-time-code">
        <button type="submit">Sign in</button>
    </form>
    <form method="post" action="{{ route('admin.two-factor.verify') }}" class="card" autocomplete="off">
        @csrf
        <label for="recovery_code">No phone? Use a recovery code</label>
        <input id="recovery_code" name="recovery_code" type="text" maxlength="32" autocomplete="off">
        <p class="muted small">Each recovery code works once.</p>
        <button type="submit">Use recovery code</button>
    </form>
    <p class="small"><a href="{{ route('admin.login') }}">Start again</a></p>
@endsection
