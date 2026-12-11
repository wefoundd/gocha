@extends('admin.layout')
@section('title', $listing->name)
@section('content')
    <p class="small"><a href="{{ route('admin.businesses') }}">← Businesses</a></p>
    <h1>{{ $listing->name }} @include('admin.partials.status', ['status' => $listing->status])</h1>

    <div class="card">
        <dl class="facts">
            <dt>Id / slug</dt><dd class="mono">{{ $listing->id }} · {{ $listing->slug }}</dd>
            <dt>Owner</dt><dd>@if ($listing->owner)<a href="{{ route('admin.users.show', $listing->owner->id) }}">{{ $listing->owner->username ?? $listing->owner->email ?? '#'.$listing->owner->id }}</a>@else — @endif</dd>
            <dt>Category</dt><dd>{{ $listing->category ?? '—' }}</dd>
            <dt>Description</dt><dd>{{ $listing->description ?? '—' }}</dd>
            <dt>Address</dt><dd>{{ $listing->no_physical_address ? 'No physical address' : ($listing->address ?? '—') }}</dd>
            <dt>Phone / email</dt><dd>{{ $listing->phone ?? '—' }} · {{ $listing->email ?? '—' }}</dd>
            <dt>Website</dt><dd class="mono">{{ $listing->website ?? '—' }}</dd>
            <dt>Customers can message</dt><dd>{{ $listing->chat_enabled ? 'Yes' : 'No' }}</dd>
            <dt>Verification</dt><dd>@include('admin.partials.status', ['status' => $listing->verification_status])</dd>
            <dt>Submitted</dt><dd class="mono">{{ $listing->submitted_at?->format('Y-m-d H:i') ?? '—' }} UTC</dd>
            <dt>Last review</dt><dd>{{ $listing->reviewed_at?->format('Y-m-d H:i') ?? '—' }}@if ($listing->reviewer) by {{ $listing->reviewer->email ?? $listing->reviewer->username }}@endif</dd>
            @if ($listing->rejection_reason)<dt>Rejection reason</dt><dd>{{ $listing->rejection_reason }}</dd>@endif
            @if ($listing->status === 'suspended')
                <dt>Suspended</dt><dd>{{ $listing->suspended_at?->format('Y-m-d H:i') }} UTC @if ($suspendedBy) by {{ $suspendedBy->email ?? $suspendedBy->username }}@endif</dd>
                <dt>Suspension reason</dt><dd>{{ $listing->suspension_reason }}</dd>
            @endif
            <dt>Open orders / bookings</dt><dd>{{ $openOrders }} / {{ $openReservations }} · <a href="{{ route('admin.orders', ['business' => $listing->id]) }}">orders</a> · <a href="{{ route('admin.orders', ['kind' => 'reservations', 'business' => $listing->id]) }}">reservations</a></dd>
        </dl>
    </div>

    <h2>Actions</h2>
    <div class="actions">
        @if ($listing->status === 'pending_review')
            <form method="post" action="{{ route('admin.businesses.approve', $listing) }}" class="card">
                @csrf
                <b>Approve</b>
                <p class="muted small">Goes live in Discover at once.</p>
                <button type="submit">Approve</button>
            </form>
            <form method="post" action="{{ route('admin.businesses.reject', $listing) }}" class="card">
                @csrf
                <label for="reject-reason">Reject: reason (the owner sees it)</label>
                <textarea id="reject-reason" name="reason" required maxlength="1000">{{ old('reason') }}</textarea>
                <button type="submit" class="danger">Reject</button>
            </form>
        @endif
        @if ($listing->status === 'approved')
            <form method="post" action="{{ route('admin.businesses.suspend', $listing) }}" class="card">
                @csrf
                <label for="suspend-reason">Suspend: reason (the owner sees it)</label>
                <textarea id="suspend-reason" name="reason" required maxlength="1000">{{ old('reason') }}</textarea>
                <p class="muted small">Hidden from Discover. No new chats, customer messages, orders or bookings. Open orders and bookings stay with the owner.</p>
                <button type="submit" class="danger">Suspend</button>
            </form>
        @endif
        @if ($listing->status === 'suspended')
            <form method="post" action="{{ route('admin.businesses.unsuspend', $listing) }}" class="card">
                @csrf
                <b>Unsuspend</b>
                <p class="muted small">Live again in Discover, chats and orders reopen.</p>
                <button type="submit">Unsuspend</button>
            </form>
        @endif
        @if (! in_array($listing->status, ['pending_review', 'approved', 'suspended'], true))
            <p class="muted">No admin action for a {{ str_replace('_', ' ', $listing->status) }} listing. The owner submits it for review.</p>
        @endif
    </div>

    <h2>Verification documents</h2>
    <table>
        <thead><tr><th>#</th><th>Status</th><th>Sent</th><th></th></tr></thead>
        <tbody>
        @forelse ($listing->verificationSubmissions as $submission)
            <tr>
                <td class="mono">{{ $submission->id }}</td>
                <td>@include('admin.partials.status', ['status' => $submission->status])</td>
                <td class="mono small">{{ $submission->created_at?->format('Y-m-d H:i') }}</td>
                <td><a href="{{ route('admin.verifications.show', $submission) }}">Open</a></td>
            </tr>
        @empty
            <tr><td colspan="4" class="muted">None sent.</td></tr>
        @endforelse
        </tbody>
    </table>
@endsection
