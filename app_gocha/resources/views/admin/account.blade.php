@extends('admin.layout')
@section('title', 'Your account')
@section('main-class', 'narrow')
@section('content')
    <h1>Your account</h1>
    <div class="card">
        <div><b>{{ $account->email }}</b> <span class="tag">{{ $account->role }}</span></div>
        <div class="muted small">Last sign-in: {{ $account->last_login_at?->toDayDateTimeString() ?? 'never' }} UTC</div>
        <div class="muted small">Recovery codes left: {{ $account->recoveryCodesLeft() }}</div>
    </div>

    @if ($account->password_change_required)
        <div class="notice" role="status">Your sign-in was created by another admin. Choose your own password below before using the other pages.</div>
    @endif

    <h2>Change password</h2>
    <form method="post" action="{{ route('admin.account.password') }}" class="card" autocomplete="off">
        @csrf
        <label for="current_password">Current password</label>
        <input id="current_password" name="current_password" type="password" required autocomplete="current-password">
        <label for="password">New password (at least {{ config('admin.password.min_length') }} characters)</label>
        <input id="password" name="password" type="password" required autocomplete="new-password">
        <label for="password_confirmation">New password again</label>
        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">
        <button type="submit">Change password</button>
    </form>

    <h2>New recovery codes</h2>
    <form method="post" action="{{ route('admin.account.recovery-codes') }}" class="card" autocomplete="off">
        @csrf
        <p class="muted small">The old codes stop working.</p>
        <label for="code">6-digit code from your authenticator app</label>
        <input id="code" name="code" type="text" inputmode="numeric" maxlength="7" required autocomplete="one-time-code">
        <button type="submit">Make new codes</button>
    </form>
@endsection
