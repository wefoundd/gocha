/**
 * Order and reservation cards (3-11, docs/design/orders.md section 11). The
 * server draws the card per viewer; `card.subject` says which order or
 * reservation it is and which side the viewer is on. This file turns a card
 * button into the 3-10 request it stands for. No rules of its own: a button
 * the server did not send is never offered, and the server checks every move
 * again under its lock.
 */
import { ApiError } from '../api/client';
import { businessCancelChoices, businessMayKeepPayment, type CancelChoice } from '../business/orderActions';
import type { OrderStatus } from '../business/orderApi';
import type { CardAction } from '../components/ui/structuredCardModel';

export type CommerceKind = 'order' | 'reservation';
export type CommerceRole = 'customer' | 'owner';

export type CommerceSubject = {
  kind: CommerceKind;
  id: number;
  businessId: number | null;
  role: CommerceRole | null;
  status: string;
  totalMinor: number;
  currency: string;
  currencyDecimals: number;
  /** Reservations: the start, ISO 8601. */
  startsAt: string | null;
  /** The order Pay pays (the reservation's payment order for a paid booking). */
  paymentOrderId: number | null;
  /** Owner of a paid order at ready / out for delivery: a cancel may keep the money. */
  keepPaymentAllowed: boolean;
  paid: boolean;
};

export const COMMERCE_CARD_TYPES: readonly string[] = ['order', 'reservation'];

type Raw = Record<string, unknown>;

