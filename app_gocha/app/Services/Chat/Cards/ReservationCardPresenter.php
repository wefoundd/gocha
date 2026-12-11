<?php

namespace App\Services\Chat\Cards;

use App\Models\Message;
use App\Models\Reservation;
use App\Models\User;
use App\Support\CatalogCurrency;
use App\Support\CommerceText;
use App\Support\MessageType;
use App\Support\OrderActor;
use App\Support\OrderStatus;
use App\Support\ReservationStatus;

/**
 * Reservation card (3-11). Drawn from the reservation row for each viewer;
 * buttons come from Reservation::toPayload (`nextStatuses`, `canCancel`) and
 * go to the reservation API.
 *
 * - Owner: Confirm / Decline a request (Confirm disabled while a paid
 *   booking waits for its payment), then Completed / No-show once it has
 *   started, and Cancel.
 * - Customer: Pay while its payment (Q12 `full`) is due, Cancel while allowed.
 * The time row is sent in the offset the customer booked from; the app
 * rewrites it in the viewer's own timezone from `subject.startsAt`.
 */
class ReservationCardPresenter implements CardPresenter
{
    private const STEP_LABELS = [
        ReservationStatus::CONFIRMED => ['card.reservation.confirm', 'Confirm'],
        ReservationStatus::COMPLETED => ['card.reservation.markCompleted', 'Mark completed'],
        ReservationStatus::NO_SHOW => ['card.reservation.noShow', 'No-show'],
        ReservationStatus::DECLINED => ['card.reservation.decline', 'Decline'],
    ];

    public function type(): string
    {
        return MessageType::RESERVATION;
    }

