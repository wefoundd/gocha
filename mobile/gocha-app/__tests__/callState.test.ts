import {
  callReducer,
  initialCallState,
  type CallAction,
  type CallStoreState,
  type CallViewer,
} from '../src/calls/callState';
import { parseCallEvent, parseCallJoin, parseCallRecord, type CallRecord } from '../src/calls/types';

/**
 * The client call state (1B-05): socket events and polls arrive late, twice
 * or out of order, and the room can finish connecting after the call ended.
 * A call must never ring again or reopen once it is over on this device.
 */

const ME: CallViewer = { userId: 1, deviceId: 'device-aaaa-1111' };
const PEER = 2;

function run(actions: CallAction[], from: CallStoreState = initialCallState): CallStoreState {
  return actions.reduce(callReducer, from);
}

function event(name: string, fields: Record<string, unknown>) {
  const parsed = parseCallEvent(name, {
    callId: 10,
    conversationId: 5,
    kind: 'audio',
    initiatorUserId: PEER,
    at: '2026-12-11T10:00:00Z',
    ...fields,
  });
  if (!parsed) throw new Error(`bad event ${name}`);
  return parsed;
}

function record(fields: Partial<CallRecord> & { participants?: unknown[] }): CallRecord {
  const parsed = parseCallRecord({
    id: 10,
    conversationId: 5,
    kind: 'audio',
    state: 'ringing',
    endReason: null,
    initiatorUserId: ME.userId,
    isOutgoing: true,
    answeredAt: null,
    durationSec: null,
    myState: 'accepted',
    participants: [
      { userId: ME.userId, name: 'Me', state: 'accepted' },
      { userId: PEER, name: 'Sam', state: 'ringing' },
    ],
    ...fields,
  });
  if (!parsed) throw new Error('bad record');
  return parsed;
}

const ringingIn: CallAction = { type: 'incoming', key: 1, event: event('call.ringing', { state: 'ringing' }), peerName: 'Sam' };
const ev = (name: string, fields: Record<string, unknown>): CallAction => ({
  type: 'event',
  event: event(name, fields),
  viewer: ME,
  nowMs: 1000,
});

describe('incoming call', () => {
  test('rings, and a late duplicate ringing changes nothing', () => {
    const state = run([ringingIn, ringingIn]);
    expect(state.session).toMatchObject({ callId: 10, direction: 'incoming', phase: 'ringing', peerName: 'Sam' });
  });

  test('my own call ringing on my other device is not an incoming call', () => {
    const own = event('call.ringing', { state: 'ringing', initiatorUserId: ME.userId });
    // The engine filters by initiator; the reducer still refuses a non-ringing state.
    const state = run([{ type: 'incoming', key: 1, event: { ...own, state: 'active' }, peerName: null }]);
    expect(state.session).toBeNull();
  });

  test('a cancelled call never rings again from a late event or poll', () => {
    let state = run([ringingIn, ev('call.cancelled', { state: 'cancelled', byUserId: PEER })]);
    expect(state.session).toMatchObject({ phase: 'ended', outcome: 'missed' });
    state = run([{ type: 'clear', key: 1 }], state);
    expect(state.session).toBeNull();
    // The ringing event shows up late (or a poll still lists it as ringing).
    state = run(
      [
        { type: 'incoming', key: 2, event: event('call.ringing', { state: 'ringing' }), peerName: null },
        {
          type: 'incomingRecord',
          key: 3,
          call: record({ isOutgoing: false, initiatorUserId: PEER, myState: 'ringing' }),
          peerName: null,
        },
      ],
      state,
    );
    expect(state.session).toBeNull();
  });

  test('answered on my other device: stops ringing here', () => {
    const state = run([
      ringingIn,
      ev('call.accepted', { state: 'active', byUserId: ME.userId, deviceId: 'device-other-2222' }),
    ]);
    expect(state.session).toMatchObject({ phase: 'ended', outcome: 'answeredElsewhere' });
    expect(state.finished).toContain(10);
  });

  test('my own accept echo from this device keeps the call', () => {
    const state = run([
      ringingIn,
      { type: 'acceptRequested' },
      ev('call.accepted', { state: 'active', byUserId: ME.userId, deviceId: ME.deviceId }),
    ]);
    expect(state.session).toMatchObject({ phase: 'accepting', serverState: 'active' });
  });

  test('a poll that shows another device answered also stops ringing', () => {
    const state = run([
      ringingIn,
      {
        type: 'snapshot',
        call: record({ state: 'active', isOutgoing: false, initiatorUserId: PEER, myState: 'accepted' }),
        viewer: ME,
        nowMs: 1000,
      },
    ]);
    expect(state.session).toMatchObject({ phase: 'ended', outcome: 'answeredElsewhere' });
  });

  test('declined on my other device', () => {
    const state = run([ringingIn, ev('call.declined', { state: 'declined', byUserId: ME.userId })]);
    expect(state.session?.phase).toBe('ended');
  });

  test('accept response puts this device in the call', () => {
    const state = run([
      ringingIn,
      { type: 'acceptRequested' },
      {
        type: 'snapshot',
        call: record({ state: 'active', isOutgoing: false, initiatorUserId: PEER, myState: 'accepted' }),
        viewer: ME,
        nowMs: 5000,
      },
    ]);
    expect(state.session).toMatchObject({ phase: 'joined', answeredAtMs: 5000, serverState: 'active' });
  });

  test('a second call while one rings is not shown', () => {
    const other = event('call.ringing', { state: 'ringing', callId: 11 });
    const state = run([ringingIn, { type: 'incoming', key: 2, event: other, peerName: null }]);
    expect(state.session?.callId).toBe(10);
  });
});

