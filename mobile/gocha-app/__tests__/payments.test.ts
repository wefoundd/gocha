import { ApiError } from '../src/api/client';
import {
  SETUP_LABEL,
  parseOwnerPayments,
  paymentAccountErrorKey,
  paymentAccountView,
  payoutStatusKey,
  requirementHints,
  type OwnerPayments,
} from '../src/business/paymentAccount';
import { startOrderPayment } from '../src/commerce/payment';
import {
  buildPaymentReturnUrl,
  confirmOutcome,
  parsePaymentStart,
  startErrorOutcome,
  stripeLocale,
} from '../src/commerce/paymentFlow';
import { parsePaymentReturn, stripPaymentReturnSearch } from '../src/commerce/paymentReturn';
import { openPaymentSheet, registerPaymentSheetHost, getPaymentSheetRequest } from '../src/commerce/paymentSheetBus';
import { parseChatLinkSearch } from '../src/notifications/chatLink';
import { paymentString } from '../src/i18n/paymentStrings';

const start = {
  payment: {
    orderId: 42,
    clientSecret: 'pi_3AbC_secret_XyZ',
    publishableKey: 'pk_test_placeholder',
    stripeAccountId: 'acct_1Biz',
    amountMinor: 2450,
    currency: 'usd',
    merchantDisplayName: 'Corner Cafe',
    merchantCountryCode: 'us',
    livemode: false,
    expiresAt: '2026-12-12T10:15:00+00:00',
  },
};

const apiError = (status: number, code: string) => new ApiError({ code, message: 'x' }, status);

describe('payment start answer', () => {
  it('reads what the sheet needs', () => {
    expect(parsePaymentStart(start)).toEqual({
      orderId: 42,
      clientSecret: 'pi_3AbC_secret_XyZ',
      publishableKey: 'pk_test_placeholder',
      stripeAccountId: 'acct_1Biz',
      amountMinor: 2450,
      currency: 'USD',
      merchantDisplayName: 'Corner Cafe',
      merchantCountryCode: 'US',
      livemode: false,
      expiresAt: '2026-12-12T10:15:00+00:00',
    });
  });

  it('refuses an answer the sheet cannot work with', () => {
    const broken = (patch: Record<string, unknown>) => parsePaymentStart({ payment: { ...start.payment, ...patch } });
    expect(broken({ publishableKey: '' })).toBeNull(); // no key configured on the server
    expect(broken({ publishableKey: 'sk_test_oops' })).toBeNull(); // never a secret key
    expect(broken({ clientSecret: 'pi_3AbC' })).toBeNull();
    expect(broken({ stripeAccountId: '' })).toBeNull(); // a direct charge needs the business account
    expect(broken({ amountMinor: 0 })).toBeNull();
    expect(broken({ orderId: '42' })).toBeNull();
    expect(parsePaymentStart(null)).toBeNull();
    expect(parsePaymentStart({})).toBeNull();
  });
});

describe('payment start refusals', () => {
  it('maps payments off to unavailable and each refusal to its words', () => {
    expect(startErrorOutcome(apiError(404, 'NOT_FOUND'))).toEqual({ status: 'unavailable' });
    expect(startErrorOutcome(apiError(409, 'PAYMENTS_UNAVAILABLE'))).toEqual({ status: 'failed', messageKey: 'payment.error.businessUnavailable' });
    expect(startErrorOutcome(apiError(409, 'PAYMENT_WINDOW_PASSED'))).toEqual({ status: 'failed', messageKey: 'payment.error.windowPassed' });
    expect(startErrorOutcome(apiError(409, 'INVALID_TRANSITION'))).toEqual({ status: 'failed', messageKey: 'payment.error.notPayable' });
    expect(startErrorOutcome(apiError(422, 'BELOW_MINIMUM'))).toEqual({ status: 'failed', messageKey: 'payment.error.belowMinimum' });
    expect(startErrorOutcome(apiError(502, 'PAYMENT_PROVIDER_ERROR'))).toEqual({ status: 'failed', messageKey: 'payment.error.provider' });
    expect(startErrorOutcome(apiError(429, 'SOMETHING'))).toEqual({ status: 'failed', messageKey: 'payment.error.rateLimited' });
    expect(startErrorOutcome(apiError(422, 'VALIDATION_ERROR'))).toEqual({ status: 'failed', messageKey: 'payment.error.generic' });
    expect(startErrorOutcome(new TypeError('Failed to fetch'))).toEqual({ status: 'failed', messageKey: 'payment.error.network' });
  });
});

