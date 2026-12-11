<?php

namespace App\Http\Controllers\Admin;

use App\Models\Order;
use App\Models\Reservation;
use App\Support\OrderStatus;
use App\Support\ReservationStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Orders and reservations (3-17, admin, read-only). The status history is the
 * 3-10 audit trail (`commerce_transitions`). No route here changes an order:
 * every move still goes through CommerceService from the app or the webhook.
 */
class OrderController extends AdminController
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'kind' => ['nullable', 'string', Rule::in(['orders', 'reservations'])],
            'status' => ['nullable', 'string', 'max:32'],
            'business' => ['nullable', 'integer', 'min:1'],
            'customer' => ['nullable', 'integer', 'min:1'],
        ]);
        $kind = $filters['kind'] ?? 'orders';
        $statuses = $kind === 'orders' ? OrderStatus::all() : ReservationStatus::all();
        $status = in_array($filters['status'] ?? null, $statuses, true) ? $filters['status'] : null;

        $query = $kind === 'orders' ? Order::query() : Reservation::query();
        $rows = $query
            ->when($status, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['business'] ?? null, fn ($q, $v) => $q->where('business_listing_id', $v))
            ->when($filters['customer'] ?? null, fn ($q, $v) => $q->where('customer_user_id', $v))
            ->orderByDesc('id')
            ->simplePaginate(50)
            ->withQueryString();

        return view('admin.orders.index', [
            'rows' => $rows,
            'kind' => $kind,
            'statuses' => $statuses,
            'filters' => ['status' => $status, 'business' => $filters['business'] ?? null, 'customer' => $filters['customer'] ?? null],
        ]);
    }

    public function show(Order $order): View
    {
        $order->load(['lines', 'transitions', 'reservation', 'business:id,name,status', 'customer:id,username,email']);

        return view('admin.orders.show', [
            'order' => $order,
            // 3-14 tables, shown once they exist (PR #104).
            'refunds' => Schema::hasTable('order_refunds')
                ? DB::table('order_refunds')->where('order_id', $order->id)->orderBy('seq')->get(['seq', 'amount_minor', 'currency', 'status', 'source', 'failure_reason', 'created_at', 'succeeded_at'])
                : null,
            'disputes' => Schema::hasTable('order_disputes')
                ? DB::table('order_disputes')->where('order_id', $order->id)->orderBy('id')->get(['amount_minor', 'currency', 'reason', 'status', 'evidence_due_by', 'closed_at'])
                : null,
        ]);
    }

    public function showReservation(Reservation $reservation): View
    {
        $reservation->load(['transitions', 'order', 'business:id,name,status', 'customer:id,username,email']);

        return view('admin.orders.reservation', ['reservation' => $reservation]);
    }
}
