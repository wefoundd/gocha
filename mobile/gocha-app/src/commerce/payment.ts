/**
 * The payment hook (3-11). Payments are not built yet (3-14 server, 3-15
 * sheet): the card's Pay button is drawn disabled with "Payments are coming
 * soon" while `payments.enabled` in /api/meta is false (the server decides
 * the button's state; this checks the flag again).
 *
 * **3-15 plugs in here and only here**: replace the body of
 * `startOrderPayment` with the payment sheet (Stripe native sheet, `.web`
 * twin for the Payment Element; docs/design/payments-stripe.md section 9).
 * The client never marks an order paid: only the verified webhook does
 * (3-14), and the card updates from the server when it has.
 */
import { fetchAppMeta, type AppMeta } from '../api/client';

export type PaymentOutcome =
  /** Payments are switched off (today): nothing was opened. */
  | { status: 'unavailable' }
  /** The sheet ran; the result arrives through the order (webhook → card update). */
  | { status: 'submitted' }
  | { status: 'cancelled' };

export function paymentsEnabled(meta: Pick<AppMeta, 'payments'> | null | undefined): boolean {
  return meta?.payments?.enabled === true;
}

export async function startOrderPayment(request: { orderId: number }): Promise<PaymentOutcome> {
  const meta = await fetchAppMeta().catch(() => null);
  if (!paymentsEnabled(meta) || request.orderId <= 0) {
    return { status: 'unavailable' };
  }
  // 3-15: open the payment sheet for `request.orderId` here.
  return { status: 'unavailable' };
}
