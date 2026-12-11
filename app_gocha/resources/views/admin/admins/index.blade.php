@extends('admin.layout')
@section('title', 'Admins')
@section('content')
    <h1>Admin sign-ins</h1>
    <table>
        <thead><tr><th>Email</th><th>Role</th><th>Two-step</th><th>Last sign-in (UTC)</th><th>State</th><th>Actions</th></tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                <td>{{ $row->email }}@if ($row->id === $me->id) <span class="tag">you</span>@endif</td>
                <td><span class="tag">{{ $row->role }}</span></td>
                <td>{{ $row->totp_confirmed_at ? 'set up' : 'not set up' }}</td>
                <td class="mono small">{{ $row->last_login_at?->format('Y-m-d H:i') ?? 'never' }}</td>
                <td>
                    @include('admin.partials.status', ['status' => $row->disabled_at ? 'off' : 'on'])
                    @if ($row->locked_until && $row->locked_until->isFuture())<span class="tag warn">locked</span>@endif
                </td>
                <td>
                    @if ($row->id !== $me->id)
                        <div class="inline-actions">
                            <form method="post" action="{{ route($row->disabled_at ? 'admin.admins.enable' : 'admin.admins.disable', $row) }}">
                                @csrf
                                <button type="submit" class="{{ $row->disabled_at ? '' : 'danger' }}">{{ $row->disabled_at ? 'Turn on' : 'Turn off' }}</button>
                            </form>
                            @if ($row->totp_confirmed_at)
                                <form method="post" action="{{ route('admin.admins.reset-2fa', $row) }}" autocomplete="off">
                                    @csrf
                                    <label for="reset-pw-{{ $row->id }}" class="small">Your password</label>
                                    <input id="reset-pw-{{ $row->id }}" name="current_password" type="password" required autocomplete="current-password">
                                    <button type="submit" class="danger">Reset two-step</button>
                                </form>
                            @endif
                        </div>
                    @else
                        <span class="muted small">Change yours on <a href="{{ route('admin.account') }}">your account</a>.</span>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">None.</td></tr>
        @endforelse
        </tbody>
    </table>
    @include('admin.partials.pager', ['rows' => $rows])
    <p class="muted small">Reset two-step only after confirming the person's identity: until they set up a new authenticator, the password alone starts the setup.</p>

    <h2>New admin sign-in</h2>
    <form method="post" action="{{ route('admin.admins.store') }}" class="card" autocomplete="off">
        @csrf
        <div class="filters">
            <div><label for="email">Email of their Gocha user</label><input id="email" name="email" type="email" required value="{{ old('email') }}"></div>
            <div>
                <label for="role">Role</label>
                <select id="role" name="role">
                    @foreach ($roles as $role)
                        <option value="{{ $role }}" @selected(old('role', 'support') === $role)>{{ $role }}</option>
                    @endforeach
                </select>
            </div>
            <div><label for="password">Password (at least {{ $minPassword }} characters)</label><input id="password" name="password" type="password" required autocomplete="new-password"></div>
            <div><label for="password_confirmation">Password again</label><input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"></div>
            <div><label for="current_password">Your own password (to confirm)</label><input id="current_password" name="current_password" type="password" required autocomplete="current-password"></div>
        </div>
        <p class="muted small">The person must have signed in to the Gocha app once, and must not be disabled. They set up an authenticator and choose their own password at the first sign-in.</p>
        <button type="submit">Create</button>
    </form>
@endsection
