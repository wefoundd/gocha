/**
 * The owner's payments screen (3-15) on the 3-14 routes: the business's
 * Stripe account status, Stripe-hosted onboarding and the payouts list.
 * Owner only on the server (`BusinessListingPolicy::managePayments`); every
 * route answers 404 while payments are switched off, and the app hides the
 * screen then (`/api/meta` `payments.enabled`).
 *
 * The pure parts (status → what the screen shows, requirement hints, payout
 * words, errors) are tested in `__tests__/payments.test.ts`.
 */
import { ApiError, apiRequest } from '../api/client';
import { API_PATHS } from '../config/api';
import type { StringKey } from '../i18n/strings';

/** `App\Support\PaymentAccountStatus` (design section 1.4). */
export type PaymentAccountStatus =
  | 'not_started'
  | 'incomplete'
  | 'pending_verification'
  | 'active'
  | 'action_needed'
  | 'restricted'
  | 'disconnected';

export type PaymentRequirements = {
  currentlyDue: string[];
  pastDue: string[];
  pendingVerification: string[];
  disabledReason: string | null;
  deadline: string | null;
};

export type BalanceRow = { amount: number; currency: string };

/** `PaymentAccountService::ownerPayload`. A business with no account has only the first four keys. */
export type OwnerPayments = {
  status: PaymentAccountStatus;
  canTakePayments: boolean;
  chargesEnabled: boolean;
  payoutsEnabled: boolean;
  detailsSubmitted: boolean;
  country: string | null;
  currency: string | null;
  requirements: PaymentRequirements;
  balance: { available: BalanceRow[]; pending: BalanceRow[] } | null;
  dashboardUrl: string | null;
  syncedAt: string | null;
};

export type Payout = {
  id: number;
  amountMinor: number;
  currency: string;
  status: string;
  arrivalDate: string | null;
  failureCode: string | null;
  createdAt: string | null;
};

const STATUSES: PaymentAccountStatus[] = [
  'not_started',
  'incomplete',
  'pending_verification',
  'active',
  'action_needed',
  'restricted',
  'disconnected',
];

function strings(value: unknown): string[] {
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
}

function balanceRows(value: unknown): BalanceRow[] {
  if (!Array.isArray(value)) return [];
  return value
    .filter((row): row is { amount: number; currency: string } =>
      !!row && typeof row === 'object' && typeof (row as BalanceRow).amount === 'number' && typeof (row as BalanceRow).currency === 'string')
    .map((row) => ({ amount: row.amount, currency: row.currency.toUpperCase() }));
}

/** The server's answer, with every optional part filled in. An unknown status reads as not connected. */
export function parseOwnerPayments(raw: unknown): OwnerPayments {
  const p = (raw && typeof raw === 'object' ? raw : {}) as Record<string, unknown>;
  const req = (p.requirements && typeof p.requirements === 'object' ? p.requirements : {}) as Record<string, unknown>;
  const balance = p.balance && typeof p.balance === 'object' ? (p.balance as Record<string, unknown>) : null;
  const status = STATUSES.includes(p.status as PaymentAccountStatus) ? (p.status as PaymentAccountStatus) : 'not_started';
  return {
    status,
    canTakePayments: p.canTakePayments === true,
    chargesEnabled: p.chargesEnabled === true,
    payoutsEnabled: p.payoutsEnabled === true,
    detailsSubmitted: p.detailsSubmitted === true,
    country: typeof p.country === 'string' ? p.country : null,
    currency: typeof p.currency === 'string' ? p.currency.toUpperCase() : null,
    requirements: {
      currentlyDue: strings(req.currentlyDue),
      pastDue: strings(req.pastDue),
      pendingVerification: strings(req.pendingVerification),
      disabledReason: typeof req.disabledReason === 'string' ? req.disabledReason : null,
      deadline: typeof req.deadline === 'string' ? req.deadline : null,
    },
    balance: balance ? { available: balanceRows(balance.available), pending: balanceRows(balance.pending) } : null,
    dashboardUrl: typeof p.dashboardUrl === 'string' && /^https:\/\//.test(p.dashboardUrl) ? p.dashboardUrl : null,
    syncedAt: typeof p.syncedAt === 'string' ? p.syncedAt : null,
  };
}

