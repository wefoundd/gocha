@extends('admin.layout')
@section('title', 'Report #'.$report->id)
@section('content')
    <p class="small"><a href="{{ route('admin.reports') }}">← Reports</a></p>
    <h1>Report #{{ $report->id }} @include('admin.partials.status', ['status' => $report->status])</h1>

    <div class="card">
        <dl class="facts">
            <dt>Reason</dt><dd>{{ $report->reason }}</dd>
            <dt>Reporter's words</dt><dd>{{ $report->details ?? '—' }}</dd>
            <dt>Reported person</dt><dd>@if ($report->reportedUser)<a href="{{ route('admin.users.show', $report->reportedUser->id) }}">{{ $report->reportedUser->username ?? $report->reportedUser->email ?? '#'.$report->reportedUser->id }}</a>@else — @endif</dd>
            <dt>Reported by</dt><dd>@if ($report->reporter)<a href="{{ route('admin.users.show', $report->reporter->id) }}">{{ $report->reporter->username ?? $report->reporter->email ?? '#'.$report->reporter->id }}</a>@else deleted account @endif</dd>
            <dt>What</dt><dd class="mono">
                @if ($report->message_id) message #{{ $report->message_id }} in conversation #{{ $report->conversation_id }}
                @elseif ($report->status_item_id) status #{{ $report->status_item_id }}
                @elseif ($report->conversation_id) conversation #{{ $report->conversation_id }}
                @else the person @endif
            </dd>
            <dt>Sent in with the report</dt><dd><pre>{{ $report->message_excerpt ?? '—' }}</pre><span class="muted small">The excerpt the reporter sent. Nothing else from the chat is shown.</span></dd>
            <dt>Received</dt><dd class="mono">{{ $report->created_at?->format('Y-m-d H:i') }} UTC</dd>
            @if ($report->resolved_at)
                <dt>Closed</dt><dd>{{ $report->resolved_at->format('Y-m-d H:i') }} UTC @if ($report->resolver) by {{ $report->resolver->email ?? $report->resolver->username }}@endif</dd>
                <dt>Note</dt><dd>{{ $report->resolution_note ?? '—' }}</dd>
            @endif
        </dl>
    </div>

    @if ($report->status === 'open')
        <h2>Close the report</h2>
        <form method="post" action="{{ route('admin.reports.close', $report) }}" class="card">
            @csrf
            <label for="outcome">Outcome</label>
            <select id="outcome" name="outcome" required>
                <option value="resolved">Resolved: action taken</option>
                <option value="dismissed">Dismissed: no breach</option>
            </select>
            <label for="note">Note (what you did or why)</label>
            <textarea id="note" name="note" required maxlength="2000">{{ old('note') }}</textarea>
            <button type="submit">Close report</button>
        </form>
        <p class="muted small">To act on the person, open their user page (disable is admin only). To act on a business, open it under Businesses.</p>
    @endif
@endsection
