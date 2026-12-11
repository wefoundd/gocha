/**
 * What the order screens offer (3-12), as pure functions of the payload:
 * the one-tap next step (decision 8: the business moves the order by hand),
 * the cancel choices with the refund rule, the reservation buttons, list
 * filters and badge tones. The server stays the judge: a step is offered only
 * when the payload's `nextStatuses` allows it, and a refused tap refreshes.
 * Rules: docs/design/orders.md sections 3 and 4. Tests: __tests__/orderActions.test.ts.
 */
import type {
  FulfilmentType,
  Order,
  OrderLine,
  OrderListGroup,
  OrderStatus,
  Reservation,
  ReservationListGroup,
  ReservationStatus,
} from './orderApi';

// ---- Orders: the one-tap next step ----------------------------------------

type StepInput = Pick<Order, 'status' | 'nextStatuses'> & { fulfilment: { type: FulfilmentType } };

/** The fulfilment step after `status`; the branch at `preparing` follows the fulfilment type. */
export function nextFulfilmentStep(status: OrderStatus, fulfilment: FulfilmentType): OrderStatus | null {
  switch (status) {
    case 'paid':
      return 'received';
    case 'received':
      return 'preparing';
    case 'preparing':
      return fulfilment === 'delivery' ? 'out_for_delivery' : 'ready';
    case 'out_for_delivery':
      return 'delivered';
    case 'ready':
      return 'completed';
    default:
      return null;
  }
}

/** The primary button of the business view: the next step, if the server allows it now. */
export function orderPrimaryStep(order: StepInput): OrderStatus | null {
  const next = nextFulfilmentStep(order.status, order.fulfilment.type);
  return next && order.nextStatuses.includes(next) ? next : null;
}

// ---- Orders: cancel and the refund rule -----------------------------------

/**
 * The business may keep a paid order's money only after a failed handover:
 * a pickup nobody collected (`ready`) or a delivery that failed at the door
 * (`out_for_delivery`). Mirrors `OrderTransitions::businessMayKeepPayment()`.
 */
export function businessMayKeepPayment(status: OrderStatus): boolean {
  return status === 'ready' || status === 'out_for_delivery';
}

export type CancelChoice =
  /** Unpaid: nothing to refund, the refund flag is not sent. */
  | { kind: 'unpaid'; refund: undefined }
  /** Paid: cancel and request a refund. */
  | { kind: 'refund'; refund: true }
  /** Paid, after a failed handover: cancel and keep the payment. */
  | { kind: 'notCollected' | 'deliveryFailed'; refund: false };

/**
 * The choices of the business cancel sheet, in order; empty when the order
 * cannot be cancelled now. Every cancel of a paid order refunds, except the
 * one "keep the payment" choice from `ready` / `out_for_delivery`.
 */
export function businessCancelChoices(order: Pick<Order, 'status' | 'nextStatuses' | 'paidAt'>): CancelChoice[] {
  if (!order.nextStatuses.includes('cancelled')) {
    return [];
  }
  if (order.paidAt === null) {
    return [{ kind: 'unpaid', refund: undefined }];
  }
  const choices: CancelChoice[] = [{ kind: 'refund', refund: true }];
  if (order.status === 'ready') {
    choices.push({ kind: 'notCollected', refund: false });
  } else if (order.status === 'out_for_delivery') {
    choices.push({ kind: 'deliveryFailed', refund: false });
  }
  return choices;
}

// ---- Reservations ---------------------------------------------------------

export type ReservationButtons = {
  primary: ReservationStatus | null;
  secondary: ReservationStatus | null;
  /** A paid reservation cannot be confirmed before its payment is in. */
  waitingForPayment: boolean;
  canCancel: boolean;
};

/**
 * The business view: Confirm / Decline while requested, Completed / No-show
 * once a confirmed booking has started (the server leaves those out of
 * `nextStatuses` before that), Cancel behind a confirmation.
 */
