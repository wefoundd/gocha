<?php

namespace App\Models;

use App\Support\CatalogCurrency;
use App\Support\OrderActor;
use App\Support\ReservationStatus;
use App\Support\ReservationTransitions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A booking of a service item (3-10, docs/design/orders.md). `status` is
 * written only by CommerceService, under a row lock. A paid reservation points
 * at the order that carries its payment.
 */
class Reservation extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'duration_minutes' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'party_size' => 'integer',
        'price_minor' => 'integer',
        'confirmed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected $hidden = ['idempotency_key', 'request_hash'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class, 'business_listing_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_user_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function transitions(): HasMany
    {
        return $this->hasMany(CommerceTransition::class, 'subject_id')
            ->where('subject_type', CommerceTransition::RESERVATION)
            ->orderBy('id');
    }

    /**
     * @param  string  $viewer  OrderActor::CUSTOMER or OrderActor::BUSINESS
     * @return array<string, mixed>
     */
    public function toPayload(string $viewer, bool $withHistory = false): array
    {
        $started = $this->starts_at !== null && ! $this->starts_at->isFuture();
        $next = array_values(array_filter(
            ReservationTransitions::next($this->status, $viewer),
            fn (string $to) => match ($to) {
                // Done and no-show only once it started; a confirmed booking
                // that started is no longer the customer's to cancel.
                ReservationStatus::COMPLETED, ReservationStatus::NO_SHOW => $started,
                ReservationStatus::CANCELLED => ! ($viewer === OrderActor::CUSTOMER
                    && $started
                    && $this->status === ReservationStatus::CONFIRMED),
                default => true,
            },
        ));
        $order = $this->order;

        $payload = [
            'id' => $this->id,
            'status' => $this->status,
            'businessId' => $this->business_listing_id,
            'businessName' => $this->business_name,
            'customerUserId' => $this->customer_user_id,
            'conversationId' => $this->conversation_id,
            'itemId' => $this->catalog_item_id,
            'serviceName' => $this->service_name,
            'durationMinutes' => $this->duration_minutes,
            'startsAt' => $this->starts_at?->toIso8601String(),
            'endsAt' => $this->ends_at?->toIso8601String(),
            'partySize' => $this->party_size,
            'note' => $this->customer_note,
            'paymentMode' => $this->payment_mode,
            'priceMinor' => $this->price_minor,
            'currency' => $this->currency,
            'currencyDecimals' => CatalogCurrency::decimals($this->currency),
            // The payment, when there is one: pay it like any order.
            'payment' => $order ? [
                'orderId' => $order->id,
                'status' => $order->status,
                'totalMinor' => $order->total_minor,
                'expiresAt' => $order->paid_at === null ? $order->expires_at?->toIso8601String() : null,
                'paidAt' => $order->paid_at?->toIso8601String(),
                'refundRequested' => $order->refund_requested_at !== null,
                'refundedAt' => $order->refunded_at?->toIso8601String(),
            ] : null,
            'confirmedAt' => $this->confirmed_at?->toIso8601String(),
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'nextStatuses' => $next,
            'canCancel' => in_array(ReservationStatus::CANCELLED, $next, true),
        ];

        if ($viewer === OrderActor::BUSINESS) {
            $payload['customerName'] = $this->customer?->name;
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
