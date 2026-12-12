<?php

namespace App\Services\Commerce;

use App\Exceptions\OrderException;
use App\Exceptions\PaymentException;
use App\Jobs\Payments\CancelOrderPaymentIntent;
use App\Jobs\Payments\RefundOrder;
use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\CommerceTransition;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Reservation;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Payments\PaymentTerms;
use App\Services\Safety\ContentFilter;
use App\Support\BusinessListingStatus;
use App\Support\CatalogItemType;
use App\Support\CatalogOptionSelection;
use App\Support\CommerceReason;
use App\Support\CommerceText;
use App\Support\FulfilmentType;
use App\Support\OrderActor;
use App\Support\OrderKind;
use App\Support\OrderStatus;
use App\Support\OrderTransitions;
use App\Support\ReservationPaymentMode;
use App\Support\ReservationStatus;
use App\Support\ReservationTransitions;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Orders and reservations (3-10, docs/design/orders.md).
 *
 * Every status change of an order or a reservation happens here, in one
 * transaction, on rows read again under a lock, checked against
 * OrderTransitions / ReservationTransitions, and written to the audit trail
 * (`commerce_transitions`). Do not write `orders.status`,
 * `reservations.status` or `catalog_items.stock` for an order anywhere else.
 *
 * Lock order, always the same so two requests cannot deadlock (section 5 of
 * the design note says why each step is where it is):
 *   0. the conversation row, shared, when a create names a chat (a message
 *      send locks the conversation, then its insert locks the sender's user
 *      row; account deletion locks the user's conversations first too),
 *   1. the acting user's row (customer or owner): every customer and owner
 *      call takes it first, so the per-customer caps hold and the audit row's
 *      user reference never waits behind an order lock,
 *   2. the business listing row: shared when creating and before an
 *      existing order or reservation is locked (lockOrder, lockReservation;
 *      a status change takes it anyway, see lockBusinessOf), exclusive when
 *      the business or its owner's account is deleted,
 *   3. the reservation row (when one is involved),
 *   4. the order row,
 *   5. catalog item rows, in ascending id (a deletion that closes several
 *      orders and bookings takes all of its items in one pass, settleDeletion).
 * The system (payment webhook, expiry job, refunds) starts at step 2.
 *
 * Nothing here marks an order paid for a client. `markOrderPaid` and
 * `markOrderRefunded` are for the payment webhook (3-14) only.
 *
 * Payments (3-14, docs/design/payments-stripe.md): the fee, the Q9 refund
 * rule and the Stripe account are copied onto the order at creation
 * (PaymentTerms), which also refuses a priced order the business cannot
 * charge. This class never calls Stripe. When it asks for a refund
 * (`requestRefund`) or closes an unpaid order that has a PaymentIntent, it
 * queues a job after the transaction commits; the payment services come back
 * in through `withLockedOrder`.
 */
class CommerceService
{
    public function __construct(
        private readonly ContentFilter $filter,
        private readonly CommerceCards $cards,
        private readonly PaymentTerms $terms,
    ) {}

    // ---------------------------------------------------------------------
    // Orders: customer
    // ---------------------------------------------------------------------

    /**
     * Place an order from a business's catalog. Idempotent per customer and
     * `idempotencyKey`: a repeat returns the first order and changes nothing.
     *
     * @param  array{
     *     idempotencyKey: string,
     *     fulfilment: string,
     *     address?: string|null,
     *     pickupNote?: string|null,
     *     note?: string|null,
     *     conversationId?: int|null,
     *     draft?: bool,
     *     lines: list<array{itemId: int, quantity: int, options?: list<int>}>
     * }  $data
     * @return array{0: Order, 1: bool} the order, and whether this call created it
     */
    public function placeOrder(User $customer, BusinessListing $business, array $data): array
    {
        $key = (string) $data['idempotencyKey'];
        $fulfilment = (string) $data['fulfilment'];
        $isDelivery = $fulfilment === FulfilmentType::DELIVERY;

        $lines = [];
        foreach ($data['lines'] as $line) {
            $options = array_map('intval', $line['options'] ?? []);
            sort($options);
            $lines[] = [
                'itemId' => (int) $line['itemId'],
                'quantity' => (int) $line['quantity'],
                'options' => $options,
            ];
        }

        $input = [
            'fulfilment' => $fulfilment,
            'address' => $isDelivery ? $this->text($data['address'] ?? null) : null,
            'pickupNote' => $isDelivery ? null : $this->text($data['pickupNote'] ?? null),
            'note' => $this->text($data['note'] ?? null),
            'conversationId' => isset($data['conversationId']) ? (int) $data['conversationId'] : null,
            'draft' => (bool) ($data['draft'] ?? false),
            'lines' => $lines,
        ];
        $hash = $this->requestHash('order', (int) $business->id, $input);

        if ($existing = $this->replayedOrder($customer, $key, $hash)) {
            return [$this->withOrderCard($existing), false];
        }

        $this->assertMayBuyFrom($customer, $business);

        // The open-orders cap is checked inside the transaction, under the
        // customer's lock: two orders sent at once cannot both slip under it.
        try {
            $order = DB::transaction(
                fn () => $this->createOrder($customer, (int) $business->id, $key, $hash, $input),
            );
        } catch (UniqueConstraintViolationException $e) {
            // The same key arrived twice at once: the other request won, and
            // this transaction rolled back, stock included.
            if ($existing = $this->replayedOrder($customer, $key, $hash)) {
                return [$this->withOrderCard($existing), false];
            }
            throw $e;
        }

        return [$this->withOrderCard($this->freshOrder($order)), true];
    }

    /**
     * Draft → awaiting payment. The payment window starts again.
     *
     * `$conversationId` (4-09): a draft made without a chat (Gocha AI chat) may
     * name the customer's business chat with this business now. The order then
     * gets its one card there, written after the commit as for a new order, so
     * the business sees and hears of it like any other. Ignored when the draft
     * already has a chat. The chat is locked first, shared (step 0 of the lock
     * order, as on create): the UPDATE checks the conversation key.
     */
    public function submitOrder(Order $order, User $customer, ?int $conversationId = null): Order
    {
        $submitted = DB::transaction(function () use ($order, $customer, $conversationId) {
            if ($conversationId !== null) {
                Conversation::query()->whereKey($conversationId)->sharedLock()->first();
            }
            $this->lockUser($customer);
            [$locked] = $this->lockOrder((int) $order->id);
            $this->assertCustomer($locked->customer_user_id, $customer);

            // Submitting is placing the order: the same checks as creating it.
            // A draft can sit for a while; the business may have closed or a
            // block been made since.
            if ($locked->status === OrderStatus::DRAFT) {
                $business = $this->approvedBusiness((int) $locked->business_listing_id);
                if (UserBlock::existsBetween((int) $customer->id, (int) $business->owner_user_id)) {
                    throw new OrderException('FORBIDDEN', 'You cannot order from this business.', 403);
                }
                $this->confirmPaymentTerms($locked, $business);
                if ($conversationId !== null && $locked->conversation_id === null && ! $locked->isReservationPayment()) {
                    $locked->conversation_id = $this->conversationFor($customer, $business, $conversationId);
                }
            }

            $this->moveOrder($locked, OrderStatus::AWAITING_PAYMENT, OrderActor::CUSTOMER, $customer, CommerceReason::SUBMITTED);
            $this->settleIfFree($locked);

            return $locked;
        });

        return $this->withOrderCard($this->freshOrder($submitted));
    }

    /** A customer may cancel only while nothing was paid. */
    public function cancelOrderAsCustomer(Order $order, User $customer, ?string $note = null): Order
    {
        return $this->freshOrder(DB::transaction(function () use ($order, $customer, $note) {
            $this->lockUser($customer);
            [$locked] = $this->lockOrder((int) $order->id);
            $this->assertCustomer($locked->customer_user_id, $customer);
            $this->assertOrdinaryOrder($locked);

            $this->moveOrder(
                $locked,
                OrderStatus::CANCELLED,
                OrderActor::CUSTOMER,
                $customer,
                CommerceReason::CUSTOMER_CANCELLED,
                $this->text($note),
            );

            return $locked;
        }));
    }

    // ---------------------------------------------------------------------
    // Orders: business owner
    // ---------------------------------------------------------------------

    /**
     * A fulfilment step, or a cancel / decline. `$refund` applies to a cancel
     * of an order that was paid: true (the default) asks for the money to go
     * back; 3-14 makes the refund and then calls markOrderRefunded. `false`
     * (the business keeps the payment) is accepted only from `ready` (a pickup
     * nobody collected) or `out_for_delivery` (a delivery that failed);
     * anywhere else it is refused with 422 REFUND_REQUIRED.
     */
    public function transitionOrderAsBusiness(
        Order $order,
        User $owner,
        string $to,
        ?bool $refund = null,
        ?string $note = null,
    ): Order {
        return $this->freshOrder(DB::transaction(function () use ($order, $owner, $to, $refund, $note) {
            $this->lockUser($owner);
            [$locked] = $this->lockOrder((int) $order->id);
            $this->assertOwner($locked->business_listing_id, $owner);
            $this->assertOrdinaryOrder($locked);

            $cancel = $to === OrderStatus::CANCELLED;
            if ($cancel && $locked->paid_at !== null) {
                $keep = $refund === false;
                $from = (string) $locked->status;
                if (
                    $keep
                    && ! in_array($from, OrderTransitions::businessMayKeepPayment(), true)
                    && OrderTransitions::allows($locked->kind, $from, OrderStatus::CANCELLED, OrderActor::BUSINESS)
                ) {
                    throw new OrderException(
                        'REFUND_REQUIRED',
                        'A paid order can be cancelled only with a refund at this stage.',
                        422,
                        ['status' => $from],
                    );
                }
                if (! $keep) {
                    $this->requestRefund($locked);
                }
            }

            $this->moveOrder(
                $locked,
                $to,
                OrderActor::BUSINESS,
                $owner,
                $cancel ? CommerceReason::BUSINESS_CANCELLED : CommerceReason::BUSINESS_UPDATE,
                $this->text($note),
            );

            return $locked;
        }));
    }

    // ---------------------------------------------------------------------
    // Orders: system (payment webhook in 3-14, expiry job). No HTTP route.
    // ---------------------------------------------------------------------

    /**
     * Remember the order's PaymentIntent. One per order: a second call returns
     * the first id, so 3-14 can create the intent with a Stripe idempotency
     * key of the order id and call this safely on a retry.
     */
    public function attachPaymentIntent(int $orderId, string $paymentIntentId): string
    {
        return DB::transaction(function () use ($orderId, $paymentIntentId) {
            [$order] = $this->lockOrder($orderId);

            if ($order->payment_intent_id !== null) {
                return (string) $order->payment_intent_id;
            }
            if ($order->status !== OrderStatus::AWAITING_PAYMENT) {
                throw $this->staleOrder($order, 'This order is not waiting for payment.');
            }

            $order->payment_intent_id = $paymentIntentId;
            $order->save();

            return $paymentIntentId;
        });
    }

    /**
     * The payment succeeded. Called only by the verified payment webhook
     * (3-14); safe to call again for the same event.
     *
     * - awaiting payment: the order becomes `paid`.
     * - already paid (or further along): nothing changes.
     * - cancelled or expired meanwhile (its stock or slot is gone): the money
     *   is recorded and a refund is requested; check `$order->needsRefund()`.
     * - a different intent, amount or currency than the order's: refused.
     */
    public function markOrderPaid(int $orderId, string $paymentIntentId, int $amountMinor, string $currency): Order
    {
        return $this->freshOrder(DB::transaction(function () use ($orderId, $paymentIntentId, $amountMinor, $currency) {
            [$order] = $this->lockOrder($orderId);

            if ($order->payment_intent_id !== null && $order->payment_intent_id !== $paymentIntentId) {
                throw new OrderException(
                    'PAYMENT_INTENT_MISMATCH',
                    'This order belongs to another payment.',
                    409,
                    ['orderId' => $order->id],
                );
            }
            if ($amountMinor !== (int) $order->total_minor || strtoupper($currency) !== $order->currency) {
                throw new OrderException(
                    'AMOUNT_MISMATCH',
                    'The payment does not match the order total.',
                    409,
                    ['orderId' => $order->id],
                );
            }
            if ($order->paid_at !== null) {
                return $order;
            }

            $order->payment_intent_id = $paymentIntentId;

            // The business is gone (deleted, or its owner deleted their
            // account): nobody can fulfil the order, so it is never marked
            // paid. Close it if it was still open, then record the money as a
            // late payment to refund.
            if ($this->businessGone($order) && in_array($order->status, OrderStatus::unpaid(), true)) {
                $this->moveOrder($order, OrderStatus::CANCELLED, OrderActor::SYSTEM, null, CommerceReason::BUSINESS_DELETED);
            }

            if ($order->status === OrderStatus::AWAITING_PAYMENT) {
                $this->moveOrder($order, OrderStatus::PAID, OrderActor::SYSTEM, null, CommerceReason::PAYMENT_SUCCEEDED);

                return $order;
            }

            if (in_array($order->status, [OrderStatus::CANCELLED, OrderStatus::EXPIRED], true)) {
                $order->paid_at = now();
                $this->requestRefund($order);
                $order->save();
                $this->audit(
                    CommerceTransition::ORDER,
                    (int) $order->id,
                    OrderActor::SYSTEM,
                    null,
                    $order->status,
                    $order->status,
                    CommerceReason::LATE_PAYMENT,
                );

                return $order;
            }

            throw $this->staleOrder($order, 'This order is not waiting for payment.');
        }));
    }

    /**
     * The whole payment went back. Called only by the payment webhook (3-14);
     * safe to call again. A partial refund does not change the status.
     * `$reason` is one of CommerceReason::refund().
     */
    public function markOrderRefunded(int $orderId, string $reason = CommerceReason::REFUNDED): Order
    {
        if (! in_array($reason, CommerceReason::refund(), true)) {
            throw new \InvalidArgumentException('Unknown refund reason: '.substr($reason, 0, 48));
        }

        return $this->freshOrder(DB::transaction(function () use ($orderId, $reason) {
            [$order] = $this->lockOrder($orderId);

            if ($order->status === OrderStatus::REFUNDED) {
                return $order;
            }
            if ($order->paid_at === null) {
                throw $this->staleOrder($order, 'This order was never paid.');
            }

            $this->moveOrder($order, OrderStatus::REFUNDED, OrderActor::SYSTEM, null, $reason);

            return $order;
        }));
    }

    /**
     * Close unpaid orders whose payment window passed, giving back their stock
     * and slots. Safe to run again or twice at once: each order is checked
     * under its lock.
     *
     * `$mayExpire` (3-14) is asked first for each order, outside any
     * transaction: it cancels the order's PaymentIntent, and answers false
     * when a payment is in progress (the order then waits a little longer).
     *
     * @param  (Closure(int): bool)|null  $mayExpire
     * @return int orders expired by this call
     */
    public function expireDueOrders(int $limit = 500, ?Closure $mayExpire = null): int
    {
        $ids = Order::query()
            ->whereIn('status', OrderStatus::unpaid())
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $expired = 0;
        foreach ($ids as $id) {
            try {
                if ($mayExpire !== null && ! $mayExpire((int) $id)) {
                    continue;
                }
                $expired += $this->expireOrder((int) $id) ? 1 : 0;
            } catch (Throwable $e) {
                // One bad order must not hold up the rest.
                report($e);
            }
        }

        return $expired;
    }

    public function expireOrder(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId) {
            [$order, $reservation] = $this->lockOrder($orderId);

            $due = in_array($order->status, OrderStatus::unpaid(), true)
                && $order->expires_at !== null
                && ! $order->expires_at->isFuture();
            if (! $due) {
                return false;
            }

            $this->moveOrder($order, OrderStatus::EXPIRED, OrderActor::SYSTEM, null, CommerceReason::PAYMENT_WINDOW_PASSED);

            if ($reservation && $reservation->status === ReservationStatus::REQUESTED) {
                $this->moveReservation(
                    $reservation,
                    ReservationStatus::CANCELLED,
                    OrderActor::SYSTEM,
                    null,
                    CommerceReason::PAYMENT_EXPIRED,
                );
            }

            return true;
        });
    }

    /**
     * Give an order still waiting for payment a little longer, because its
     * payment is in progress at the deadline (3-14, design section 2.6).
     * Never shortens the window. False when the order is no longer waiting.
     */
    public function extendPaymentWindow(int $orderId, int $minutes): bool
    {
        return DB::transaction(function () use ($orderId, $minutes) {
            [$order] = $this->lockOrder($orderId);
            if ($order->status !== OrderStatus::AWAITING_PAYMENT) {
                return false;
            }

            $until = now()->addMinutes(max(1, $minutes));
            if ($order->expires_at === null || $order->expires_at->lt($until)) {
                $order->expires_at = $until;
                $order->save();
            }

            return true;
        });
    }

    /**
     * Run `$work` in a transaction holding the order's lock (lockOrder: the
     * business shared, the reservation, then the order: steps 2, 3 and 4 of
     * the lock order). For the payment services (3-14), which keep refunds
     * and payment details under the same lock as the status. `$work` must not
     * change `status`: only the methods of this class do. Its reads of
     * anything that can change must be locking reads: the transaction's
     * snapshot was fixed before the lock waits (lockOrder).
     *
     * @template T
     *
     * `$actor`, when a person asked (an owner's refund), is locked first:
     * step 1, as for every owner call.
     *
     * @param  Closure(Order): T  $work
     * @return T
     */
    public function withLockedOrder(int $orderId, Closure $work, ?User $actor = null): mixed
    {
        return DB::transaction(function () use ($orderId, $work, $actor) {
            if ($actor !== null) {
                $this->lockUser($actor);
            }
            [$order] = $this->lockOrder($orderId);

            return $work($order);
        });
    }

    // ---------------------------------------------------------------------
    // Reservations
    // ---------------------------------------------------------------------

    /**
     * Ask for a booking of a service item. Idempotent per customer and
     * `idempotencyKey`. Holds the slot from now on.
     *
     * @param  array{
     *     idempotencyKey: string,
     *     itemId: int,
     *     startsAt: CarbonInterface|string,
     *     partySize?: int,
     *     note?: string|null,
     *     conversationId?: int|null
     * }  $data
     * @return array{0: Reservation, 1: bool} the reservation, and whether this call created it
     */
    public function requestReservation(User $customer, BusinessListing $business, array $data): array
    {
        $key = (string) $data['idempotencyKey'];
        $startsAt = CarbonImmutable::parse($data['startsAt'])->utc()->startOfMinute();

        $input = [
            'itemId' => (int) $data['itemId'],
            'startsAt' => $startsAt->toIso8601String(),
            'partySize' => (int) ($data['partySize'] ?? 1),
            'note' => $this->text($data['note'] ?? null),
            'conversationId' => isset($data['conversationId']) ? (int) $data['conversationId'] : null,
        ];
        $hash = $this->requestHash('reservation', (int) $business->id, $input);

        $offset = CommerceText::offsetOf($data['startsAt'] instanceof CarbonInterface ? $data['startsAt']->toIso8601String() : $data['startsAt']);

        if ($existing = $this->replayedReservation($customer, $key, $hash)) {
            return [$this->withReservationCard($existing, $offset), false];
        }

        $this->assertMayBuyFrom($customer, $business);

        // The pending cap is checked inside the transaction, under the customer's lock.
        try {
            $reservation = DB::transaction(
                fn () => $this->createReservation($customer, (int) $business->id, $key, $hash, $input, $startsAt),
            );
        } catch (UniqueConstraintViolationException $e) {
            if ($existing = $this->replayedReservation($customer, $key, $hash)) {
                return [$this->withReservationCard($existing, $offset), false];
            }
            throw $e;
        }

        return [$this->withReservationCard($this->freshReservation($reservation), $offset), true];
    }

    /**
     * A customer may cancel a request, or a confirmed booking before it
     * starts. A paid request that was not confirmed yet is refunded; after
     * confirmation the refund is the business's decision (PLAN Q12).
     */
    public function cancelReservationAsCustomer(Reservation $reservation, User $customer, ?string $note = null): Reservation
    {
        return $this->freshReservation(DB::transaction(function () use ($reservation, $customer, $note) {
            $this->lockUser($customer);
            [$locked, $order] = $this->lockReservation((int) $reservation->id);
            $this->assertCustomer($locked->customer_user_id, $customer);
            $this->assertReservationMove($locked, ReservationStatus::CANCELLED, OrderActor::CUSTOMER);

            $wasConfirmed = $locked->status === ReservationStatus::CONFIRMED;
            if ($wasConfirmed && ! $locked->starts_at->isFuture()) {
                throw new OrderException(
                    'TOO_LATE',
                    'This reservation has already started.',
                    409,
                    ['status' => $locked->status],
                );
            }

            $this->closeReservationPayment($order, OrderActor::CUSTOMER, $customer, CommerceReason::RESERVATION_CANCELLED, ! $wasConfirmed);
            $this->moveReservation(
                $locked,
                ReservationStatus::CANCELLED,
                OrderActor::CUSTOMER,
                $customer,
                CommerceReason::CUSTOMER_CANCELLED,
                $this->text($note),
            );

            return $locked;
        }));
    }

    /**
     * Confirm, decline, complete, mark a no-show, or cancel. A paid
     * reservation can be confirmed only once its payment arrived. A decline
     * and a cancel always refund what was paid: `refund: false` on a cancel
     * of a paid reservation is refused with 422 REFUND_REQUIRED (the business
     * keeps a payment only through `no_show` or `completed`).
     */
    public function transitionReservationAsBusiness(
        Reservation $reservation,
        User $owner,
        string $to,
        ?bool $refund = null,
        ?string $note = null,
    ): Reservation {
        return $this->freshReservation(DB::transaction(function () use ($reservation, $owner, $to, $refund, $note) {
            $this->lockUser($owner);
            [$locked, $order] = $this->lockReservation((int) $reservation->id);
            $this->assertOwner($locked->business_listing_id, $owner);
            $this->assertReservationMove($locked, $to, OrderActor::BUSINESS);

            $reason = CommerceReason::BUSINESS_UPDATE;
            switch ($to) {
                case ReservationStatus::CONFIRMED:
                    if ($order && $order->status !== OrderStatus::PAID) {
                        throw new OrderException(
                            'PAYMENT_PENDING',
                            'This reservation is not paid yet.',
                            409,
                            ['status' => $locked->status, 'paymentStatus' => $order->status],
                        );
                    }
                    break;

                case ReservationStatus::DECLINED:
                    $reason = CommerceReason::BUSINESS_DECLINED;
                    $this->closeReservationPayment($order, OrderActor::BUSINESS, $owner, CommerceReason::RESERVATION_DECLINED, true);
                    break;

                case ReservationStatus::CANCELLED:
                    $reason = CommerceReason::BUSINESS_CANCELLED;
                    // The same rule as an order cancelled before handover: a
                    // business that cancels a paid booking gives the money
                    // back. Keeping it is for a no-show, which is its own move.
                    if ($refund === false && $order && $order->status === OrderStatus::PAID) {
                        throw new OrderException(
                            'REFUND_REQUIRED',
                            'A paid reservation can be cancelled only with a refund.',
                            422,
                            ['status' => $locked->status],
                        );
                    }
                    $this->closeReservationPayment($order, OrderActor::BUSINESS, $owner, CommerceReason::RESERVATION_CANCELLED, true);
                    break;

                case ReservationStatus::COMPLETED:
                case ReservationStatus::NO_SHOW:
                    if ($locked->starts_at->isFuture()) {
                        throw new OrderException(
                            'TOO_EARLY',
                            'This reservation has not started yet.',
                            422,
                            ['status' => $locked->status],
                        );
                    }
                    // The service was delivered, or the customer did not come: the business keeps the payment.
                    if ($order && $order->status === OrderStatus::PAID) {
                        $this->moveOrder($order, OrderStatus::COMPLETED, OrderActor::BUSINESS, $owner, $to === ReservationStatus::COMPLETED ? CommerceReason::RESERVATION_COMPLETED : CommerceReason::RESERVATION_NO_SHOW);
                    }
                    break;
            }

            $this->moveReservation($locked, $to, OrderActor::BUSINESS, $owner, $reason, $this->text($note));

            return $locked;
        }));
    }

    /**
     * Requests the business never answered before the start time: cancelled by
     * the system, and refunded when they were paid. Safe to run again.
     *
     * @return int reservations closed by this call
     */
    public function closeUnansweredReservations(int $limit = 500): int
    {
        $ids = Reservation::query()
            ->where('status', ReservationStatus::REQUESTED)
            ->where('starts_at', '<=', now())
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $closed = 0;
        foreach ($ids as $id) {
            try {
                $closed += DB::transaction(function () use ($id) {
                    [$locked, $order] = $this->lockReservation((int) $id);
                    if ($locked->status !== ReservationStatus::REQUESTED || $locked->starts_at->isFuture()) {
                        return 0;
                    }

                    $this->closeReservationPayment($order, OrderActor::SYSTEM, null, CommerceReason::RESERVATION_UNANSWERED, true);
                    $this->moveReservation($locked, ReservationStatus::CANCELLED, OrderActor::SYSTEM, null, CommerceReason::UNANSWERED);

                    return 1;
                });
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $closed;
    }

    // ---------------------------------------------------------------------
    // Account and business deletion (docs/design/orders.md section 9)
    // ---------------------------------------------------------------------

    /**
     * Settle the commerce of a user who is deleting their account, before the
     * database cascade runs. Call inside the deletion transaction, after
     * locking the user's conversations (step 0), with no plain read before it
     * in that transaction. The rows to settle are found with locking reads,
     * which see the latest rows. MySQL (REPEATABLE READ) fixes what plain
     * reads see at the first plain read: here that is the read of the
     * businesses to lock, after the user lock and before the business lock
     * waits (see below), so later plain reads may miss what was committed
     * while this waited. Each is safe; settleDeletion lists why. As the system:
     *
     * - every open order (`draft` to `ready`) and open reservation
     *   (`requested`, `confirmed`) of the businesses they own is cancelled
     *   with reason `business_deleted`, a refund requested on anything paid;
     * - their own unpaid orders and open reservations are cancelled with
     *   reason `customer_deleted`, a refund requested if a reservation was
     *   paid. Their paid orders being fulfilled stay: the business still
     *   delivers them, and the address is cleared when they finish (moveOrder).
     *
     * The store rules require deletion to be possible, so this never refuses.
     */
    public function settleAccountDeletion(User $user): void
    {
        // Step 1: no new order or business can start for this user until the
        // deletion commits (a create locks its customer; a new business
        // checks its owner's row, a foreign key).
        User::query()->whereKey($user->id)->lockForUpdate()->first(['id']);

        // Step 2, in one pass in ascending id: the businesses the user owns,
        // exclusive, and the businesses they have orders or bookings with,
        // shared, before any of their rows (steps 3 and 4) is locked below:
        // cancelling those rows takes these businesses anyway (lockBusinessOf).
        // One pass: with two (owned ones, then the rest), two users who each
        // own a business the other buys from, deleting at once, each held
        // their own business and waited for the other's.
        //
        // These two reads are unlocked, and the first plain reads of the
        // transaction: they fix its REPEATABLE READ snapshot here, before the
        // lock waits below. They are still exact: with the user locked,
        // neither set can grow (a business's owner never changes after it is
        // created, every business deletion locks its owner first, and an
        // order or booking is created holding its customer), and a link only
        // ever becomes NULL (its business deleted, so there is nothing to
        // lock). See settleDeletion for the reads after the waits.
        $owned = BusinessListing::query()->where('owner_user_id', $user->id)->pluck('id')
            ->map(fn ($id) => (int) $id)->sort()->values()->all();
        $customerOf = Order::query()->where('customer_user_id', $user->id)->whereNotNull('business_listing_id')
            ->distinct()->pluck('business_listing_id')
            ->merge(Reservation::query()->where('customer_user_id', $user->id)->whereNotNull('business_listing_id')
                ->distinct()->pluck('business_listing_id'))
            ->map(fn ($id) => (int) $id)->all();

        $involved = array_values(array_unique(array_merge($owned, $customerOf)));
        sort($involved);
        foreach ($involved as $listingId) {
            $query = BusinessListing::query()->whereKey($listingId);
            in_array($listingId, $owned, true) ? $query->lockForUpdate()->first(['id']) : $query->sharedLock()->first(['id']);
        }

        $this->settleDeletion($owned, (int) $user->id);
    }

    /**
     * The same for one business its owner deletes (BusinessListingService::delete):
     * its open orders and reservations are cancelled with reason
     * `business_deleted`. Call inside the deletion transaction, after locking
     * the business's chats, with no plain read before it (as above).
     */
    public function settleBusinessDeletion(BusinessListing $business): void
    {
        User::query()->whereKey($business->owner_user_id)->lockForUpdate()->first(['id']);
        BusinessListing::query()->whereKey($business->id)->lockForUpdate()->first(['id']);

        $this->settleDeletion([(int) $business->id], null);
    }

    /**
     * @param  list<int>  $listingIds  businesses being deleted
     * @param  int|null  $customerId  the customer deleting their account
     */
    private function settleDeletion(array $listingIds, ?int $customerId): void
    {
        // Steps 3 and 4 for every row the cascade will touch: all the
        // reservations, then all the orders, of these businesses and of this
        // customer. Nothing new can appear while the user and business locks
        // above are held.
        //
        // The rows of a business being deleted are found with locking reads
        // (they see the latest rows, also those committed after the
        // snapshot, see below). The business is held exclusively, so the gap
        // locks of that index scan stop no create at it.
        //
        // The customer's own rows are locked by primary key, from an
        // unlocked read of their ids. That read is exact: a create holds its
        // customer, so every row of this customer was committed before the
        // user lock and is in the snapshot, and the link only becomes NULL
        // with this deletion. Not a locking scan of the customer index: its
        // gap locks stopped another customer's new order or booking whose
        // index entry fell next to this customer's (a first order, say). That
        // create, at a business the deletion holds only shared, already held
        // its items, which the deletion then wanted: a deadlock, the create
        // the likely victim.
        $reservations = collect();
        $orders = collect();
        foreach ($listingIds as $listingId) {
            $reservations = $reservations->merge(
                Reservation::query()->where('business_listing_id', $listingId)->lockForUpdate()->get()->all(),
            );
        }
        if ($customerId !== null) {
            $ids = Reservation::query()->where('customer_user_id', $customerId)->pluck('id')->all();
            $reservations = $reservations->merge(
                $ids === [] ? [] : Reservation::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->all(),
            );
        }
        foreach ($listingIds as $listingId) {
            $orders = $orders->merge(
                Order::query()->where('business_listing_id', $listingId)->lockForUpdate()->get()->all(),
            );
        }
        if ($customerId !== null) {
            $ids = Order::query()->where('customer_user_id', $customerId)->pluck('id')->all();
            $orders = $orders->merge(
                $ids === [] ? [] : Order::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->all(),
            );
        }
        $reservations = $reservations->keyBy(fn (Reservation $reservation) => (int) $reservation->id)->sortKeys();
        $orders = $orders->keyBy(fn (Order $order) => (int) $order->id)->sortKeys();

        $closingBusiness = fn (mixed $listingId) => $listingId !== null
            && in_array((int) $listingId, $listingIds, true);
        // Why an order is cancelled here, or null when it stays as it is.
        $reasonFor = function (Order $order) use ($closingBusiness): ?string {
            // A reservation's payment moves with its reservation.
            if ($order->isReservationPayment()) {
                return null;
            }
            if ($closingBusiness($order->business_listing_id)) {
                return in_array($order->status, OrderStatus::open(), true) ? CommerceReason::BUSINESS_DELETED : null;
            }

            // The customer's paid order stays: the business still fulfils it.
            return in_array($order->status, OrderStatus::unpaid(), true) ? CommerceReason::CUSTOMER_DELETED : null;
        };

        // Step 5, once for the whole settling, before anything is cancelled:
        // every catalog row this transaction will write or check, in one pass
        // in ascending id. The products of the orders that give stock back
        // (releaseStock locks them again, already held), and the services of
        // the bookings it cancels (a reservation's status UPDATE checks its
        // catalog item key, a shared lock). Locked order by order instead,
        // the deletion held the item of one order and waited for the item of
        // the next, while a new order at a business the deleting customer
        // buys from (that business is held shared, so the create does not
        // queue behind the deletion) held the second and waited for the
        // first: a deadlock, and the create can be the victim.
        $restocking = $orders->filter(fn (Order $order) => $reasonFor($order) !== null
            && $order->stock_released_at === null
            && in_array($order->status, OrderStatus::restockable(), true))->keys();
        $itemIds = $restocking->isEmpty() ? [] : OrderLine::query()
            ->whereIn('order_id', $restocking->all())
            ->where('stock_decremented', true)
            ->whereNotNull('catalog_item_id')
            ->pluck('catalog_item_id')
            ->all();
        $serviceIds = $reservations
            ->filter(fn (Reservation $reservation) => in_array($reservation->status, ReservationStatus::holdingSlot(), true))
            ->pluck('catalog_item_id')
            ->filter()
            ->all();
        $this->lockItems(array_merge($itemIds, $serviceIds));

        // The plain reads from here on see the snapshot fixed before the lock
        // waits (settleAccountDeletion: before the business locks;
        // settleBusinessDeletion: at the read of the order lines just above,
        // or the first unlocked read in lockReservation or lockOrder below,
        // after every lock but the item locks). Rows committed in that gap
        // can only be orders and bookings of a business being deleted, made
        // by a create that held the business (shared) when the snapshot was
        // taken; the customer's own rows were all there, since a create holds
        // its customer, locked before. Why each such read is safe:
        //
        // - The order lines read above (and again by releaseStock) are
        //   written once, with the order. An order missing from the snapshot
        //   is at a business being deleted, whose catalog goes with it in the
        //   cascade, so no stock is owed back and no item needs locking.
        //   Everything else that decides the item locks is read from the
        //   locked rows.
        // - lockReservation / lockOrder read the business id unlocked only to
        //   lock that business, shared. Every business of these rows is
        //   already locked here (exclusive or shared), so a stale id (a
        //   business deleted since: nothing to lock) or a row missing from
        //   the snapshot (no lock taken) changes nothing.
        // - lockOrder reads the reservation an order pays for, unlocked: the
        //   link is written once, with the order. A payment order missing
        //   from the snapshot has no reservation found; its reservation is
        //   locked here already and the loop below skips payment orders.
        // - CommerceCards::announce reads the chat card message (written once
        //   a create commits) and the business owner (never changes). A card
        //   missing from the snapshot would skip both the card refresh and
        //   the "order cancelled" / "reservation cancelled" push, since the
        //   push is sent only once the card is found. It cannot happen: an
        //   order or booking with a card is in a chat, account deletion locks
        //   that business's chats first (step 0), and a create in a chat
        //   locks it too, so no carded row is in the gap.
        // - Everything else (status, payment, stock_released_at) is read
        //   from the locked rows.
        foreach ($reservations->keys() as $id) {
            [$reservation, $payment] = $this->lockReservation($id);
            if (! in_array($reservation->status, ReservationStatus::holdingSlot(), true)) {
                continue;
            }

            $reason = $closingBusiness($reservation->business_listing_id)
                ? CommerceReason::BUSINESS_DELETED
                : CommerceReason::CUSTOMER_DELETED;
            $this->closeReservationPayment($payment, OrderActor::SYSTEM, null, $reason, true);
            $this->moveReservation($reservation, ReservationStatus::CANCELLED, OrderActor::SYSTEM, null, $reason);
        }

        foreach ($orders->keys() as $id) {
            [$order] = $this->lockOrder($id);
            $reason = $reasonFor($order);
            if ($reason === null) {
                continue;
            }

            if ($order->paid_at !== null) {
                $this->requestRefund($order);
            }
            $this->moveOrder($order, OrderStatus::CANCELLED, OrderActor::SYSTEM, null, $reason);
        }
    }

    /** Bookings of one service that may overlap. The one place to add a per-business setting. */
    public function slotCapacity(BusinessListing $business, CatalogItem $service): int
    {
        return max(1, (int) config('orders.reservations.capacity_per_service', 1));
    }

    /** PLAN Q12. The one place to add a per-business or per-service setting. */
    public function reservationPaymentMode(BusinessListing $business, CatalogItem $service): string
    {
        if ((int) $service->price_minor === 0) {
            return ReservationPaymentMode::NONE;
        }

        return config('orders.reservations.payment') === ReservationPaymentMode::FULL
            ? ReservationPaymentMode::FULL
            : ReservationPaymentMode::NONE;
    }

    // ---------------------------------------------------------------------
    // Creation, inside the transaction
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     */
    private function createOrder(User $customer, int $businessId, string $key, string $hash, array $input): Order
    {
        /** @var array<int, int> $wanted item id => units across all its lines */
        $wanted = [];
        foreach ($input['lines'] as $line) {
            $wanted[$line['itemId']] = ($wanted[$line['itemId']] ?? 0) + $line['quantity'];
        }

        // Lock, then check, then decrement (catalog.md section 4). The locks
        // are the first statements of the transaction on purpose: see lockItems.
        [$business, $items] = $this->lockForCreate($customer, $businessId, $input['conversationId'], array_keys($wanted));

        $open = Order::query()
            ->where('customer_user_id', $customer->id)
            ->where('kind', OrderKind::ORDER)
            ->whereIn('status', OrderStatus::unpaid())
            ->count();
        if ($open >= (int) config('orders.max_open_unpaid_per_customer')) {
            throw new OrderException(
                'TOO_MANY_OPEN_ORDERS',
                'Pay or cancel one of your open orders first.',
            );
        }

        $conversationId = $this->conversationFor($customer, $business, $input['conversationId']);
        $currency = null;
        foreach ($wanted as $itemId => $quantity) {
            $item = $this->sellable($items->get($itemId), $business, CatalogItemType::PRODUCT, $itemId);
            $currency ??= $item->currency;
            if ($item->currency !== $currency) {
                throw $this->itemUnavailable($itemId);
            }
            if ($item->stock !== null && $item->stock < $quantity) {
                throw new OrderException(
                    'OUT_OF_STOCK',
                    'There is not enough of "'.$item->name.'" left.',
                    409,
                    ['itemId' => $itemId],
                );
            }
        }

        $rows = [];
        $total = 0;
        foreach ($input['lines'] as $line) {
            /** @var CatalogItem $item */
            $item = $items->get($line['itemId']);
            [$options, $optionsTotal] = $this->chosenOptions($item, $line['options']);
            $lineTotal = ((int) $item->price_minor + $optionsTotal) * $line['quantity'];
            $total += $lineTotal;
            $rows[] = [
                'catalog_item_id' => $item->id,
                'item_type' => $item->type,
                'name' => $item->name,
                'unit_price_minor' => (int) $item->price_minor,
                'options' => $options,
                'options_total_minor' => $optionsTotal,
                'quantity' => $line['quantity'],
                'line_total_minor' => $lineTotal,
                'stock_decremented' => $item->stock !== null,
            ];
        }

        // 3-14: refused here when the business cannot be charged or the total
        // is below the card minimum; otherwise the terms are copied below.
        $terms = $this->terms->forNewOrder($business, (string) $currency, $total);

        foreach ($wanted as $itemId => $quantity) {
            /** @var CatalogItem $item */
            $item = $items->get($itemId);
            if ($item->stock !== null) {
                $item->stock = $item->stock - $quantity;
                $item->save();
            }
        }

        $status = $input['draft'] ? OrderStatus::DRAFT : OrderStatus::AWAITING_PAYMENT;
        $order = Order::query()->create([
            'kind' => OrderKind::ORDER,
            'business_listing_id' => $business->id,
            'business_name' => $business->name,
            'customer_user_id' => $customer->id,
            'conversation_id' => $conversationId,
            'status' => $status,
            'fulfilment_type' => $input['fulfilment'],
            'delivery_address' => $input['address'],
            'pickup_note' => $input['pickupNote'],
            'customer_note' => $input['note'],
            'currency' => $currency,
            'total_minor' => $total,
            // Fee, Q9 rule and Stripe account, fixed for the order's life.
            // All NULL when there is nothing to pay or payments are off.
            ...($terms ?? []),
            'idempotency_key' => $key,
            'request_hash' => $hash,
            'expires_at' => $this->paymentDeadline(),
        ]);
        $order->lines()->createMany($rows);

        $this->audit(CommerceTransition::ORDER, (int) $order->id, OrderActor::CUSTOMER, $customer, null, $status, CommerceReason::CREATED);
        $this->settleIfFree($order);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function createReservation(
        User $customer,
        int $businessId,
        string $key,
        string $hash,
        array $input,
        CarbonImmutable $startsAt,
    ): Reservation {
        // The service row is the lock for its slots: bookings of one service
        // are counted and inserted one at a time. The locks must be the first
        // statements of the transaction, or the count below could miss a
        // booking committed a moment ago: see lockItems.
        $itemId = $input['itemId'];
        [$business, $items] = $this->lockForCreate($customer, $businessId, $input['conversationId'], [$itemId]);

        $pending = Reservation::query()
            ->where('customer_user_id', $customer->id)
            ->where('status', ReservationStatus::REQUESTED)
            ->count();
        if ($pending >= (int) config('orders.max_pending_reservations_per_customer')) {
            throw new OrderException(
                'TOO_MANY_OPEN_RESERVATIONS',
                'You have too many reservation requests waiting for an answer.',
            );
        }

        $conversationId = $this->conversationFor($customer, $business, $input['conversationId']);
        $item = $this->sellable($items->get($itemId), $business, CatalogItemType::SERVICE, $itemId);
        if (! $item->duration_minutes) {
            throw $this->itemUnavailable($itemId);
        }

        if (! $startsAt->isFuture()) {
            throw new OrderException('INVALID_TIME', 'Choose a time in the future.', 422);
        }
        $endsAt = $startsAt->addMinutes((int) $item->duration_minutes);

        // A booking overlaps when it starts before this one ends and ends after
        // it starts. No booking is longer than the longest service allowed,
        // so one that started more than that before cannot reach this one:
        // the lower bound keeps the scan on the (item, status, starts_at)
        // index short however many past bookings the service has.
        $longest = max((int) config('catalog.limits.max_duration_minutes', 1440), (int) $item->duration_minutes);
        $busy = Reservation::query()
            ->where('catalog_item_id', $item->id)
            ->whereIn('status', ReservationStatus::holdingSlot())
            ->where('starts_at', '>', $startsAt->subMinutes($longest))
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->get(['starts_at', 'ends_at']);
        if ($this->peakOverlap($busy, $startsAt, $endsAt) >= $this->slotCapacity($business, $item)) {
            throw new OrderException('SLOT_FULL', 'That time is no longer available.', 409, ['itemId' => $itemId]);
        }

        $mode = $this->reservationPaymentMode($business, $item);
        $order = null;
        if ($mode !== ReservationPaymentMode::NONE) {
            $terms = $this->terms->forNewOrder($business, (string) $item->currency, (int) $item->price_minor);
            $order = Order::query()->create([
                'kind' => OrderKind::RESERVATION,
                'business_listing_id' => $business->id,
                'business_name' => $business->name,
                'customer_user_id' => $customer->id,
                'conversation_id' => $conversationId,
                'status' => OrderStatus::AWAITING_PAYMENT,
                'currency' => $item->currency,
                'total_minor' => (int) $item->price_minor,
                ...($terms ?? []),
                'expires_at' => $this->paymentDeadline(),
            ]);
            $order->lines()->create([
                'catalog_item_id' => $item->id,
                'item_type' => $item->type,
                'name' => $item->name,
                'unit_price_minor' => (int) $item->price_minor,
                'options' => [],
                'options_total_minor' => 0,
                'quantity' => 1,
                'line_total_minor' => (int) $item->price_minor,
                'duration_minutes' => $item->duration_minutes,
                'stock_decremented' => false,
            ]);
            $this->audit(
                CommerceTransition::ORDER,
                (int) $order->id,
                OrderActor::CUSTOMER,
                $customer,
                null,
                OrderStatus::AWAITING_PAYMENT,
                CommerceReason::RESERVATION_REQUESTED,
            );
        }

        $reservation = Reservation::query()->create([
            'business_listing_id' => $business->id,
            'business_name' => $business->name,
            'customer_user_id' => $customer->id,
            'conversation_id' => $conversationId,
            'catalog_item_id' => $item->id,
            'service_name' => $item->name,
            'duration_minutes' => $item->duration_minutes,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'party_size' => $input['partySize'],
            'customer_note' => $input['note'],
            'status' => ReservationStatus::REQUESTED,
            'payment_mode' => $mode,
            'price_minor' => (int) $item->price_minor,
            'currency' => $item->currency,
            'order_id' => $order?->id,
            'idempotency_key' => $key,
            'request_hash' => $hash,
        ]);
        $this->audit(
            CommerceTransition::RESERVATION,
            (int) $reservation->id,
            OrderActor::CUSTOMER,
            $customer,
            null,
            ReservationStatus::REQUESTED,
            CommerceReason::CREATED,
        );

        return $reservation;
    }

    // ---------------------------------------------------------------------
    // The two places a status is written
    // ---------------------------------------------------------------------

    /** `$order` must be the locked row. */
    private function moveOrder(
        Order $order,
        string $to,
        string $actor,
        ?User $user,
        string $reason,
        ?string $note = null,
    ): void {
        $from = (string) $order->status;

        if ($from === $to) {
            throw new OrderException(
                'ALREADY_IN_STATUS',
                'This order is already '.str_replace('_', ' ', $to).'.',
                409,
                ['status' => $from],
            );
        }
        if (! OrderTransitions::allows($order->kind, $from, $to, $actor)) {
            throw $this->staleOrder($order, 'This order cannot be changed that way now.');
        }
        if (! OrderTransitions::fitsFulfilment($order->kind, $order->fulfilment_type, $to)) {
            throw new OrderException(
                'WRONG_FULFILMENT',
                'That step does not apply to a '.$order->fulfilment_type.' order.',
                422,
                ['status' => $from],
            );
        }

        $now = now();
        $order->status = $to;
        match ($to) {
            OrderStatus::AWAITING_PAYMENT => $order->expires_at = $this->paymentDeadline(),
            OrderStatus::PAID => $order->paid_at = $now,
            OrderStatus::CANCELLED => $order->cancelled_at = $now,
            OrderStatus::REFUNDED => $order->refunded_at = $now,
            default => null,
        };

        $closed = in_array($to, [OrderStatus::CANCELLED, OrderStatus::EXPIRED, OrderStatus::REFUNDED], true);
        if ($closed && in_array($from, OrderStatus::restockable(), true)) {
            $this->releaseStock($order);
        }

        // The customer deleted their account while the order was being
        // fulfilled: the business needed the address until now, and no longer.
        if ($order->customer_user_id === null && in_array($to, OrderStatus::terminal(), true)) {
            $order->delivery_address = null;
            $order->pickup_note = null;
            $order->customer_note = null;
        }

        $order->save();
        $this->audit(CommerceTransition::ORDER, (int) $order->id, $actor, $user, $from, $to, $reason, $note);

        // An unpaid order that closes must not be payable any more (3-14):
        // cancel its PaymentIntent. If the customer paid in that moment, the
        // webhook records a late payment and it is refunded.
        if (
            in_array($to, [OrderStatus::CANCELLED, OrderStatus::EXPIRED], true)
            && $order->paid_at === null
            && $order->payment_intent_id !== null
            && $order->stripe_account_id !== null
        ) {
            $this->afterCommit(fn () => CancelOrderPaymentIntent::dispatch((int) $order->id));
        }

        // 3-11: the chat card follows (realtime and push go out after commit).
        $this->cards->orderMoved($order, $to, $actor, $user);
    }

    /** `$reservation` must be the locked row. Leaving `requested` / `confirmed` frees the slot. */
    private function moveReservation(
        Reservation $reservation,
        string $to,
        string $actor,
        ?User $user,
        string $reason,
        ?string $note = null,
    ): void {
        $this->assertReservationMove($reservation, $to, $actor);

        $from = (string) $reservation->status;
        $reservation->status = $to;
        if ($to === ReservationStatus::CONFIRMED) {
            $reservation->confirmed_at = now();
        }
        if ($to === ReservationStatus::CANCELLED) {
            $reservation->cancelled_at = now();
        }
        $reservation->save();

        $this->audit(CommerceTransition::RESERVATION, (int) $reservation->id, $actor, $user, $from, $to, $reason, $note);

        // 3-11: the chat card follows (realtime and push go out after commit).
        $this->cards->reservationMoved($reservation, $to, $actor, $user);
    }

    private function assertReservationMove(Reservation $reservation, string $to, string $actor): void
    {
        $from = (string) $reservation->status;

        if ($from === $to) {
            throw new OrderException(
                'ALREADY_IN_STATUS',
                'This reservation is already '.str_replace('_', ' ', $to).'.',
                409,
                ['status' => $from],
            );
        }
        if (! ReservationTransitions::allows($from, $to, $actor)) {
            throw new OrderException(
                'INVALID_TRANSITION',
                'This reservation cannot be changed that way now.',
                409,
                ['status' => $from],
            );
        }
    }

    /**
     * Give the order's units back to the catalog, once. Runs under the order
     * lock; `stock_released_at` is the guard.
     */
    private function releaseStock(Order $order): void
    {
        if ($order->stock_released_at !== null) {
            return;
        }

        /** @var array<int, int> $units */
        $units = [];
        foreach ($order->lines()->where('stock_decremented', true)->get() as $line) {
            if ($line->catalog_item_id !== null) {
                $units[$line->catalog_item_id] = ($units[$line->catalog_item_id] ?? 0) + $line->quantity;
            }
        }

        foreach ($this->lockItems(array_keys($units)) as $itemId => $item) {
            // The owner switched the item to unlimited since: nothing to give back.
            if ($item->stock !== null) {
                $item->stock = $item->stock + $units[$itemId];
                $item->save();
            }
        }

        $order->stock_released_at = now();
    }

    /** An order with nothing to pay does not wait for a payment. */
    private function settleIfFree(Order $order): void
    {
        if ($order->status === OrderStatus::AWAITING_PAYMENT && (int) $order->total_minor === 0) {
            $this->moveOrder($order, OrderStatus::PAID, OrderActor::SYSTEM, null, CommerceReason::NOTHING_TO_PAY);
        }
    }

    /** Cancel the payment of a reservation that is being cancelled or declined. */
    private function closeReservationPayment(?Order $order, string $actor, ?User $user, string $reason, bool $refund): void
    {
        if (! $order || ! in_array($order->status, [OrderStatus::AWAITING_PAYMENT, OrderStatus::PAID], true)) {
            return;
        }
        if ($order->paid_at !== null && $refund) {
            $this->requestRefund($order);
        }

        $this->moveOrder($order, OrderStatus::CANCELLED, $actor, $user, $reason);
    }

    /**
     * The one place a refund is asked for. `$order` must be the locked row;
     * the caller saves it (moveOrder, or itself). 3-14 makes the refund at
     * Stripe from a queued job once this transaction has committed, and the
     * refund webhook then calls markOrderRefunded. An order that was never
     * charged through Stripe (free, or paid by the development command) has
     * nothing to send.
     */
    private function requestRefund(Order $order): void
    {
        $order->refund_requested_at = now();

        if ($order->payment_intent_id !== null && $order->stripe_account_id !== null) {
            $this->afterCommit(fn () => RefundOrder::dispatch((int) $order->id));
        }
    }

    /**
     * Queue work for after the outermost transaction commits. A failure to
     * queue must not undo or fail the order change: the every-minute sweep
     * (RefundService::sweep) and the daily reconciliation pick it up.
     */
    private function afterCommit(Closure $dispatch): void
    {
        DB::afterCommit(function () use ($dispatch) {
            try {
                $dispatch();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * A draft becomes a real order when it is submitted: its payment terms
     * must still hold. One created while payments were off gets them now.
     */
    private function confirmPaymentTerms(Order $order, BusinessListing $business): void
    {
        if ((int) $order->total_minor === 0) {
            return;
        }

        if ($order->stripe_account_id === null) {
            foreach ($this->terms->forNewOrder($business, (string) $order->currency, (int) $order->total_minor) ?? [] as $column => $value) {
                $order->{$column} = $value;
            }

            return;
        }

        $account = $this->terms->chargeableAccount((int) $business->id, (string) $order->currency);
        if ($account->stripe_account_id !== $order->stripe_account_id) {
            throw PaymentException::unavailable();
        }
    }

    // ---------------------------------------------------------------------
    // Locks
    // ---------------------------------------------------------------------

    /**
     * Lock an order, and first its business (shared, lockBusinessOf) and the
     * reservation it pays for: steps 2, 3 and 4.
     *
     * The two unlocked reads are the first plain reads of most callers'
     * transactions, so they fix its REPEATABLE READ snapshot before the lock
     * waits: later plain reads in it may miss what another transaction
     * committed while this one waited. Read anything that can change from the
     * locked rows. The unlocked reads this class makes afterwards are of
     * things written once (the reservation link and the order lines, both
     * with the order; the chat card message) or never changed (a business's
     * owner); a business that disappears shows as a NULL link on the locked
     * order. settleDeletion lists the same for the deletions.
     *
     * @return array{0: Order, 1: Reservation|null}
     */
    private function lockOrder(int $orderId): array
    {
        // The link never changes after creation, so it can be read unlocked.
        $reservationId = Reservation::query()->where('order_id', $orderId)->value('id');
        $this->lockBusinessOf(Order::query()->whereKey($orderId)->value('business_listing_id'));
        $reservation = $reservationId
            ? Reservation::query()->whereKey($reservationId)->lockForUpdate()->first()
            : null;

        $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();
        if (! $order) {
            throw new OrderException('NOT_FOUND', 'Order not found.', 404);
        }

        return [$order, $reservation];
    }

    /**
     * Lock a reservation, first its business (shared, lockBusinessOf), then
     * its payment order: steps 2, 3 and 4. The unlocked read of the business
     * id fixes the snapshot before the lock waits, as in lockOrder, and the
     * same holds for the reads after it.
     *
     * @return array{0: Reservation, 1: Order|null}
     */
    private function lockReservation(int $reservationId): array
    {
        $this->lockBusinessOf(Reservation::query()->whereKey($reservationId)->value('business_listing_id'));
        $reservation = Reservation::query()->whereKey($reservationId)->lockForUpdate()->first();
        if (! $reservation) {
            throw new OrderException('NOT_FOUND', 'Reservation not found.', 404);
        }

        $order = $reservation->order_id
            ? Order::query()->whereKey($reservation->order_id)->lockForUpdate()->first()
            : null;

        return [$reservation, $order];
    }

    /**
     * Step 2, shared, before an existing order or reservation is locked.
     *
     * The business foreign key of `orders` and of `reservations` uses the
     * (business_listing_id, status) index. A status change rewrites that
     * index entry, and InnoDB checks the foreign key again: a shared lock on
     * the business row, in the middle of the UPDATE, after the order (and
     * item) locks. Account and business deletion hold the business row
     * exclusively and then lock every order and reservation of it through
     * that same index (the entry, then the row); CatalogService holds it and
     * then locks an item. A cancel, payment, expiry or refund holding its
     * order deadlocked with them (1213; CI on PR #118): its UPDATE wanted the
     * business row, or the index entry the deletion held while it waited for
     * the order. Taken first,
     * the lock waits for the deletion instead, and the deletion then finds
     * the order closed or moves it itself.
     *
     * Read unlocked: the business link only ever becomes NULL (its business
     * deleted, which also deletes the row this would lock), and with NULL
     * the foreign key takes no lock.
     */
    private function lockBusinessOf(mixed $listingId): void
    {
        if ($listingId !== null) {
            BusinessListing::query()->whereKey((int) $listingId)->sharedLock()->first(['id']);
        }
    }

    /**
     * Lock catalog rows one by one in ascending id, deleted ones included.
     *
     * When creating, this and the locks before it (lockForCreate) come
     * before any plain query of the transaction. MySQL (REPEATABLE READ)
     * fixes what plain SELECTs can see at the first plain SELECT; locking
     * reads do not fix it. Taken after the locks, that view includes
     * everything the previous holder committed (its bookings, its orders
     * counted by the cap, its option edits). Taken before, the overlap count
     * or the cap would be stale and a slot could be booked twice. For the same
     * reason the create methods must not be called inside an outer transaction
     * that has already read.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, CatalogItem> keyed by id; a missing id has no entry
     */
    private function lockItems(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        $items = collect();
        foreach ($ids as $id) {
            $item = CatalogItem::withTrashed()->whereKey($id)->lockForUpdate()->first();
            if ($item) {
                $items->put($id, $item);
            }
        }

        return $items;
    }

    // ---------------------------------------------------------------------
    // Checks
    // ---------------------------------------------------------------------

    /**
     * The locks of a create, in the order of the class comment, before any
     * plain read of the transaction: the chat (shared), the customer, the
     * business (shared), then the items.
     *
     * @param  array<int, int>  $itemIds
     * @return array{0: BusinessListing, 1: Collection<int, CatalogItem>}
     */
    private function lockForCreate(User $customer, int $businessId, ?int $conversationId, array $itemIds): array
    {
        if ($conversationId !== null) {
            Conversation::query()->whereKey($conversationId)->sharedLock()->first();
        }
        $this->lockUser($customer);

        $business = BusinessListing::query()->whereKey($businessId)->sharedLock()->first();
        if (! $business || $business->status !== BusinessListingStatus::APPROVED) {
            throw new OrderException('BUSINESS_UNAVAILABLE', 'This business is not taking orders.', 409);
        }

        return [$business, $this->lockItems($itemIds)];
    }

    /**
     * Lock the acting customer's or owner's row: step 1 of the lock order.
     * Gone means the account was deleted while this request was in flight.
     */
    private function lockUser(User $user): void
    {
        if (! User::query()->whereKey($user->id)->lockForUpdate()->first(['id'])) {
            throw new OrderException('FORBIDDEN', 'This account no longer exists.', 403);
        }
    }

    /** The order's business was deleted, or its owner deleted their account. */
    private function businessGone(Order $order): bool
    {
        return $order->business_listing_id === null
            || ! BusinessListing::query()->whereKey($order->business_listing_id)->exists();
    }

    private function approvedBusiness(int $businessId): BusinessListing
    {
        $business = BusinessListing::query()->whereKey($businessId)->first();
        if (! $business || $business->status !== BusinessListingStatus::APPROVED) {
            throw new OrderException('BUSINESS_UNAVAILABLE', 'This business is not taking orders.', 409);
        }

        return $business;
    }

    /** Not your own business, and no block between you and its owner (BusinessListingPolicy::placeOrder). */
    private function assertMayBuyFrom(User $customer, BusinessListing $business): void
    {
        if (Gate::forUser($customer)->denies('placeOrder', $business)) {
            throw new OrderException('FORBIDDEN', 'You cannot order from this business.', 403);
        }
    }

    private function assertCustomer(mixed $customerUserId, User $user): void
    {
        if ($customerUserId === null || (int) $customerUserId !== (int) $user->id) {
            throw new OrderException('FORBIDDEN', 'This is not yours to change.', 403);
        }
    }

    private function assertOwner(mixed $businessId, User $user): void
    {
        $ownerId = $businessId === null
            ? null
            : BusinessListing::query()->whereKey($businessId)->value('owner_user_id');

        if ($ownerId === null || (int) $ownerId !== (int) $user->id) {
            throw new OrderException('FORBIDDEN', 'Only the business owner can do that.', 403);
        }
    }

    private function assertOrdinaryOrder(Order $order): void
    {
        if ($order->isReservationPayment()) {
            throw new OrderException(
                'RESERVATION_ORDER',
                'This payment belongs to a reservation. Change the reservation instead.',
                422,
            );
        }
    }

    private function sellable(?CatalogItem $item, BusinessListing $business, string $type, int $itemId): CatalogItem
    {
        if (
            ! $item
            || $item->trashed()
            || ! $item->is_available
            || (int) $item->business_listing_id !== (int) $business->id
        ) {
            throw $this->itemUnavailable($itemId);
        }

        if ($item->type !== $type) {
            throw new OrderException(
                $type === CatalogItemType::PRODUCT ? 'ITEM_NOT_ORDERABLE' : 'ITEM_NOT_BOOKABLE',
                $type === CatalogItemType::PRODUCT
                    ? 'A service is booked as a reservation, not ordered.'
                    : 'Only a service can be reserved.',
                422,
                ['itemId' => $itemId],
            );
        }

        return $item;
    }

    /**
     * The chosen option values, checked against the locked item: each belongs
     * to it, a `single` group has at most one, a required group has one.
     *
     * @param  list<int>  $valueIds
     * @return array{0: list<array<string, mixed>>, 1: int} snapshots and the sum of their deltas
     */
    private function chosenOptions(CatalogItem $item, array $valueIds): array
    {
        $invalid = fn () => new OrderException(
            'INVALID_OPTIONS',
            'The options chosen for "'.$item->name.'" are not valid.',
            422,
            ['itemId' => $item->id],
        );

        if (count($valueIds) !== count(array_unique($valueIds))) {
            throw $invalid();
        }

        $left = array_flip($valueIds);
        $chosen = [];
        $total = 0;
        foreach ($item->optionGroups()->with('values')->get() as $group) {
            $picked = $group->values->filter(fn ($value) => isset($left[$value->id]));

            if ($group->is_required && $picked->isEmpty()) {
                throw $invalid();
            }
            if ($group->selection === CatalogOptionSelection::SINGLE && $picked->count() > 1) {
                throw $invalid();
            }

            foreach ($picked as $value) {
                unset($left[$value->id]);
                $total += (int) $value->price_delta_minor;
                $chosen[] = [
                    'groupId' => $group->id,
                    'group' => $group->name,
                    'valueId' => $value->id,
                    'value' => $value->name,
                    'priceDeltaMinor' => (int) $value->price_delta_minor,
                ];
            }
        }

        // Anything left is not a value of this item.
        if ($left !== []) {
            throw $invalid();
        }

        return [$chosen, $total];
    }

    /**
     * The chat the card will live in (3-11): the customer's business chat
     * with this business (3-02), nothing else.
     */
    private function conversationFor(User $customer, BusinessListing $business, ?int $conversationId): ?int
    {
        if ($conversationId === null) {
            return null;
        }

        $conversation = Conversation::query()->whereKey($conversationId)->first();
        if (
            ! $conversation
            || ! $conversation->is_business
            || (int) $conversation->business_listing_id !== (int) $business->id
            || (int) $conversation->created_by_user_id !== (int) $customer->id
            || ! $conversation->allowsParticipant($customer)
        ) {
            throw new OrderException('INVALID_CONVERSATION', 'That chat cannot hold this order.', 422);
        }

        return (int) $conversation->id;
    }

    /**
     * The most existing bookings that overlap each other at any moment inside
     * the wanted time.
     *
     * @param  Collection<int, Reservation>  $busy
     */
    private function peakOverlap(Collection $busy, CarbonInterface $startsAt, CarbonInterface $endsAt): int
    {
        $events = [];
        foreach ($busy as $row) {
            $events[] = [max($row->starts_at->getTimestamp(), $startsAt->getTimestamp()), 1];
            $events[] = [min($row->ends_at->getTimestamp(), $endsAt->getTimestamp()), -1];
        }
        // At the same instant an ending booking frees its place first.
        usort($events, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $current = 0;
        $peak = 0;
        foreach ($events as [, $delta]) {
            $current += $delta;
            $peak = max($peak, $current);
        }

        return $peak;
    }

    // ---------------------------------------------------------------------
    // Small helpers
    // ---------------------------------------------------------------------

    private function replayedOrder(User $customer, string $key, string $hash): ?Order
    {
        $existing = Order::query()
            ->where('customer_user_id', $customer->id)
            ->where('idempotency_key', $key)
            ->first();
        if (! $existing) {
            return null;
        }
        if (! hash_equals((string) $existing->request_hash, $hash)) {
            throw $this->keyReused();
        }

        return $this->freshOrder($existing);
    }

    private function replayedReservation(User $customer, string $key, string $hash): ?Reservation
    {
        $existing = Reservation::query()
            ->where('customer_user_id', $customer->id)
            ->where('idempotency_key', $key)
            ->first();
        if (! $existing) {
            return null;
        }
        if (! hash_equals((string) $existing->request_hash, $hash)) {
            throw $this->keyReused();
        }

        return $this->freshReservation($existing);
    }

    private function keyReused(): OrderException
    {
        return new OrderException(
            'IDEMPOTENCY_KEY_REUSED',
            'That idempotency key was already used for a different request.',
            422,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function requestHash(string $kind, int $businessId, array $input): string
    {
        return hash('sha256', json_encode([$kind, $businessId, $input], JSON_THROW_ON_ERROR));
    }

    private function staleOrder(Order $order, string $message): OrderException
    {
        return new OrderException('INVALID_TRANSITION', $message, 409, ['status' => $order->status]);
    }

    private function itemUnavailable(int $itemId): OrderException
    {
        return new OrderException('ITEM_UNAVAILABLE', 'An item is no longer available.', 409, ['itemId' => $itemId]);
    }

    private function paymentDeadline(): CarbonInterface
    {
        return now()->addMinutes(max(1, (int) config('orders.payment_window_minutes', 15)));
    }

    private function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $this->filter->clean($value);
    }

    private function audit(
        string $subject,
        int $subjectId,
        string $actor,
        ?User $user,
        ?string $from,
        string $to,
        string $reason,
        ?string $note = null,
    ): void {
        if (! CommerceReason::isValid($reason)) {
            throw new \LogicException('Unknown commerce reason code: '.substr($reason, 0, 48));
        }

        CommerceTransition::query()->create([
            'subject_type' => $subject,
            'subject_id' => $subjectId,
            'actor' => $actor,
            'actor_user_id' => $user?->id,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    /**
     * The order's card in its chat (3-11), written once after the create
     * committed; a replay writes it if the first request failed after the
     * order was stored.
     */
    private function withOrderCard(Order $order): Order
    {
        if ($order->conversation_id !== null && $order->message_id === null && $this->cards->postOrderCard($order)) {
            return $this->freshOrder($order);
        }

        return $order;
    }

    private function withReservationCard(Reservation $reservation, ?string $offset): Reservation
    {
        if ($reservation->conversation_id !== null && $reservation->message_id === null && $this->cards->postReservationCard($reservation, $offset)) {
            return $this->freshReservation($reservation);
        }

        return $reservation;
    }

    private function freshOrder(Order $order): Order
    {
        return Order::query()->with(['lines', 'reservation', 'customer'])->findOrFail($order->id);
    }

    private function freshReservation(Reservation $reservation): Reservation
    {
        return Reservation::query()->with(['order', 'customer'])->findOrFail($reservation->id);
    }
}
