import type { PublicBusinessPhoto } from '../business/photoApi';
import { TOKEN_ROTATION_SUPPORTED } from '../accounts/tokenRotationSupport';
import { API_BASE_URL, API_PATHS } from '../config/api';
import { DEVICE_ID_HEADER, deviceIdHeaders } from '../push/deviceId';

export type BusinessListingSummary = {
  id: number;
  slug: string;
  name: string;
  category: string | null;
  status: string;
  verificationStatus: string;
  isVerified: boolean;
  chatEnabled: boolean;
  chatUserId: number;
};

export type AuthUser = {
  id: number;
  email: string | null;
  phone: string | null;
  emailVerified: boolean;
  phoneVerified: boolean;
  primaryLoginChannel: string;
  displayName: string;
  username: string | null;
  chatDisplayName: string;
  status: string | null;
  bio: string | null;
  language: string;
  avatarUrl: string | null;
  discoverable: boolean;
  needsOnboarding: boolean;
  isAdmin: boolean;
  userVerificationStatus: string;
  effectiveVerificationStatus: string;
  profileMode: 'personal' | 'business';
  businessChatName: string | null;
  businessChatWebsite: string | null;
  activeBusinessListingId: number | null;
  activeBusinessListing: BusinessListingSummary | null;
  /** Older API builds omit these; treat missing as accepted/decided. */
  termsAccepted?: boolean;
  aiFeaturesEnabled?: boolean;
  aiConsentDecided?: boolean;
  /** 4-02: consent version and whether to ask again. Omitted by an older API. */
  aiConsent?: AiConsentStatus;
};

export type AiConsentStatus = {
  enabled: boolean;
  /** The wording the user agreed to; null when AI is off. */
  version: number | null;
  agreedAt: string | null;
  /** The wording the app should show and ask for now. */
  requiredVersion: number;
  upToDate: boolean;
  /** Show the one-time "what changed" sheet. */
  reask: boolean;
};

export type AccountSwitcherEntry = {
  id: number;
  label: string;
  displayName: string;
  avatarUrl: string | null;
  primaryLoginChannel: string;
};

export type ApiErrorBody = {
  code: string;
  message: string;
  correlationId?: string;
  retryable?: boolean;
  retryAfterSeconds?: number;
  errors?: Record<string, string[]>;
  /** Call errors (docs/design/calls-backend.md, section 5): ids and states only. */
  callId?: number;
  conversationId?: number;
  state?: string;
  endReason?: string | null;
};

export class ApiError extends Error {
  constructor(
    public readonly body: ApiErrorBody,
    public readonly status: number,
  ) {
    super(body.message);
  }
}

let activeDeviceToken: string | null = null;
let csrfPrimed = false;

export function resetCsrfPrimed(): void {
  csrfPrimed = false;
}

export function resetAppMetaCache(): void {
  appMetaPromise = null;
}

export function setActiveDeviceToken(token: string | null): void {
  activeDeviceToken = token;
}

export function getActiveDeviceToken(): string | null {
  return activeDeviceToken;
}

/**
 * Device token rotation (docs/design/auth-tokens.md). Native builds tell the
 * API they can rotate; the API answers with a hint when the token that made
 * the request is due. The hint is passed on and nothing else happens here: a
 * rotation problem must never affect the request or the session.
 */
const TOKEN_ROTATION_HEADER = 'X-Gocha-Token-Rotation';
const TOKEN_ROTATE_HINT_HEADER = 'X-Gocha-Token-Rotate';

let tokenRotationDueHandler: ((deviceToken: string) => void) | null = null;

export function setTokenRotationDueHandler(
  handler: ((deviceToken: string) => void) | null,
): void {
  tokenRotationDueHandler = handler;
}

function tokenAuthHeaders(deviceToken: string): Record<string, string> {
  const headers: Record<string, string> = { Authorization: `Bearer ${deviceToken}` };
  if (TOKEN_ROTATION_SUPPORTED) {
    headers[TOKEN_ROTATION_HEADER] = '1';
  }
  return headers;
}

function noteTokenRotationHint(response: Response, deviceToken: string | null): void {
  if (!deviceToken || !tokenRotationDueHandler) {
    return;
  }
  try {
    if (response.headers?.get?.(TOKEN_ROTATE_HINT_HEADER) === 'due') {
      tokenRotationDueHandler(deviceToken);
    }
  } catch {
    // Rotation is best effort.
  }
}

