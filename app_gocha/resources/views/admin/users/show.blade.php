@extends('admin.layout')
@section('title', 'User #'.$person->id)
@section('content')
    <p class="small"><a href="{{ route('admin.users') }}">← Users</a></p>
    <h1>{{ $person->username ?? $person->name ?? 'User #'.$person->id }} @include('admin.partials.status', ['status' => $person->disabled_at ? 'disabled' : 'active'])</h1>

    <div class="card">
        <dl class="facts">
            <dt>Id</dt><dd class="mono">{{ $person->id }}</dd>
            <dt>Name</dt><dd>{{ $person->name ?? '—' }}</dd>
            <dt>Email</dt><dd>{{ $person->email ?? '—' }} @if ($person->email_verified_at)<span class="tag ok">verified</span>@endif</dd>
            <dt>Phone</dt><dd class="mono">{{ $person->phone ?? '—' }} @if ($person->phone_verified_at)<span class="tag ok">verified</span>@endif</dd>
            <dt>Signs in with</dt><dd>{{ $person->primary_login_channel ?? '—' }}</dd>
            <dt>Language / mode</dt><dd>{{ $person->language ?? '—' }} · {{ $person->profile_mode ?? '—' }}</dd>
            <dt>Joined</dt><dd class="mono">{{ $person->created_at?->format('Y-m-d H:i') }} UTC</dd>
            <dt>Identity check</dt><dd>@include('admin.partials.status', ['status' => $person->user_verification_status ?? 'none'])</dd>
            <dt>Signed-in devices</dt><dd>{{ $tokenCount }} token(s), last used {{ $tokenLastUsed ? \Illuminate\Support\Carbon::parse($tokenLastUsed)->format('Y-m-d H:i').' UTC' : 'never' }} · {{ $pushDevices }} push device(s)</dd>
            <dt>App admin flag</dt><dd>{{ $person->is_admin ? 'Yes (in-app review screen)' : 'No' }}</dd>
            <dt>Web admin sign-in</dt><dd>@if ($targetAdmin){{ $targetAdmin->role }} @include('admin.partials.status', ['status' => $targetAdmin->disabled_at ? 'off' : 'on'])@else None @endif</dd>
            <dt>Reports about them</dt><dd>{{ $reportsAgainst }} ({{ $openReportsAgainst }} open)</dd>
            <dt>Reports they sent</dt><dd>{{ $reportsFiled }}</dd>
            <dt>Orders placed</dt><dd>{{ $ordersPlaced }}@if ($ordersPlaced) · <a href="{{ route('admin.orders', ['customer' => $person->id]) }}">see</a>@endif</dd>
            @if ($person->disabled_at)
                <dt>Disabled</dt><dd>{{ $person->disabled_at->format('Y-m-d H:i') }} UTC @if ($disabledBy) by {{ $disabledBy->email ?? $disabledBy->username }}@endif</dd>
                <dt>Reason</dt><dd>{{ $person->disabled_reason ?? '—' }}</dd>
            @endif
        </dl>
    </div>

    <h2>Businesses they own</h2>
    <table>
        <thead><tr><th>#</th><th>Name</th><th>Status</th></tr></thead>
        <tbody>
        @forelse ($businesses as $business)
            <tr>
                <td class="mono">{{ $business->id }}</td>
                <td>{{ $business->name }}</td>
                <td>@include('admin.partials.status', ['status' => $business->status])</td>
            </tr>
        @empty
            <tr><td colspan="3" class="muted">None.</td></tr>
        @endforelse
        </tbody>
    </table>

    @if ($canDisable)
        <h2>Account</h2>
        <div class="actions">
            @if ($person->disabled_at)
                <form method="post" action="{{ route('admin.users.enable', $person->id) }}" class="card">
                    @csrf
                    <b>Enable</b>
                    <p class="muted small">They can sign in again with a code. Nothing else is restored.</p>
                    <button type="submit">Enable</button>
                </form>
            @else
                <form method="post" action="{{ route('admin.users.disable', $person->id) }}" class="card">
                    @csrf
                    <label for="reason">Disable: reason (kept in the audit log)</label>
                    <textarea id="reason" name="reason" required maxlength="1000">{{ old('reason') }}</textarea>
                    <p class="muted small">Signs them out everywhere at once and blocks sign-in. Their businesses stay up: suspend those separately.</p>
                    <button type="submit" class="danger">Disable</button>
                </form>
            @endif
        </div>
    @endif
@endsection