describe('Stripe confirm result', () => {
  it('closes the sheet only when Stripe has the payment', () => {
    expect(confirmOutcome({ paymentIntent: { status: 'succeeded' } })).toEqual({ kind: 'done' });
    expect(confirmOutcome({ paymentIntent: { status: 'processing' } })).toEqual({ kind: 'done' });
    // Confirmed already (another tab): nothing left to do here.
    expect(confirmOutcome({ error: { type: 'invalid_request_error', code: 'payment_intent_unexpected_state', payment_intent: { status: 'succeeded' } } })).toEqual({ kind: 'done' });
  });

  it('keeps the sheet open with Stripe’s words for card and form problems', () => {
    expect(confirmOutcome({ error: { type: 'card_error', code: 'card_declined', message: 'Your card was declined.' } })).toEqual({
      kind: 'retry',
      message: 'Your card was declined.',
      messageKey: 'payment.error.declined',
    });
    expect(confirmOutcome({ error: { type: 'validation_error', message: 'Your card number is incomplete.' } })).toMatchObject({
      kind: 'retry',
      message: 'Your card number is incomplete.',
    });
  });

  it('keeps the sheet open with our words otherwise', () => {
    expect(confirmOutcome({ error: { type: 'api_connection_error', message: 'Network' } })).toEqual({ kind: 'retry', message: null, messageKey: 'payment.error.tryAgain' });
    expect(confirmOutcome({ error: { type: 'invalid_request_error', code: 'payment_intent_unexpected_state', payment_intent: { status: 'canceled' } } })).toEqual({
      kind: 'retry',
      message: null,
      messageKey: 'payment.error.notPayable',
    });
    expect(confirmOutcome({ paymentIntent: { status: 'requires_payment_method' } })).toMatchObject({ kind: 'retry', messageKey: 'payment.error.declined' });
    expect(confirmOutcome({ paymentIntent: { status: 'requires_action' } })).toMatchObject({ kind: 'retry', messageKey: 'payment.error.notFinished' });
    expect(confirmOutcome({ paymentIntent: { status: 'canceled' } })).toMatchObject({ kind: 'retry', messageKey: 'payment.error.notPayable' });
    expect(confirmOutcome({})).toMatchObject({ kind: 'retry', messageKey: 'payment.error.tryAgain' });
    expect(confirmOutcome(null)).toMatchObject({ kind: 'retry' });
  });

  it('gives Stripe a locale it knows', () => {
    expect(stripeLocale('ar')).toBe('ar');
    expect(stripeLocale('he')).toBe('he');
    expect(stripeLocale('pt')).toBe('pt');
    expect(stripeLocale('zh-TW')).toBe('zh-TW');
    expect(stripeLocale('ur')).toBe('auto');
  });
});

