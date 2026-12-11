/**
 * The payment hook (3-11, 3-15), native build. The card's Pay button calls
 * `startOrderPayment`; the server decides whether the button is enabled
 * (`payments.enabled` in /api/meta and the order's payment terms).
 *
 * **Native has no payment sheet yet, on purpose.** Stripe's native sheet
 * (`@stripe/stripe-react-native`) needs iOS dynamic frameworks and a native
 * build check the owner must approve first (docs/design/payments-stripe.md
 * section 9). Until then this always answers `unavailable` and nothing is
 * opened: the card says payments are coming soon. Do not add the SDK here
 * without that approval; the web twin (`payment.web.ts`) has the real sheet.
 *
 * The client never marks an order paid on any platform: only the verified
 * webhook does (3-14), and the card updates from the server when it has.
 */
import { paymentsEnabled, type PaymentOutcome } from './paymentFlow';

export { paymentsEnabled, type PaymentOutcome };

export async function startOrderPayment(_request: { orderId: number; chatId?: string | null }): Promise<PaymentOutcome> {
  // Native sheet: waits on the owner-approved build check (see above).
  return { status: 'unavailable' };
}