export async function fetchBusinessPayments(listingId: number, options: { refresh?: boolean } = {}): Promise<OwnerPayments> {
  const path = API_PATHS.businessPayments(listingId) + (options.refresh ? '?refresh=1' : '');
  const payload = await apiRequest<{ payments: unknown }>(path);
  return parseOwnerPayments(payload.payments);
}

/** Creates the business's Stripe account (or returns the one it has). */
export async function createPaymentAccount(listingId: number): Promise<OwnerPayments> {
  const payload = await apiRequest<{ payments: unknown }>(API_PATHS.businessPaymentsAccount(listingId), { method: 'POST', body: '{}' });
  return parseOwnerPayments(payload.payments);
}

/** A single-use Stripe-hosted onboarding link: open it at once, never store or share it. */
export async function createOnboardingLink(listingId: number): Promise<string> {
  const payload = await apiRequest<{ onboarding: { url?: unknown } }>(API_PATHS.businessPaymentsOnboardingLink(listingId), {
    method: 'POST',
    body: '{}',
  });
  const url = payload.onboarding?.url;
  if (typeof url !== 'string' || !/^https:\/\//.test(url)) {
    throw new Error('onboarding link missing');
  }
  return url;
}

export async function fetchBusinessPayouts(listingId: number): Promise<Payout[]> {
  const payload = await apiRequest<{ payouts: unknown }>(API_PATHS.businessPayouts(listingId));
  if (!Array.isArray(payload.payouts)) return [];
  return payload.payouts
    .filter((row): row is Record<string, unknown> => !!row && typeof row === 'object')
    .map((row) => ({
      id: typeof row.id === 'number' ? row.id : 0,
      amountMinor: typeof row.amountMinor === 'number' ? row.amountMinor : 0,
      currency: typeof row.currency === 'string' ? row.currency.toUpperCase() : 'USD',
      status: typeof row.status === 'string' ? row.status : '',
      arrivalDate: typeof row.arrivalDate === 'string' ? row.arrivalDate : null,
      failureCode: typeof row.failureCode === 'string' ? row.failureCode : null,
      createdAt: typeof row.createdAt === 'string' ? row.createdAt : null,
    }));
}

export type SetupAction = 'connect' | 'continue' | 'update' | 'reconnect';

export type PaymentAccountView = {
  tone: 'info' | 'warning' | 'error' | 'success';
  titleKey: StringKey;
  bodyKey: StringKey;
  /** The setup button, or null when there is nothing to do in Stripe. */
  action: SetupAction | null;
  /** What Stripe still needs, in plain words (deduplicated, at most a few). */
  hints: StringKey[];
  /** Stripe's deadline for what is due, when it gave one. */
  deadline: string | null;
  /** Show balance, payouts and the Stripe Dashboard button (onboarding finished at least once). */
  connected: boolean;
  /** Sales work but Stripe holds payouts (no bank account yet, or under review). */
  payoutsPaused: boolean;
};

export const SETUP_LABEL: Record<SetupAction, StringKey> = {
  connect: 'payments.action.connect',
  continue: 'payments.action.continue',
  update: 'payments.action.update',
  reconnect: 'payments.action.reconnect',
};

/**
 * Stripe's requirement field codes (`external_account`,
 * `individual.verification.document`, `tos_acceptance.date`, ...) as a few
 * plain hints. Unknown codes fall into "other details".
 */
export function requirementHints(codes: string[]): StringKey[] {
  const out: StringKey[] = [];
  const add = (key: StringKey) => {
    if (!out.includes(key)) out.push(key);
  };
  for (const code of codes) {
    if (code === 'external_account' || code.startsWith('external_account.')) add('payments.need.bank');
    else if (/\.verification\.(additional_)?document/.test(code)) add('payments.need.document');
    else if (code.startsWith('tos_acceptance')) add('payments.need.terms');
    else if (/^(individual|representative|person_|owners|directors|executives|relationship)/.test(code)) add('payments.need.person');
    else if (/^(business_profile|company|business_type|settings)/.test(code)) add('payments.need.business');
    else add('payments.need.other');
  }
  return out;
}

