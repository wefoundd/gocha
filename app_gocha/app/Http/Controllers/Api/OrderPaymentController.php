<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\Order;
use App\Services\Payments\OrderPaymentService;
use App\Services\Payments\Payments;
use App\Services\Payments\RefundService;
use App\Support\OrderActor;
use App\Support\OrderStatus;
use App\Support\RefundStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Paying and refunding an order (3-14, docs/design/payments-stripe.md
 * sections 2 and 4). Neither route marks an order paid or refunded: the
 * Stripe webhook does.
 */
class OrderPaymentController extends Controller
{
    /**
     * POST /orders/{order}/payment: the customer starts (or resumes) payment
     * of an order waiting for it. Returns what the payment sheet needs. 404
     * while payments are switched off.
     */
    public function start(Order $order, OrderPaymentService $payments): JsonResponse
    {
        abort_unless(Payments::enabled(), 404);
        $this->authorize('pay', $order);

        return response()->json(['payment' => $payments->start($order)])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * POST /businesses/mine/{businessListing}/orders/{order}/refunds: the
     * owner refunds part (`amountMinor`) or all of a paid order, including a
     * reservation's payment. The order becomes `refunded` only when Stripe
     * confirms a full refund.
     */
    public function refund(Request $request, BusinessListing $businessListing, Order $order, RefundService $refunds): JsonResponse
    {
        $this->authorize('manageOrders', $businessListing);
        abort_if(
            (int) $order->business_listing_id !== (int) $businessListing->id || $order->status === OrderStatus::DRAFT,
            404,
        );

        $data = $request->validate([
            'amountMinor' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:'.config('orders.limits.reason_max')],
        ]);

        $refund = $refunds->refundByBusiness(
            $order,
            $request->user(),
            isset($data['amountMinor']) ? (int) $data['amountMinor'] : null,
            $data['reason'] ?? null,
        );

        $order = $order->fresh(['lines', 'reservation', 'customer', 'transitions']);

        // 202: Stripe did not answer yet. The refund keeps its amount and is
        // sent again with the same key (the sweep, or the owner's next tap).
        return response()->json([
            'refund' => $refund->toPayload(),
            'order' => $order->toPayload(OrderActor::BUSINESS, withHistory: true),
        ], $refund->status === RefundStatus::CREATED ? 202 : 201);
    }
}
