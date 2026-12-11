/**
 * The payment hook (3-15), web twin of `payment.ts`. DOM mechanics only: it
 * starts the payment on the server and hands it to the one sheet the app
 * renders (`components/commerce/PaymentSheetHost.web.tsx`), which mounts
 * Stripe's Payment Element. The rules live in `paymentFlow.ts`.
 *
 * - Card details go from Stripe's own frames to Stripe; nothing reaches our
 *   server but the order id.
 * - It answers `submitted` or `cancelled` (or `unavailable` / `failed` when
 *   the server refuses). It never marks the order paid: the webhook does, and
 *   the card updates through realtime or the chat poll.
 */
import { apiRequest, fetchAppMeta } from '../api/client';
import { API_PATHS } from '../config/api';
import { parsePaymentStart, paymentsEnabled, startErrorOutcome, type PaymentOutcome } from './paymentFlow';
import { hasPaymentSheetHost, openPaymentSheet } from './paymentSheetBus';

export { paymentsEnabled, type PaymentOutcome };

export async function startOrderPayment(request: { orderId: number; chatId?: string | null }): Promise<PaymentOutcome> {
  const meta = await fetchAppMeta().catch(() => null);
  if (!paymentsEnabled(meta) || request.orderId <= 0 || !hasPaymentSheetHost()) {
    return { status: 'unavailable' };
  }

  let raw: unknown;
  try {
    raw = await apiRequest<unknown>(API_PATHS.orderPayment(request.orderId), { method: 'POST', body: '{}' });
  } catch (error) {
    return startErrorOutcome(error);
  }

  const session = parsePaymentStart(raw);
  if (!session || session.orderId !== request.orderId) {
    return { status: 'failed', messageKey: 'payment.error.generic' };
  }

  const result = await openPaymentSheet(session, request.chatId ?? null);
  return { status: result };
}
