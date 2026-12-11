<?php

namespace App\Models;

use App\Support\CatalogCurrency;
use App\Support\OrderActor;
use App\Support\OrderKind;
use App\Support\OrderStatus;
use App\Support\OrderTransitions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An order (3-10, docs/design/orders.md). `status` and the money columns are
 * written only by CommerceService, under a row lock. Lines are a snapshot of
 * the catalog at creation and never change.
 */
class Order extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'total_minor' => 'integer',
        'fee_bps' => 'integer',
        'fee_minor' => 'integer',
        'fee_refundable' => 'boolean',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'refund_requested_at' => 'datetime',
        'refunded_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'stock_released_at' => 'datetime',
    ];

    protected $hidden = [
        'idempotency_key', 'request_hash', 'payment_intent_id',
        'stripe_account_id', 'charge_id', 'application_fee_id',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class, 'business_listing_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_user_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('id');
    }

    public function reservation(): HasOne
    {
        return $this->hasOne(Reservation::class);
    }

    public function transitions(): HasMany
    {
        return $this->hasMany(CommerceTransition::class, 'subject_id')
            ->where('subject_type', CommerceTransition::ORDER)
            ->orderBy('id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(OrderRefund::class)->orderBy('seq');
    }

    public function isReservationPayment(): bool
    {
        return $this->kind === OrderKind::RESERVATION;
    }

    /** Money was taken and is owed back: 3-14 refunds it, then calls markOrderRefunded. */
    public function needsRefund(): bool
    {
        return $this->paid_at !== null
            && $this->refund_requested_at !== null
            && $this->refunded_at === null;
    }

    /**
     * @param  string  $viewer  OrderActor::CUSTOMER or OrderActor::BUSINESS
     * @return array<string, mixed>
     */
    public function toPayload(string $viewer, bool $withHistory = false): array
    {
        // The payment of a reservation moves only through the reservation.
        $next = $this->isReservationPayment()
            ? []
            : OrderTransitions::next($this->kind, $this->fulfilment_type, $this->status, $viewer);

        $payload = [
            'id' => $this->id,
            'kind' => $this->kind,
            'status' => $this->status,
            'businessId' => $this->business_listing_id,
            'businessName' => $this->business_name,
            'customerUserId' => $this->customer_user_id,
            'conversationId' => $this->conversation_id,
            'reservationId' => $this->isReservationPayment() ? $this->reservation?->id : null,
            'fulfilment' => [
                'type' => $this->fulfilment_type,
                'address' => $this->delivery_address,
                'pickupNote' => $this->pickup_note,
            ],
            'note' => $this->customer_note,
            'currency' => $this->currency,
            'currencyDecimals' => CatalogCurrency::decimals($this->currency),
            'totalMinor' => $this->total_minor,
            'lines' => $this->lines->map(fn (OrderLine $line) => $line->toPayload())->values()->all(),
            'expiresAt' => in_array($this->status, OrderStatus::unpaid(), true)
                ? $this->expires_at?->toIso8601String()
                : null,
            'paidAt' => $this->paid_at?->toIso8601String(),
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
            // 3-14: true when the customer may open the payment sheet
            // (POST /orders/{id}/payment); the last decline code, if any.
            'payable' => $this->status === OrderStatus::AWAITING_PAYMENT
                && (int) $this->total_minor > 0
                && $this->stripe_account_id !== null,
            'lastPaymentError' => $this->paid_at === null ? $this->last_payment_error : null,
            'refundRequested' => $this->refund_requested_at !== null,
            'refundedAt' => $this->refunded_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            // Viewer flags, like `message.post`: what this viewer may do now.
            'nextStatuses' => $next,
            'canCancel' => in_array(OrderStatus::CANCELLED, $next, true),
            'canSubmit' => $viewer === OrderActor::CUSTOMER
                && in_array(OrderStatus::AWAITING_PAYMENT, $next, true),
        ];

        if ($viewer === OrderActor::BUSINESS) {
            $payload['customerName'] = $this->customer?->name;
            $payload['feeBps'] = $this->fee_bps;
            $payload['feeMinor'] = $this->fee_minor;
            $payload['feeRefundable'] = $this->fee_refundable;
        }

        if ($withHistory) {
            $payload['history'] = $this->transitions
                ->map(fn (CommerceTransition $row) => $row->toPayload())
                ->values()
                ->all();
        }

        return $payload;
    }
}
