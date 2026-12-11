/**
 * Orders and reservations API for the order screens (3-12), on the 3-10
 * routes (docs/design/orders.md section 7). Money is integer minor units.
 * Every change goes through a transition route and the screen shows the
 * server's answer: no optimistic updates.
 */
import { apiRequest } from '../api/client';
import { API_PATHS } from '../config/api';

export type OrderStatus =
  | 'draft'
  | 'awaiting_payment'
  | 'paid'
  | 'received'
  | 'preparing'
  | 'out_for_delivery'
  | 'ready'
  | 'delivered'
  | 'completed'
  | 'cancelled'
  | 'expired'
  | 'refunded';

export type ReservationStatus = 'requested' | 'confirmed' | 'declined' | 'completed' | 'no_show' | 'cancelled';

export type FulfilmentType = 'delivery' | 'pickup';

export type CommerceActor = 'customer' | 'business' | 'system';

export type OrderLineOption = {
  groupId: number | null;
  group: string;
  valueId: number | null;
  value: string;
  priceDeltaMinor: number;
};

export type OrderLine = {
  id: number;
  itemId: number | null;
  type: string;
  name: string;
  unitPriceMinor: number;
  options: OrderLineOption[];
  optionsTotalMinor: number;
  quantity: number;
  lineTotalMinor: number;
  durationMinutes: number | null;
};

/** One row of the audit trail (`commerce_transitions`). */
export type CommerceHistoryEntry = {
  actor: CommerceActor;
  from: string | null;
  to: string;
  reason: string | null;
  note: string | null;
  at: string | null;
};

export type Order = {
  id: number;
  kind: 'order' | 'reservation';
  status: OrderStatus;
  businessId: number | null;
  businessName: string | null;
  customerUserId: number | null;
  conversationId: number | null;
  reservationId: number | null;
  fulfilment: { type: FulfilmentType; address: string | null; pickupNote: string | null };
  note: string | null;
  currency: string;
  currencyDecimals: number;
  totalMinor: number;
  lines: OrderLine[];
  expiresAt: string | null;
  paidAt: string | null;
  cancelledAt: string | null;
  refundRequested: boolean;
  refundedAt: string | null;
  createdAt: string | null;
  updatedAt: string | null;
  nextStatuses: OrderStatus[];
  canCancel: boolean;
  canSubmit: boolean;
  /** Business view only. */
  customerName?: string | null;
  /** Detail only. */
  history?: CommerceHistoryEntry[];
};

export type ReservationPayment = {
  orderId: number;
  status: OrderStatus;
  totalMinor: number;
  expiresAt: string | null;
  paidAt: string | null;
  refundRequested: boolean;
  refundedAt: string | null;
};

export type Reservation = {
  id: number;
  status: ReservationStatus;
  businessId: number | null;
  businessName: string | null;
  customerUserId: number | null;
  conversationId: number | null;
  itemId: number | null;
  serviceName: string;
  durationMinutes: number;
  startsAt: string | null;
  endsAt: string | null;
  partySize: number;
  note: string | null;
  paymentMode: 'none' | 'full';
  priceMinor: number;
  currency: string;
  currencyDecimals: number;
  payment: ReservationPayment | null;
  confirmedAt: string | null;
  cancelledAt: string | null;
  createdAt: string | null;
  updatedAt: string | null;
  nextStatuses: ReservationStatus[];
  canCancel: boolean;
  /** Business view only. */
  customerName?: string | null;
  /** Detail only. */
  history?: CommerceHistoryEntry[];
};

/** List filters; the server's `OrderStatus::listGroups()` / `ReservationStatus::listGroups()`. */
export type OrderListGroup = 'active' | 'awaiting_payment' | 'done' | 'cancelled';
export type ReservationListGroup = 'active' | 'done' | 'cancelled';

export type Page<T> = { rows: T[]; nextBefore: number | null };

type ListQuery = { group?: string; before?: number | null; limit?: number };

