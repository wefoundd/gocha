@extends('admin.layout')
@section('title', 'AI costs')
@php
    $usd = fn ($micros) => '$'.number_format(((int) $micros) / 1000000, 4);
    $time = fn ($unix) => $unix ? gmdate('Y-m-d H:i:s', (int) $unix).' UTC' : '—';
@endphp
@section('content')
    <h1>AI costs</h1>

    <div class="grid">
        <div class="card stat">
            <b>{{ $enabled ? 'On' : 'Off' }}</b>
            <span class="muted">AI pipeline (GOCHA_AI_PIPELINE_ENABLED)</span>
            @if ($enabled && ! $eventDriven)
                <div class="small">Queue is <span class="mono">{{ $queueDriver }}</span>: no jobs are queued on new messages. Budgets and the ledger still apply to the Catch Up sweep.</div>
            @elseif (! $enabled)
                <div class="small muted">Nothing below is counted while it is off.</div>
            @endif
        </div>
        <div class="card stat">
            <b>
                @if ($breaker['state'] === 'closed')<span class="tag good">closed</span>
                @elseif ($breaker['state'] === 'half_open')<span class="tag bad">half-open</span>
                @else<span class="tag bad">open</span>@endif
            </b>
            <span class="muted">Circuit breaker</span>
            <div class="small">Last 5 minutes: {{ $breaker['calls'] }} calls, {{ $breaker['failures'] }} failed, {{ $breaker['slow'] }} slow.</div>
            @if ($breaker['state'] !== 'closed')
                <div class="small">Reason <span class="mono">{{ $breaker['reason'] }}</span>, opened {{ $time($breaker['openedAt']) }}, next probe {{ $time($breaker['retryAt']) }}, opened {{ $breaker['trips'] }} time(s) in a row.</div>
            @endif
            @if ($breaker['legacyBudgetCircuit'])
                <div class="small">The older hourly call budget is also spent. It reopens when the hour ends and cannot be reset here.</div>
            @endif
        </div>
        <div class="card stat">
            <b>{{ $queues[$aiQueue] === null ? '—' : number_format($queues[$aiQueue]) }}</b>
            <span class="muted">Jobs ready to run on the <span class="mono">{{ $aiQueue }}</span> queue (not counting delayed or running ones)</span>
            <div class="small">Low-priority work is dropped from {{ number_format($softDepth) }}, nothing is queued from {{ number_format($hardDepth) }}.</div>
            <div class="small muted">Last job: {{ $lastRun ? $time($lastRun['at']).', '.$lastRun['calls'].' call(s)' : 'none in the last day' }}</div>
        </div>
    </div>

    @if ($canManage && $breaker['state'] !== 'closed')
        <form method="post" action="{{ route('admin.ai.breaker.reset') }}" class="card" autocomplete="off">
            @csrf
            <b>Close the circuit breaker now</b>
            <div class="muted small">Use this only after the cause is fixed (for example a new API key). The action is written to the audit log.</div>
            <div class="inline">
                <div><label for="current_password">Your password</label><input id="current_password" name="current_password" type="password" required autocomplete="current-password"></div>
                <div><button type="submit" class="danger">Reset breaker</button></div>
            </div>
        </form>
    @endif

    <h2>Budgets</h2>
    <table>
        <thead><tr><th>Budget</th><th>Period (UTC)</th><th class="num">Limit</th><th class="num">Spent</th><th class="num">Left</th><th class="num">Calls</th><th class="num">Refused</th></tr></thead>
        <tbody>
        @foreach ($headroom as $row)
            <tr>
                <td>{{ $row['label'] }}</td>
                <td class="mono">{{ $row['period'] }}</td>
                <td class="num">{{ $usd($row['limitMicros']) }}</td>
                <td class="num">{{ $usd($row['spentMicros']) }}</td>
                <td class="num">{{ $usd($row['leftMicros']) }}@if ($row['leftMicros'] === 0) <span class="tag bad">reached</span>@endif</td>
                <td class="num">{{ number_format($row['calls']) }}</td>
                <td class="num">{{ number_format($row['refusals']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p class="muted small">Each person also has a daily budget of {{ $usd($userDailyLimit) }}. A feature stops before the global limit at its own ceiling (docs/design/ai-pipeline.md).</p>

    <h2>Usage by day and feature (last {{ $days }} days, UTC)</h2>
    <table>
        <thead><tr><th>Day</th><th>Feature</th><th class="num">Calls</th><th class="num">Failed</th><th class="num">Input tokens</th><th class="num">Output tokens</th><th class="num">Cost</th></tr></thead>
        <tbody>
        @forelse ($usage as $row)
            <tr>
                <td class="mono">{{ $row->day }}</td>
                <td class="mono">{{ $row->feature }}</td>
                <td class="num">{{ number_format((int) $row->calls) }}</td>
                <td class="num">{{ number_format((int) $row->failed) }}</td>
                <td class="num">{{ number_format((int) $row->input_tokens) }}</td>
                <td class="num">{{ number_format((int) $row->output_tokens) }}</td>
                <td class="num">{{ $usd($row->cost_micros) }}</td>
            </tr>
        @empty
            <tr><td colspan="7" class="muted">No AI calls recorded.</td></tr>
        @endforelse
        </tbody>
    </table>

    <h2>Highest spend per person today</h2>
    <table>
        <thead><tr><th>User id</th><th class="num">Spent</th><th class="num">Calls</th><th class="num">Refused</th></tr></thead>
        <tbody>
        @forelse ($topUsers as $row)
            <tr>
                <td class="mono">{{ \Illuminate\Support\Str::after($row->scope, 'user:') }}</td>
                <td class="num">{{ $usd($row->spent_micros) }}</td>
                <td class="num">{{ number_format($row->calls) }}</td>
                <td class="num">{{ number_format($row->refusals) }}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="muted">Nobody yet today.</td></tr>
        @endforelse
        </tbody>
    </table>

    @if ($retrieval)
        <h2>Retrieval index</h2>
        <p class="small">
            {{ $retrieval['enabled'] ? 'On' : 'Off' }} (GOCHA_AI_RETRIEVAL_ENABLED), store <span class="mono">{{ $retrieval['store'] }}</span>,
            model <span class="mono">{{ $retrieval['model'] }}</span> at {{ number_format($retrieval['dimensions']) }} dimensions.
            {{ number_format($retrieval['chunks']) }} chunks in {{ number_format($retrieval['conversations']) }} conversations, {{ number_format($retrieval['waiting']) }} messages waiting.
            Embeddings today: {{ number_format($retrieval['callsToday']) }} calls, {{ number_format($retrieval['tokensToday']) }} tokens, {{ $usd($retrieval['costTodayMicros']) }}
            (indexing is under <span class="mono">retrieval_index</span> above, search questions under <span class="mono">assistant_chat</span>).
        </p>
    @endif

    <h2>Models and queues</h2>
    <table>
        <thead><tr><th>Tier</th><th>Model</th></tr></thead>
        <tbody>
        @foreach ($tiers as $tier => $model)
            <tr><td class="mono">{{ $tier }}</td><td class="mono">{{ $model }}</td></tr>
        @endforeach
        </tbody>
    </table>
    <p class="muted small">
        Queue driver <span class="mono">{{ $queueDriver }}</span>.
        @foreach ($queues as $name => $depth)
            <span class="mono">{{ $name }}</span>: {{ $depth === null ? 'unknown' : number_format($depth) }}@if (! $loop->last), @endif
        @endforeach
        . Costs are worked out from token counts and the price table in <span class="mono">config/gocha.php</span>; the provider's invoice is the final word.
    </p>
@endsection
