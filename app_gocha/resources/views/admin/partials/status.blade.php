{{-- A status word as a coloured tag: @include('admin.partials.status', ['status' => $row->status]) --}}
@php
    $tone = match ((string) $status) {
        'approved', 'verified', 'resolved', 'paid', 'delivered', 'completed', 'confirmed', 'paid_out', 'active', 'on' => 'ok',
        'pending_review', 'pending', 'open', 'awaiting_payment', 'requested', 'draft', 'in_transit' => 'warn',
        'rejected', 'suspended', 'disabled', 'cancelled', 'expired', 'refunded', 'declined', 'no_show', 'failed', 'off' => 'bad',
        default => '',
    };
@endphp
<span class="tag {{ $tone }}">{{ str_replace('_', ' ', (string) $status) }}</span>
