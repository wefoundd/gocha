@extends('admin.layout')
@section('title', 'Verifications')
@section('content')
    <h1>Verifications</h1>
    <nav class="tabs">
        @foreach ($statuses as $status)
            @continue($status === 'none')
            <a href="{{ route('admin.verifications', ['status' => $status, 'type' => $filters['type']]) }}" class="{{ $filters['status'] === $status ? 'current' : '' }}">{{ $status }}</a>
        @endforeach
        <span class="muted">|</span>
        <a href="{{ route('admin.verifications', ['status' => $filters['status']]) }}" class="{{ $filters['type'] === null ? 'current' : '' }}">all types</a>
        <a href="{{ route('admin.verifications', ['status' => $filters['status'], 'type' => 'user_identity']) }}" class="{{ $filters['type'] === 'user_identity' ? 'current' : '' }}">people</a>
        <a href="{{ route('admin.verifications', ['status' => $filters['status'], 'type' => 'business_listing']) }}" class="{{ $filters['type'] === 'business_listing' ? 'current' : '' }}">businesses</a>
    </nav>

    <table>
        <thead><tr><th>#</th><th>Type</th><th>Who</th><th>Status</th><th>Sent (UTC)</th><th></th></tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                <td class="mono">{{ $row->id }}</td>
                <td>{{ $row->type === 'business_listing' ? 'Business' : 'Person' }}</td>
                <td>
                    @if ($row->type === 'business_listing')
                        {{ $row->businessListing?->name ?? 'deleted business' }}
                    @else
                        {{ $row->user?->username ?? $row->user?->email ?? $row->user?->phone ?? 'deleted user' }}
                    @endif
                </td>
                <td>@include('admin.partials.status', ['status' => $row->status])</td>
                <td class="mono small">{{ $row->created_at?->format('Y-m-d H:i') }}</td>
                <td><a href="{{ route('admin.verifications.show', $row) }}">Review</a></td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">Nothing here.</td></tr>
        @endforelse
        </tbody>
    </table>
    @include('admin.partials.pager', ['rows' => $rows])
@endsection
