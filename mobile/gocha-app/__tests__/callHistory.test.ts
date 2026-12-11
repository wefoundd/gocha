import { CALL_PATHS, createCallApi, parseHistoryPage } from '../src/calls/callApi';
import {
  canLoadMore,
  historyReducer,
  initialHistory,
  toHistoryRow,
  type CallHistoryState,
} from '../src/calls/callHistory';
import { parseCallRecord, type CallRecord } from '../src/calls/types';

/** The Calls tab (1B-08): mapping a call to a history row, and cursor paging. */

const ME = 1;

function call(fields: Partial<Record<string, unknown>> = {}): CallRecord {
  return parseCallRecord({
    id: 10,
    conversationId: 5,
    kind: 'audio',
    state: 'ended',
    endReason: 'hangup',
    initiatorUserId: 2,
    isOutgoing: false,
    startedAt: '2026-12-11T10:00:00Z',
    answeredAt: '2026-12-11T10:00:04Z',
    endedAt: '2026-12-11T10:02:18Z',
    durationSec: 134,
    myState: 'left',
    participants: [
      { userId: ME, name: 'Me', state: 'left' },
      { userId: 2, name: 'Sam', state: 'left' },
    ],
    ...fields,
  })!;
}

describe('history rows', () => {
  test('an answered incoming call: direction, time and duration; the other person names a 1:1 row', () => {
    expect(toHistoryRow(call(), ME, null)).toEqual({
      id: 10,
      conversationId: 5,
      kind: 'audio',
      direction: 'incoming',
      missed: false,
      isGroup: false,
      title: 'Sam',
      startedAtMs: Date.parse('2026-12-11T10:00:00Z'),
      durationSec: 134,
    });
  });

  test('missed: an incoming call never answered here (missed, or still marked ringing once over)', () => {
    const missed = call({ state: 'missed', endReason: 'timeout', answeredAt: null, durationSec: null, myState: 'missed' });
    expect(toHistoryRow(missed, ME, null)).toMatchObject({ missed: true, durationSec: null });
    const cancelled = call({ state: 'cancelled', answeredAt: null, durationSec: null, myState: 'ringing' });
    expect(toHistoryRow(cancelled, ME, null).missed).toBe(true);
    // Still ringing now is not missed (yet).
    expect(toHistoryRow(call({ state: 'ringing', answeredAt: null, myState: 'ringing' }), ME, null).missed).toBe(false);
  });

  test('declined here, or an outgoing call nobody answered, is not red', () => {
    expect(toHistoryRow(call({ myState: 'declined', state: 'declined', answeredAt: null }), ME, null).missed).toBe(false);
    const unanswered = call({
      isOutgoing: true,
      initiatorUserId: ME,
      state: 'missed',
      answeredAt: null,
      durationSec: null,
      myState: 'left',
    });
    expect(toHistoryRow(unanswered, ME, null)).toMatchObject({ direction: 'outgoing', missed: false, durationSec: null });
  });

  test('a group call others answered but this user missed shows no duration', () => {
    const group = call({
      kind: 'video',
      myState: 'missed',
      participants: [
        { userId: ME, name: 'Me', state: 'missed' },
        { userId: 2, name: 'Sam', state: 'left' },
        { userId: 3, name: 'Kim', state: 'left' },
      ],
    });
    expect(toHistoryRow(group, ME, null)).toMatchObject({ isGroup: true, title: '', missed: true, durationSec: null, kind: 'video' });
    // The chat list names it and says it is a group.
    expect(toHistoryRow(group, ME, { name: 'Neighbours', isGroup: true })).toMatchObject({ isGroup: true, title: 'Neighbours' });
  });

  test('the chat list decides group vs 1:1 when it knows the chat', () => {
    const twoPeople = call();
    expect(toHistoryRow(twoPeople, ME, { name: 'Weekend', isGroup: true }).isGroup).toBe(true);
    expect(toHistoryRow(call({ startedAt: null }), ME, { name: 'Sam S.', isGroup: false })).toMatchObject({
      title: 'Sam S.',
      startedAtMs: null,
    });
  });
});

