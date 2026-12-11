@extends('admin.layout')
@section('title', $kind === 'orders' ? 'Orders' : 'Reservations')
@section('content')
    <h1>{{ $kind === 'orders' ? 'Orders' : 'Reservations' }}</h1>
    <nav class="tabs">
        <a href="{{ route('admin.orders', ['business' => $filters['business'], 'customer' => $filters['customer']]) }}" class="{{ $kind === 'orders' ? 'current' : '' }}">Orders</a>
        <a href="{{ route('admin.orders', ['kind' => 'reservations', 'business' => $filters['business'], 'customer' => $filters['customer']]) }}" class="{{ $kind === 'reservations' ? 'current' : '' }}">Reservations</a>
    </nav>
    <form method="get" action="{{ route('admin.orders') }}" class="card filters">
        <input type="hidden" name="kind" value="{{ $kind }}">
        <div>
            <label for="status">Status</label>
            <select id="status" name="status">
                <option value="">any</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ str_replace('_', ' ', $status) }}</option>
                @endforeach
            </select>
        </div>
        <div><label for="business">Business id</label><input id="business" name="business" type="text" inputmode="numeric" value="{{ $filters['business'] }}"></div>
        <div><label for="customer">Customer user id</label><input id="customer" name="customer" type="text" inputmode="numeric" value="{{ $filters['customer'] }}"></div>
        <div><button type="submit">Filter</button></div>
    </form>

    <table>
        @if ($kind === 'orders')
            <thead><tr><th>#</th><th>Business</th><th>Customer</th><th>Status</th><th class="num">Total</th><th class="num">Gocha fee</th><th>Created (UTC)</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="mono"><a href="{{ route('admin.orders.show', $row) }}">{{ $row->id }}</a>@if ($row->kind === 'reservation') <span class="tag">booking</span>@endif</td>
                    <td>{{ $row->business_name }}<div class="muted small mono">#{{ $row->business_listing_id ?? 'deleted' }}</div></td>
                    <td class="mono">{{ $row->customer_user_id ?? 'deleted' }}</td>
                    <td>@include('admin.partials.status', ['status' => $row->status])</td>
                    <td class="num mono">{{ \App\Admin\Pages\Money::format($row->total_minor, $row->currency) }}</td>
                    <td class="num mono">{{ $row->fee_minor === null ? '—' : \App\Admin\Pages\Money::format($row->fee_minor, $row->currency) }}</td>
                    <td class="mono small">{{ $row->created_at?->format('Y-m-d H:i') }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">No orders match.</td></tr>
            @endforelse
            </tbody>
        @else
            <thead><tr><th>#</th><th>Service</th><th>Business</th><th>Customer</th><th>Status</th><th>Starts (UTC)</th><th>Party</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="mono"><a href="{{ route('admin.reservations.show', $row) }}">{{ $row->id }}</a></td>
                    <td>{{ $row->service_name }}</td>
                    <td class="mono">#{{ $row->business_listing_id ?? 'deleted' }}</td>
                    <td class="mono">{{ $row->customer_user_id ?? 'deleted' }}</td>
                    <td>@include('admin.partials.status', ['status' => $row->status])</td>
                    <td class="mono small">{{ $row->starts_at?->format('Y-m-d H:i') }}</td>
                    <td>{{ $row->party_size }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">No reservations match.</td></tr>
            @endforelse
            </tbody>
        @endif
    </table>
    @include('admin.partials.pager', ['rows' => $rows])
    <p class="muted small">Read only. Orders change only through the app and the payment webhook.</p>
@endsection
