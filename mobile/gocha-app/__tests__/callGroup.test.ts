import { ApiError } from '../src/api/client';
import type { CallApi } from '../src/calls/callApi';
import { CallEngine, POLL_CHAT_CALL_MS } from '../src/calls/callEngine';
import type { CallMedia, CallMediaSession, MediaConnectOptions, MediaEvent } from '../src/calls/media/types';
import { parseCallRecord, type CallJoin, type CallRecord } from '../src/calls/types';

/**
 * Group calls on the client (1B-06): several people in one room, joining a
 * call that is already going on, the group end rules, the server's size cap
 * and the open group chat's "Call in progress · Join" banner.
 */

const ME = 1;
const BOB = 2;
const CAROL = 3;
const DAVE = 4;
const GROUP = 9;
const JOIN: CallJoin = { url: 'wss://lk.test', token: 'jwt', room: 'gc_room', e2ee: null };

function groupCall(fields: Partial<Record<string, unknown>> = {}): CallRecord {
  return parseCallRecord({
    id: 20,
    conversationId: GROUP,
    kind: 'video',
    state: 'active',
    endReason: null,
    initiatorUserId: BOB,
    isOutgoing: false,
    startedAt: '2026-12-11T10:00:00Z',
    answeredAt: '2026-12-11T10:00:05Z',
    durationSec: null,
    myState: 'declined',
    participants: [
      { userId: ME, name: 'Me', state: 'declined' },
      { userId: BOB, name: 'Bob', state: 'accepted' },
      { userId: CAROL, name: 'Carol', state: 'accepted' },
    ],
    ...fields,
  })!;
}

const joined = () =>
  groupCall({
    myState: 'accepted',
    participants: [
      { userId: ME, name: 'Me', state: 'accepted' },
      { userId: BOB, name: 'Bob', state: 'accepted' },
      { userId: CAROL, name: 'Carol', state: 'accepted' },
    ],
  });

function apiError(status: number, body: Record<string, unknown>): ApiError {
  return new ApiError({ code: String(body.code), message: 'x', ...body } as never, status);
}

function fakeApi(overrides: Partial<CallApi> = {}): jest.Mocked<CallApi> {
  return {
    start: jest.fn(async () => ({
      call: groupCall({ id: 21, state: 'ringing', isOutgoing: true, initiatorUserId: ME, myState: 'accepted' }),
      join: JOIN,
    })),
    accept: jest.fn(async () => ({ call: joined(), join: JOIN })),
    decline: jest.fn(async () => null),
    cancel: jest.fn(async () => null),
    leave: jest.fn(async () => null),
    token: jest.fn(async () => ({ call: joined(), join: JOIN })),
    get: jest.fn(async () => joined()),
    recent: jest.fn(async () => []),
    history: jest.fn(async () => ({ calls: [], nextCursor: null })),
    active: jest.fn(async () => groupCall()),
    ...overrides,
  } as jest.Mocked<CallApi>;
}

type FakeMedia = CallMedia & { connect: jest.Mock; options: MediaConnectOptions[] };

function fakeMedia(): FakeMedia {
  const options: MediaConnectOptions[] = [];
  return {
    supportsSpeaker: false,
    options,
    ensurePermissions: async () => ({ microphone: true, camera: true }),
    connect: jest.fn(async (opts: MediaConnectOptions) => {
      options.push(opts);
      const session: CallMediaSession = {
        setMicrophoneEnabled: jest.fn(async (on: boolean) => on),
        setCameraEnabled: jest.fn(async (on: boolean) => on),
        flipCamera: jest.fn(async (front: boolean) => front),
        setSpeaker: jest.fn(async () => undefined),
        disconnect: jest.fn(async () => undefined),
      };
      return session;
    }),
  };
}

const engines: CallEngine[] = [];

function makeEngine(api: CallApi, media: CallMedia = fakeMedia(), live = true) {
  const ringer = { start: jest.fn(), stop: jest.fn() };
  const socket = { live };
  const engine = new CallEngine({
    api,
    loadMedia: async () => media,
    userId: ME,
    deviceId: () => 'device-here-0001',
    ringer,
    isSocketLive: () => socket.live,
    peerNameFor: (id) => (id === GROUP ? 'Neighbours' : null),
    isGroupChat: (id) => id === GROUP,
    now: () => 1_000,
  });
  engine.setEnabled(true);
  engines.push(engine);
  return { engine, ringer, socket };
}

const flush = async () => {
  for (let i = 0; i < 10; i += 1) await Promise.resolve();
};

