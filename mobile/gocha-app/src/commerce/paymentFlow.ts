/**
 * The rules of the payment sheet (3-15), shared by every platform and free of
 * DOM and Stripe imports so they can be tested: what the start endpoint's
 * answer must hold, which refusals mean what, and what a Stripe confirm
 * result means for the sheet.
 *
 * The client never marks an order paid. "submitted" only means the customer
 * finished Stripe's form; the verified webhook (3-14) moves the order, and
 * the card updates from the server (realtime, else the chat poll).
 */
import { ApiError, type AppMeta } from '../api/client';
import type { StringKey } from '../i18n/strings';

export type PaymentOutcome =
  /** Payments are switched off (or this platform has no sheet yet): nothing was opened. */
  | { status: 'unavailable' }
  /** The customer finished the sheet; the result arrives through the order (webhook → card update). */
  | { status: 'submitted' }
  /** The customer closed the sheet without paying. */
  | { status: 'cancelled' }
  /** The server refused to start the payment; the card shows this message. */
  | { status: 'failed'; messageKey: StringKey };

export function paymentsEnabled(meta: Pick<AppMeta, 'payments'> | null | undefined): boolean {
  return meta?.payments?.enabled === true;
}

/** What `POST /api/orders/{order}/payment` answers (`OrderPaymentService::start`), checked. */
export type PaymentSession = {
  orderId: number;
  clientSecret: string;
  publishableKey: string;
  /** The business's connected account: a direct charge is confirmed on it. */
  stripeAccountId: string;
  amountMinor: number;
  currency: string;
  merchantDisplayName: string;
  merchantCountryCode: string;
  livemode: boolean;
  expiresAt: string | null;
};

function text(value: unknown): string {
  return typeof value === 'string' ? value : '';
}

/**
 * The start answer as the sheet needs it, or null when something it cannot
 * work without is missing or malformed (no publishable key configured on the
 * server, a client secret that is not one). Only keys and ids are checked;
 * the client secret is never logged or stored.
 */
export function parsePaymentStart(raw: unknown): PaymentSession | null {
  const body = raw && typeof raw === 'object' ? (raw as { payment?: unknown }).payment : null;
  if (!body || typeof body !== 'object') return null;
  const p = body as Record<string, unknown>;

  const orderId = typeof p.orderId === 'number' && Number.isInteger(p.orderId) ? p.orderId : 0;
  const amountMinor = typeof p.amountMinor === 'number' && Number.isInteger(p.amountMinor) ? p.amountMinor : -1;
  const clientSecret = text(p.clientSecret);
  const publishableKey = text(p.publishableKey);
  const stripeAccountId = text(p.stripeAccountId);
  const currency = text(p.currency).toUpperCase();

  if (
    orderId <= 0 ||
    amountMinor <= 0 ||
    !/^pi_[A-Za-z0-9]+_secret_[A-Za-z0-9]+$/.test(clientSecret) ||
    !/^pk_(test|live)_[A-Za-z0-9]+$/.test(publishableKey) ||
    !/^acct_[A-Za-z0-9]+$/.test(stripeAccountId) ||
    !/^[A-Z]{3}$/.test(currency)
  ) {
    return null;
  }

  return {
    orderId,
    clientSecret,
    publishableKey,
    stripeAccountId,
    amountMinor,
    currency,
    merchantDisplayName: text(p.merchantDisplayName),
    merchantCountryCode: text(p.merchantCountryCode).toUpperCase(),
    livemode: p.livemode === true,
    expiresAt: typeof p.expiresAt === 'string' && p.expiresAt !== '' ? p.expiresAt : null,
  };
}

/**
 * A refused start, as the card shows it. 404 is the payments switch being
 * off (`unavailable`, "Payments are coming soon"); the 409s and the other
 * refusals get their own words.
 */
export function startErrorOutcome(error: unknown): PaymentOutcome {
  if (!(error instanceof ApiError)) {
    return { status: 'failed', messageKey: 'payment.error.network' };
  }
  if (error.status === 404) {
    return { status: 'unavailable' };
  }
  switch (error.body?.code) {
    case 'PAYMENTS_UNAVAILABLE':
      return { status: 'failed', messageKey: 'payment.error.businessUnavailable' };
    case 'PAYMENT_WINDOW_PASSED':
      return { status: 'failed', messageKey: 'payment.error.windowPassed' };
    case 'INVALID_TRANSITION':
      return { status: 'failed', messageKey: 'payment.error.notPayable' };
    case 'BELOW_MINIMUM':
      return { status: 'failed', messageKey: 'payment.error.belowMinimum' };
    case 'PAYMENT_PROVIDER_ERROR':
      return { status: 'failed', messageKey: 'payment.error.provider' };
    case 'RATE_LIMITED':
      return { status: 'failed', messageKey: 'payment.error.rateLimited' };
    default:
      return { status: 'failed', messageKey: error.status === 429 ? 'payment.error.rateLimited' : 'payment.error.generic' };
  }
}

