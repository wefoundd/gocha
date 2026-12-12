<?php

namespace App\Services\Chat\Cards;

use App\Models\Message;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\User;
use App\Support\CatalogCurrency;
use App\Support\CommerceText;
use App\Support\FulfilmentType;
use App\Support\MessageType;
use App\Support\OrderActor;
use App\Support\OrderStatus;
use App\Support\OrderTransitions;

/**
 * Order card (3-11, docs/design/orders.md section 11). Drawn from the order
 * row for each viewer; every button comes from the flags Order::toPayload
 * gives that viewer (`nextStatuses`, `canCancel`, `canSubmit`), so the card and
 * the order API can never disagree. The buttons go to the order API (not
 * `act`): `subject` tells the app which order and which side it is on.
 *
 * - Customer: Pay while awaiting payment (disabled with "Payments are coming
 *   soon" while `orders.payments_enabled` is off), Cancel while the order
 *   allows it, Place order for a draft.
 * - Owner: the next fulfilment step and Cancel (Decline for a paid order not
 *   yet accepted). `keepPaymentAllowed` says the cancel may keep the money
 *   (only from ready / out for delivery).
 * - Paid or later: the same card is the receipt (items with prices, total,
 *   status, "Receipt · Order #12").
 */
class OrderCardPresenter implements CardPresenter
{
    /** Item names in the title before "+N". */
    private const NAMES_SHOWN = 2;

    private const STEP_LABELS = [
        OrderStatus::RECEIVED => ['card.order.accept', 'Accept order'],
        OrderStatus::PREPARING => ['card.order.startPreparing', 'Start preparing'],
        OrderStatus::OUT_FOR_DELIVERY => ['card.order.outForDelivery', 'Out for delivery'],
        OrderStatus::READY => ['card.order.readyForPickup', 'Ready for pickup'],
        OrderStatus::DELIVERED => ['card.order.markDelivered', 'Mark delivered'],
        OrderStatus::COMPLETED => ['card.order.markPickedUp', 'Mark picked up'],
    ];

    public function type(): string
    {
        return MessageType::ORDER;
    }

    public function present(Message $message, User $viewer, array $post): array
    {
        /** @var Order|null $order */
        $order = $message->commerceOrder;
        if (! $order) {
            // The order is gone (should not happen: orders are kept as records).
            return Card::make(MessageType::ORDER, (string) $message->body, [
                'statusBadge' => Card::badge('unavailable', 'card.order.unavailable', 'Unavailable'),
                'compact' => true,
            ]);
        }

        return $this->forOrder($order, CommerceCardRole::forOrder($order, $viewer));
    }

    /**
     * The card of an order for one side, without a chat message: the customer's
     * order routes return it (`card`), and a draft made in Gocha AI chat (4-09)
     * is shown with it. The same card the business chat would draw.
     *
     * @param  string|null  $role  CommerceCardRole::CUSTOMER, OWNER, or null for a reader with no buttons
     * @return array<string, mixed>
     */
    public function forOrder(Order $order, ?string $role): array
    {
        $order->loadMissing('lines');
        $flags = $order->toPayload($role === CommerceCardRole::OWNER ? OrderActor::BUSINESS : OrderActor::CUSTOMER);
        $next = $role === null ? [] : $flags['nextStatuses'];
        $status = (string) $order->status;
        $paid = $order->paid_at !== null;
        $receipt = $paid && ! in_array($status, [OrderStatus::AWAITING_PAYMENT, OrderStatus::DRAFT], true);
        $currency = (string) $order->currency;
        $total = CommerceText::money((int) $order->total_minor, $currency);
        // 3-14: Pay works only for an order that carries its payment terms (an
        // order made while payments were off has none and cannot be paid).
        $paymentsOn = (bool) config('orders.payments_enabled') && $order->stripe_account_id !== null;

        $primary = null;
        $secondary = null;
        if ($role === CommerceCardRole::CUSTOMER) {
            if (! empty($flags['canSubmit'])) {
                $primary = Card::action('submit', 'card.order.placeOrder', 'Place order');
            } elseif ($status === OrderStatus::AWAITING_PAYMENT) {
                $primary = Card::action('pay', 'card.order.pay', 'Pay', 'primary', null, $paymentsOn);
            }
            if (in_array(OrderStatus::CANCELLED, $next, true)) {
                $secondary = Card::action('cancel', 'card.order.cancel', 'Cancel order', 'secondary');
            }
        } elseif ($role === CommerceCardRole::OWNER) {
            foreach ($next as $to) {
                if (isset(self::STEP_LABELS[$to])) {
                    [$key, $label] = self::STEP_LABELS[$to];
                    $primary = Card::action('transition', $key, $label, 'primary', $to);
                    break;
                }
            }
            if (in_array(OrderStatus::CANCELLED, $next, true)) {
                $secondary = $status === OrderStatus::PAID
                    ? Card::action('cancel', 'card.order.decline', 'Decline order', 'secondary')
                    : Card::action('cancel', 'card.order.cancel', 'Cancel order', 'secondary');
            }
        }

        $closedUnpaid = ! $paid && in_array($status, [OrderStatus::CANCELLED, OrderStatus::EXPIRED], true);

        return Card::make(MessageType::ORDER, $this->title($order), [
            'body' => $this->body($order, $receipt),
            'rows' => $this->rows($order, $total),
            'primaryAction' => $primary,
            'secondaryAction' => $secondary,
            'statusBadge' => Card::badge(
                $status,
                'card.orderStatus.'.$status,
                CommerceText::orderStatus($status),
                self::tone($status),
            ),
            'footnote' => $this->footnote($order, $role, $receipt, $paymentsOn),
            'compact' => $closedUnpaid,
            'subject' => [
                'kind' => 'order',
                'id' => (int) $order->id,
                'businessId' => $order->business_listing_id !== null ? (int) $order->business_listing_id : null,
                'role' => $role,
                'status' => $status,
                'totalMinor' => (int) $order->total_minor,
                'currency' => $currency,
                'currencyDecimals' => CatalogCurrency::decimals($currency),
                'startsAt' => null,
                // The order Pay would pay (3-15 opens the payment sheet for it).
                'paymentOrderId' => $role === CommerceCardRole::CUSTOMER && $status === OrderStatus::AWAITING_PAYMENT
                    ? (int) $order->id
                    : null,
                'keepPaymentAllowed' => $role === CommerceCardRole::OWNER
                    && $paid
                    && in_array($status, OrderTransitions::businessMayKeepPayment(), true),
                'paid' => $paid,
            ],
        ]);
    }