    public function present(Message $message, User $viewer, array $post): array
    {
        /** @var Reservation|null $reservation */
        $reservation = $message->commerceReservation;
        if (! $reservation) {
            return Card::make(MessageType::RESERVATION, (string) $message->body, [
                'statusBadge' => Card::badge('unavailable', 'card.order.unavailable', 'Unavailable'),
                'compact' => true,
            ]);
        }

        $role = CommerceCardRole::forReservation($reservation, $viewer);
        $flags = $reservation->toPayload($role === CommerceCardRole::OWNER ? OrderActor::BUSINESS : OrderActor::CUSTOMER);
        $next = $role === null ? [] : $flags['nextStatuses'];
        $status = (string) $reservation->status;
        $payment = $reservation->order;
        $paymentDue = $payment !== null && $payment->status === OrderStatus::AWAITING_PAYMENT;
        $paymentsOn = (bool) config('orders.payments_enabled') && $payment?->stripe_account_id !== null;
        $currency = (string) $reservation->currency;
        $offset = is_array($message->metadata['commerce'] ?? null) ? ($message->metadata['commerce']['utcOffset'] ?? null) : null;

        $actions = [];
        if ($role === CommerceCardRole::CUSTOMER) {
            if ($paymentDue && in_array($status, [ReservationStatus::REQUESTED], true)) {
                $actions[] = Card::action('pay', 'card.order.pay', 'Pay', 'primary', null, $paymentsOn);
            }
            if (in_array(ReservationStatus::CANCELLED, $next, true)) {
                $actions[] = Card::action('cancel', 'card.reservation.cancel', 'Cancel reservation', 'secondary');
            }
        } elseif ($role === CommerceCardRole::OWNER) {
            foreach ([ReservationStatus::CONFIRMED, ReservationStatus::COMPLETED, ReservationStatus::DECLINED, ReservationStatus::NO_SHOW] as $to) {
                if (in_array($to, $next, true)) {
                    [$key, $label] = self::STEP_LABELS[$to];
                    $primaryStyle = $actions === [] ? 'primary' : 'secondary';
                    // A paid booking is confirmed only once its payment arrived (PAYMENT_PENDING).
                    $enabled = ! ($to === ReservationStatus::CONFIRMED && $payment !== null && $payment->status !== OrderStatus::PAID);
                    $actions[] = Card::action('transition', $key, $label, $primaryStyle, $to, $enabled);
                }
            }
            if (in_array(ReservationStatus::CANCELLED, $next, true)) {
                $actions[] = Card::action('cancel', 'card.reservation.cancel', 'Cancel reservation', 'secondary');
            }
        }

        // The one filled button is the first `primary` action; the rest are outlined.
        $primary = null;
        $others = [];
        foreach ($actions as $action) {
            if ($primary === null && $action['style'] === 'primary') {
                $primary = $action;
            } else {
                $others[] = $action;
            }
        }

        $rows = [];
        if ($reservation->starts_at !== null) {
            $rows[] = Card::row('calendar', CommerceText::reservationDateTime($reservation->starts_at, is_string($offset) ? $offset : null));
        }
        $rows[] = Card::row('people', (string) (int) $reservation->party_size, 'card.reservation.party', 'Party');
        if ((int) $reservation->price_minor > 0) {
            $rows[] = Card::row('price', CommerceText::money((int) $reservation->price_minor, $currency), 'card.reservation.price', 'Price');
        }
        if (is_string($reservation->customer_note) && trim($reservation->customer_note) !== '') {
            $rows[] = Card::row('info', $reservation->customer_note, 'card.order.note', 'Note');
        }

        $badge = $status === ReservationStatus::REQUESTED && $paymentDue
            ? Card::badge(OrderStatus::AWAITING_PAYMENT, 'card.orderStatus.awaiting_payment', 'Awaiting payment', 'warning')
            : Card::badge($status, 'card.reservationStatus.'.$status, CommerceText::reservationStatus($status), self::tone($status));

        return Card::make(MessageType::RESERVATION, (string) $reservation->service_name, [
            'rows' => $rows,
            'primaryAction' => $primary,
            'secondaryAction' => $others[0] ?? null,
            'extraActions' => array_slice($others, 1),
            'statusBadge' => $badge,
            'footnote' => $this->footnote($reservation, $role, $paymentDue, $paymentsOn),
            'compact' => in_array($status, [ReservationStatus::DECLINED, ReservationStatus::CANCELLED], true)
                && ($payment === null || $payment->paid_at === null),
            'subject' => [
                'kind' => 'reservation',
                'id' => (int) $reservation->id,
                'businessId' => $reservation->business_listing_id !== null ? (int) $reservation->business_listing_id : null,
                'role' => $role,
                'status' => $status,
                'totalMinor' => (int) $reservation->price_minor,
                'currency' => $currency,
                'currencyDecimals' => CatalogCurrency::decimals($currency),
                'startsAt' => $reservation->starts_at?->toIso8601String(),
                'paymentOrderId' => $role === CommerceCardRole::CUSTOMER && $paymentDue ? (int) $payment->id : null,
                // The order rule (refund: false only from ready / out for delivery) has no
                // reservation equivalent yet (orders.md section 10): the card always refunds.
                'keepPaymentAllowed' => false,
                'paid' => $payment !== null && $payment->paid_at !== null,
            ],
        ]);
    }

    public static function tone(string $status): string
    {
        return match ($status) {
            ReservationStatus::REQUESTED => 'warning',
            ReservationStatus::CONFIRMED, ReservationStatus::COMPLETED => 'success',
            ReservationStatus::DECLINED, ReservationStatus::NO_SHOW => 'danger',
            default => 'neutral',
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function footnote(Reservation $reservation, ?string $role, bool $paymentDue, bool $paymentsOn): ?array
    {
        if ($paymentDue && $role === CommerceCardRole::CUSTOMER && ! $paymentsOn) {
            return Card::text('card.order.paymentsSoon', 'Payments are coming soon');
        }
        if ($paymentDue && $role === CommerceCardRole::OWNER) {
            return Card::text('card.order.waitingForPayment', 'Waiting for payment');
        }
        if ($reservation->status === ReservationStatus::REQUESTED) {
            return $role === CommerceCardRole::OWNER
                ? Card::text('card.reservation.respond', 'Confirm or decline this request')
                : Card::text('card.reservation.waiting', 'Waiting for the business to confirm');
        }
        if ($reservation->order?->needsRefund()) {
            return Card::text('card.order.refundRequested', 'Refund requested');
        }

        return null;
    }
}