/** The parts of Stripe.js's `confirmPayment` result this reads (`{error}` or `{paymentIntent}`). */
export type StripeConfirmResult = {
  error?: {
    type?: string;
    code?: string;
    message?: string;
    payment_intent?: { status?: string } | null;
  } | null;
  paymentIntent?: { status?: string } | null;
};

export type ConfirmStep =
  /** Close the sheet: the payment is with Stripe (paid, or still processing). */
  | { kind: 'done' }
  /**
   * Keep the sheet open and show why. `message` is Stripe's own text (already
   * in the sheet's language) for card and form problems; otherwise null and
   * `messageKey` is ours.
   */
  | { kind: 'retry'; message: string | null; messageKey: StringKey };

const FINISHED = ['succeeded', 'processing', 'requires_capture'];

/**
 * What a confirm result means. Only a PaymentIntent Stripe reports as
 * succeeded or processing closes the sheet as "submitted"; even then the
 * order is paid only when the webhook says so.
 */
export function confirmOutcome(result: StripeConfirmResult | null | undefined): ConfirmStep {
  const error = result?.error ?? null;
  if (error) {
    // The intent was already confirmed (a second tab, a double submit).
    if (error.payment_intent?.status && FINISHED.includes(error.payment_intent.status)) {
      return { kind: 'done' };
    }
    if (error.type === 'card_error' || error.type === 'validation_error') {
      return { kind: 'retry', message: error.message ?? null, messageKey: 'payment.error.declined' };
    }
    if (error.code === 'payment_intent_unexpected_state') {
      return { kind: 'retry', message: null, messageKey: 'payment.error.notPayable' };
    }
    return { kind: 'retry', message: null, messageKey: 'payment.error.tryAgain' };
  }

  const status = result?.paymentIntent?.status ?? '';
  if (FINISHED.includes(status)) {
    return { kind: 'done' };
  }
  if (status === 'requires_payment_method') {
    return { kind: 'retry', message: null, messageKey: 'payment.error.declined' };
  }
  if (status === 'canceled') {
    return { kind: 'retry', message: null, messageKey: 'payment.error.notPayable' };
  }
  if (status === 'requires_action' || status === 'requires_confirmation') {
    return { kind: 'retry', message: null, messageKey: 'payment.error.notFinished' };
  }
  return { kind: 'retry', message: null, messageKey: 'payment.error.tryAgain' };
}

/** Locales Stripe Elements speaks; anything else lets Stripe pick from the browser. */
const STRIPE_LOCALES = new Set([
  'ar', 'bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fil', 'fr', 'he', 'hr', 'hu', 'id', 'it', 'ja',
  'ko', 'lt', 'lv', 'ms', 'mt', 'nb', 'nl', 'pl', 'pt', 'pt-BR', 'ro', 'ru', 'sk', 'sl', 'sv', 'th', 'tr', 'vi',
  'zh', 'zh-HK', 'zh-TW',
]);

export function stripeLocale(language: string): string {
  if (STRIPE_LOCALES.has(language)) return language;
  const base = language.split('-')[0];
  return STRIPE_LOCALES.has(base) ? base : 'auto';
}

/** Our keys on the 3-D Secure / redirect return address (Stripe adds its own). */
export const PAYMENT_RETURN_PARAM = 'payment';
export const PAYMENT_RETURN_ORDER_PARAM = 'order';

/**
 * Where Stripe sends the browser back after a redirect-based check (3-D
 * Secure on some cards, bank pages): the app's own address with the 1A-10
 * chat link (`account`, `conversation`), so the customer lands in the chat
 * the card is in, plus our marker. Without a chat the app opens normally.
 */
export function buildPaymentReturnUrl(
  origin: string,
  target: { accountId: number | null; conversationId: number | null; orderId: number },
): string {
  const query: string[] = [];
  if (target.accountId && target.conversationId) {
    query.push(`account=${target.accountId}`, `conversation=${target.conversationId}`);
  }
  query.push(`${PAYMENT_RETURN_PARAM}=return`, `${PAYMENT_RETURN_ORDER_PARAM}=${target.orderId}`);
  return `${origin.replace(/\/+$/, '')}/?${query.join('&')}`;
}