function query({ group, before, limit }: ListQuery): string {
  const parts: string[] = [];
  if (group) parts.push(`group=${encodeURIComponent(group)}`);
  if (before) parts.push(`before=${before}`);
  if (limit) parts.push(`limit=${limit}`);
  return parts.length ? `?${parts.join('&')}` : '';
}

const businessBase = (listingId: number) => `${API_PATHS.businessesMine}/${listingId}`;

async function orderPage(path: string, q: ListQuery): Promise<Page<Order>> {
  const payload = await apiRequest<{ orders: Order[]; paging: { nextBefore: number | null } }>(`${path}${query(q)}`);
  return { rows: payload.orders, nextBefore: payload.paging.nextBefore };
}

async function reservationPage(path: string, q: ListQuery): Promise<Page<Reservation>> {
  const payload = await apiRequest<{ reservations: Reservation[]; paging: { nextBefore: number | null } }>(
    `${path}${query(q)}`,
  );
  return { rows: payload.reservations, nextBefore: payload.paging.nextBefore };
}

async function oneOrder(path: string, init?: RequestInit): Promise<Order> {
  return (await apiRequest<{ order: Order }>(path, init)).order;
}

async function oneReservation(path: string, init?: RequestInit): Promise<Reservation> {
  return (await apiRequest<{ reservation: Reservation }>(path, init)).reservation;
}

function post(body: Record<string, unknown> = {}): RequestInit {
  return { method: 'POST', body: JSON.stringify(body) };
}

// ---- Business owner ------------------------------------------------------

export function fetchBusinessOrders(listingId: number, q: ListQuery): Promise<Page<Order>> {
  return orderPage(`${businessBase(listingId)}/orders`, q);
}

export function fetchBusinessOrder(listingId: number, orderId: number): Promise<Order> {
  return oneOrder(`${businessBase(listingId)}/orders/${orderId}`);
}

/** `refund` only on a cancel; leave it out to let the server apply its rule. */
export function transitionBusinessOrder(
  listingId: number,
  orderId: number,
  to: OrderStatus,
  refund?: boolean,
): Promise<Order> {
  return oneOrder(
    `${businessBase(listingId)}/orders/${orderId}/transition`,
    post(refund === undefined ? { to } : { to, refund }),
  );
}

export function fetchBusinessReservations(listingId: number, q: ListQuery): Promise<Page<Reservation>> {
  return reservationPage(`${businessBase(listingId)}/reservations`, q);
}

export function fetchBusinessReservation(listingId: number, reservationId: number): Promise<Reservation> {
  return oneReservation(`${businessBase(listingId)}/reservations/${reservationId}`);
}

export function transitionBusinessReservation(
  listingId: number,
  reservationId: number,
  to: ReservationStatus,
): Promise<Reservation> {
  return oneReservation(`${businessBase(listingId)}/reservations/${reservationId}/transition`, post({ to }));
}

// ---- Customer ------------------------------------------------------------

export function fetchMyOrders(q: ListQuery): Promise<Page<Order>> {
  return orderPage(API_PATHS.myOrders, q);
}

export function fetchMyOrder(orderId: number): Promise<Order> {
  return oneOrder(`${API_PATHS.myOrders}/${orderId}`);
}

export function cancelMyOrder(orderId: number): Promise<Order> {
  return oneOrder(`${API_PATHS.myOrders}/${orderId}/cancel`, post());
}

export function fetchMyReservations(q: ListQuery): Promise<Page<Reservation>> {
  return reservationPage(API_PATHS.myReservations, q);
}

export function fetchMyReservation(reservationId: number): Promise<Reservation> {
  return oneReservation(`${API_PATHS.myReservations}/${reservationId}`);
}

export function cancelMyReservation(reservationId: number): Promise<Reservation> {
  return oneReservation(`${API_PATHS.myReservations}/${reservationId}/cancel`, post());
}