    public static function tone(string $status): string
    {
        return match ($status) {
            OrderStatus::AWAITING_PAYMENT => 'warning',
            OrderStatus::PAID, OrderStatus::DELIVERED, OrderStatus::COMPLETED => 'success',
            OrderStatus::RECEIVED, OrderStatus::PREPARING, OrderStatus::OUT_FOR_DELIVERY, OrderStatus::READY => 'info',
            default => 'neutral',
        };
    }

    /** "2× Margherita, 1× Cola", or "2× Margherita, 1× Cola +3". */
    private function title(Order $order): string
    {
        $parts = [];
        foreach ($order->lines as $line) {
            $parts[] = $line->quantity.'× '.$line->name;
        }
        if ($parts === []) {
            return CommerceText::orderSummary($order);
        }
        $shown = implode(', ', array_slice($parts, 0, self::NAMES_SHOWN));
        $more = count($parts) - self::NAMES_SHOWN;

        return $more > 0 ? $shown.' +'.$more : $shown;
    }

    /**
     * The chosen options per line; on the receipt every line with its price.
     */
    private function body(Order $order, bool $receipt): ?string
    {
        $lines = [];
        foreach ($order->lines as $line) {
            $options = $this->options($line);
            if ($receipt) {
                $text = $line->quantity.'× '.$line->name.($options !== '' ? ' ('.$options.')' : '');
                $lines[] = $text.' · '.CommerceText::money((int) $line->line_total_minor, (string) $order->currency);
            } elseif ($options !== '') {
                $lines[] = $line->name.': '.$options;
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    private function options(OrderLine $line): string
    {
        $names = [];
        foreach (is_array($line->options) ? $line->options : [] as $option) {
            if (is_array($option) && is_string($option['value'] ?? null)) {
                $names[] = $option['value'];
            }
        }

        return implode(', ', $names);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(Order $order, string $total): array
    {
        $rows = [Card::row('price', $total, 'card.order.total', 'Total')];

        if ($order->fulfilment_type === FulfilmentType::DELIVERY) {
            $rows[] = Card::row('location', (string) ($order->delivery_address ?? ''), 'card.order.delivery', 'Delivery');
        } else {
            $rows[] = Card::row('location', (string) ($order->pickup_note ?? ''), 'card.order.pickup', 'Pickup');
        }

        if (is_string($order->customer_note) && trim($order->customer_note) !== '') {
            $rows[] = Card::row('info', $order->customer_note, 'card.order.note', 'Note');
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function footnote(Order $order, ?string $role, bool $receipt, bool $paymentsOn): ?array
    {
        $number = ['number' => (int) $order->id];

        if ($order->status === OrderStatus::AWAITING_PAYMENT) {
            if ($role === CommerceCardRole::CUSTOMER && ! $paymentsOn) {
                return Card::text('card.order.paymentsSoon', 'Payments are coming soon');
            }
            if ($role === CommerceCardRole::OWNER) {
                return Card::text('card.order.waitingForPayment', 'Waiting for payment');
            }
        }
        if ($order->status === OrderStatus::DRAFT && $role === CommerceCardRole::CUSTOMER) {
            return Card::text('card.order.draft', 'Not sent to the business yet');
        }
        if ($order->needsRefund()) {
            return Card::text('card.order.refundRequested', 'Refund requested');
        }
        if ($receipt) {
            return Card::text('card.order.receipt', 'Receipt · Order #'.$order->id, $number);
        }

        return Card::text('card.order.number', 'Order #'.$order->id, $number);
    }
}
