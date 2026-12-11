@extends('admin.layout')
@section('title', 'Reports')
@section('content')
    <h1>Reports</h1>
    <nav class="tabs">
        @foreach (['open', 'resolved', 'dismissed', 'all'] as $status)
            <a href="{{ route('admin.reports', ['status' => $status, 'reason' => $filters['reason']]) }}" class="{{ $filters['status'] === $status ? 'current' : '' }}">{{ $status }}</a>
        @endforeach
        <span class="muted">|</span>
        <a href="{{ route('admin.reports', ['status' => $filters['status']]) }}" class="{{ $filters['reason'] === null ? 'current' : '' }}">any reason</a>
        @foreach (\App\Models\ContentReport::REASONS as $reason)
            <a href="{{ route('admin.reports', ['status' => $filters['status'], 'reason' => $reason]) }}" class="{{ $filters['reason'] === $reason ? 'current' : '' }}">{{ $reason }}</a>
        @endforeach
    </nav>

    <table>
        <thead><tr><th>#</th><th>Reason</th><th>About</th><th>Reported by</th><th>Status</th><th>When (UTC)</th><th></th></tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                <td class="mono">{{ $row->id }}</td>
                <td>{{ $row->reason }}</td>
                <td>
                    {{ $row->reportedUser?->username ?? $row->reportedUser?->email ?? ($row->reported_user_id ? '#'.$row->reported_user_id : '—') }}
                    <div class="muted small">{{ $row->message_id ? 'message' : ($row->status_item_id ? 'status' : ($row->conversation_id ? 'conversation' : 'person')) }}</div>
                </td>
                <td>{{ $row->reporter?->username ?? $row->reporter?->email ?? ($row->reporter_user_id ? '#'.$row->reporter_user_id : 'deleted') }}</td>
                <td>@include('admin.partials.status', ['status' => $row->status])</td>
                <td class="mono small">{{ $row->created_at?->format('Y-m-d H:i') }}</td>
                <td><a href="{{ route('admin.reports.show', $row) }}">Open</a></td>
            </tr>
        @empty
            <tr><td colspan="7" class="muted">No reports here.</td></tr>
        @endforelse
        </tbody>
    </table>
    @include('admin.partials.pager', ['rows' => $rows])
@endsection
