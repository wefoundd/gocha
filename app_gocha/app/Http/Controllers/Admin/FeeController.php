<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Admin\AdminPermission;
use App\Admin\Pages\FeeSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Gocha's fee (3-17, admin): the current value, its history, and a change.
 * A change is a new history row and applies to orders created after it:
 * every order keeps the `fee_bps` / `fee_minor` copied at its creation (3-14).
 * Until the 3-14 table exists the page says so and refuses changes.
 */
class FeeController extends AdminController
{
    public function __construct(
        private readonly FeeSettings $fees,
        private readonly AdminAudit $audit,
    ) {}

    public function index(Request $request): View
    {
        $available = $this->fees->available();

        return view('admin.fees.index', [
            'available' => $available,
            'current' => $available ? $this->fees->current() : null,
            'history' => $available ? $this->fees->history() : null,
            'maxFeeBps' => $this->fees->maxFeeBps(),
            'canManage' => $this->admin($request)->allows(AdminPermission::FEES_MANAGE),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        if (! $this->fees->available()) {
            return redirect()->route('admin.fees')->withErrors(['fee' => 'Payments (3-14) are not installed yet. Nothing changed.']);
        }

        $data = $request->validate([
            // Percent with up to two decimals, e.g. 1 or 1.25. Stored as basis points.
            'fee_percent' => ['required', 'numeric', 'regex:/^\d{1,2}(\.\d{1,2})?$/', 'min:0', 'max:'.($this->fees->maxFeeBps() / 100)],
            'refund_returns_fee' => ['required', 'boolean'],
        ]);
        $bps = (int) round(((float) $data['fee_percent']) * 100);
        $refund = (bool) $data['refund_returns_fee'];
        $admin = $this->actingUser($request);

        DB::transaction(function () use ($bps, $refund, $admin) {
            $before = $this->fees->current();
            $id = $this->fees->change($bps, $refund, $admin);
            $this->audit->record('fees.changed', ['PlatformFeeSetting', $id], [
                'fee_bps' => $before['feeBps'],
                'refund_returns_fee' => $before['refundReturnsFee'],
            ], [
                'fee_bps' => $bps,
                'refund_returns_fee' => $refund,
                'applies_to' => 'orders created from now on',
            ]);
        });

        return redirect()->route('admin.fees')->with('admin_notice', 'Fee set to '.FeeSettings::percent($bps).'. It applies to orders created from now on; existing orders keep theirs.');
    }
}
