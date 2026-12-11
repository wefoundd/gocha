import type { CallHistoryPage } from './callApi';
import { isLiveState, type CallKind, type CallRecord } from './types';

/**
 * The Calls tab: one row per call from `GET /api/calls` (cursor paged, newest
 * first) and the paging state. Pure, so the rules are tested without React
 * (__tests__/callHistory.test.ts).
 */

export type CallHistoryRow = {
  id: number;
  conversationId: number;
  kind: CallKind;
  direction: 'outgoing' | 'incoming';
  /** An incoming call this user never answered (drawn in red). */
  missed: boolean;
  isGroup: boolean;
  /** Chat name, or the other person's name; empty when neither is known. */
  title: string;
  startedAtMs: number | null;
  /** Only for a call this user took part in. */
  durationSec: number | null;
};

/** What the chat list knows about the conversation, when it has it. */
export type HistoryChat = { name: string; isGroup: boolean } | null;

const TOOK_PART: readonly string[] = ['accepted', 'left'];

export function toHistoryRow(call: CallRecord, viewerId: number, chat: HistoryChat): CallHistoryRow {
  const others = call.participants.filter((row) => row.userId !== viewerId);
  const isGroup = chat?.isGroup ?? others.length > 1;
  const tookPart = call.myState !== null && TOOK_PART.includes(call.myState);
  const missed =
    !call.isOutgoing &&
    (call.myState === 'missed' || (call.myState === 'ringing' && !isLiveState(call.state)));
  const started = call.startedAt ? Date.parse(call.startedAt) : NaN;
  return {
    id: call.id,
    conversationId: call.conversationId,
    kind: call.kind,
    direction: call.isOutgoing ? 'outgoing' : 'incoming',
    missed,
    isGroup,
    title: chat?.name || (isGroup ? '' : (others[0]?.name ?? '')),
    startedAtMs: Number.isFinite(started) ? started : null,
    durationSec: tookPart && call.answeredAt !== null ? call.durationSec : null,
  };
}

export type CallHistoryStatus = 'idle' | 'loading' | 'loadingMore' | 'ready' | 'error';

export type CallHistoryState = {
  calls: CallRecord[];
  nextCursor: string | null;
  status: CallHistoryStatus;
  /** The request whose answer is awaited; older answers are dropped. */
  requestId: number;
};

export const initialHistory: CallHistoryState = { calls: [], nextCursor: null, status: 'idle', requestId: 0 };

export type CallHistoryAction =
  | { type: 'request'; mode: 'refresh' | 'more'; requestId: number }
  | { type: 'loaded'; mode: 'refresh' | 'more'; requestId: number; page: CallHistoryPage }
  | { type: 'failed'; requestId: number };

/** A next page exists and nothing is loading. */
export function canLoadMore(state: CallHistoryState): boolean {
  return state.status === 'ready' && state.nextCursor !== null;
}

export function historyReducer(state: CallHistoryState, action: CallHistoryAction): CallHistoryState {
  switch (action.type) {
    case 'request':
      if (action.mode === 'more' && !canLoadMore(state)) return state;
      return {
        ...state,
        status: action.mode === 'more' ? 'loadingMore' : 'loading',
        requestId: action.requestId,
      };
    case 'loaded': {
      if (action.requestId !== state.requestId) return state;
      const base = action.mode === 'more' ? state.calls : [];
      const seen = new Set(base.map((call) => call.id));
      const added = action.page.calls.filter((call) => !seen.has(call.id) && seen.add(call.id));
      return {
        calls: [...base, ...added].sort((a, b) => b.id - a.id),
        nextCursor: action.page.nextCursor,
        status: 'ready',
        requestId: state.requestId,
      };
    }
    case 'failed':
      if (action.requestId !== state.requestId) return state;
      // A failed next page keeps what is shown; a failed first load shows the error.
      return { ...state, status: state.calls.length > 0 ? 'ready' : 'error' };
    default:
      return state;
  }
}
