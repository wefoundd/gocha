{{-- The 3-10 audit trail (commerce_transitions): @include('admin.orders._history', ['transitions' => ...]) --}}
<table>
    <thead><tr><th>When (UTC)</th><th>Who</th><th>From → to</th><th>Reason</th><th>Note</th></tr></thead>
    <tbody>
    @forelse ($transitions as $step)
        <tr>
            <td class="mono small">{{ $step->created_at?->format('Y-m-d H:i:s') }}</td>
            <td>{{ $step->actor }}@if ($step->actor_user_id) <span class="muted small mono">#{{ $step->actor_user_id }}</span>@endif</td>
            <td>{{ $step->from_status ? str_replace('_', ' ', $step->from_status) : 'new' }} → <b>{{ str_replace('_', ' ', $step->to_status) }}</b></td>
            <td class="mono small">{{ $step->reason ?? '—' }}</td>
            <td>{{ $step->note ?? '' }}</td>
        </tr>
    @empty
        <tr><td colspan="5" class="muted">No history.</td></tr>
    @endforelse
    </tbody>
</table>
