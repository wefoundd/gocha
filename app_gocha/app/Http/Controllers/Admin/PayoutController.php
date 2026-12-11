<?php

namespace App\Http\Controllers\Admin;

use App\Models\BusinessStripeAccount;
use App\Models\PaymentLedgerEntry;
use App\Models\PaymentReconciliationIssue;
use App\Models\StripePayout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Payouts overview (3-17, admin, read-only). Reads the 3-14 tables only
 * (docs/design/payments-stripe.md sections 6 and 10): the ledger (what Stripe
 * reported per balance transaction), the payouts Stripe sent to businesses,
 * the connected accounts and the open reconciliation issues. It makes no
 * Stripe call, so it shows what the webhooks and the reconcile job recorded.
 */
class PayoutController extends AdminController
{
    public function index(Request $request): View
    {
        $data = $request->validate(['days' => ['nullable', 'integer', 'in:7,30,90,365']]);
        $days = (int) ($data['days'] ?? 30);

        $since = now()->subDays($days);

        $totals = PaymentLedgerEntry::query()->toBase()
            ->where('occurred_at', '>=', $since)
            ->groupBy('currency')
            ->orderBy('currency')
            ->get([
                'currency',
                DB::raw('count(*) as entries'),
                DB::raw('sum(gross_minor) as gross'),
                DB::raw('sum(coalesce(gocha_fee_minor, 0)) as gocha_fee'),
                DB::raw('sum(coalesce(stripe_fee_minor, 0)) as stripe_fee'),
                DB::raw('sum(net_minor) as net'),
                DB::raw('sum(case when reconciled_at is null then 1 else 0 end) as unreconciled'),
            ]);

        $byBusiness = PaymentLedgerEntry::query()->toBase()
            ->leftJoin('business_listings', 'business_listings.id', '=', 'payment_ledger.business_listing_id')
            ->where('payment_ledger.occurred_at', '>=', $since)
            ->groupBy('payment_ledger.business_listing_id', 'business_listings.name', 'payment_ledger.currency')
            ->orderByRaw('sum(payment_ledger.gross_minor) desc')
            ->limit(50)
            ->get([
                'payment_ledger.business_listing_id as business_id',
                'business_listings.name as business_name',
                'payment_ledger.currency',
                DB::raw('sum(payment_ledger.gross_minor) as gross'),
                DB::raw('sum(coalesce(payment_ledger.gocha_fee_minor, 0)) as gocha_fee'),
                DB::raw('sum(payment_ledger.net_minor) as net'),
            ]);

        $payouts = StripePayout::query()->toBase()
            ->leftJoin('business_listings', 'business_listings.id', '=', 'stripe_payouts.business_listing_id')
            ->orderByDesc('stripe_payouts.id')
            ->limit(50)
            ->get([
                'stripe_payouts.business_listing_id as business_id',
                'business_listings.name as business_name',
                'stripe_payouts.amount_minor',
                'stripe_payouts.currency',
                'stripe_payouts.status',
                'stripe_payouts.arrival_date',
                'stripe_payouts.failure_code',
            ]);

        $accounts = BusinessStripeAccount::query()->toBase()->first([
            DB::raw('count(*) as total'),
            DB::raw('sum(case when charges_enabled = 1 and disconnected_at is null then 1 else 0 end) as charging'),
            DB::raw('sum(case when payouts_enabled = 1 and disconnected_at is null then 1 else 0 end) as paying_out'),
            DB::raw('sum(case when disconnected_at is not null then 1 else 0 end) as disconnected'),
        ]);

        $issues = PaymentReconciliationIssue::query()->toBase()
            ->whereNull('resolved_at')
            ->orderByDesc('last_seen_at')
            ->limit(20)
            ->get(['id', 'type', 'order_id', 'stripe_object_id', 'first_seen_at', 'last_seen_at']);

        return view('admin.payouts.index', [
            'days' => $days,
            'totals' => $totals,
            'byBusiness' => $byBusiness,
            'payouts' => $payouts,
            'accounts' => $accounts,
            'issues' => $issues,
        ]);
    }
}
