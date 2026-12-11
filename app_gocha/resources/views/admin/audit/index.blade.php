@extends('admin.layout')
@section('title', 'Audit log')
@section('content')
    <h1>Audit log</h1>
    <form method="get" action="{{ route('admin.audit') }}" class="card filters">
        <div><label for="actor">Admin email</label><input id="actor" name="actor" type="text" value="{{ $filters['actor'] ?? '' }}"></div>
        <div><label for="action">Action starts with</label><input id="action" name="action" type="text" value="{{ $filters['action'] ?? '' }}"></div>
        <div><label for="target_type">Target type</label><input id="target_type" name="target_type" type="text" value="{{ $filters['target_type'] ?? '' }}"></div>
        <div><label for="target_id">Target id</label><input id="target_id" name="target_id" type="text" value="{{ $filters['target_id'] ?? '' }}"></div>
        <div><label for="from">From</label><input id="from" name="from" type="date" value="{{ $filters['from'] ?? '' }}"></div>
        <div><label for="to">To</label><input id="to" name="to" type="date" value="{{ $filters['to'] ?? '' }}"></div>
        <div><button type="submit">Filter</button></div>
    </form>

    <table>
        <thead>
        <tr><th>Time (UTC)</th><th>Who</th><th>Action</th><th>Target</th><th>Before → after</th><th>From</th></tr>
        </thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                <td class="mono">{{ $row->created_at?->format('Y-m-d H:i:s') }}</td>
                <td>{{ $row->actor_email ?? '—' }}@if ($row->actor_role) <span class="tag">{{ $row->actor_role }}</span>@endif</td>
                <td class="mono">{{ $row->action }}</td>
                <td class="mono">{{ $row->target_type ?? '—' }}@if ($row->target_id) #{{ $row->target_id }}@endif</td>
                <td>
                    @if ($row->before)<pre>− {{ json_encode($row->before, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>@endif
                    @if ($row->after)<pre>+ {{ json_encode($row->after, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>@endif
                </td>
                <td class="small">{{ $row->ip ?? '—' }}<div class="muted">{{ \Illuminate\Support\Str::limit((string) $row->user_agent, 60) }}</div></td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">Nothing matches.</td></tr>
        @endforelse
        </tbody>
    </table>
    @include('admin.partials.pager', ['rows' => $rows])

    <p class="muted small">
        Rows can only be added.
        @if ($databaseGuard)
            The database refuses any change or removal.
        @else
            <b>Warning:</b> the database guard is missing, only the application refuses changes. See docs/design/admin.md.
        @endif
    </p>
@endsection