const event = (name: string, fields: Record<string, unknown> = {}) => ({
  callId: 20,
  conversationId: GROUP,
  kind: 'video',
  state: 'active',
  initiatorUserId: BOB,
  ...fields,
});

afterEach(() => {
  engines.splice(0).forEach((engine) => engine.dispose());
  jest.useRealTimers();
});

describe('joining a group call that is going on', () => {
  test('join accepts the call and connects to the room as a group', async () => {
    const api = fakeApi();
    const media = fakeMedia();
    const { engine, ringer } = makeEngine(api, media);
    await engine.join(groupCall(), 'Neighbours');
    expect(api.accept).toHaveBeenCalledWith(20);
    expect(ringer.start).not.toHaveBeenCalled();
    expect(engine.getSnapshot().session).toMatchObject({
      callId: 20,
      phase: 'joined',
      media: 'connected',
      isGroup: true,
      join: true,
      peerName: 'Neighbours',
    });
    expect(media.options[0]).toMatchObject({ group: true, kind: 'video' });
  });

  test('leaving ends it only here (left), with leave and never cancel; joining again works', async () => {
    const api = fakeApi();
    const { engine } = makeEngine(api);
    await engine.join(groupCall(), 'Neighbours');
    await engine.hangUp();
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'left' });
    expect(api.leave).toHaveBeenCalledWith(20);
    expect(api.cancel).not.toHaveBeenCalled();
    expect(engine.getSnapshot().finished).toContain(20);

    // Still going on for the others: the banner offers it again and it joins.
    await engine.join(groupCall({ myState: 'left' }), 'Neighbours');
    expect(api.accept).toHaveBeenCalledTimes(2);
    expect(engine.getSnapshot().session).toMatchObject({ callId: 20, phase: 'joined' });
  });

  test('a long outage that took me out of a call that goes on says disconnected, not ended', async () => {
    // The room removed us and the server already counts us as left.
    const api = fakeApi({ get: jest.fn(async () => groupCall({ myState: 'left' })) });
    const media = fakeMedia();
    const { engine } = makeEngine(api, media);
    await engine.join(groupCall(), 'Neighbours');
    media.options[0].onEvent({ type: 'disconnected', reason: 'closed' });
    await flush();
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'disconnected' });

    // The room was lost instead: the fresh token is refused because we are out.
    jest.useFakeTimers();
    const notJoined = apiError(409, { code: 'CALL_NOT_JOINED', callId: 20, state: 'active' });
    const lostApi = fakeApi({ token: jest.fn(async () => Promise.reject(notJoined)) });
    const lostMedia = fakeMedia();
    const lost = makeEngine(lostApi, lostMedia).engine;
    await lost.join(groupCall(), 'Neighbours');
    lostMedia.options[0].onEvent({ type: 'disconnected', reason: 'lost' });
    jest.advanceTimersByTime(500);
    await flush();
    expect(lost.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'disconnected' });

    // The call itself ended meanwhile: that is still "ended".
    const overApi = fakeApi({ get: jest.fn(async () => groupCall({ state: 'ended', myState: 'left' })) });
    const overMedia = fakeMedia();
    const over = makeEngine(overApi, overMedia).engine;
    await over.join(groupCall(), 'Neighbours');
    overMedia.options[0].onEvent({ type: 'disconnected', reason: 'closed' });
    await flush();
    expect(over.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'ended' });
  });

  test('a network failure on join ends it as failed instead of ringing', async () => {
    const api = fakeApi({ accept: jest.fn(async () => Promise.reject(new TypeError('Network request failed'))) });
    const { engine, ringer } = makeEngine(api);
    await engine.join(groupCall(), 'Neighbours');
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'failed' });
    expect(ringer.start).not.toHaveBeenCalled();
  });

  test('a call that is over is not joined', async () => {
    const api = fakeApi();
    const { engine } = makeEngine(api);
    await engine.join(groupCall({ state: 'ended' }), 'Neighbours');
    expect(api.accept).not.toHaveBeenCalled();
    expect(engine.getSnapshot().session).toBeNull();
  });

  test('the server cap: CALL_GROUP_TOO_LARGE on start or join ends with that outcome', async () => {
    const full = apiError(422, { code: 'CALL_GROUP_TOO_LARGE' });
    const starter = makeEngine(fakeApi({ start: jest.fn(async () => Promise.reject(full)) })).engine;
    await starter.start(GROUP, 'audio', 'Neighbours', true);
    expect(starter.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'tooLarge' });

    const joiner = makeEngine(fakeApi({ accept: jest.fn(async () => Promise.reject(full)) })).engine;
    await joiner.join(groupCall(), 'Neighbours');
    expect(joiner.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'tooLarge' });
  });

  test('starting a call in a group that has one: CALL_IN_PROGRESS joins it, even after leaving it before', async () => {
    const api = fakeApi({
      start: jest.fn(async () => Promise.reject(apiError(409, { code: 'CALL_IN_PROGRESS', callId: 20 }))),
    });
    const { engine } = makeEngine(api);
    await engine.join(groupCall(), 'Neighbours');
    await engine.hangUp();
    await engine.start(GROUP, 'video', 'Neighbours', true);
    expect(api.accept).toHaveBeenCalledTimes(2);
    expect(engine.getSnapshot().session).toMatchObject({ callId: 20, phase: 'joined', join: true });
  });
});

