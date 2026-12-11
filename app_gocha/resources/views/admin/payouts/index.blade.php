@extends('admin.layout')
@section('title', 'Payouts')
@section('content')
    <h1>Payouts overview</h1>
    @if (! $available)
        <div class="warnbox">
            Payments are not installed on this server yet. The ledger and payout tables come with the Stripe build (3-14, PR #104).
            This page fills in once that is merged and migrated.
        </div>
    @else
        <nav class="tabs">
            @foreach ([7, 30, 90, 365] as $option)
                <a href="{{ route('admin.payouts', ['days' => $option]) }}" class="{{ $days === $option ? 'current' : '' }}">last {{ $option }} days</a>
            @endforeach
        </nav>

        <h2>Ledger totals</h2>
        <table>
            <thead><tr><th>Currency</th><th class="num">Entries</th><th class="num">Gross</th><th class="num">Gocha fee</th><th class="num">Stripe fee</th><th class="num">Net to businesses</th><th class="num">Not reconciled</th></tr></thead>
            <tbody>
            @forelse ($totals as $row)
                <tr>
                    <td class="mono">{{ $row->currency }}</td>
                    <td class="num">{{ $row->entries }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $row->gross, $row->currency) }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $row->gocha_fee, $row->currency) }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $row->stripe_fee, $row->currency) }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $row->net, $row->currency) }}</td>
                    <td class="num">{{ $row->unreconciled }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">No ledger entries in this period.</td></tr>
            @endforelse
            </tbody>
        </table>
        <p class="muted small">Amounts as Stripe reported them for each balance transaction (sales, refunds, disputes). Stripe fees are never computed by Gocha.</p>

        <h2>By business</h2>
        <table>
            <thead><tr><th>Business</th><th>Currency</th><th class="num">Gross</th><th class="num">Gocha fee</th><th class="num">Net</th></tr></thead>
            <tbody>
            @forelse ($byBusiness as $row)
                <tr>
                    <td>@if ($row->business_id)<a href="{{ route('admin.businesses.show', $row->business_id) }}">{{ $row->business_name ?? '#'.$row->business_id }}</a>@else deleted @endif</td>
                    <td class="mono">{{ $row->currency }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $row->gross, $row->currency) }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $row->gocha_fee, $row->currency) }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $row->net, $row->currency) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">Nothing in this period.</td></tr>
            @endforelse
            </tbody>
        </table>

        <h2>Connected accounts</h2>
        <div class="grid">
            <div class="card stat"><b>{{ (int) ($accounts->total ?? 0) }}</b><span class="muted">businesses connected to Stripe</span></div>
            <div class="card stat"><b>{{ (int) ($accounts->charging ?? 0) }}</b><span class="muted">can take payments</span></div>
            <div class="card stat"><b>{{ (int) ($accounts->paying_out ?? 0) }}</b><span class="muted">can receive payouts</span></div>
            <div class="card stat"><b>{{ (int) ($accounts->disconnected ?? 0) }}</b><span class="muted">disconnected</span></div>
        </div>

        <h2>Latest payouts to businesses</h2>
        <table>
            <thead><tr><th>Business</th><th class="num">Amount</th><th>Status</th><th>Arrival</th><th>Failure</th></tr></thead>
            <tbody>
            @forelse ($payouts as $row)
                <tr>
                    <td>@if ($row->business_id)<a href="{{ route('admin.businesses.show', $row->business_id) }}">{{ $row->business_name ?? '#'.$row->business_id }}</a>@else deleted @endif</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $row->amount_minor, $row->currency) }}</td>
                    <td>@include('admin.partials.status', ['status' => $row->status])</td>
                    <td class="mono small">{{ $row->arrival_date ?? '—' }}</td>
                    <td class="mono small">{{ $row->failure_code ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">No payouts recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        <p class="muted small">Stripe pays businesses on their own schedule. Gocha only records what Stripe reports.</p>

        <h2>Open reconciliation issues</h2>
        <table>
            <thead><tr><th>#</th><th>Type</th><th>Order</th><th>Stripe object</th><th>First seen</th><th>Last seen</th></tr></thead>
            <tbody>
            @forelse ($issues as $issue)
                <tr>
                    <td class="mono">{{ $issue->id }}</td>
                    <td class="mono">{{ $issue->type }}</td>
                    <td>@if ($issue->order_id)<a href="{{ route('admin.orders.show', $issue->order_id) }}">#{{ $issue->order_id }}</a>@else — @endif</td>
                    <td class="mono small">{{ $issue->stripe_object_id ?? '—' }}</td>
                    <td class="mono small">{{ $issue->first_seen_at }}</td>
                    <td class="mono small">{{ $issue->last_seen_at }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">None open.</td></tr>
            @endforelse
            </tbody>
        </table>
    @endif
@endsection