describe('outgoing call', () => {
  const start: CallAction = { type: 'startRequested', key: 1, conversationId: 5, kind: 'video', peerName: 'Sam' };
  const started: CallAction = { type: 'snapshot', call: record({}), viewer: ME, nowMs: 0 };

  test('start, ring, answered', () => {
    let state = run([start]);
    expect(state.session).toMatchObject({ phase: 'starting', callId: null, direction: 'outgoing' });
    expect(state.controls).toMatchObject({ cameraOn: true, speakerOn: true });
    state = run([started], state);
    expect(state.session).toMatchObject({ phase: 'ringing', callId: 10 });
    state = run([ev('call.accepted', { state: 'active', byUserId: PEER })], state);
    expect(state.session).toMatchObject({ phase: 'joined', answeredAtMs: 1000 });
  });

  test('events out of order: ended before accepted, then a stale ringing poll', () => {
    const state = run([
      start,
      started,
      ev('call.ended', { state: 'ended', byUserId: PEER, durationSec: 3 }),
      ev('call.accepted', { state: 'active', byUserId: PEER }),
      { type: 'snapshot', call: record({ state: 'ringing' }), viewer: ME, nowMs: 2000 },
    ]);
    expect(state.session).toMatchObject({ phase: 'ended', outcome: 'ended', serverState: 'ended' });
  });

  test('a ringing event after accepted does not move the call back', () => {
    const state = run([
      start,
      started,
      ev('call.accepted', { state: 'active', byUserId: PEER }),
      ev('call.ringing', { state: 'ringing', initiatorUserId: ME.userId }),
    ]);
    expect(state.session).toMatchObject({ phase: 'joined', serverState: 'active' });
  });

  test('the other side declines, does not answer, or is busy', () => {
    expect(run([start, started, ev('call.declined', { state: 'declined', byUserId: PEER })]).session?.outcome).toBe(
      'declined',
    );
    expect(run([start, started, ev('call.missed', { state: 'missed', endReason: 'timeout' })]).session?.outcome).toBe(
      'noAnswer',
    );
    const busy = run([start, { type: 'snapshot', call: record({ state: 'missed', endReason: 'busy' }), viewer: ME, nowMs: 0 }]);
    expect(busy.session?.outcome).toBe('busy');
  });

  test('a snapshot for another conversation is not adopted', () => {
    const state = run([start, { type: 'snapshot', call: record({ conversationId: 99 }), viewer: ME, nowMs: 0 }]);
    expect(state.session).toMatchObject({ phase: 'starting', callId: null });
  });

  test('CALL_IN_PROGRESS: the start becomes an answer of the existing call', () => {
    const state = run([start, { type: 'adoptExisting', key: 1, callId: 42 }]);
    expect(state.session).toMatchObject({ callId: 42, direction: 'incoming', phase: 'accepting' });
  });

  test('cannot start a second call while one is live', () => {
    const state = run([start, started, { ...start, key: 2, conversationId: 6 } as CallAction]);
    expect(state.session).toMatchObject({ key: 1, conversationId: 5 });
  });
});

describe('media', () => {
  test('ended while connecting: a late "connected" does not reopen the call', () => {
    const state = run([
      ringingIn,
      { type: 'acceptRequested' },
      { type: 'media', status: 'connecting' },
      ev('call.ended', { state: 'ended', byUserId: PEER }),
      { type: 'media', status: 'connected', nowMs: 9000 },
    ]);
    expect(state.session).toMatchObject({ phase: 'ended', media: 'idle' });
  });

  test('connected while accepting means joined', () => {
    const state = run([ringingIn, { type: 'acceptRequested' }, { type: 'media', status: 'connected', nowMs: 7000 }]);
    expect(state.session).toMatchObject({ phase: 'joined', answeredAtMs: 7000 });
  });

  test('a network failure on accept rings again', () => {
    const state = run([ringingIn, { type: 'acceptRequested' }, { type: 'acceptRejected' }]);
    expect(state.session?.phase).toBe('ringing');
  });
});

test('clear only removes the session it was scheduled for', () => {
  let state = run([ringingIn, { type: 'end', outcome: 'ended' }]);
  state = run([{ type: 'clear', key: 99 }], state);
  expect(state.session).not.toBeNull();
  state = run([{ type: 'clear', key: 1 }], state);
  expect(state.session).toBeNull();
});

describe('parsers', () => {
  test('a join without token (null provider) is no join; e2ee is kept for the seam', () => {
    expect(parseCallJoin({ provider: 'null', url: null, token: null, room: null, e2ee: null })).toBeNull();
    expect(parseCallJoin({ url: 'wss://x', token: 't', room: 'r', e2ee: { key: 'k', keyIndex: 0 } })).toEqual({
      url: 'wss://x',
      token: 't',
      room: 'r',
      e2ee: { key: 'k', keyIndex: 0 },
    });
  });

  test('unknown events and events without ids are dropped', () => {
    expect(parseCallEvent('call.unknown', { callId: 1, conversationId: 1 })).toBeNull();
    expect(parseCallEvent('call.ended', { conversationId: 1 })).toBeNull();
    expect(parseCallEvent('call.participant', { callId: 1, conversationId: 2, callState: 'active' })?.state).toBe(
      'active',
    );
  });
});
