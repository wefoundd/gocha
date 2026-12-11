import { ApiError, apiRequest } from '../api/client';
import { deviceIdHeaders } from '../push/deviceId';
import {
  CALL_E2EE_HEADER,
  parseCallJoin,
  parseCallRecord,
  type CallJoin,
  type CallKind,
  type CallRecord,
} from './types';

/**
 * Call signalling over the REST API (docs/design/calls-backend.md, section 5).
 *
 * Every request carries `X-Gocha-Device-Id`: the server uses it to tell this
 * device from the user's others ("answered elsewhere"). Without it a web
 * cookie session counts as one device and a native token id changes on
 * rotation, so it is always sent (and simply left out if storage failed).
 *
 * Every request also carries `X-Gocha-Call-E2EE: 1`: this build can join an
 * end-to-end encrypted call. While the server has encryption on, a build that
 * does not send it is refused (`426 CALL_UPDATE_REQUIRED`) instead of getting a
 * join token (calls-backend.md, section 12).
 *
 * None of these can sign anyone out: errors are thrown to the call engine,
 * which turns them into call outcomes (session rule).
 */

export type RequestFn = <T>(path: string, options?: RequestInit) => Promise<T>;

export type CallActionResult = { call: CallRecord; join: CallJoin | null };

export type CallApi = {
  start(conversationId: number, kind: CallKind): Promise<CallActionResult>;
  accept(callId: number): Promise<CallActionResult>;
  decline(callId: number): Promise<CallRecord | null>;
  cancel(callId: number): Promise<CallRecord | null>;
  leave(callId: number): Promise<CallRecord | null>;
  token(callId: number): Promise<CallActionResult>;
  get(callId: number): Promise<CallRecord | null>;
  /** The newest calls this user was rung for or took part in. */
  recent(limit: number): Promise<CallRecord[]>;
  /** One page of call history, newest first (`GET /api/calls`). */
  history(cursor: string | null, limit?: number): Promise<CallHistoryPage>;
  /** The live call in a conversation, if any (`GET /conversations/{id}/calls/active`). */
  active(conversationId: number): Promise<CallRecord | null>;
};

export type CallHistoryPage = { calls: CallRecord[]; nextCursor: string | null };

export const CALL_HISTORY_PAGE = 30;

export const CALL_PATHS = {
  start: (conversationId: number) => `/api/conversations/${conversationId}/calls`,
  call: (callId: number) => `/api/calls/${callId}`,
  action: (callId: number, action: 'accept' | 'decline' | 'cancel' | 'leave' | 'token') =>
    `/api/calls/${callId}/${action}`,
  list: (limit: number, cursor?: string | null) =>
    `/api/calls?limit=${limit}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`,
  active: (conversationId: number) => `/api/conversations/${conversationId}/calls/active`,
};

/**
 * Requests go out with whichever device token is active when they are sent.
 * This pins them to the engine's account
 * (the account id, so a silent token rotation does not matter): once the user
 * switches account, a late cancel, leave or token refresh from the old engine
 * is refused locally (`ACCOUNT_CHANGED`) instead of acting as the new account.
 * The server's ring timeout and reconnect grace then end the old call.
 */
export function accountBoundRequest(
  userId: number,
  getActiveAccountId: () => number | null,
  request: RequestFn = apiRequest,
): RequestFn {
  return <T>(path: string, options?: RequestInit) => {
    // Null: no saved account recorded (web cookie session); nothing to compare.
    const active = getActiveAccountId();
    if (active !== null && active !== userId) {
      return Promise.reject(
        new ApiError({ code: 'ACCOUNT_CHANGED', message: 'The account changed during the call.' }, 0),
      );
    }
    return request<T>(path, options);
  };
}

function asResult(payload: unknown): CallActionResult {
  const body = (payload ?? {}) as Record<string, unknown>;
  const call = parseCallRecord(body.call);
  if (!call) {
    throw new ApiError({ code: 'CALL_BAD_RESPONSE', message: 'Unexpected call response.' }, 0);
  }
  return { call, join: parseCallJoin(body.join) };
}

function asCall(payload: unknown): CallRecord | null {
  return parseCallRecord(((payload ?? {}) as Record<string, unknown>).call);
}

/** The headers of every call request. */
export function callHeaders(): Record<string, string> {
  return { ...deviceIdHeaders(), [CALL_E2EE_HEADER]: '1' };
}

export function createCallApi(request: RequestFn = apiRequest): CallApi {
  const post = <T>(path: string, body?: Record<string, unknown>) =>
    request<T>(path, {
      method: 'POST',
      headers: callHeaders(),
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
  const get = <T>(path: string) => request<T>(path, { headers: callHeaders() });

  return {
    start: async (conversationId, kind) => asResult(await post(CALL_PATHS.start(conversationId), { kind })),
    accept: async (callId) => asResult(await post(CALL_PATHS.action(callId, 'accept'))),
    decline: async (callId) => asCall(await post(CALL_PATHS.action(callId, 'decline'))),
    cancel: async (callId) => asCall(await post(CALL_PATHS.action(callId, 'cancel'))),
    leave: async (callId) => asCall(await post(CALL_PATHS.action(callId, 'leave'))),
    token: async (callId) => asResult(await post(CALL_PATHS.action(callId, 'token'))),
    get: async (callId) => asCall(await get(CALL_PATHS.call(callId))),
    recent: async (limit) => {
      const payload = (await get<{ calls?: unknown[] }>(CALL_PATHS.list(limit))) ?? {};
      return Array.isArray(payload.calls)
        ? payload.calls.map(parseCallRecord).filter((call): call is CallRecord => call !== null)
        : [];
    },
    history: async (cursor, limit = CALL_HISTORY_PAGE) =>
      parseHistoryPage(await get<unknown>(CALL_PATHS.list(limit, cursor))),
    active: async (conversationId) => asCall(await get(CALL_PATHS.active(conversationId))),
  };
}

/** `{calls, paging: {hasMore, nextCursor}}`; rows that do not parse are dropped. */
export function parseHistoryPage(payload: unknown): CallHistoryPage {
  const body = (payload ?? {}) as { calls?: unknown; paging?: { hasMore?: unknown; nextCursor?: unknown } };
  const calls = Array.isArray(body.calls)
    ? body.calls.map(parseCallRecord).filter((call): call is CallRecord => call !== null)
    : [];
  const next = body.paging?.nextCursor;
  return {
    calls,
    nextCursor: body.paging?.hasMore === true && typeof next === 'string' && next !== '' ? next : null,
  };
}

/** The parts of a refused call request the engine decides on. */
export type CallError = {
  code: string;
  status: number;
  callId: number | null;
  conversationId: number | null;
  state: string | null;
  endReason: string | null;
};

/** Null for anything that is not an API answer (network down, a bug). */
export function readCallError(error: unknown): CallError | null {
  if (!(error instanceof ApiError) || error.status === 0) {
    return null;
  }
  const body = error.body;
  return {
    code: body.code,
    status: error.status,
    callId: typeof body.callId === 'number' ? body.callId : null,
    conversationId: typeof body.conversationId === 'number' ? body.conversationId : null,
    state: typeof body.state === 'string' ? body.state : null,
    endReason: typeof body.endReason === 'string' ? body.endReason : null,
  };
}