describe('several people in one call', () => {
  test('the room roster and the server list are both kept, loudest first', async () => {
    jest.useFakeTimers();
    const api = fakeApi();
    const media = fakeMedia();
    const { engine } = makeEngine(api, media);
    await engine.join(groupCall(), 'Neighbours');
    const emit = (e: MediaEvent) => media.options[0].onEvent(e);
    const roster = () => [
      { userId: CAROL, micOn: true, speaking: true, video: null },
      { userId: BOB, micOn: false, speaking: false, video: null },
      { userId: DAVE, micOn: true, speaking: false, video: null },
    ];
    const listener = jest.fn();
    engine.subscribe(listener);
    emit({ type: 'video', local: null, remote: null, remotes: roster() });
    expect(engine.getSnapshot().remotes.map((r) => r.userId)).toEqual([CAROL, BOB, DAVE]);
    expect(listener).toHaveBeenCalledTimes(1);
    // The same room again (new objects, nothing changed): no re-render.
    emit({ type: 'video', local: null, remote: null, remotes: roster() });
    expect(listener).toHaveBeenCalledTimes(1);
    // Bob unmutes: one update.
    emit({ type: 'video', local: null, remote: null, remotes: roster().map((r) => (r.userId === BOB ? { ...r, micOn: true } : r)) });
    expect(listener).toHaveBeenCalledTimes(2);

    // Dave joins on the server: the event has ids only, so the call is read again (debounced).
    api.get.mockResolvedValueOnce(
      parseCallRecord({ ...joined(), participants: [...joined().participants, { userId: DAVE, name: 'Dave', state: 'accepted' }] })!,
    );
    engine.handleSocketEvent('call.participant', { callId: 20, conversationId: GROUP, userId: DAVE, state: 'accepted', callState: 'active' });
    engine.handleSocketEvent('call.participant', { callId: 20, conversationId: GROUP, userId: DAVE, state: 'accepted', callState: 'active' });
    jest.advanceTimersByTime(300);
    await flush();
    expect(api.get).toHaveBeenCalledTimes(1);
    expect(engine.getSnapshot().session?.participants.map((p) => p.name)).toContain('Dave');

    emit({ type: 'audioOnly', on: true });
    expect(engine.getSnapshot().audioOnly).toBe(true);

    await engine.hangUp();
    expect(engine.getSnapshot()).toMatchObject({ remotes: [], audioOnly: false });
  });

  test('others declining, missing or leaving never end the call here; the server ending it does', async () => {
    const api = fakeApi();
    const { engine } = makeEngine(api);
    await engine.start(GROUP, 'audio', 'Neighbours', true);
    expect(engine.getSnapshot().session).toMatchObject({ callId: 21, phase: 'ringing', isGroup: true });
    const at = { callId: 21, initiatorUserId: ME };

    engine.handleSocketEvent('call.declined', event('call.declined', { ...at, state: 'ringing', byUserId: BOB }));
    expect(engine.getSnapshot().session?.phase).toBe('ringing');

    engine.handleSocketEvent('call.accepted', event('call.accepted', { ...at, byUserId: CAROL }));
    expect(engine.getSnapshot().session?.phase).toBe('joined');

    engine.handleSocketEvent('call.missed', event('call.missed', { ...at, reason: 'timeout' }));
    engine.handleSocketEvent('call.participant', { ...at, conversationId: GROUP, userId: CAROL, state: 'left', callState: 'active' });
    expect(engine.getSnapshot().session?.phase).toBe('joined');

    engine.handleSocketEvent('call.ended', event('call.ended', { ...at, state: 'ended', durationSec: 30 }));
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'ended' });
  });

  test('the caller hanging up before anyone answered cancels; after an answer it leaves', async () => {
    const api = fakeApi();
    const ringingOut = makeEngine(api).engine;
    await ringingOut.start(GROUP, 'audio', 'Neighbours', true);
    await ringingOut.hangUp();
    expect(api.cancel).toHaveBeenCalledWith(21);
    expect(ringingOut.getSnapshot().session?.outcome).toBe('ended');

    const api2 = fakeApi();
    const answered = makeEngine(api2).engine;
    await answered.start(GROUP, 'audio', 'Neighbours', true);
    answered.handleSocketEvent('call.accepted', event('call.accepted', { callId: 21, initiatorUserId: ME, byUserId: CAROL }));
    await answered.hangUp();
    expect(api2.leave).toHaveBeenCalledWith(21);
    expect(api2.cancel).not.toHaveBeenCalled();
    expect(answered.getSnapshot().session?.outcome).toBe('left');
  });

  test('a second ring while in a group call is ignored', async () => {
    const api = fakeApi();
    const { engine, ringer } = makeEngine(api);
    await engine.join(groupCall(), 'Neighbours');
    api.get.mockClear();
    engine.handleSocketEvent('call.ringing', { callId: 99, conversationId: 5, kind: 'audio', state: 'ringing', initiatorUserId: DAVE });
    await flush();
    expect(ringer.start).not.toHaveBeenCalled();
    expect(engine.getSnapshot().session).toMatchObject({ callId: 20, phase: 'joined' });
  });

  test('an incoming group ring shows the group name', async () => {
    const api = fakeApi({
      get: jest.fn(async () =>
        groupCall({
          state: 'ringing',
          myState: 'ringing',
          participants: [
            { userId: ME, name: 'Me', state: 'ringing' },
            { userId: BOB, name: 'Bob', state: 'accepted' },
            { userId: CAROL, name: 'Carol', state: 'ringing' },
          ],
        }),
      ),
    });
    const { engine, ringer } = makeEngine(api);
    engine.handleSocketEvent('call.ringing', event('call.ringing', { state: 'ringing' }));
    await flush();
    expect(ringer.start).toHaveBeenCalled();
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ringing', isGroup: true, peerName: 'Neighbours' });
  });
});