describe('history paging', () => {
  const page = (ids: number[], nextCursor: string | null) => ({ calls: ids.map((id) => call({ id })), nextCursor });
  const ids = (state: CallHistoryState) => state.calls.map((c) => c.id);

  test('refresh, then next pages by cursor, merged newest first without duplicates', () => {
    let state = historyReducer(initialHistory, { type: 'request', mode: 'refresh', requestId: 1 });
    expect(state.status).toBe('loading');
    state = historyReducer(state, { type: 'loaded', mode: 'refresh', requestId: 1, page: page([30, 29, 28], 'c1') });
    expect(ids(state)).toEqual([30, 29, 28]);
    expect(canLoadMore(state)).toBe(true);

    state = historyReducer(state, { type: 'request', mode: 'more', requestId: 2 });
    expect(state.status).toBe('loadingMore');
    // A second "more" while one is loading does nothing.
    expect(historyReducer(state, { type: 'request', mode: 'more', requestId: 3 })).toBe(state);
    // A call that moved onto the next page is not shown twice.
    state = historyReducer(state, { type: 'loaded', mode: 'more', requestId: 2, page: page([28, 27, 26], null) });
    expect(ids(state)).toEqual([30, 29, 28, 27, 26]);
    expect(canLoadMore(state)).toBe(false);
    expect(historyReducer(state, { type: 'request', mode: 'more', requestId: 4 })).toBe(state);
  });

  test('a refresh replaces the list and drops a late next page', () => {
    let state = historyReducer(initialHistory, { type: 'request', mode: 'refresh', requestId: 1 });
    state = historyReducer(state, { type: 'loaded', mode: 'refresh', requestId: 1, page: page([5, 4], 'c') });
    state = historyReducer(state, { type: 'request', mode: 'more', requestId: 2 });
    state = historyReducer(state, { type: 'request', mode: 'refresh', requestId: 3 });
    const late = historyReducer(state, { type: 'loaded', mode: 'more', requestId: 2, page: page([3, 2], null) });
    expect(late).toBe(state);
    state = historyReducer(state, { type: 'loaded', mode: 'refresh', requestId: 3, page: page([6, 5, 4], 'c2') });
    expect(ids(state)).toEqual([6, 5, 4]);
    expect(state.nextCursor).toBe('c2');
  });

  test('a failed first load shows the error; a failed next page keeps the list and can be tried again', () => {
    let state = historyReducer(initialHistory, { type: 'request', mode: 'refresh', requestId: 1 });
    expect(historyReducer(state, { type: 'failed', requestId: 1 }).status).toBe('error');

    state = historyReducer(state, { type: 'loaded', mode: 'refresh', requestId: 1, page: page([9], 'c') });
    state = historyReducer(state, { type: 'request', mode: 'more', requestId: 2 });
    state = historyReducer(state, { type: 'failed', requestId: 2 });
    expect(state).toMatchObject({ status: 'ready', nextCursor: 'c' });
    expect(ids(state)).toEqual([9]);
    expect(canLoadMore(state)).toBe(true);
  });

  test('the page parser: a next cursor only with hasMore, bad rows dropped', () => {
    expect(
      parseHistoryPage({
        calls: [call({ id: 3 }), { id: 'x' }, null],
        paging: { limit: 30, hasMore: true, nextCursor: 'eyJpZCI6M30' },
      }),
    ).toEqual({ calls: [call({ id: 3 })], nextCursor: 'eyJpZCI6M30' });
    expect(parseHistoryPage({ calls: [], paging: { hasMore: false, nextCursor: 'stale' } }).nextCursor).toBeNull();
    expect(parseHistoryPage(null)).toEqual({ calls: [], nextCursor: null });
  });

  test('requests: the cursor is sent encoded, the open chat asks for its live call', async () => {
    const request = jest.fn(async (_path: string, _options?: RequestInit): Promise<unknown> => ({ calls: [], paging: {} }));
    const api = createCallApi(request as never);
    await api.history(null);
    await api.history('a+b/c');
    request.mockResolvedValueOnce({ call: null });
    expect(await api.active(9)).toBeNull();
    expect(request.mock.calls.map(([path]) => path)).toEqual([
      CALL_PATHS.list(30),
      '/api/calls?limit=30&cursor=a%2Bb%2Fc',
      '/api/conversations/9/calls/active',
    ]);
  });
});
