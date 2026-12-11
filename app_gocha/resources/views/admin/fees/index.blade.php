@extends('admin.layout')
@section('title', 'Fees')
@section('content')
    <h1>Gocha fee</h1>
    @if (! $available)
        <div class="warnbox">
            Payments are not installed on this server yet. The fee table comes with the Stripe build (3-14, PR #104).
            This page shows the fee and its history, and changes it, once that is merged and migrated.
        </div>
        <p class="muted">Until then no order carries a fee: orders keep <span class="mono">fee_bps</span> empty.</p>
    @else
        <div class="grid">
            <div class="card stat"><b>{{ \App\Admin\Pages\FeeSettings::percent($current['feeBps']) }}</b><span class="muted">current fee ({{ $current['feeBps'] }} basis points)</span></div>
            <div class="card stat"><b>{{ $current['refundReturnsFee'] ? 'Yes' : 'No' }}</b><span class="muted">fee returned on refunds, in proportion</span></div>
            <div class="card stat"><b>{{ $current['since']?->format('Y-m-d') ?? 'default' }}</b><span class="muted">{{ $current['isDefault'] ? 'no change made yet: the config default applies' : 'in effect since (UTC)' }}</span></div>
        </div>

        @if ($canManage)
            <h2>Change</h2>
            <form method="post" action="{{ route('admin.fees.update') }}" class="card">
                @csrf
                <div class="filters">
                    <div>
                        <label for="fee_percent">Fee in % (0 to {{ number_format($maxFeeBps / 100, 2) }})</label>
                        <input id="fee_percent" name="fee_percent" type="text" inputmode="decimal" required value="{{ old('fee_percent', number_format($current['feeBps'] / 100, 2, '.', '')) }}">
                    </div>
                    <div>
                        <label for="refund_returns_fee">Return the fee on refunds</label>
                        <select id="refund_returns_fee" name="refund_returns_fee">
                            <option value="1" @selected(old('refund_returns_fee', $current['refundReturnsFee'] ? '1' : '0') === '1')>Yes, in proportion</option>
                            <option value="0" @selected(old('refund_returns_fee', $current['refundReturnsFee'] ? '1' : '0') === '0')>No</option>
                        </select>
                    </div>
                </div>
                <p class="muted small">Applies to orders created after the change. Every order keeps the fee it was created with.</p>
                <button type="submit">Save new fee</button>
            </form>
        @endif

        <h2>History</h2>
        <table>
            <thead><tr><th>From (UTC)</th><th class="num">Fee</th><th>Refund returns fee</th><th>Changed by</th></tr></thead>
            <tbody>
            @forelse ($history as $row)
                <tr>
                    <td class="mono small">{{ $row->effective_at }}</td>
                    <td class="num mono">{{ \App\Admin\Pages\FeeSettings::percent((int) $row->fee_bps) }}</td>
                    <td>{{ $row->refund_returns_fee ? 'Yes' : 'No' }}</td>
                    <td>{{ $row->changed_by_email ?? $row->changed_by_username ?? ($row->changed_by_user_id ? '#'.$row->changed_by_user_id : '—') }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">No change yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        @include('admin.partials.pager', ['rows' => $history])
    @endif
@endsection