test('a group ring found by polling still rings after someone else answered (call active, me ringing)', async () => {
  jest.useFakeTimers();
  const ringing = groupCall({
    myState: 'ringing',
    participants: [
      { userId: ME, name: 'Me', state: 'ringing' },
      { userId: BOB, name: 'Bob', state: 'accepted' },
      { userId: CAROL, name: 'Carol', state: 'accepted' },
    ],
  });
  const api = fakeApi({ recent: jest.fn(async () => [ringing]) });
  const { engine, ringer } = makeEngine(api, fakeMedia(), false);
  jest.advanceTimersByTime(5_000);
  await flush();
  expect(ringer.start).toHaveBeenCalled();
  expect(engine.getSnapshot().session).toMatchObject({ callId: 20, phase: 'ringing', isGroup: true, serverState: 'active' });
  jest.useRealTimers();
  await engine.accept();
  expect(engine.getSnapshot().session).toMatchObject({ phase: 'joined', media: 'connected' });
});

describe('review fixes', () => {
  test('a video tap adopted into a voice call never starts the camera', async () => {
    const api = fakeApi({
      start: jest.fn(async () => Promise.reject(apiError(409, { code: 'CALL_IN_PROGRESS', callId: 20 }))),
      accept: jest.fn(async () => ({ call: { ...joined(), kind: 'audio' as const }, join: JOIN })),
    });
    const media = fakeMedia();
    const { engine } = makeEngine(api, media);
    await engine.start(GROUP, 'video', 'Neighbours', true);
    expect(engine.getSnapshot().session).toMatchObject({ callId: 20, kind: 'audio', phase: 'joined' });
    expect(engine.getSnapshot().controls.cameraOn).toBe(false);
    expect(media.options[0]).toMatchObject({ kind: 'audio', camera: false });
  });

  test('join while in another call offers to leave that call', async () => {
    const api = fakeApi();
    const { engine } = makeEngine(api);
    await engine.start(GROUP, 'audio', 'Neighbours', true);
    const inCall = engine.getSnapshot().session;
    expect(inCall).toMatchObject({ callId: 21, phase: 'ringing' });
    await engine.join(groupCall({ id: 30, conversationId: 7 }), 'Other group');
    expect(api.accept).not.toHaveBeenCalled();
    expect(engine.getSnapshot().session).toBe(inCall);
    expect(engine.getSnapshot().notice).toEqual({ kind: 'alreadyInCall', callId: 21, conversationId: GROUP });
  });

  test('someone else answering does not start the clock of a group ring still ringing here', async () => {
    const api = fakeApi({
      get: jest.fn(async () => groupCall({ state: 'ringing', myState: 'ringing', answeredAt: null })),
    });
    const { engine } = makeEngine(api);
    engine.handleSocketEvent('call.ringing', event('call.ringing', { state: 'ringing' }));
    await flush();
    engine.handleSocketEvent('call.accepted', event('call.accepted', { byUserId: CAROL }));
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ringing', answeredAtMs: null });
  });
});

