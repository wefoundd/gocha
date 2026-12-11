@extends('admin.layout')
@section('title', 'Businesses')
@section('content')
    <h1>Businesses</h1>
    <nav class="tabs">
        <a href="{{ route('admin.businesses', ['q' => $filters['q'] ?: null]) }}" class="{{ $filters['status'] === null ? 'current' : '' }}">All</a>
        @foreach ($statuses as $status)
            <a href="{{ route('admin.businesses', ['status' => $status, 'q' => $filters['q'] ?: null]) }}" class="{{ $filters['status'] === $status ? 'current' : '' }}">{{ str_replace('_', ' ', $status) }}</a>
        @endforeach
    </nav>
    <form method="get" action="{{ route('admin.businesses') }}" class="card filters">
        @if ($filters['status'])<input type="hidden" name="status" value="{{ $filters['status'] }}">@endif
        <div><label for="q">Name, slug or id</label><input id="q" name="q" type="text" value="{{ $filters['q'] }}"></div>
        <div><button type="submit">Search</button></div>
    </form>

    <table>
        <thead><tr><th>#</th><th>Name</th><th>Owner</th><th>Status</th><th>Verified</th><th>Submitted</th></tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                <td class="mono">{{ $row->id }}</td>
                <td><a href="{{ route('admin.businesses.show', $row) }}">{{ $row->name }}</a><div class="muted small mono">{{ $row->slug }}</div></td>
                <td>@if ($row->owner)<a href="{{ route('admin.users.show', $row->owner->id) }}">{{ $row->owner->username ?? $row->owner->email ?? '#'.$row->owner->id }}</a>@else — @endif</td>
                <td>@include('admin.partials.status', ['status' => $row->status])</td>
                <td>@include('admin.partials.status', ['status' => $row->verification_status])</td>
                <td class="mono small">{{ $row->submitted_at?->format('Y-m-d H:i') ?? '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">Nothing matches.</td></tr>
        @endforelse
        </tbody>
    </table>
    @include('admin.partials.pager', ['rows' => $rows])
@endsection
