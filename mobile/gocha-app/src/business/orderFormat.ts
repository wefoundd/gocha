/**
 * Display helpers for the order screens (3-12): status words, times and
 * money for the app language. No rules here; those are in orderActions.ts.
 */
import type { StringKey } from '../i18n/strings';
import { intlLocale } from '../utils/localeDateTime';
import { formatMinor } from './catalogMoney';
import type { CommerceHistoryEntry, Order, OrderStatus, Reservation, ReservationStatus } from './orderApi';

type T = (key: StringKey) => string;

/**
 * A paid order is "New" to the business (it has to act) and "Paid" to the
 * customer and in the history.
 */
export function orderStatusLabel(t: T, status: OrderStatus, viewer: 'business' | 'customer' = 'business'): string {
  if (status === 'paid' && viewer === 'customer') return t('orders.paymentPaid');
  return t(`orders.status.${status}` as StringKey);
}

export function reservationStatusLabel(t: T, status: ReservationStatus): string {
  return t(`orders.rstatus.${status}` as StringKey);
}

export function orderStepLabel(t: T, to: OrderStatus): string {
  return t(`orders.step.${to}` as StringKey);
}

export function reservationStepLabel(t: T, to: ReservationStatus): string {
  return t(`orders.rstep.${to}` as StringKey);
}

/** A history row's status word, for either kind. */
export function historyStatusLabel(t: T, kind: 'order' | 'reservation', to: string): string {
  return kind === 'order'
    ? orderStatusLabel(t, to as OrderStatus, 'customer')
    : reservationStatusLabel(t, to as ReservationStatus);
}

const REASONS: Record<string, StringKey> = {
  payment_window_passed: 'orders.reason.payment_window_passed',
  payment_expired: 'orders.reason.payment_window_passed',
  unanswered: 'orders.reason.unanswered',
  reservation_unanswered: 'orders.reason.unanswered',
  business_deleted: 'orders.reason.business_deleted',
  customer_deleted: 'orders.reason.customer_deleted',
  late_payment: 'orders.reason.late_payment',
  nothing_to_pay: 'orders.reason.nothing_to_pay',
  dispute_lost: 'orders.reason.dispute_lost',
};

/** Words for the reason codes worth showing; null for the ordinary ones ("created", "business_update"). */
export function historyReason(t: T, entry: CommerceHistoryEntry): string | null {
  const key = entry.reason ? REASONS[entry.reason] : undefined;
  return key ? t(key) : null;
}

function format(date: Date, language: string, options: Intl.DateTimeFormatOptions): string | null {
  try {
    return new Intl.DateTimeFormat(intlLocale(language), options).format(date);
  } catch {
    return null;
  }
}

/** "14:05" today, "Dec 9, 14:05" otherwise (with the year when it is not this year). */
export function formatOrderMoment(iso: string | null, language: string, now: Date = new Date()): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return iso;
  const sameDay = date.toDateString() === now.toDateString();
  const options: Intl.DateTimeFormatOptions = sameDay
    ? { hour: 'numeric', minute: '2-digit' }
    : {
        day: 'numeric',
        month: 'short',
        hour: 'numeric',
        minute: '2-digit',
        ...(date.getFullYear() !== now.getFullYear() ? { year: 'numeric' as const } : {}),
      };
  return format(date, language, options) ?? iso;
}

/** "Sat, Dec 13, 18:30": a reservation's start, always with the weekday. */
export function formatBookingTime(iso: string | null, language: string): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return iso;
  return (
    format(date, language, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) ??
    iso
  );
}

export function orderTotal(order: Pick<Order, 'totalMinor' | 'currency' | 'currencyDecimals'>, language: string): string {
  return formatMinor(order.totalMinor, order.currency, order.currencyDecimals, language);
}

/** The service price, or "Free" for a booking with nothing to pay. */
export function reservationPrice(
  reservation: Pick<Reservation, 'priceMinor' | 'currency' | 'currencyDecimals'>,
  language: string,
  t: T,
): string {
  return reservation.priceMinor === 0
    ? t('orders.free')
    : formatMinor(reservation.priceMinor, reservation.currency, reservation.currencyDecimals, language);
}