describe('redirect return', () => {
  it('returns to the chat the card is in, and the address is cleaned', () => {
    const url = buildPaymentReturnUrl('https://app.gocha.ai/', { accountId: 7, conversationId: 31, orderId: 42 });
    expect(url).toBe('https://app.gocha.ai/?account=7&conversation=31&payment=return&order=42');

    // What Stripe sends back: our URL plus its own keys.
    const search = `${url.slice(url.indexOf('?'))}&payment_intent=pi_3AbC&payment_intent_client_secret=pi_3AbC_secret_XyZ&redirect_status=succeeded`;
    expect(parsePaymentReturn(search)).toEqual({ kind: 'order', orderId: 42, redirectStatus: 'succeeded' });
    const cleaned = stripPaymentReturnSearch(search);
    expect(cleaned).toBe('?account=7&conversation=31');
    expect(cleaned).not.toContain('secret');
    expect(parseChatLinkSearch(cleaned)).toEqual({ accountId: 7, conversationId: 31 });
  });

  it('works without a chat and reads a failed check', () => {
    const url = buildPaymentReturnUrl('https://app.gocha.ai', { accountId: null, conversationId: null, orderId: 9 });
    expect(url).toBe('https://app.gocha.ai/?payment=return&order=9');
    expect(parsePaymentReturn('?payment=return&order=9&redirect_status=failed')).toEqual({ kind: 'order', orderId: 9, redirectStatus: 'failed' });
  });

  it('reads the owner’s return from Stripe onboarding', () => {
    expect(parsePaymentReturn('?payments=return&business=12')).toEqual({ kind: 'onboarding', businessId: 12, state: 'return' });
    expect(parsePaymentReturn('?payments=retry&business=12')).toEqual({ kind: 'onboarding', businessId: 12, state: 'retry' });
    expect(parsePaymentReturn('?payments=return&business=abc')).toBeNull();
    expect(stripPaymentReturnSearch('?payments=return&business=12&utm=x')).toBe('?utm=x');
  });

  it('leaves unrelated addresses alone, but always drops a stray client secret', () => {
    expect(parsePaymentReturn('?order=5')).toBeNull();
    expect(stripPaymentReturnSearch('?order=5&business=2')).toBe('?order=5&business=2');
    expect(stripPaymentReturnSearch('?payment_intent_client_secret=pi_1_secret_2')).toBe('');
  });
});

describe('payment sheet hand-off', () => {
  const session = parsePaymentStart(start)!;

  it('opens nothing without a host (native)', async () => {
    await expect(openPaymentSheet(session, '31')).resolves.toBe('cancelled');
  });

  it('opens one sheet at a time and resolves when it closes', async () => {
    const unregister = registerPaymentSheetHost();
    const first = openPaymentSheet(session, '31');
    expect(getPaymentSheetRequest()?.chatId).toBe('31');
    await expect(openPaymentSheet(session, '31')).resolves.toBe('cancelled');
    getPaymentSheetRequest()!.finish('submitted');
    await expect(first).resolves.toBe('submitted');
    expect(getPaymentSheetRequest()).toBeNull();

    // A host that goes away closes its sheet.
    const second = openPaymentSheet(session, null);
    unregister();
    await expect(second).resolves.toBe('cancelled');
  });

  it('native never opens a sheet', async () => {
    await expect(startOrderPayment({ orderId: 42 })).resolves.toEqual({ status: 'unavailable' });
  });
});