function readCookie(name: string): string | null {
  if (typeof document === 'undefined') {
    return null;
  }

  const matches = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`, 'g'));
  if (!matches || matches.length === 0) {
    return null;
  }
  const last = matches[matches.length - 1];
  const value = last.split('=').slice(1).join('=');
  try {
    return decodeURIComponent(value);
  } catch {
    return value;
  }
}

function expireBrowserCookie(name: string): void {
  if (typeof document === 'undefined' || typeof window === 'undefined') {
    return;
  }

  const host = window.location.hostname;
  const expires = 'Thu, 01 Jan 1970 00:00:00 GMT';
  const variants = [
    `${name}=; expires=${expires}; path=/`,
    `${name}=; expires=${expires}; path=/; domain=${host}`,
    `${name}=; expires=${expires}; path=/; domain=.${host}`,
  ];
  for (const cookie of variants) {
    document.cookie = cookie;
  }
}

async function ensureCsrfCookie(): Promise<void> {
  if (csrfPrimed) {
    return;
  }

  expireBrowserCookie('XSRF-TOKEN');

  await fetch(`${API_BASE_URL}${API_PATHS.csrfCookie}`, {
    method: 'GET',
    credentials: 'include',
  });

  csrfPrimed = true;
}

export async function primeCsrfCookie(): Promise<void> {
  resetCsrfPrimed();
  await ensureCsrfCookie();
}

function isCsrfMismatch(error: unknown): boolean {
  return (
    error instanceof ApiError &&
    (error.status === 419 || error.body.code === 'CSRF_MISMATCH')
  );
}

async function parseResponse<T>(response: Response): Promise<T> {
  const payload = await response.json().catch(() => ({}));

  if (!response.ok) {
    throw new ApiError(
      {
        code: payload.code ?? 'REQUEST_FAILED',
        message: payload.message ?? 'Request failed.',
        correlationId: payload.correlationId,
        retryable: payload.retryable,
        retryAfterSeconds: payload.retryAfterSeconds,
        errors: payload.errors,
        ...(typeof payload.callId === 'number' ? { callId: payload.callId } : {}),
        ...(typeof payload.conversationId === 'number' ? { conversationId: payload.conversationId } : {}),
        ...(typeof payload.state === 'string' ? { state: payload.state } : {}),
        ...(typeof payload.endReason === 'string' ? { endReason: payload.endReason } : {}),
      },
      response.status,
    );
  }

  return payload as T;
}

async function apiRequestOnce<T>(
  path: string,
  options: RequestInit = {},
): Promise<T> {
  const method = (options.method ?? 'GET').toUpperCase();
  if (method !== 'GET' && method !== 'HEAD') {
    await ensureCsrfCookie();
  }

  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...(options.headers as Record<string, string> | undefined),
  };

  if (options.body && !(options.body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
  }

  // Captured now: the active account may change while the request is in flight.
  const deviceToken = activeDeviceToken;
  if (deviceToken) {
    headers.Authorization = `Bearer ${deviceToken}`;
  }
  // Also sent while signing in, so the first token already has an expiry.
  if (TOKEN_ROTATION_SUPPORTED) {
    headers[TOKEN_ROTATION_HEADER] = '1';
  }

  const xsrf = readCookie('XSRF-TOKEN');
  if (xsrf) {
    headers['X-XSRF-TOKEN'] = xsrf;
  }

  const response = await fetch(`${API_BASE_URL}${path}`, {
    ...options,
    credentials: 'include',
    headers,
  });

  noteTokenRotationHint(response, deviceToken);

  return parseResponse<T>(response);
}

export async function apiRequest<T>(
  path: string,
  options: RequestInit = {},
): Promise<T> {
  try {
    return await apiRequestOnce<T>(path, options);
  } catch (error) {
    const method = (options.method ?? 'GET').toUpperCase();
    if (
      method !== 'GET' &&
      method !== 'HEAD' &&
      isCsrfMismatch(error)
    ) {
      await primeCsrfCookie();
      return await apiRequestOnce<T>(path, options);
    }
    throw error;
  }
}

function isAuthFailure(error: unknown): boolean {
  return (
    error instanceof ApiError &&
    (error.status === 401 ||
      error.status === 419 ||
      error.body.code === 'UNAUTHENTICATED' ||
      error.body.code === 'CSRF_MISMATCH')
  );
}

export async function fetchCurrentUser(): Promise<AuthUser | null> {
  try {
    const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.me);
    return payload.user;
  } catch (error) {
    if (isAuthFailure(error)) {
      resetCsrfPrimed();
      return null;
    }
    throw error;
  }
}

export type OtpAuthMode = 'signin' | 'signup' | 'link';
export type AccountChannel = 'email' | 'phone';

export type FirebasePublicConfig = {
  apiKey: string;
  authDomain?: string | null;
  projectId: string;
  appId?: string | null;
};

export type AppMeta = {
  auth: {
    phoneSignInEnabled: boolean;
    reviewLoginEnabled?: boolean;
    reviewLoginEmail?: string | null;
    firebase: FirebasePublicConfig | null;
  };
  account: {
    phoneSignInEnabled: boolean;
  };
  /** Where the realtime socket is. Null or absent: realtime is off and the app polls. */
  realtime?: unknown;
  /** 1B-02. Absent (older API) or `enabled: false`: no call buttons anywhere. */
  calls?: { enabled?: boolean } | null;
  /** 3-11. Absent (older API) or `enabled: false`: the card's Pay button stays disabled (commerce/payment.ts). */
  payments?: { enabled?: boolean } | null;
  /**
   * 3-06. "Set up with AI" for business owners: `extraction` false (or absent,
   * older API) hides it and the manual form stays; `websiteReader` false hides
   * the website step (menu files only).
   */
  /** `assistant` (4-10): false or absent hides the owner's "Automated replies" switch. */
  businessAi?: { extraction?: boolean; websiteReader?: boolean; assistant?: boolean } | null;
  /** 4-08. Absent (older API) or `enabled: false`: no Find it in search or Gocha AI chat. */
  findIt?: { enabled?: boolean } | null;
};

export type OtpVerifyResult = {
  user: AuthUser;
  deviceToken?: string;
  account?: AccountSwitcherEntry;
};

let appMetaPromise: Promise<AppMeta> | null = null;

export async function fetchAppMeta(): Promise<AppMeta> {
  if (!appMetaPromise) {
    appMetaPromise = apiRequest<AppMeta>(API_PATHS.meta).catch((error) => {
      appMetaPromise = null;
      throw error;
    });
  }
  return appMetaPromise;
}

export async function clearSession(): Promise<void> {
  const url = `${API_BASE_URL}${API_PATHS.clearSession}`;
  try {
    let cleared = false;
    try {
      const response = await fetch(url, {
        method: 'POST',
        credentials: 'include',
        headers: { Accept: 'application/json', ...deviceIdHeaders() },
      });
      cleared = Boolean(response?.ok);
    } catch {
      cleared = false;
    }
    if (!cleared) {
      // An API that predates the POST route still answers the old GET.
      await fetch(url, {
        method: 'GET',
        credentials: 'include',
        headers: deviceIdHeaders(),
      });
    }
  } finally {
    expireBrowserCookie('XSRF-TOKEN');
    resetCsrfPrimed();
  }
}

export async function requestOtp(
  identifier: string,
  mode: OtpAuthMode,
  options?: { channel?: AccountChannel },
): Promise<{
  message: string;
  resendAvailableInSeconds: number;
}> {
  const channel = options?.channel ?? 'email';
  await primeCsrfCookie();
  return apiRequest(API_PATHS.otpRequest, {
    method: 'POST',
    body: JSON.stringify({
      channel,
      identifier,
      mode,
    }),
  });
}

export async function loginWithReviewPassword(
  email: string,
  password: string,
  options?: { linkCurrentAccount?: boolean },
): Promise<OtpVerifyResult> {
  await primeCsrfCookie();
  const payload = await apiRequest<OtpVerifyResult>(API_PATHS.reviewLogin, {
    method: 'POST',
    body: JSON.stringify({
      email,
      password,
      linkCurrentAccount: options?.linkCurrentAccount ?? false,
    }),
  });
  resetCsrfPrimed();
  return payload;
}

export async function verifyOtp(
  identifier: string,
  code: string,
  mode: OtpAuthMode,
  options?: {
    channel?: AccountChannel;
    firebaseIdToken?: string;
    language?: string;
    country?: string | null;
    linkCurrentAccount?: boolean;
  },
): Promise<OtpVerifyResult> {
  const channel = options?.channel ?? 'email';
  await primeCsrfCookie();
  const payload = await apiRequest<OtpVerifyResult>(API_PATHS.otpVerify, {
    method: 'POST',
    body: JSON.stringify({
      channel,
      identifier,
      code,
      mode,
      firebaseIdToken: options?.firebaseIdToken,
      language: options?.language,
      country: options?.country,
      linkCurrentAccount: options?.linkCurrentAccount ?? false,
    }),
  });
  resetCsrfPrimed();
  return payload;
}

/**
 * Switches the server session to a linked account (by user id) or to the
 * owner of a stored device token.
 */
export async function switchSession(input: {
  deviceToken?: string;
  userId?: number;
}): Promise<OtpVerifyResult> {
  const payload = await apiRequest<OtpVerifyResult>(API_PATHS.authSwitch, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  resetCsrfPrimed();
  return payload;
}

export async function fetchLinkedAccounts(): Promise<AccountSwitcherEntry[]> {
  const payload = await apiRequest<{ accounts: AccountSwitcherEntry[] }>(API_PATHS.linkedAccounts);
  return payload.accounts ?? [];
}

export async function linkAccount(counterpartDeviceToken: string): Promise<AccountSwitcherEntry[]> {
  const payload = await apiRequest<{ accounts: AccountSwitcherEntry[] }>(API_PATHS.linkAccount, {
    method: 'POST',
    body: JSON.stringify({ counterpartDeviceToken }),
  });
  return payload.accounts ?? [];
}

export async function unlinkAccount(userId: number): Promise<AccountSwitcherEntry[]> {
  const payload = await apiRequest<{ accounts: AccountSwitcherEntry[] }>(API_PATHS.unlinkAccount, {
    method: 'POST',
    // The server then drops the unlinked account's push row for this device.
    headers: deviceIdHeaders(),
    body: JSON.stringify({ userId }),
  });
  return payload.accounts ?? [];
}

export async function logout(options?: { deviceOnly?: boolean }): Promise<void> {
  await primeCsrfCookie();
  try {
    await apiRequest(API_PATHS.logout, {
      method: 'POST',
      // The server then drops this account's push row for this device.
      headers: deviceIdHeaders(),
      body: JSON.stringify({ device_only: options?.deviceOnly ?? false }),
    });
  } finally {
    resetCsrfPrimed();
  }
}

export type PushTokenRegistration = {
  deviceId: string;
  platform: 'ios' | 'android' | 'web';
  token: string;
};

/**
 * Registers (or refreshes) this device's push token for one account, with
 * that account's own device token, so every account signed in here gets its
 * row (docs/design/push.md, section 3). No cookie: on web the session cookie
 * belongs to the active account only and would win over the bearer token.
 */
export async function putPushToken(
  deviceToken: string,
  registration: PushTokenRegistration,
): Promise<void> {
  const response = await fetch(`${API_BASE_URL}${API_PATHS.pushToken}`, {
    method: 'PUT',
    credentials: 'omit',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...tokenAuthHeaders(deviceToken),
    },
    body: JSON.stringify(registration),
  });
  noteTokenRotationHint(response, deviceToken);
  await parseResponse<unknown>(response);
}

/** The account stops receiving pushes on this device. Idempotent on the server. */
export async function deletePushToken(deviceToken: string, deviceId: string): Promise<void> {
  const response = await fetch(`${API_BASE_URL}${API_PATHS.pushToken}`, {
    method: 'DELETE',
    credentials: 'omit',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      // Header and body: some proxies drop the body of a DELETE.
      [DEVICE_ID_HEADER]: deviceId,
      ...tokenAuthHeaders(deviceToken),
    },
    body: JSON.stringify({ deviceId }),
  });
  noteTokenRotationHint(response, deviceToken);
  await parseResponse<unknown>(response);
}

export async function issueDeviceToken(): Promise<{ deviceToken: string; account: AccountSwitcherEntry }> {
  return apiRequest(API_PATHS.deviceToken, { method: 'POST' });
}

export type DeviceTokenRotation = {
  rotated: boolean;
  deviceToken?: string;
  userId?: number;
  expiresAt?: string | null;
};

/**
 * Asks for the successor of one specific device token (not necessarily the
 * active account's). The old token keeps working until the new one is used.
 * Call it through accounts/tokenRotation, which handles failure.
 */
export async function requestDeviceTokenRotation(deviceToken: string): Promise<DeviceTokenRotation> {
  const response = await fetch(`${API_BASE_URL}${API_PATHS.tokenRotate}`, {
    method: 'POST',
    credentials: 'omit',
    headers: {
      Accept: 'application/json',
      ...tokenAuthHeaders(deviceToken),
    },
  });
  return parseResponse<DeviceTokenRotation>(response);
}

export async function completeOnboarding(input: {
  displayName: string;
  username?: string;
  status?: string;
  bio?: string;
  phone?: string;
  discoverable: boolean;
}): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.onboarding, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.user;
}

export async function updateProfile(input: {
  displayName: string;
  status?: string;
  bio?: string;
  phone?: string;
  discoverable: boolean;
}): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.profileUpdate, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.user;
}

export async function updateProfileContact(input: {
  email?: string;
  phone?: string;
}): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.contact, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.user;
}

/** Permanently deletes the signed-in account (App Store guideline 5.1.1(v)). */
export async function deleteAccount(): Promise<void> {
  await apiRequest<{ message: string }>(API_PATHS.accountDelete, {
    method: 'POST',
    body: JSON.stringify({ confirm: 'DELETE' }),
  });
}

export async function acceptTerms(): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.acceptTerms, {
    method: 'POST',
    body: JSON.stringify({ accepted: true }),
  });
  return payload.user;
}

/**
 * @param version the consent wording the app showed when turning AI on
 *   (4-02). The server records it, never more than it asks for.
 */
export async function updateAiConsent(enabled: boolean, version?: number): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.aiConsent, {
    method: 'POST',
    body: JSON.stringify(enabled && version !== undefined ? { enabled, version } : { enabled }),
  });
  return payload.user;
}

/** "Not now" on the sheet that asks again: nothing changes, the sheet is not shown again. */
export async function deferAiConsent(): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.aiConsentLater, {
    method: 'POST',
    body: JSON.stringify({}),
  });
  return payload.user;
}

export async function blockUser(userId: number): Promise<void> {
  await apiRequest<{ blocked: boolean }>(API_PATHS.blocks, {
    method: 'POST',
    body: JSON.stringify({ userId }),
  });
}

export async function unblockUser(userId: number): Promise<void> {
  await apiRequest<{ blocked: boolean }>(`${API_PATHS.blocks}/${userId}`, {
    method: 'DELETE',
  });
}

export type ReportReason = 'spam' | 'harassment' | 'hate' | 'sexual' | 'violence' | 'scam' | 'other';

export async function reportContent(input: {
  reason: ReportReason;
  details?: string;
  userId?: number;
  messageId?: number;
  conversationId?: number;
  statusItemId?: number;
}): Promise<string> {
  const payload = await apiRequest<{ message: string }>(API_PATHS.reports, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.message;
}

export async function updateLanguage(language: string): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.profileLanguage, {
    method: 'POST',
    body: JSON.stringify({ language }),
  });
  return payload.user;
}

export async function updateProfileMode(input: {
  profileMode: 'personal' | 'business';
  businessChatName?: string;
  businessChatWebsite?: string;
  activeBusinessListingId?: number | null;
}): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.profileMode, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.user;
}

export async function uploadAvatar(file: Blob, filename = 'avatar.png'): Promise<AuthUser> {
  const form = new FormData();
  form.append('avatar', file, filename);

  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.avatar, {
    method: 'POST',
    body: form,
  });
  return payload.user;
}

export type PublicBusinessListing = {
  id: number;
  slug: string;
  name: string;
  category: string | null;
  description: string | null;
  address: string | null;
  noPhysicalAddress: boolean;
  website: string | null;
  coverPhotoUrl: string | null;
  logoPhotoUrl: string | null;
  verificationStatus: string;
  isVerified: boolean;
  chatEnabled: boolean;
  chatUserId: number;
  ownerUserId: number;
  /** Gallery (3-07), only from GET /businesses/{slug}; directory rows leave it out. */
  photos?: PublicBusinessPhoto[];
  /** Owner-set contact details and hours (3-05); absent from older APIs. */
  phone?: string | null;
  email?: string | null;
  openingHours?: { day: 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat' | 'sun'; opens: string; closes: string }[];
};

export type OwnerBusinessListing = PublicBusinessListing & {
  status: string;
  googleBusinessUrl: string | null;
  googlePlaceId: string | null;
  submittedAt: string | null;
  reviewedAt: string | null;
  rejectionReason: string | null;
  /** Set while Gocha has suspended the listing (status `suspended`, 3-17). */
  suspensionReason?: string | null;
  /** 4-10: automated replies in customer chats (owner's switch, default off); absent from older APIs. */
  assistantEnabled?: boolean;
};

export type BusinessIndustry = {
  id: string;
  label: string;
};

export type GoogleBusinessImport = {
  name: string | null;
  address: string | null;
  website: string | null;
  category: string | null;
  description: string | null;
  googleBusinessUrl: string;
  googlePlaceId: string | null;
  noPhysicalAddress: boolean;
  source: string;
};

export type BusinessListingInput = {
  name: string;
  category?: string;
  description?: string;
  address?: string;
  no_physical_address?: boolean;
  website?: string;
  google_business_url?: string;
  google_place_id?: string;
  /** 3-05/3-06: null clears; leave out to keep the saved value. */
  phone?: string | null;
  email?: string | null;
  opening_hours?: { day: string; opens: string; closes: string }[] | null;
  submit?: boolean;
};

/** A category with approved listings, for the Discover filter chips (3-01). */
export type BusinessDirectoryCategory = {
  id: string;
  label: string;
  count: number;
};

export type BusinessDirectoryPage = {
  listings: PublicBusinessListing[];
  paging: { page: number; limit: number; hasMore: boolean; nextPage: number | null };
  categories: BusinessDirectoryCategory[];
};

export type BusinessDirectoryQuery = {
  q?: string;
  category?: string | null;
  page?: number;
  limit?: number;
};

/** One page of approved listings; search and category are filtered on the server. */
export async function fetchPublicBusinesses(query: BusinessDirectoryQuery = {}): Promise<BusinessDirectoryPage> {
  const params = new URLSearchParams();
  if (query.q?.trim()) params.set('q', query.q.trim());
  if (query.category) params.set('category', query.category);
  if (query.page && query.page > 1) params.set('page', String(query.page));
  if (query.limit) params.set('limit', String(query.limit));
  const qs = params.toString();
  const payload = await apiRequest<Partial<BusinessDirectoryPage>>(
    qs ? `${API_PATHS.businesses}?${qs}` : API_PATHS.businesses,
  );
  const listings = payload.listings ?? [];
  return {
    listings,
    paging: payload.paging ?? { page: query.page ?? 1, limit: listings.length, hasMore: false, nextPage: null },
    categories: payload.categories ?? [],
  };
}

export async function fetchPublicBusiness(slug: string): Promise<PublicBusinessListing> {
  const payload = await apiRequest<{ listing: PublicBusinessListing }>(
    `${API_PATHS.businesses}/${encodeURIComponent(slug)}`,
  );
  return payload.listing;
}

/** Start or reopen the caller's chat with a business (3-02). */
export async function startBusinessConversation(listingId: number): Promise<ConversationRecord> {
  const payload = await apiRequest<{ conversation: ConversationRecord }>(
    API_PATHS.businessConversation(listingId),
    { method: 'POST' },
  );
  return payload.conversation;
}

/** The owner turns customer messages on or off for one listing. */
export async function setBusinessChatEnabled(listingId: number, enabled: boolean): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(API_PATHS.businessChatSetting(listingId), {
    method: 'POST',
    body: JSON.stringify({ enabled }),
  });
  return payload.listing;
}

/** 4-10: the owner turns automated replies on or off for one listing. */
export async function setBusinessAssistantEnabled(listingId: number, enabled: boolean): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(API_PATHS.businessAssistantSetting(listingId), {
    method: 'POST',
    body: JSON.stringify({ enabled }),
  });
  return payload.listing;
}

export type VerificationSubmissionRecord = {
  id: number;
  type: 'user_identity' | 'business_listing' | string;
  status: 'pending' | 'verified' | 'rejected' | string;
  businessListingId: number | null;
  /** Always null in owner responses: the document is private (1A-16). */
  documentUrl: string | null;
  reviewedAt: string | null;
  rejectionReason: string | null;
  createdAt: string | null;
};

export async function fetchMyVerifications(): Promise<VerificationSubmissionRecord[]> {
  const payload = await apiRequest<{ submissions: VerificationSubmissionRecord[] }>(API_PATHS.verificationsMine);
  return payload.submissions ?? [];
}

/** Upload a business verification document (photo or PDF) for admin review (3-03). */
export async function uploadBusinessVerification(
  listingId: number,
  file: Blob,
  fileName: string,
  onProgress?: UploadProgressHandler,
): Promise<VerificationSubmissionRecord> {
  const form = new FormData();
  form.append('document', file, fileName);
  const payload = await apiUpload<{ submission: VerificationSubmissionRecord }>(
    API_PATHS.verificationBusiness(listingId),
    form,
    onProgress,
  );
  return payload.submission;
}

export async function fetchBusinessIndustries(): Promise<BusinessIndustry[]> {
  const payload = await apiRequest<{ industries: BusinessIndustry[] }>(API_PATHS.businessesIndustries);
  return payload.industries;
}

export async function fetchMyBusinessListings(): Promise<OwnerBusinessListing[]> {
  const payload = await apiRequest<{ listings: OwnerBusinessListing[] }>(API_PATHS.businessesMine);
  return payload.listings;
}

export async function importGoogleBusiness(url: string): Promise<GoogleBusinessImport> {
  const payload = await apiRequest<{ import: GoogleBusinessImport }>(API_PATHS.businessesImportGoogle, {
    method: 'POST',
    body: JSON.stringify({ url }),
  });
  return payload.import;
}

export async function submitBusinessListing(input: BusinessListingInput): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(API_PATHS.businesses, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.listing;
}

export async function updateBusinessListing(
  id: number,
  input: Partial<BusinessListingInput>,
): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(
    `${API_PATHS.businessesMine}/${id}`,
    { method: 'PUT', body: JSON.stringify(input) },
  );
  return payload.listing;
}

export async function saveBusinessListingDraft(
  id: number,
  input: Partial<BusinessListingInput>,
): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(
    `${API_PATHS.businessesMine}/${id}/draft`,
    { method: 'POST', body: JSON.stringify(input) },
  );
  return payload.listing;
}

export async function submitBusinessListingForReview(id: number): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(
    `${API_PATHS.businessesMine}/${id}/submit`,
    { method: 'POST' },
  );
  return payload.listing;
}

export async function unpublishBusinessListing(id: number): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(
    `${API_PATHS.businessesMine}/${id}/unpublish`,
    { method: 'POST' },
  );
  return payload.listing;
}

export async function deleteBusinessListing(id: number): Promise<void> {
  await apiRequest(`${API_PATHS.businessesMine}/${id}`, { method: 'DELETE' });
}

export async function uploadBusinessCover(id: number, file: Blob, filename = 'cover.jpg'): Promise<OwnerBusinessListing> {
  const form = new FormData();
  form.append('cover', file, filename);
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(
    `${API_PATHS.businessesMine}/${id}/cover`,
    { method: 'POST', body: form },
  );
  return payload.listing;
}

export async function uploadBusinessLogo(id: number, file: Blob, filename = 'logo.jpg'): Promise<OwnerBusinessListing> {
  const form = new FormData();
  form.append('logo', file, filename);
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(
    `${API_PATHS.businessesMine}/${id}/logo`,
    { method: 'POST', body: form },
  );
  return payload.listing;
}

export async function approveBusinessListing(id: number): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(
    `${API_PATHS.adminBusinessListings}/${id}/approve`,
    { method: 'POST' },
  );
  return payload.listing;
}

export async function rejectBusinessListing(id: number, reason: string): Promise<OwnerBusinessListing> {
  const payload = await apiRequest<{ listing: OwnerBusinessListing }>(
    `${API_PATHS.adminBusinessListings}/${id}/reject`,
    { method: 'POST', body: JSON.stringify({ reason }) },
  );
  return payload.listing;
}

export async function fetchPendingBusinessListings(): Promise<OwnerBusinessListing[]> {
  const payload = await apiRequest<{ listings: OwnerBusinessListing[] }>(
    `${API_PATHS.adminBusinessListings}?status=pending_review`,
  );
  return payload.listings;
}

export async function updateUsername(username: string): Promise<AuthUser> {
  const payload = await apiRequest<{ user: AuthUser }>(API_PATHS.profileUsername, {
    method: 'POST',
    body: JSON.stringify({ username }),
  });
  return payload.user;
}

export type GroupJoinRequest = {
  id: number;
  groupId: number;
  groupName: string | null;
  status: 'pending' | 'approved' | 'declined';
  role: string;
  requestedAt: string | null;
  decidedAt: string | null;
  user: { id: number; displayName: string; username: string | null } | null;
};

export type CommunityGroupRecord = {
  id: number;
  name: string;
  description: string | null;
  privacy: 'public' | 'private';
  address: string | null;
  city: string | null;
  state: string | null;
  googlePlaceId: string | null;
  latitude: number | null;
  longitude: number | null;
  showInAroundMe: boolean;
  avatarLabel: string | null;
  avatarColor: string | null;
  memberCount: number;
  isPublic: boolean;
  hasLocation: boolean;
  ownerUserId: number;
  conversationId?: number | null;
  membershipStatus?: 'none' | 'pending' | 'member' | 'owner';
  pendingRequestCount?: number;
  pendingRequests?: GroupJoinRequest[];
};

export async function fetchDiscoverableGroups(): Promise<CommunityGroupRecord[]> {
  const payload = await apiRequest<{ groups: CommunityGroupRecord[] }>(API_PATHS.groupsDiscover);
  return payload.groups;
}

export async function fetchMyCommunityGroups(): Promise<CommunityGroupRecord[]> {
  const payload = await apiRequest<{ groups: CommunityGroupRecord[] }>(API_PATHS.groupsMine);
  return payload.groups;
}

export async function createCommunityGroup(input: {
  name: string;
  description?: string;
  privacy: 'public' | 'private';
  showInAroundMe?: boolean;
  address?: string;
  city?: string;
  state?: string;
  googlePlaceId?: string;
  latitude?: number | null;
  longitude?: number | null;
  conversationId?: number | null;
}): Promise<CommunityGroupRecord> {
  const payload = await apiRequest<{ group: CommunityGroupRecord }>(API_PATHS.groups, {
    method: 'POST',
    body: JSON.stringify({
      name: input.name,
      description: input.description,
      privacy: input.privacy,
      show_in_around_me: input.showInAroundMe ?? false,
      address: input.address,
      city: input.city,
      state: input.state,
      google_place_id: input.googlePlaceId,
      latitude: input.latitude,
      longitude: input.longitude,
      conversation_id: input.conversationId,
    }),
  });
  return payload.group;
}

export async function requestJoinCommunityGroup(groupId: number): Promise<{
  request: GroupJoinRequest;
  group: CommunityGroupRecord;
}> {
  return apiRequest(`${API_PATHS.groups}/${groupId}/join-requests`, {
    method: 'POST',
  });
}

export async function fetchCommunityGroupJoinRequests(groupId: number): Promise<GroupJoinRequest[]> {
  const payload = await apiRequest<{ requests: GroupJoinRequest[] }>(
    `${API_PATHS.groups}/${groupId}/join-requests`,
  );
  return payload.requests;
}

export async function approveCommunityGroupJoinRequest(
  groupId: number,
  requestId: number,
): Promise<{ request: GroupJoinRequest; group: CommunityGroupRecord }> {
  return apiRequest(`${API_PATHS.groups}/${groupId}/join-requests/${requestId}/approve`, {
    method: 'POST',
  });
}

export async function declineCommunityGroupJoinRequest(
  groupId: number,
  requestId: number,
): Promise<{ request: GroupJoinRequest; group: CommunityGroupRecord }> {
  return apiRequest(`${API_PATHS.groups}/${groupId}/join-requests/${requestId}/decline`, {
    method: 'POST',
  });
}

export async function updateCommunityGroup(
  id: number,
  input: Partial<{
    name: string;
    description?: string;
    privacy: 'public' | 'private';
    showInAroundMe: boolean;
    address?: string;
    city?: string;
    state?: string;
    googlePlaceId?: string | null;
    latitude?: number | null;
    longitude?: number | null;
  }>,
): Promise<CommunityGroupRecord> {
  const payload = await apiRequest<{ group: CommunityGroupRecord }>(`${API_PATHS.groups}/${id}`, {
    method: 'PUT',
    body: JSON.stringify({
      name: input.name,
      description: input.description,
      privacy: input.privacy,
      show_in_around_me: input.showInAroundMe,
      address: input.address,
      city: input.city,
      state: input.state,
      google_place_id: input.googlePlaceId,
      latitude: input.latitude,
      longitude: input.longitude,
    }),
  });
  return payload.group;
}

export type PublicUserProfile = {
  id: number;
  username: string | null;
  displayName: string;
  status: string | null;
  bio: string | null;
  avatarUrl: string | null;
  verificationStatus: string;
  profileMode: string;
  website: string | null;
  chatUserId: number;
};

export type GlobalSearchContactResult = {
  conversationId: number;
  userId: number;
  displayName: string;
  username: string | null;
  avatarUrl: string | null;
};

export type GlobalSearchMessageResult = {
  id: string;
  conversationId: number;
  conversationName: string;
  text: string;
  sentAt: string | null;
  isOutgoing: boolean;
};

export type GlobalSearchResponse = {
  contacts: GlobalSearchContactResult[];
  messages: GlobalSearchMessageResult[];
  people: PublicUserProfile[];
};

export async function searchUsers(query: string): Promise<PublicUserProfile[]> {
  const payload = await apiRequest<{ results: PublicUserProfile[] }>(
    `${API_PATHS.userSearch}?q=${encodeURIComponent(query)}`,
  );
  return payload.results;
}

export type InboxUnread = {
  unreadMessages: number;
  unreadConversations: number;
  hasUnread: boolean;
};

export async function fetchInboxUnread(deviceToken: string): Promise<InboxUnread> {
  const response = await fetch(`${API_BASE_URL}${API_PATHS.inboxUnread}`, {
    method: 'GET',
    credentials: 'omit',
    headers: {
      Accept: 'application/json',
      ...tokenAuthHeaders(deviceToken),
    },
  });
  noteTokenRotationHint(response, deviceToken);
  return parseResponse<InboxUnread>(response);
}

export type PlacePredictionRecord = {
  placeId: string;
  description: string;
  mainText: string;
  secondaryText: string;
};

export type PlaceDetailsRecord = {
  placeId: string;
  formattedAddress: string;
  city: string | null;
  state: string | null;
  latitude: number | null;
  longitude: number | null;
};

export async function fetchPlacePredictions(
  query: string,
  sessionToken?: string,
  type: 'address' | 'geocode' = 'address',
): Promise<PlacePredictionRecord[]> {
  const params = new URLSearchParams({ query, type });
  if (sessionToken) {
    params.set('sessionToken', sessionToken);
  }
  const payload = await apiRequest<{ predictions: PlacePredictionRecord[] }>(
    `${API_PATHS.placesAutocomplete}?${params.toString()}`,
  );
  return payload.predictions;
}

export async function fetchPlaceDetails(placeId: string, sessionToken?: string): Promise<PlaceDetailsRecord> {
  const payload = await apiRequest<{ place: PlaceDetailsRecord }>(API_PATHS.placesDetails, {
    method: 'POST',
    body: JSON.stringify({ placeId, sessionToken }),
  });
  return payload.place;
}

export async function globalSearch(query: string): Promise<GlobalSearchResponse> {
  return apiRequest<GlobalSearchResponse>(
    `${API_PATHS.globalSearch}?q=${encodeURIComponent(query)}`,
  );
}

/**
 * One "Find it" result (4-08): a message of the user's own chats, checked by
 * the server when it answered. `snippet` is the message's own words.
 */
export type FoundMessage = {
  messageId: string;
  conversationId: number;
  conversationName: string;
  isGroup: boolean;
  senderName: string | null;
  isOutgoing: boolean;
  type: string;
  fileName: string | null;
  snippet: string;
  sentAt: string | null;
};

/** 4-08 Find it section of search. 404 while it is off; 403 without the retrieval consent. */
export async function findInChats(query: string): Promise<{ mode: string; results: unknown[] }> {
  return apiRequest<{ mode: string; results: unknown[] }>(API_PATHS.findIt, {
    method: 'POST',
    body: JSON.stringify({ q: query }),
  });
}

export type ConversationMemberRecord = {
  id: number;
  displayName: string;
  username: string | null;
};

export type ConversationRecord = {
  id: number;
  type: string;
  name: string;
  avatarUrl: string | null;
  avatarLabel: string;
  avatarColor: string;
  otherUserId: number | null;
  preview: string;
  lastActivityAt: string | null;
  unreadCount: number;
  isBusiness: boolean;
  /** Business conversations (3-02): the viewer's side, or null on personal chats. Absent from older servers. */
  businessRole?: 'customer' | 'owner' | null;
  business?: ConversationBusinessRecord | null;
  isGroup?: boolean;
  isBroadcast?: boolean;
  createdByUserId?: number | null;
  groupCount?: number | null;
  members?: ConversationMemberRecord[];
  hasStatus?: boolean;
  statusUnseen?: boolean;
  isBlocked?: boolean;
  /** 4-07: true where suggested replies may be asked for. Only sent while the feature is on. */
  suggestedReplies?: boolean;
} & Partial<ConversationFlagsRecord>;

export type ConversationBusinessRecord = {
  id: number | null;
  slug: string | null;
  name: string;
  logoPhotoUrl: string | null;
  /** The customer may write only while this is true; the owner can always answer. */
  acceptingMessages: boolean;
};

/** The viewer's own flags for one chat. Absent from servers older than 1A-09. */
export type ConversationFlagsRecord = {
  muted: boolean;
  mutedUntil: string | null;
  hidden: boolean;
  locked: boolean;
};

export type ConversationPreferencesInput = Partial<ConversationFlagsRecord>;

export type ConversationMessageRecord = {
  id: string;
  /** Position in the conversation. Null or absent from a server without sequences. */
  sequence?: number | null;
  type: string;
  text: string | null;
  originalText?: string | null;
  isTranslated?: boolean;
  sourceLanguage?: string | null;
  sentAt: string | null;
  senderUserId?: number;
  senderName?: string;
  senderAvatarLabel?: string;
  isOutgoing: boolean;
  status?: 'sent' | 'delivered' | 'read';
  mediaUrl?: string | null;
  fileName?: string | null;
  mimeType?: string | null;
  /** Bytes. Voice notes and files only. */
  fileSize?: number | null;
  /** Voice notes only. */
  durationSec?: number | null;
  /** Voice notes only (2-08). */
  transcript?: import('../chat/voiceTranscript').TranscriptRecord | null;
  post?: {
    offer?: import('../chat/types').OfferPost;
    poll?: import('../chat/types').PollPost;
    rsvp?: import('../chat/types').RsvpPost;
    ride?: import('../chat/types').RidePost;
  };
  /** Interactive types: the structured card (2-02). Read it with `parseStructuredCard`. */
  card?: unknown;
  /** Type `call` only: the call-log entry (1B-02). `text` carries a plain label for older builds. */
  call?: import('../chat/types').CallLogInfo | null;
  /** 4-10: written by the business assistant for the business (senderName is the business). */
  automated?: boolean;
  senderKind?: string;
};

export async function fetchConversations(): Promise<ConversationRecord[]> {
  const payload = await apiRequest<{ conversations: ConversationRecord[] }>(API_PATHS.conversations);
  return payload.conversations;
}

export async function fetchConversation(conversationId: number): Promise<ConversationRecord> {
  const payload = await apiRequest<{ conversation: ConversationRecord }>(
    `${API_PATHS.conversations}/${conversationId}`,
  );
  return payload.conversation;
}

export async function createConversation(participantUserId: number): Promise<ConversationRecord> {
  const payload = await apiRequest<{ conversation: ConversationRecord }>(API_PATHS.conversations, {
    method: 'POST',
    body: JSON.stringify({ participantUserId }),
  });
  return payload.conversation;
}

export async function createGroupConversation(input: {
  name: string;
  participantUserIds: number[];
}): Promise<ConversationRecord> {
  const payload = await apiRequest<{ conversation: ConversationRecord }>(API_PATHS.conversations, {
    method: 'POST',
    body: JSON.stringify({
      type: 'group',
      name: input.name,
      participantUserIds: input.participantUserIds,
    }),
  });
  return payload.conversation;
}

export async function createBroadcastConversation(input: {
  name: string;
  participantUserIds: number[];
}): Promise<ConversationRecord> {
  const payload = await apiRequest<{ conversation: ConversationRecord }>(API_PATHS.conversations, {
    method: 'POST',
    body: JSON.stringify({
      type: 'broadcast',
      name: input.name,
      participantUserIds: input.participantUserIds,
    }),
  });
  return payload.conversation;
}

export async function addConversationParticipant(
  conversationId: number,
  userId: number,
): Promise<ConversationRecord> {
  const payload = await apiRequest<{ conversation: ConversationRecord }>(
    `${API_PATHS.conversations}/${conversationId}/participants`,
    {
      method: 'POST',
      body: JSON.stringify({ userId }),
    },
  );
  return payload.conversation;
}

export async function removeConversationParticipant(
  conversationId: number,
  userId: number,
): Promise<ConversationRecord> {
  const payload = await apiRequest<{ conversation: ConversationRecord }>(
    `${API_PATHS.conversations}/${conversationId}/participants/${userId}`,
    { method: 'DELETE' },
  );
  return payload.conversation;
}

export async function fetchConversationMessages(
  conversationId: number,
): Promise<ConversationMessageRecord[]> {
  const payload = await apiRequest<{ messages: ConversationMessageRecord[] }>(
    `${API_PATHS.conversations}/${conversationId}/messages`,
  );
  return payload.messages;
}

export async function sendConversationMessage(
  conversationId: number,
  text: string,
  type: 'text' | 'emoji' = 'text',
): Promise<ConversationMessageRecord> {
  const payload = await apiRequest<{ message: ConversationMessageRecord }>(
    `${API_PATHS.conversations}/${conversationId}/messages`,
    {
      method: 'POST',
      body: JSON.stringify({ text, type }),
    },
  );
  return payload.message;
}

export async function sendConversationImageMessage(
  conversationId: number,
  file: Blob,
  options: { fileName: string; mimeType: string; text?: string },
): Promise<ConversationMessageRecord> {
  const form = new FormData();
  form.append('type', 'image');
  form.append('image', file, options.fileName);
  if (options.text?.trim()) {
    form.append('text', options.text.trim());
  }

  const payload = await apiRequest<{ message: ConversationMessageRecord }>(
    `${API_PATHS.conversations}/${conversationId}/messages`,
    {
      method: 'POST',
      body: form,
    },
  );
  return payload.message;
}

export type UploadProgressHandler = (fraction: number) => void;

/** One multipart POST with upload progress. `fetch` cannot report it, so this uses XMLHttpRequest. */
async function apiUploadOnce<T>(
  path: string,
  form: FormData,
  onProgress: UploadProgressHandler,
): Promise<T> {
  await ensureCsrfCookie();

  return new Promise<T>((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', `${API_BASE_URL}${path}`);
    xhr.withCredentials = true;
    // Same headers as apiRequestOnce.
    xhr.setRequestHeader('Accept', 'application/json');
    if (activeDeviceToken) {
      for (const [name, value] of Object.entries(tokenAuthHeaders(activeDeviceToken))) {
        xhr.setRequestHeader(name, value);
      }
    }
    const xsrf = readCookie('XSRF-TOKEN');
    if (xsrf) {
      xhr.setRequestHeader('X-XSRF-TOKEN', xsrf);
    }

    xhr.upload.onprogress = (event) => {
      if (event.lengthComputable && event.total > 0) {
        onProgress(Math.min(1, event.loaded / event.total));
      }
    };
    xhr.onload = () => {
      const response = {
        ok: xhr.status >= 200 && xhr.status < 300,
        status: xhr.status,
        json: async () => JSON.parse(xhr.responseText),
      } as Response;
      parseResponse<T>(response).then(resolve, reject);
    };
    const fail = () => reject(new TypeError('Network request failed'));
    xhr.onerror = fail;
    xhr.ontimeout = fail;
    xhr.onabort = fail;
    xhr.send(form);
  });
}

/**
 * Multipart POST. With `onProgress` it reports how much has been uploaded;
 * without it (or where XMLHttpRequest is missing) it is a plain apiRequest.
 */
export async function apiUpload<T>(
  path: string,
  form: FormData,
  onProgress?: UploadProgressHandler,
): Promise<T> {
  if (!onProgress || typeof XMLHttpRequest === 'undefined') {
    return apiRequest<T>(path, { method: 'POST', body: form });
  }
  try {
    return await apiUploadOnce<T>(path, form, onProgress);
  } catch (error) {
    if (isCsrfMismatch(error)) {
      await primeCsrfCookie();
      return await apiUploadOnce<T>(path, form, onProgress);
    }
    throw error;
  }
}

/** A voice note or a document. The server decides the real type from the file's content. */
export async function sendConversationAttachmentMessage(
  conversationId: number,
  file: Blob,
  options: {
    type: 'voice' | 'file';
    fileName: string;
    text?: string;
    durationSec?: number;
    onProgress?: UploadProgressHandler;
  },
): Promise<ConversationMessageRecord> {
  const form = new FormData();
  form.append('type', options.type);
  form.append('file', file, options.fileName);
  if (options.type === 'voice') {
    form.append('durationSec', String(Math.max(1, Math.round(options.durationSec ?? 1))));
  }
  if (options.text?.trim()) {
    form.append('text', options.text.trim());
  }

  const payload = await apiUpload<{ message: ConversationMessageRecord }>(
    `${API_PATHS.conversations}/${conversationId}/messages`,
    form,
    options.onProgress,
  );
  return payload.message;
}

export type ConversationTypingUser = {
  userId: number;
  name: string;
};

export async function postConversationTyping(
  conversationId: number,
  typing: boolean,
): Promise<void> {
  await apiRequest<{ ok: boolean }>(API_PATHS.conversationTyping(conversationId), {
    method: 'POST',
    body: JSON.stringify({ typing }),
  });
}

export async function fetchConversationTyping(
  conversationId: number,
): Promise<ConversationTypingUser[]> {
  const payload = await apiRequest<{ typing: ConversationTypingUser[] }>(
    API_PATHS.conversationTyping(conversationId),
  );
  return payload.typing;
}

export type GroupPostInput = {
  type: 'offer' | 'poll' | 'rsvp' | 'ride';
  title?: string;
  description?: string;
  location?: string;
  locationKind?: string;
  question?: string;
  kind?: 'vote' | 'multi';
  anonymous?: boolean;
  options?: string[];
  when?: string;
  where?: string;
  /** Ride (2-06/2-07): places, `YYYY-MM-DD`, `HH:mm` and seats 1 to 8. */
  origin?: string;
  destination?: string;
  date?: string;
  time?: string;
  seats?: number;
  image?: { file: Blob; filename: string };
};

export async function sendGroupPost(
  conversationId: number,
  input: GroupPostInput,
): Promise<ConversationMessageRecord> {
  if (input.image) {
    const form = new FormData();
    form.append('type', input.type);
    if (input.title) form.append('title', input.title);
    if (input.description) form.append('description', input.description);
    if (input.location) form.append('location', input.location);
    if (input.locationKind) form.append('locationKind', input.locationKind);
    form.append('image', input.image.file, input.image.filename);
    const payload = await apiRequest<{ message: ConversationMessageRecord }>(
      `${API_PATHS.conversations}/${conversationId}/messages`,
      { method: 'POST', body: form },
    );
    return payload.message;
  }

  const payload = await apiRequest<{ message: ConversationMessageRecord }>(
    `${API_PATHS.conversations}/${conversationId}/messages`,
    {
      method: 'POST',
      body: JSON.stringify({
        type: input.type,
        title: input.title,
        description: input.description,
        location: input.location,
        locationKind: input.locationKind,
        question: input.question,
        kind: input.kind,
        anonymous: input.anonymous,
        options: input.options,
        when: input.when,
        where: input.where,
        origin: input.origin,
        destination: input.destination,
        date: input.date,
        time: input.time,
        seats: input.seats,
      }),
    },
  );
  return payload.message;
}

export async function deleteConversationMessage(
  conversationId: number,
  messageId: string,
  scope: 'me' | 'everyone',
): Promise<void> {
  await apiRequest<{ ok: boolean }>(
    `${API_PATHS.conversations}/${conversationId}/messages/${messageId}/delete`,
    {
      method: 'POST',
      body: JSON.stringify({ scope }),
    },
  );
}

export async function actOnConversationMessage(
  conversationId: number,
  messageId: string,
  action: string,
  choice?: string,
  /** Explicit vote state (2-05); omitted, the server toggles. */
  selected?: boolean,
): Promise<ConversationMessageRecord> {
  const payload = await apiRequest<{ message: ConversationMessageRecord }>(
    `${API_PATHS.conversations}/${conversationId}/messages/${messageId}/act`,
    {
      method: 'POST',
      body: JSON.stringify(selected === undefined ? { action, choice } : { action, choice, selected }),
    },
  );
  return payload.message;
}

export async function markConversationRead(conversationId: number): Promise<void> {
  await apiRequest(`${API_PATHS.conversations}/${conversationId}/read`, {
    method: 'POST',
  });
}

/** Sets the given flags; the rest stay as they are. Safe to repeat. */
export async function updateConversationPreferences(
  conversationId: number,
  input: ConversationPreferencesInput,
): Promise<ConversationFlagsRecord> {
  const payload = await apiRequest<{ preferences: ConversationFlagsRecord }>(
    `${API_PATHS.conversations}/${conversationId}/preferences`,
    {
      method: 'PUT',
      body: JSON.stringify(input),
    },
  );
  return payload.preferences;
}

export type CatchUpAttentionItem = {
  id: string;
  conversationId: number;
  tone: 'critical' | 'warning';
  text: string;
};

/**
 * One "needs attention" or "follow up" entry (4-05). `messageId` is the
 * message it comes from (open the chat there); null only for summaries
 * written before 4-05. The server checks it is still visible to the reader.
 */
export type CatchUpItem = {
  id: string;
  kind: 'needs_attention' | 'follow_up';
  reason: string;
  conversationId: number;
  conversationName: string;
  messageId: string | null;
  tone: 'critical' | 'warning' | 'info';
  /**
   * 4-06, only sent while detection is on: what kind of item it is, the day
   * it is due (YYYY-MM-DD), and the key to dismiss it with (null: cannot be
   * dismissed).
   */
  signal?: 'question' | 'promise' | 'deadline' | null;
  dueOn?: string | null;
  dismissKey?: string | null;
};

export type CatchUpOverall = {
  summary: string;
  generatedAt: string | null;
  conversationCount: number;
};

export type CatchUpConversationBrief = {
  id: number;
  name: string;
  avatarUrl: string | null;
  avatarLabel: string;
  unreadCount: number;
  priority: 'High' | 'Medium' | 'Low' | string;
  summary: string;
  plans: string[];
  /** 4-05 fields; missing from an older server. */
  isGroup?: boolean;
  generatedAt?: string | null;
  needsAttentionCount?: number;
  followUpCount?: number;
};

export type CatchUpPayload = {
  briefing: string;
  generatedAt: string | null;
  attention: CatchUpAttentionItem[];
  conversations: CatchUpConversationBrief[];
  /** 4-05 (schemaVersion 2); missing from an older server. */
  schemaVersion?: number;
  overall?: CatchUpOverall | null;
  needsAttention?: CatchUpItem[];
  followUp?: CatchUpItem[];
};

export async function fetchCatchUp(): Promise<CatchUpPayload> {
  return apiRequest<CatchUpPayload>(API_PATHS.catchUp);
}

/** 4-06: dismiss a Catch Up item (its `messageId` and `dismissKey`). It stays dismissed. */
export async function dismissCatchUpItem(messageId: string, dismissKey: string): Promise<void> {
  await apiRequest<{ dismissed: boolean }>(API_PATHS.catchUpDismissals, {
    method: 'POST',
    body: JSON.stringify({ messageId, signal: dismissKey }),
  });
}

/** 4-06: take a dismissal back. */
export async function restoreCatchUpItem(messageId: string, dismissKey: string): Promise<void> {
  await apiRequest<{ dismissed: boolean }>(
    `${API_PATHS.catchUpDismissals}/${encodeURIComponent(messageId)}/${encodeURIComponent(dismissKey)}`,
    { method: 'DELETE' },
  );
}

export type GochaAiHistoryItem = {
  role: 'user' | 'assistant';
  content: string;
};

export type GochaAiChatResponse = {
  reply: string;
  correlationId?: string;
  /** 4-08, only while Find it is on: the messages the reply points to (src/chat/findIt.ts reads it). */
  findIt?: { messages?: unknown[] } | null;
};

export async function postGochaAiChat(
  message: string,
  history: GochaAiHistoryItem[] = [],
): Promise<GochaAiChatResponse> {
  return apiRequest<GochaAiChatResponse>(API_PATHS.gochaAiChat, {
    method: 'POST',
    body: JSON.stringify({ message, history }),
  });
}

export type ProfileCardType = 'professional' | 'match' | 'custom';
export type ProfileCardVisibility = 'public' | 'request' | 'private';
export type ProfileCardAccessStatus = 'pending' | 'approved' | 'declined';

export type ProfileCardBody = {
  company?: string;
  role?: string;
  location?: string;
  about?: string;
  skills?: string;
  website?: string;
  lookingFor?: string;
  interests?: string;
  details?: string;
};

export type ProfileCardSummary = {
  id: number;
  type: ProfileCardType;
  title: string;
  slug?: string | null;
  visibility: ProfileCardVisibility;
  canView: boolean;
  accessStatus: ProfileCardAccessStatus | null;
  photoUrl: string | null;
  headline: string | null;
};

export type ProfileCardRecord = ProfileCardSummary & {
  body: ProfileCardBody;
  pendingRequestCount?: number;
  owner?: {
    id: number;
    displayName: string;
    username: string | null;
  };
};

export type ProfileCardAccessRecord = {
  id: number;
  status: ProfileCardAccessStatus;
  requestedAt: string | null;
  decidedAt: string | null;
  cardId: number;
  cardTitle: string | null;
  cardType: ProfileCardType | null;
  viewer: {
    id: number;
    displayName: string;
    username: string | null;
    avatarUrl: string | null;
  } | null;
};

export type ProfileCardOwnerSummary = {
  id: number;
  displayName: string;
  username: string | null;
  avatarUrl: string | null;
};

export type PublicProfileCardRecord = {
  id: number;
  type: ProfileCardType;
  title: string;
  slug: string;
  headline: string | null;
  photoUrl: string | null;
  body: ProfileCardBody;
  owner: ProfileCardOwnerSummary;
  viewerIsOwner: boolean;
};

export type ProfileCardWriteInput = {
  type: ProfileCardType;
  title?: string;
  slug?: string;
  headline?: string;
  visibility?: ProfileCardVisibility;
  body?: ProfileCardBody;
};

export async function fetchPublicProfileCard(slug: string): Promise<PublicProfileCardRecord> {
  const payload = await apiRequest<{ card: PublicProfileCardRecord }>(
    API_PATHS.publicProfileCard(slug),
  );
  return payload.card;
}

export async function fetchMyProfileCards(): Promise<ProfileCardRecord[]> {
  const payload = await apiRequest<{ cards: ProfileCardRecord[] }>(API_PATHS.profileCards);
  return payload.cards;
}

export async function fetchUserProfileCards(userId: number): Promise<{
  owner: ProfileCardOwnerSummary;
  cards: ProfileCardSummary[];
}> {
  return apiRequest(API_PATHS.userProfileCards(userId));
}

export async function createProfileCard(input: ProfileCardWriteInput): Promise<ProfileCardRecord> {
  const payload = await apiRequest<{ card: ProfileCardRecord }>(API_PATHS.profileCards, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.card;
}

export async function fetchProfileCard(cardId: number): Promise<ProfileCardRecord> {
  const payload = await apiRequest<{ card: ProfileCardRecord }>(`${API_PATHS.profileCards}/${cardId}`);
  return payload.card;
}

export async function updateProfileCard(
  cardId: number,
  input: Partial<ProfileCardWriteInput>,
): Promise<ProfileCardRecord> {
  const payload = await apiRequest<{ card: ProfileCardRecord }>(`${API_PATHS.profileCards}/${cardId}`, {
    method: 'PUT',
    body: JSON.stringify(input),
  });
  return payload.card;
}

export async function deleteProfileCard(cardId: number): Promise<void> {
  await apiRequest(`${API_PATHS.profileCards}/${cardId}`, { method: 'DELETE' });
}

export async function uploadProfileCardPhoto(
  cardId: number,
  file: Blob,
  filename = 'photo.jpg',
): Promise<ProfileCardRecord> {
  const form = new FormData();
  form.append('photo', file, filename);
  const payload = await apiRequest<{ card: ProfileCardRecord }>(
    `${API_PATHS.profileCards}/${cardId}/photo`,
    { method: 'POST', body: form },
  );
  return payload.card;
}

export async function requestProfileCardAccess(cardId: number): Promise<ProfileCardSummary> {
  const payload = await apiRequest<{ card: ProfileCardSummary }>(
    `${API_PATHS.profileCards}/${cardId}/request`,
    { method: 'POST' },
  );
  return payload.card;
}

export async function grantProfileCardAccess(
  cardId: number,
  userId: number,
): Promise<ProfileCardAccessRecord> {
  const payload = await apiRequest<{ access: ProfileCardAccessRecord }>(
    `${API_PATHS.profileCards}/${cardId}/grant`,
    { method: 'POST', body: JSON.stringify({ userId }) },
  );
  return payload.access;
}

export async function fetchProfileCardRequests(): Promise<ProfileCardAccessRecord[]> {
  const payload = await apiRequest<{ requests: ProfileCardAccessRecord[] }>(
    `${API_PATHS.profileCards}/requests`,
  );
  return payload.requests;
}

export async function approveProfileCardAccess(accessId: number): Promise<ProfileCardAccessRecord> {
  const payload = await apiRequest<{ access: ProfileCardAccessRecord }>(
    `${API_PATHS.profileCards}/accesses/${accessId}/approve`,
    { method: 'POST' },
  );
  return payload.access;
}

export async function declineProfileCardAccess(accessId: number): Promise<ProfileCardAccessRecord> {
  const payload = await apiRequest<{ access: ProfileCardAccessRecord }>(
    `${API_PATHS.profileCards}/accesses/${accessId}/decline`,
    { method: 'POST' },
  );
  return payload.access;
}

export type StatusItemRecord = {
  id: number;
  userId: number;
  type: 'text' | 'image' | 'video' | string;
  text: string | null;
  mediaUrl: string | null;
  backgroundColor: string;
  durationMs: number;
  createdAt: string | null;
  expiresAt: string | null;
  viewed: boolean;
  viewCount?: number;
};

export type StatusAuthorRecord = {
  userId: number;
  displayName: string;
  avatarUrl: string | null;
  itemCount: number;
  unseenCount: number;
  latestAt: string | null;
  items: StatusItemRecord[];
};

export type StatusFeed = {
  mine: StatusAuthorRecord;
  recent: StatusAuthorRecord[];
};

export type StatusViewerRecord = {
  userId: number;
  displayName: string;
  avatarUrl: string | null;
  viewedAt: string | null;
};

export async function fetchStatusFeed(): Promise<StatusFeed> {
  return apiRequest<StatusFeed>(API_PATHS.statuses);
}

export async function fetchUserStatuses(userId: number): Promise<{
  userId: number;
  displayName: string;
  avatarUrl: string | null;
  items: StatusItemRecord[];
}> {
  return apiRequest(`${API_PATHS.statuses}/users/${userId}`);
}

export async function createTextStatus(text: string, backgroundColor?: string): Promise<StatusItemRecord> {
  const payload = await apiRequest<{ item: StatusItemRecord }>(API_PATHS.statuses, {
    method: 'POST',
    body: JSON.stringify({ text, backgroundColor }),
  });
  return payload.item;
}

export async function createMediaStatus(input: {
  file: Blob;
  filename: string;
  type: 'image' | 'video';
  text?: string;
  durationMs?: number;
}): Promise<StatusItemRecord> {
  const form = new FormData();
  form.append('type', input.type);
  form.append('media', input.file, input.filename);
  if (input.text) {
    form.append('text', input.text);
  }
  if (input.durationMs) {
    form.append('durationMs', String(input.durationMs));
  }
  const payload = await apiRequest<{ item: StatusItemRecord }>(`${API_PATHS.statuses}/media`, {
    method: 'POST',
    body: form,
  });
  return payload.item;
}

export async function markStatusViewed(statusId: number): Promise<void> {
  await apiRequest(`${API_PATHS.statuses}/${statusId}/view`, { method: 'POST' });
}

export async function fetchStatusViewers(statusId: number): Promise<StatusViewerRecord[]> {
  const payload = await apiRequest<{ viewers: StatusViewerRecord[] }>(
    `${API_PATHS.statuses}/${statusId}/viewers`,
  );
  return payload.viewers;
}

export async function updateStatus(
  statusId: number,
  input: { text?: string; backgroundColor?: string; type?: 'text' | 'image' | 'video' },
): Promise<StatusItemRecord> {
  const payload = await apiRequest<{ item: StatusItemRecord }>(`${API_PATHS.statuses}/${statusId}`, {
    method: 'PATCH',
    body: JSON.stringify(input),
  });
  return payload.item;
}

export async function updateStatusMedia(
  statusId: number,
  input: {
    file: Blob;
    filename: string;
    type: 'image' | 'video';
    text?: string;
    durationMs?: number;
  },
): Promise<StatusItemRecord> {
  const form = new FormData();
  form.append('type', input.type);
  form.append('media', input.file, input.filename);
  if (input.text) {
    form.append('text', input.text);
  }
  if (input.durationMs) {
    form.append('durationMs', String(input.durationMs));
  }
  const payload = await apiRequest<{ item: StatusItemRecord }>(`${API_PATHS.statuses}/${statusId}`, {
    method: 'POST',
    body: form,
  });
  return payload.item;
}

export async function deleteStatus(statusId: number): Promise<void> {
  await apiRequest(`${API_PATHS.statuses}/${statusId}`, { method: 'DELETE' });
}

/** Privacy and notification settings saved on the server (1A-11). */
export type AccountSettings = {
  privacy: {
    readReceipts: boolean;
    discoverable: boolean;
  };
  notifications: {
    messages: boolean;
    previews: boolean;
    sound: boolean;
  };
};

export type AccountSettingsPatch = {
  privacy?: Partial<AccountSettings['privacy']>;
  notifications?: Partial<AccountSettings['notifications']>;
};

export async function fetchAccountSettings(): Promise<AccountSettings> {
  const payload = await apiRequest<{ settings: AccountSettings }>(API_PATHS.meSettings);
  return payload.settings;
}

/** Sends only the settings that changed; the reply is the full saved state. */
export async function updateAccountSettings(patch: AccountSettingsPatch): Promise<AccountSettings> {
  const payload = await apiRequest<{ settings: AccountSettings }>(API_PATHS.meSettings, {
    method: 'PUT',
    body: JSON.stringify(patch),
  });
  return payload.settings;
}