/** `disabled_reason` as a hint for a paused account. */
function disabledHint(reason: string | null): StringKey | null {
  if (!reason) return null;
  if (reason.startsWith('rejected')) return 'payments.reason.rejected';
  if (reason === 'under_review' || reason === 'requirements.pending_verification') return 'payments.reason.review';
  if (reason === 'platform_paused') return 'payments.reason.platform';
  return null;
}

/** What the payments screen shows for an account (design section 1.4). */
export function paymentAccountView(payments: OwnerPayments): PaymentAccountView {
  const { requirements: req } = payments;
  const due = [...req.pastDue, ...req.currentlyDue];
  const base = {
    hints: [] as StringKey[],
    deadline: null as string | null,
    connected: true,
    payoutsPaused: false,
  };
  switch (payments.status) {
    case 'not_started':
      return { ...base, tone: 'info', titleKey: 'payments.status.not_started', bodyKey: 'payments.body.not_started', action: 'connect', connected: false };
    case 'incomplete':
      return {
        ...base,
        tone: 'warning',
        titleKey: 'payments.status.incomplete',
        bodyKey: 'payments.body.incomplete',
        action: 'continue',
        hints: requirementHints(due),
        deadline: req.deadline,
        // Nothing to show or open in Stripe until onboarding is finished.
        connected: false,
      };
    case 'pending_verification':
      return { ...base, tone: 'info', titleKey: 'payments.status.pending_verification', bodyKey: 'payments.body.pending_verification', action: null };
    case 'active':
      return {
        ...base,
        tone: 'success',
        titleKey: 'payments.status.active',
        bodyKey: 'payments.body.active',
        action: null,
        payoutsPaused: !payments.payoutsEnabled,
      };
    case 'action_needed':
      return {
        ...base,
        tone: 'warning',
        titleKey: 'payments.status.action_needed',
        bodyKey: req.deadline ? 'payments.body.action_needed_by' : 'payments.body.action_needed',
        action: 'update',
        hints: requirementHints(due),
        deadline: req.deadline,
        payoutsPaused: !payments.payoutsEnabled,
      };
    case 'restricted': {
      const reason = disabledHint(req.disabledReason);
      return {
        ...base,
        tone: 'error',
        titleKey: 'payments.status.restricted',
        bodyKey: 'payments.body.restricted',
        // A rejected account cannot be fixed by sending more details.
        action: reason === 'payments.reason.rejected' ? null : 'update',
        hints: [...(reason ? [reason] : []), ...requirementHints(due)],
        deadline: req.deadline,
      };
    }
    case 'disconnected':
      return { ...base, tone: 'error', titleKey: 'payments.status.disconnected', bodyKey: 'payments.body.disconnected', action: 'reconnect', connected: false };
  }
}

/** Stripe payout statuses (`paid`, `pending`, `in_transit`, `canceled`, `failed`). */
export function payoutStatusKey(status: string): StringKey {
  switch (status) {
    case 'paid':
      return 'payments.payout.paid';
    case 'in_transit':
      return 'payments.payout.in_transit';
    case 'failed':
      return 'payments.payout.failed';
    case 'canceled':
      return 'payments.payout.canceled';
    default:
      return 'payments.payout.pending';
  }
}

/** A refused owner action, as the screen says it. */
export function paymentAccountErrorKey(error: unknown): StringKey {
  if (!(error instanceof ApiError)) return 'payments.error.network';
  switch (error.body?.code) {
    case 'BUSINESS_NOT_APPROVED':
      return 'payments.error.notApproved';
    case 'COUNTRY_NOT_SUPPORTED':
      return 'payments.error.country';
    case 'PAYMENT_PROVIDER_ERROR':
      return 'payments.error.provider';
    case 'RATE_LIMITED':
      return 'payments.error.rateLimited';
    case 'FORBIDDEN':
      return 'payments.error.notOwner';
    default:
      if (error.status === 404) return 'payments.error.off';
      if (error.status === 429) return 'payments.error.rateLimited';
      return 'payments.error.generic';
  }
}
