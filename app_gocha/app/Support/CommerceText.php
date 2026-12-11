<?php

namespace App\Support;

use App\Models\Order;
use App\Models\OrderLine;
use Carbon\CarbonInterface;

/**
 * The English words the server writes about orders and reservations (3-11):
 * money, status names, the chat-list line and the push line. The app shows
 * its own translation of the card's label keys; these are the fallback and
 * the text for places that have no keys (chat list, push), like every other
 * server preview (MessagePreview).
 *
 * Nothing here may name an item, an address or a note in a push: pushes use
 * statusLine() only.
 */
final class CommerceText
{
    /** Currencies written with a symbol in front; the rest as "CHF 12.50". */
    private const SYMBOLS = [
        'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'ILS' => '₪', 'JPY' => '¥',
        'INR' => '₹', 'CAD' => 'CA$', 'AUD' => 'A$', 'NZD' => 'NZ$', 'HKD' => 'HK$',
        'SGD' => 'S$', 'MXN' => 'MX$', 'BRL' => 'R$', 'CNY' => 'CN¥', 'KRW' => '₩',
        'TRY' => '₺', 'RUB' => '₽',
    ];

    private const ORDER_STATUS = [
        OrderStatus::DRAFT => 'Draft',
        OrderStatus::AWAITING_PAYMENT => 'Awaiting payment',
        OrderStatus::PAID => 'Paid',
        OrderStatus::RECEIVED => 'Accepted',
        OrderStatus::PREPARING => 'Preparing',
        OrderStatus::OUT_FOR_DELIVERY => 'Out for delivery',
        OrderStatus::READY => 'Ready for pickup',
        OrderStatus::DELIVERED => 'Delivered',
        OrderStatus::COMPLETED => 'Completed',
        OrderStatus::CANCELLED => 'Cancelled',
        OrderStatus::EXPIRED => 'Expired',
        OrderStatus::REFUNDED => 'Refunded',
    ];

    private const RESERVATION_STATUS = [
        ReservationStatus::REQUESTED => 'Requested',
        ReservationStatus::CONFIRMED => 'Confirmed',
        ReservationStatus::DECLINED => 'Declined',
        ReservationStatus::COMPLETED => 'Completed',
        ReservationStatus::NO_SHOW => 'No-show',
        ReservationStatus::CANCELLED => 'Cancelled',
    ];

    /**
     * "$24.50", "¥1,200", "CHF 12.50". Integer arithmetic only: the minor
     * units are split as a string, never divided as a float.
     */
    public static function money(int $minor, string $currency): string
    {
        $decimals = CatalogCurrency::decimals($currency);
        $digits = str_pad((string) max(0, $minor), $decimals + 1, '0', STR_PAD_LEFT);
        $whole = $decimals > 0 ? substr($digits, 0, -$decimals) : $digits;
        $fraction = $decimals > 0 ? substr($digits, -$decimals) : '';
        $whole = ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0');
        $grouped = strrev(implode(',', str_split(strrev($whole), 3)));
        $amount = $fraction !== '' ? $grouped.'.'.$fraction : $grouped;
        $symbol = self::SYMBOLS[$currency] ?? null;

        return $symbol !== null ? $symbol.$amount : $currency.' '.$amount;
    }

    public static function orderStatus(string $status): string
    {
        return self::ORDER_STATUS[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    public static function reservationStatus(string $status): string
    {
        return self::RESERVATION_STATUS[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    /** Units across all lines. */
    public static function units(Order $order): int
    {
        return (int) $order->lines->sum(fn (OrderLine $line) => (int) $line->quantity);
    }

    /** The order card's message text, and so its chat-list line: "2 items · $24.50". */
    public static function orderSummary(Order $order): string
    {
        $units = self::units($order);
        $items = $units === 1 ? '1 item' : $units.' items';

        return $items.' · '.self::money((int) $order->total_minor, (string) $order->currency);
    }

    /**
     * The reservation card's message text: "Fri 7:30 PM", in the offset the
     * customer booked from (the server has no other timezone for them). The
     * app writes the card's own time row in the viewer's timezone.
     */
    public static function reservationWhen(CarbonInterface $startsAt, ?string $utcOffset): string
    {
        return $startsAt->copy()->setTimezone(self::zone($utcOffset))->format('D g:i A');
    }

    /** The card's time row before the app localizes it: "Fri, Jan 5 · 7:30 PM". */
    public static function reservationDateTime(CarbonInterface $startsAt, ?string $utcOffset): string
    {
        return $startsAt->copy()->setTimezone(self::zone($utcOffset))->format('D, M j · g:i A');
    }

    /**
     * The push line for a status change: "Order: Preparing",
     * "Reservation: Confirmed". Status only, never what was bought.
     *
     * @param  'order'|'reservation'  $kind
     */
    public static function statusLine(string $kind, string $status): string
    {
        return $kind === 'reservation'
            ? 'Reservation: '.self::reservationStatus($status)
            : 'Order: '.self::orderStatus($status);
    }

    /** "+02:00" from an ISO 8601 time; null when it cannot be read. */
    public static function offsetOf(mixed $iso): ?string
    {
        if (! is_string($iso)) {
            return null;
        }
        if (preg_match('/(Z|[+-]\d{2}:\d{2})$/', trim($iso), $match) !== 1) {
            return null;
        }

        return $match[1] === 'Z' ? '+00:00' : $match[1];
    }

    private static function zone(?string $utcOffset): string
    {
        return is_string($utcOffset) && preg_match('/^[+-]\d{2}:\d{2}$/', $utcOffset) === 1 ? $utcOffset : 'UTC';
    }
}