describe('the group chat banner', () => {
  test('reads the live call when the chat opens; polls only while the socket is down', async () => {
    jest.useFakeTimers();
    const api = fakeApi();
    const { engine, socket } = makeEngine(api, fakeMedia(), false);
    const stop = engine.watchChat(GROUP);
    jest.advanceTimersByTime(0);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(1);
    expect(engine.getSnapshot().chatCall).toMatchObject({ conversationId: GROUP, call: { id: 20 } });

    jest.advanceTimersByTime(POLL_CHAT_CALL_MS);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(2);

    // Socket live: one catch-up read, then events only.
    socket.live = true;
    engine.socketChanged();
    jest.advanceTimersByTime(0);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(3);
    jest.advanceTimersByTime(POLL_CHAT_CALL_MS * 3);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(3);

    api.active.mockResolvedValueOnce(null);
    engine.handleSocketEvent('call.ended', event('call.ended', { state: 'ended' }));
    jest.advanceTimersByTime(300);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(4);
    expect(engine.getSnapshot().chatCall).toEqual({ conversationId: GROUP, call: null });

    stop();
    expect(engine.getSnapshot().chatCall).toBeNull();
    socket.live = false;
    engine.socketChanged();
    jest.advanceTimersByTime(POLL_CHAT_CALL_MS * 2);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(4);
  });

  test('no banner reads while this device is in a call in that chat; one read when it ends', async () => {
    jest.useFakeTimers();
    const api = fakeApi();
    const { engine } = makeEngine(api, fakeMedia(), false);
    engine.watchChat(GROUP);
    jest.advanceTimersByTime(0);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(1);
    jest.useRealTimers();
    await engine.join(groupCall(), 'Neighbours');
    jest.useFakeTimers();
    engine.handleSocketEvent('call.participant', { callId: 20, conversationId: GROUP, userId: DAVE, state: 'accepted', callState: 'active' });
    jest.advanceTimersByTime(POLL_CHAT_CALL_MS * 3);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(1);
    await engine.hangUp();
    jest.advanceTimersByTime(300);
    await flush();
    expect(api.active).toHaveBeenCalledTimes(2);
  });

  test('a 404 on the live-call read hides the banner', async () => {
    jest.useFakeTimers();
    const api = fakeApi();
    const { engine, socket } = makeEngine(api, fakeMedia(), true);
    engine.watchChat(GROUP);
    jest.advanceTimersByTime(0);
    await flush();
    expect(engine.getSnapshot().chatCall?.call).not.toBeNull();
    api.active.mockRejectedValueOnce(apiError(404, { code: 'NOT_FOUND' }));
    socket.live = true;
    engine.socketChanged();
    jest.advanceTimersByTime(0);
    await flush();
    expect(engine.getSnapshot().chatCall).toEqual({ conversationId: GROUP, call: null });
  });

  test('nothing is read while calls are switched off', async () => {
    jest.useFakeTimers();
    const api = fakeApi();
    const { engine } = makeEngine(api, fakeMedia(), false);
    engine.setEnabled(false);
    engine.watchChat(GROUP);
    jest.advanceTimersByTime(POLL_CHAT_CALL_MS * 3);
    await flush();
    expect(api.active).not.toHaveBeenCalled();
  });

  test('an answer for a chat that was closed meanwhile is dropped', async () => {
    let resolve: (call: CallRecord) => void = () => undefined;
    const api = fakeApi({ active: jest.fn(() => new Promise<CallRecord>((r) => (resolve = r))) });
    jest.useFakeTimers();
    const { engine } = makeEngine(api);
    const stop = engine.watchChat(GROUP);
    jest.advanceTimersByTime(0);
    stop();
    resolve(groupCall());
    await flush();
    expect(engine.getSnapshot().chatCall).toBeNull();
  });
});