describe('owner payments screen state', () => {
  const account = (patch: Partial<OwnerPayments> & { requirements?: Partial<OwnerPayments['requirements']> }): OwnerPayments => {
    const base = parseOwnerPayments({ status: 'active', chargesEnabled: true, payoutsEnabled: true, detailsSubmitted: true });
    return { ...base, ...patch, requirements: { ...base.requirements, ...(patch.requirements ?? {}) } };
  };

  it('reads the minimal answer for a business with no account', () => {
    const payments = parseOwnerPayments({ status: 'not_started', canTakePayments: false, balance: null, dashboardUrl: null });
    expect(payments.requirements.currentlyDue).toEqual([]);
    expect(paymentAccountView(payments)).toMatchObject({ titleKey: 'payments.status.not_started', action: 'connect', connected: false });
    expect(parseOwnerPayments({ status: 'something_new' }).status).toBe('not_started');
  });

  it('maps every status to what the screen shows', () => {
    const view = (status: OwnerPayments['status'], patch: Partial<OwnerPayments> = {}) => paymentAccountView(account({ status, ...patch }));
    expect(view('incomplete', { requirements: { currentlyDue: ['external_account', 'tos_acceptance.date'] } as never })).toMatchObject({
      tone: 'warning',
      action: 'continue',
      hints: ['payments.need.bank', 'payments.need.terms'],
      connected: false,
    });
    expect(view('pending_verification')).toMatchObject({ tone: 'info', action: null });
    expect(view('active')).toMatchObject({ tone: 'success', action: null, connected: true, payoutsPaused: false });
    expect(view('active', { payoutsEnabled: false })).toMatchObject({ payoutsPaused: true });
    expect(view('action_needed', { requirements: { currentlyDue: ['individual.verification.document'], deadline: '2026-12-30T00:00:00+00:00' } as never })).toMatchObject({
      tone: 'warning',
      action: 'update',
      bodyKey: 'payments.body.action_needed_by',
      hints: ['payments.need.document'],
      deadline: '2026-12-30T00:00:00+00:00',
    });
    expect(view('restricted', { requirements: { pastDue: ['company.tax_id'], disabledReason: 'requirements.past_due' } as never })).toMatchObject({
      tone: 'error',
      action: 'update',
      hints: ['payments.need.business'],
    });
    // A rejected account cannot be fixed by sending more details.
    expect(view('restricted', { requirements: { disabledReason: 'rejected.fraud' } as never })).toMatchObject({ action: null, hints: ['payments.reason.rejected'] });
    expect(view('disconnected')).toMatchObject({ tone: 'error', action: 'reconnect', connected: false });
    expect(SETUP_LABEL.continue).toBe('payments.action.continue');
  });

  it('turns Stripe requirement codes into a few plain hints', () => {
    expect(
      requirementHints([
        'individual.dob.day',
        'individual.ssn_last_4',
        'person_1Abc.verification.document',
        'business_profile.url',
        'external_account',
        'something.new',
      ]),
    ).toEqual(['payments.need.person', 'payments.need.document', 'payments.need.business', 'payments.need.bank', 'payments.need.other']);
  });

  it('names payouts and refused actions', () => {
    expect(payoutStatusKey('paid')).toBe('payments.payout.paid');
    expect(payoutStatusKey('in_transit')).toBe('payments.payout.in_transit');
    expect(payoutStatusKey('failed')).toBe('payments.payout.failed');
    expect(payoutStatusKey('weird')).toBe('payments.payout.pending');
    expect(paymentAccountErrorKey(apiError(409, 'BUSINESS_NOT_APPROVED'))).toBe('payments.error.notApproved');
    expect(paymentAccountErrorKey(apiError(409, 'COUNTRY_NOT_SUPPORTED'))).toBe('payments.error.country');
    expect(paymentAccountErrorKey(apiError(403, 'FORBIDDEN'))).toBe('payments.error.notOwner');
    expect(paymentAccountErrorKey(apiError(404, 'NOT_FOUND'))).toBe('payments.error.off');
    expect(paymentAccountErrorKey(new Error('offline'))).toBe('payments.error.network');
  });

  it('keeps a dashboard link only when it is https', () => {
    expect(parseOwnerPayments({ status: 'active', dashboardUrl: 'https://dashboard.stripe.com/' }).dashboardUrl).toBe('https://dashboard.stripe.com/');
    expect(parseOwnerPayments({ status: 'active', dashboardUrl: 'javascript:alert(1)' }).dashboardUrl).toBeNull();
  });
});

describe('payment words', () => {
  it('has all eight app languages for every key used here', () => {
    for (const key of ['payment.pay', 'payment.submitted', 'payments.status.restricted', 'payments.payoutsNote']) {
      for (const language of ['en', 'he', 'es', 'fr', 'ar', 'ru', 'de', 'pt']) {
        expect(paymentString(language, key)).toBeTruthy();
      }
    }
    expect(paymentString('he', 'payment.pay')).not.toBe(paymentString('en', 'payment.pay'));
  });
});
