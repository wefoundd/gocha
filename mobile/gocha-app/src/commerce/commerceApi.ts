/**
 * Orders and reservations API (3-10, docs/design/orders.md section 7), as the
 * chat cards and sheets use it (3-11). Creation always names the business
 * chat, so the server puts the card there.
 */
import { apiRequest } from '../api/client';
import { API_PATHS } from '../config/api';

export type FulfilmentType = 'delivery' | 'pickup';

export type PlaceOrderInput = {
  idempotencyKey: string;
  conversationId: number;
  fulfilment: FulfilmentType;
  address?: string;
  pickupNote?: string;
  note?: string;
  lines: { itemId: number; quantity: number; options: number[] }[];
};

export type RequestReservationInput = {
  idempotencyKey: string;
  conversationId: number;
  itemId: number;
  startsAt: string;
  partySize: number;
  note?: string;
};

export type CreatedCommerce = { id: number; status: string; conversationId: number | null };

export async function placeOrder(businessId: number, input: PlaceOrderInput): Promise<CreatedCommerce> {
  const payload = await apiRequest<{ order: CreatedCommerce }>(`${API_PATHS.businesses}/${businessId}/orders`, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.order;
}

export async function requestReservation(businessId: number, input: RequestReservationInput): Promise<CreatedCommerce> {
  const payload = await apiRequest<{ reservation: CreatedCommerce }>(
    `${API_PATHS.businesses}/${businessId}/reservations`,
    { method: 'POST', body: JSON.stringify(input) },
  );
  return payload.reservation;
}

/**
 * The customer's card of one of their orders, as the business chat would draw it
 * (4-09: a draft made in Gocha AI chat has no chat message to carry it).
 */
export async function fetchOrderCard(orderId: number): Promise<unknown> {
  const payload = await apiRequest<{ card?: unknown }>(`${API_PATHS.myOrders}/${orderId}`);
  return payload.card ?? null;
}

/** A card button's request (commerceCard.ts `commerceStepFor`). The answer is not used: the card comes from the chat. */
export async function sendCommerceRequest(path: string, body: Record<string, unknown>): Promise<void> {
  await apiRequest<unknown>(path, { method: 'POST', body: JSON.stringify(body) });
}