function isObject(value: unknown): value is Raw {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function int(value: unknown): number | null {
  return typeof value === 'number' && Number.isInteger(value) ? value : null;
}

/** Reads `card.subject`; null for anything that is not a well-formed order or reservation subject. */
export function parseCommerceSubject(raw: unknown): CommerceSubject | null {
  if (!isObject(raw)) return null;
  const kind = raw.kind === 'order' || raw.kind === 'reservation' ? raw.kind : null;
  const id = int(raw.id);
  if (!kind || id === null || id <= 0) return null;
  return {
    kind,
    id,
    businessId: int(raw.businessId),
    role: raw.role === 'customer' || raw.role === 'owner' ? raw.role : null,
    status: typeof raw.status === 'string' ? raw.status : '',
    totalMinor: int(raw.totalMinor) ?? 0,
    currency: typeof raw.currency === 'string' ? raw.currency : 'USD',
    currencyDecimals: int(raw.currencyDecimals) ?? 2,
    startsAt: typeof raw.startsAt === 'string' ? raw.startsAt : null,
    paymentOrderId: int(raw.paymentOrderId),
    keepPaymentAllowed: raw.keepPaymentAllowed === true,
    paid: raw.paid === true,
  };
}

export type CommerceStep =
  | { type: 'request'; path: string; body: Record<string, unknown> }
  /** The single place 3-15 opens the payment sheet (payment.ts `startOrderPayment`). */
  | { type: 'pay'; orderId: number }
  | { type: 'none' };

export type CommerceChoice = {
  /** A paid order's owner cancel: false keeps the payment (only when `keepPaymentAllowed`). */
  refund?: boolean;
};

/**
 * The 3-10 request behind a card button:
 * - customer: `cancel` → POST /orders/{id}/cancel or /reservations/{id}/cancel,
 *   `submit` → POST /orders/{id}/submit, `pay` → the payment hook;
 * - owner: `transition` (choice = target status) and `cancel` →
 *   POST /businesses/mine/{business}/orders|reservations/{id}/transition.
 */
export function commerceStepFor(subject: CommerceSubject, action: Pick<CardAction, 'id' | 'choice'>, choice: CommerceChoice = {}): CommerceStep {
  const plural = subject.kind === 'order' ? 'orders' : 'reservations';

  if (action.id === 'pay') {
    return subject.role === 'customer' && subject.paymentOrderId !== null
      ? { type: 'pay', orderId: subject.paymentOrderId }
      : { type: 'none' };
  }

  if (subject.role === 'customer') {
    if (action.id === 'cancel') return { type: 'request', path: `/api/${plural}/${subject.id}/cancel`, body: {} };
    if (action.id === 'submit' && subject.kind === 'order') {
      return { type: 'request', path: `/api/orders/${subject.id}/submit`, body: {} };
    }
    return { type: 'none' };
  }

  if (subject.role === 'owner' && subject.businessId !== null) {
    const path = `/api/businesses/mine/${subject.businessId}/${plural}/${subject.id}/transition`;
    if (action.id === 'transition' && action.choice) {
      return { type: 'request', path, body: { to: action.choice } };
    }
    if (action.id === 'cancel') {
      const body: Record<string, unknown> = { to: 'cancelled' };
      // The refund rule (orders.md section 3): keeping the money only where the server allows it.
      if (subject.paid) body.refund = keepsPayment(subject) ? choice.refund !== false : true;
      return { type: 'request', path, body };
    }
  }

  return { type: 'none' };
}

/**
 * May this cancel keep the payment? Both sides must agree: the server's flag
 * on the card and the 3-12 rule (`businessMayKeepPayment`: only a pickup
 * nobody collected or a delivery that failed).
 */
export function keepsPayment(subject: CommerceSubject): boolean {
  return (
    subject.kind === 'order' &&
    subject.role === 'owner' &&
    subject.paid &&
    subject.keepPaymentAllowed &&
    businessMayKeepPayment(subject.status as OrderStatus)
  );
}

export type ConfirmPlan = {
  titleKey: string;
  /** Lines under the title; `{choice}` in a line is the keep-payment choice's label key. */
  lines: { key: string; choiceKey?: string }[];
  choices: { key: string; labelKey: string; variant: 'destructive' | 'secondary'; choice: CommerceChoice }[];
};

/**
 * The confirm sheet in front of a card's cancel or decline, in the 3-12
 * words (orders.* keys) so the card and the order screens ask the same way.
 * The owner's order cancel takes its choices from `businessCancelChoices`.
 */
export function confirmPlan(subject: CommerceSubject, kind: 'cancel' | 'decline'): ConfirmPlan {
  if (subject.role !== 'owner') {
    const order = subject.kind === 'order';
    return {
      titleKey: order ? 'orders.customerCancelTitle' : 'orders.customerCancelReservationTitle',
      lines: [{ key: 'orders.customerCancelBody' }],
      choices: [
        { key: 'cancel', labelKey: order ? 'orders.cancelOrder' : 'orders.cancelReservation', variant: 'destructive', choice: {} },
      ],
    };
  }
  if (subject.kind === 'reservation') {
    const lines = [{ key: subject.paid ? 'orders.refundNote' : 'orders.customerSees' }];
    return kind === 'decline'
      ? { titleKey: 'orders.declineTitle', lines, choices: [{ key: 'decline', labelKey: 'orders.rstep.declined', variant: 'destructive', choice: {} }] }
      : { titleKey: 'orders.cancelReservationTitle', lines, choices: [{ key: 'cancel', labelKey: 'orders.cancelReservation', variant: 'destructive', choice: {} }] };
  }
  const choices: CancelChoice[] = businessCancelChoices({
    status: subject.status as OrderStatus,
    nextStatuses: ['cancelled'],
    paidAt: subject.paid ? 'paid' : null,
  }).filter((choice) => choice.refund !== false || keepsPayment(subject));
  const keep = choices.find((choice) => choice.refund === false);
  return {
    titleKey: 'orders.cancelTitle',
    lines: subject.paid
      ? [{ key: 'orders.refundNote' }, ...(keep ? [{ key: 'orders.keepPaymentNote', choiceKey: `orders.choice.${keep.kind}` }] : [])]
      : [{ key: 'orders.unpaidNote' }, { key: 'orders.customerSees' }],
    choices: choices.map((choice) => ({
      key: choice.kind,
      labelKey: `orders.choice.${choice.kind}`,
      variant: choice.refund === false ? 'secondary' : 'destructive',
      choice: choice.refund === undefined ? {} : { refund: choice.refund },
    })),
  };
}

/** Buttons that ask first: every cancel and every decline. */
export function confirmKind(action: Pick<CardAction, 'id' | 'choice'>): 'cancel' | 'decline' | null {
  if (action.id === 'cancel') return 'cancel';
  if (action.id === 'transition' && action.choice === 'declined') return 'decline';
  return null;
}

/**
 * The card was out of date: someone (or something, like expiry) moved it
 * first. Shown as the card refreshing, not as an error.
 */
export function isStaleAnswer(error: unknown): boolean {
  return (
    error instanceof ApiError &&
    error.status === 409 &&
    (error.body.code === 'ALREADY_IN_STATUS' || error.body.code === 'INVALID_TRANSITION')
  );
}
