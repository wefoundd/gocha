<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformFeeSetting;
use App\Services\Payments\PlatformFeeSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Gocha's fee (3-14): the percentage, and whether it is returned on refunds
 * (PLAN Q9). A change is a new history row and applies to orders created
 * after it. The admin page is 3-17; this is its API.
 */
class AdminPaymentSettingsController extends Controller
{
    public function __construct(private readonly PlatformFeeSettings $fees) {}

    /** GET /admin/payments/fee */
    public function show(): JsonResponse
    {
        return response()->json($this->payload());
    }

    /** PUT /admin/payments/fee `{feeBps?, refundReturnsFee?}` */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'feeBps' => ['required_without:refundReturnsFee', 'integer', 'min:0', 'max:'.config('payments.max_fee_bps')],
            'refundReturnsFee' => ['required_without:feeBps', 'boolean'],
        ]);

        $this->fees->change(
            isset($data['feeBps']) ? (int) $data['feeBps'] : null,
            array_key_exists('refundReturnsFee', $data) ? (bool) $data['refundReturnsFee'] : null,
            $request->user(),
        );

        return response()->json($this->payload());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'fee' => [...$this->fees->current(), 'maxFeeBps' => (int) config('payments.max_fee_bps')],
            'history' => PlatformFeeSetting::query()->orderByDesc('id')->limit(50)->get()
                ->map(fn (PlatformFeeSetting $row) => $row->toPayload())->all(),
        ];
    }
}
