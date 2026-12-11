/**
 * Coming back to the web app from Stripe (3-15). Two addresses:
 *
 * - The customer, after a redirect-based card check: our return URL
 *   (`paymentFlow.buildPaymentReturnUrl`) plus Stripe's `payment_intent`,
 *   `payment_intent_client_secret` and `redirect_status`. The chat link keys
 *   in it open the chat (chatLink.ts); here we only take the outcome for a
 *   short notice. The order itself still moves only by the webhook.
 * - The owner, after Stripe-hosted onboarding: the server's return route
 *   redirects to `/?payments=return|retry&business={id}`
 *   (`PaymentAccountController::backToApp`); the app opens that listing's
 *   payments screen, which reads the account again.
 *
 * Every key is removed from the address at once (the client secret must not
 * stay in the address bar, history or a shared link). Native never has these.
 */
import { PAYMENT_RETURN_ORDER_PARAM, PAYMENT_RETURN_PARAM } from './paymentFlow';

export type PaymentReturn =
  | { kind: 'order'; orderId: number | null; redirectStatus: 'succeeded' | 'processing' | 'failed' | 'unknown' }
  | { kind: 'onboarding'; businessId: number; state: 'return' | 'retry' };

const STRIPE_KEYS = ['payment_intent', 'payment_intent_client_secret', 'redirect_status', 'setup_intent', 'setup_intent_client_secret', 'source_redirect_slug'];
const OWNER_PARAM = 'payments';
const OWNER_BUSINESS_PARAM = 'business';

function pairs(search: string): [string, string][] {
  return search
    .replace(/^\?/, '')
    .split('&')
    .filter(Boolean)
    .map((part) => {
      const at = part.indexOf('=');
      const key = at < 0 ? part : part.slice(0, at);
      const value = at < 0 ? '' : part.slice(at + 1);
      try {
        return [decodeURIComponent(key), decodeURIComponent(value.replace(/\+/g, ' '))] as [string, string];
      } catch {
        return [key, value] as [string, string];
      }
    });
}

function positiveInt(value: string | undefined): number | null {
  if (!value || !/^\d{1,12}$/.test(value)) return null;
  const n = Number(value);
  return n > 0 ? n : null;
}

/** What the address says, or null when it is not a return from Stripe. */
export function parsePaymentReturn(search: string): PaymentReturn | null {
  const map = new Map(pairs(search));

  const owner = map.get(OWNER_PARAM);
  const businessId = positiveInt(map.get(OWNER_BUSINESS_PARAM));
  if ((owner === 'return' || owner === 'retry') && businessId !== null) {
    return { kind: 'onboarding', businessId, state: owner };
  }

  if (map.get(PAYMENT_RETURN_PARAM) === 'return') {
    const status = map.get('redirect_status');
    return {
      kind: 'order',
      orderId: positiveInt(map.get(PAYMENT_RETURN_ORDER_PARAM)),
      redirectStatus: status === 'succeeded' || status === 'processing' || status === 'failed' ? status : 'unknown',
    };
  }
  return null;
}

/**
 * The query string without the payment-return keys (other keys kept), `''`
 * when nothing is left. Stripe's own keys always go (they carry the client
 * secret); ours only when they form a return.
 */
export function stripPaymentReturnSearch(search: string): string {
  const found = parsePaymentReturn(search);
  const drop = new Set(STRIPE_KEYS);
  if (found?.kind === 'order') [PAYMENT_RETURN_PARAM, PAYMENT_RETURN_ORDER_PARAM].forEach((key) => drop.add(key));
  if (found?.kind === 'onboarding') [OWNER_PARAM, OWNER_BUSINESS_PARAM].forEach((key) => drop.add(key));
  const kept = search
    .replace(/^\?/, '')
    .split('&')
    .filter((part) => {
      if (!part) return false;
      const key = pairs(part)[0]?.[0] ?? '';
      return !drop.has(key);
    });
  return kept.length > 0 ? `?${kept.join('&')}` : '';
}

let pending: PaymentReturn | null = null;
const listeners = new Set<() => void>();

export function getPendingPaymentReturn(): PaymentReturn | null {
  return pending;
}

export function setPendingPaymentReturn(next: PaymentReturn | null): void {
  pending = next;
  listeners.forEach((listener) => listener());
}

export function finishPaymentReturn(target: PaymentReturn): void {
  if (pending === target) setPendingPaymentReturn(null);
}

export function subscribePaymentReturn(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/**
 * Web: takes a payment return from the address bar, once, at startup, before
 * the chat link is read (it leaves the chat link keys in place). No-op where
 * there is no browser history.
 */
export function takePaymentReturnFromLocation(): void {
  if (typeof window === 'undefined' || typeof window.history?.replaceState !== 'function') {
    return;
  }
  try {
    const { pathname, search, hash } = window.location;
    const found = parsePaymentReturn(search);
    const cleaned = stripPaymentReturnSearch(search);
    if (cleaned !== search) {
      window.history.replaceState(window.history.state, '', `${pathname}${cleaned}${hash}`);
    }
    if (found) setPendingPaymentReturn(found);
  } catch {
    // A malformed address must not stop the app.
  }
}
