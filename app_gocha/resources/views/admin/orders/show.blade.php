@extends('admin.layout')
@section('title', 'Order #'.$order->id)
@section('content')
    <p class="small"><a href="{{ route('admin.orders') }}">← Orders</a></p>
    <h1>Order #{{ $order->id }} @include('admin.partials.status', ['status' => $order->status])</h1>

    <div class="card">
        <dl class="facts">
            <dt>Business</dt><dd>@if ($order->business)<a href="{{ route('admin.businesses.show', $order->business) }}">{{ $order->business->name }}</a> @include('admin.partials.status', ['status' => $order->business->status])@else {{ $order->business_name }} (deleted) @endif</dd>
            <dt>Customer</dt><dd>@if ($order->customer)<a href="{{ route('admin.users.show', $order->customer->id) }}">{{ $order->customer->username ?? $order->customer->email ?? '#'.$order->customer->id }}</a>@else deleted account @endif</dd>
            <dt>Kind</dt><dd>{{ $order->kind === 'reservation' ? 'Payment of a reservation' : 'Order' }}@if ($order->reservation) · <a href="{{ route('admin.reservations.show', $order->reservation) }}">reservation #{{ $order->reservation->id }}</a>@endif</dd>
            <dt>Fulfilment</dt><dd>{{ $order->fulfilment_type ?? '—' }}@if ($order->delivery_address) · {{ $order->delivery_address }}@endif @if ($order->pickup_note) · {{ $order->pickup_note }}@endif</dd>
            <dt>Customer note</dt><dd>{{ $order->customer_note ?? '—' }}</dd>
            <dt>Total</dt><dd class="mono">{{ \App\Admin\Pages\Money::format($order->total_minor, $order->currency) }}</dd>
            <dt>Gocha fee</dt><dd class="mono">@if ($order->fee_bps === null) none (made before payments were on) @else {{ \App\Admin\Pages\FeeSettings::percent($order->fee_bps) }} = {{ \App\Admin\Pages\Money::format($order->fee_minor, $order->currency) }} @endif</dd>
            <dt>Created</dt><dd class="mono">{{ $order->created_at?->format('Y-m-d H:i') }} UTC</dd>
            @if ($order->paid_at)<dt>Paid</dt><dd class="mono">{{ $order->paid_at->format('Y-m-d H:i') }} UTC</dd>@endif
            @if ($order->refund_requested_at)<dt>Refund requested</dt><dd class="mono">{{ $order->refund_requested_at->format('Y-m-d H:i') }} UTC</dd>@endif
            @if ($order->refunded_at)<dt>Refunded</dt><dd class="mono">{{ $order->refunded_at->format('Y-m-d H:i') }} UTC</dd>@endif
            @if ($order->cancelled_at)<dt>Cancelled</dt><dd class="mono">{{ $order->cancelled_at->format('Y-m-d H:i') }} UTC</dd>@endif
        </dl>
    </div>

    <h2>Lines</h2>
    <table>
        <thead><tr><th>Item</th><th>Options</th><th class="num">Unit</th><th class="num">Qty</th><th class="num">Line</th></tr></thead>
        <tbody>
        @foreach ($order->lines as $line)
            <tr>
                <td>{{ $line->name }}</td>
                <td class="small">{{ collect($line->options ?? [])->map(fn ($o) => ($o['group'] ?? '').': '.($o['value'] ?? ''))->implode(', ') ?: '—' }}</td>
                <td class="num mono">{{ \App\Admin\Pages\Money::format($line->unit_price_minor, $order->currency) }}</td>
                <td class="num">{{ $line->quantity }}</td>
                <td class="num mono">{{ \App\Admin\Pages\Money::format($line->line_total_minor, $order->currency) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <h2>Status history</h2>
    @include('admin.orders._history', ['transitions' => $order->transitions])

    @if ($refunds !== null)
        <h2>Refunds</h2>
        <table>
            <thead><tr><th>#</th><th class="num">Amount</th><th>Status</th><th>Source</th><th>Failure</th><th>Created (UTC)</th></tr></thead>
            <tbody>
            @forelse ($refunds as $refund)
                <tr>
                    <td class="mono">{{ $refund->seq }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $refund->amount_minor, $refund->currency) }}</td>
                    <td>@include('admin.partials.status', ['status' => $refund->status])</td>
                    <td>{{ $refund->source }}</td>
                    <td class="mono small">{{ $refund->failure_reason ?? '—' }}</td>
                    <td class="mono small">{{ $refund->created_at }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">None.</td></tr>
            @endforelse
            </tbody>
        </table>
    @endif

    @if ($disputes !== null && $disputes->isNotEmpty())
        <h2>Disputes</h2>
        <table>
            <thead><tr><th class="num">Amount</th><th>Reason</th><th>Status</th><th>Evidence due</th><th>Closed</th></tr></thead>
            <tbody>
            @foreach ($disputes as $dispute)
                <tr>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format((int) $dispute->amount_minor, $dispute->currency) }}</td>
                    <td>{{ $dispute->reason ?? '—' }}</td>
                    <td>@include('admin.partials.status', ['status' => $dispute->status])</td>
                    <td class="mono small">{{ $dispute->evidence_due_by ?? '—' }}</td>
                    <td class="mono small">{{ $dispute->closed_at ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <p class="muted small">Read only. No admin action changes an order.</p>
@endsection
