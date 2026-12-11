@extends('admin.layout')
@section('title', 'Reservation #'.$reservation->id)
@section('content')
    <p class="small"><a href="{{ route('admin.orders', ['kind' => 'reservations']) }}">← Reservations</a></p>
    <h1>Reservation #{{ $reservation->id }} @include('admin.partials.status', ['status' => $reservation->status])</h1>

    <div class="card">
        <dl class="facts">
            <dt>Business</dt><dd>@if ($reservation->business)<a href="{{ route('admin.businesses.show', $reservation->business) }}">{{ $reservation->business->name }}</a> @include('admin.partials.status', ['status' => $reservation->business->status])@else deleted @endif</dd>
            <dt>Customer</dt><dd>@if ($reservation->customer)<a href="{{ route('admin.users.show', $reservation->customer->id) }}">{{ $reservation->customer->username ?? $reservation->customer->email ?? '#'.$reservation->customer->id }}</a>@else deleted account @endif</dd>
            <dt>Service</dt><dd>{{ $reservation->service_name }} · {{ $reservation->duration_minutes }} min · {{ \App\Admin\Pages\Money::format($reservation->price_minor, $reservation->currency) }}</dd>
            <dt>Time (UTC)</dt><dd class="mono">{{ $reservation->starts_at?->format('Y-m-d H:i') }} → {{ $reservation->ends_at?->format('H:i') }}</dd>
            <dt>Party</dt><dd>{{ $reservation->party_size }}</dd>
            <dt>Customer note</dt><dd>{{ $reservation->customer_note ?? '—' }}</dd>
            <dt>Payment</dt><dd>{{ $reservation->payment_mode }}@if ($reservation->order) · <a href="{{ route('admin.orders.show', $reservation->order) }}">order #{{ $reservation->order->id }}</a> @include('admin.partials.status', ['status' => $reservation->order->status])@endif</dd>
        </dl>
    </div>

    <h2>Status history</h2>
    @include('admin.orders._history', ['transitions' => $reservation->transitions])
    <p class="muted small">Read only. No admin action changes a reservation.</p>
@endsection
