<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Admin\AdminPermission;
use App\Models\PlatformFeeSetting;
use App\Services\Payments\PlatformFeeSettings;
use App\Support\PlatformFee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Gocha's fee (3-17, admin): the current value, its history, and a change.
 * Reads and changes go through 3-14's PlatformFeeSettings, the same rule as
 * `PUT /api/admin/payments/fee`: a change is a new history row and applies to
 * orders created after it, because every order keeps the `fee_bps` /
 * `fee_minor` / `fee_refundable` copied at its creation.
 */
class FeeController extends AdminController
{
    public function __construct(
        private readonly PlatformFeeSettings $fees,
        private readonly AdminAudit $audit,
    ) {}

    public function index(Request $request): View
    {
        $latest = PlatformFeeSetting::query()->orderByDesc('id')->first();

        $history = PlatformFeeSetting::query()
            ->leftJoin('users', 'users.id', '=', 'platform_fee_settings.changed_by_user_id')
            ->select('platform_fee_settings.*', 'users.email as changed_by_email', 'users.username as changed_by_username')
            ->orderByDesc('platform_fee_settings.id')
            ->simplePaginate(50)
            ->withQueryString();

        return view('admin.fees.index', [
            'current' => $this->fees->current() + [
                'since' => $latest?->effective_at,
                'isDefault' => $latest === null,
            ],
            'history' => $history,
            'maxFeeBps' => $this->maxFeeBps(),
            'canManage' => $this->admin($request)->allows(AdminPermission::FEES_MANAGE),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            // Percent with up to two decimals, e.g. 1 or 1.25. Stored as basis points.
            'fee_percent' => ['required', 'numeric', 'regex:/^\d{1,2}(\.\d{1,2})?$/', 'min:0', 'max:'.($this->maxFeeBps() / 100)],
            'refund_returns_fee' => ['required', 'boolean'],
        ]);
        $bps = (int) round(((float) $data['fee_percent']) * 100);
        $refund = (bool) $data['refund_returns_fee'];
        $admin = $this->actingUser($request);

        DB::transaction(function () use ($bps, $refund, $admin) {
            $before = $this->fees->current();
            $row = $this->fees->change($bps, $refund, $admin);
            $this->audit->record('fees.changed', ['PlatformFeeSetting', $row->id], [
                'fee_bps' => $before['feeBps'],
                'refund_returns_fee' => $before['refundReturnsFee'],
            ], [
                'fee_bps' => $bps,
                'refund_returns_fee' => $refund,
                'applies_to' => 'orders created from now on',
            ]);
        });

        return redirect()->route('admin.fees')->with('admin_notice', 'Fee set to '.PlatformFee::percent($bps).'. It applies to orders created from now on; existing orders keep theirs.');
    }

    private function maxFeeBps(): int
    {
        return (int) config('payments.max_fee_bps');
    }
}