export function reservationButtons(
  reservation: Pick<Reservation, 'status' | 'nextStatuses' | 'payment'>,
): ReservationButtons {
  const allowed = (to: ReservationStatus) => reservation.nextStatuses.includes(to);
  const waitingForPayment =
    reservation.status === 'requested' &&
    reservation.payment !== null &&
    reservation.payment.paidAt === null;
  let primary: ReservationStatus | null = null;
  let secondary: ReservationStatus | null = null;
  if (reservation.status === 'requested') {
    primary = allowed('confirmed') && !waitingForPayment ? 'confirmed' : null;
    secondary = allowed('declined') ? 'declined' : null;
  } else if (reservation.status === 'confirmed') {
    primary = allowed('completed') ? 'completed' : null;
    secondary = allowed('no_show') ? 'no_show' : null;
  }
  return { primary, secondary, waitingForPayment, canCancel: allowed('cancelled') };
}

/** Whether a business cancel of this reservation refunds a payment (always, when one was made). */
export function reservationHasPaidPayment(reservation: Pick<Reservation, 'payment'>): boolean {
  return reservation.payment !== null && reservation.payment.paidAt !== null;
}

// ---- Lists ----------------------------------------------------------------

export const ORDER_GROUPS: readonly OrderListGroup[] = ['active', 'awaiting_payment', 'done', 'cancelled'];
export const RESERVATION_GROUPS: readonly ReservationListGroup[] = ['active', 'done', 'cancelled'];

export type StatusTone = 'primary' | 'success' | 'warning' | 'danger' | 'neutral';

/** Badge colour of a status: needs action, waiting, done, or closed. */
export function orderStatusTone(status: OrderStatus): StatusTone {
  switch (status) {
    case 'paid':
    case 'received':
    case 'preparing':
    case 'out_for_delivery':
    case 'ready':
      return 'primary';
    case 'draft':
    case 'awaiting_payment':
      return 'warning';
    case 'delivered':
    case 'completed':
      return 'success';
    case 'cancelled':
    case 'refunded':
      return 'danger';
    default:
      return 'neutral';
  }
}

export function reservationStatusTone(status: ReservationStatus): StatusTone {
  switch (status) {
    case 'requested':
      return 'warning';
    case 'confirmed':
      return 'primary';
    case 'completed':
      return 'success';
    case 'declined':
    case 'cancelled':
      return 'danger';
    default:
      return 'neutral';
  }
}

/**
 * "2× Margherita, 1× Cola" for a list row: the first `max` lines, and how
 * many more there are (the caller words "+2 more").
 */
export function itemsSummary(lines: Pick<OrderLine, 'name' | 'quantity'>[], max = 2): { text: string; more: number } {
  const shown = lines.slice(0, max).map((line) => `${line.quantity}× ${line.name}`);
  return { text: shown.join(', '), more: Math.max(0, lines.length - max) };
}

/** Pagination: append a page, dropping rows already shown (a refresh can shift pages). */
export function mergePage<T extends { id: number }>(current: T[], page: T[]): T[] {
  const seen = new Set(current.map((row) => row.id));
  return [...current, ...page.filter((row) => !seen.has(row.id))];
}

/** Put the server's copy of one row in place; drop it when it no longer fits the filter. */
export function replaceRow<T extends { id: number }>(rows: T[], next: T, stillFits: boolean): T[] {
  return stillFits ? rows.map((row) => (row.id === next.id ? next : row)) : rows.filter((row) => row.id !== next.id);
}

const ORDER_GROUP_STATUSES: Record<OrderListGroup, readonly OrderStatus[]> = {
  active: ['paid', 'received', 'preparing', 'out_for_delivery', 'ready'],
  awaiting_payment: ['draft', 'awaiting_payment'],
  done: ['delivered', 'completed'],
  cancelled: ['cancelled', 'expired', 'refunded'],
};

const RESERVATION_GROUP_STATUSES: Record<ReservationListGroup, readonly ReservationStatus[]> = {
  active: ['requested', 'confirmed'],
  done: ['completed', 'no_show'],
  cancelled: ['declined', 'cancelled'],
};

export function orderInGroup(status: OrderStatus, group: OrderListGroup | null): boolean {
  return group === null || ORDER_GROUP_STATUSES[group].includes(status);
}

export function reservationInGroup(status: ReservationStatus, group: ReservationListGroup | null): boolean {
  return group === null || RESERVATION_GROUP_STATUSES[group].includes(status);
}
