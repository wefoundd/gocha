@extends('admin.layout')
@section('title', 'Users')
@section('content')
    <h1>Users</h1>
    <form method="get" action="{{ route('admin.users') }}" class="card filters">
        <div><label for="q">Email, @username, +phone or id</label><input id="q" name="q" type="text" value="{{ $q }}" autofocus></div>
        <div><button type="submit">Look up</button></div>
    </form>
    <p class="muted small">Email, phone and username match from the start. Digits alone look up an id.</p>

    @if ($rows !== null)
        <table>
            <thead><tr><th>#</th><th>Username</th><th>Email</th><th>Phone</th><th>Joined</th><th>Account</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="mono"><a href="{{ route('admin.users.show', $row->id) }}">{{ $row->id }}</a></td>
                    <td><a href="{{ route('admin.users.show', $row->id) }}">{{ $row->username ?? '—' }}</a></td>
                    <td>{{ $row->email ?? '—' }}</td>
                    <td class="mono">{{ $row->phone ?? '—' }}</td>
                    <td class="mono small">{{ $row->created_at?->format('Y-m-d') }}</td>
                    <td>@include('admin.partials.status', ['status' => $row->disabled_at ? 'disabled' : 'active'])</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">No user matches.</td></tr>
            @endforelse
            </tbody>
        </table>
        @include('admin.partials.pager', ['rows' => $rows])
    @endif
@endsection
