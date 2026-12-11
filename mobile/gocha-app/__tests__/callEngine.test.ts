import { ApiError } from '../src/api/client';
import { accountBoundRequest, createCallApi, type CallApi } from '../src/calls/callApi';
import { CallEngine, POLL_RINGING_MS, RING_CAP_MS } from '../src/calls/callEngine';
import type { CallMedia, CallMediaSession, MediaConnectOptions } from '../src/calls/media/types';
import { parseCallJoin, parseCallRecord, type CallJoin, type CallRecord } from '../src/calls/types';
import { DEVICE_ID_HEADER, getDeviceId } from '../src/push/deviceId';

/**
 * The call engine's answers to the server's error codes
 * (docs/design/calls-backend.md, section 5), the device id on every call
 * request, and hanging up a room that connected after the call ended.
 */

const ME = 1;
const PEER = 2;

function call(fields: Partial<Record<string, unknown>> = {}): CallRecord {
  return parseCallRecord({
    id: 10,
    conversationId: 5,
    kind: 'audio',
    state: 'ringing',
    endReason: null,
    initiatorUserId: ME,
    isOutgoing: true,
    answeredAt: null,
    durationSec: null,
    myState: 'accepted',
    participants: [{ userId: PEER, name: 'Sam', state: 'ringing' }],
    ...fields,
  })!;
}

const JOIN: CallJoin = { url: 'wss://lk.test', token: 'jwt', room: 'gc_room', e2ee: null };

function apiError(status: number, body: Record<string, unknown>): ApiError {
  return new ApiError({ code: String(body.code), message: 'x', ...body } as never, status);
}

function fakeApi(overrides: Partial<CallApi> = {}): jest.Mocked<CallApi> {
  return {
    start: jest.fn(async () => ({ call: call(), join: JOIN })),
    accept: jest.fn(async (id: number) => ({
      call: call({ id, state: 'active', isOutgoing: false, initiatorUserId: PEER }),
      join: JOIN,
    })),
    decline: jest.fn(async () => null),
    cancel: jest.fn(async () => null),
    leave: jest.fn(async () => null),
    token: jest.fn(async () => ({ call: call({ state: 'active' }), join: JOIN })),
    get: jest.fn(async () => call()),
    recent: jest.fn(async () => []),
    ...overrides,
  } as jest.Mocked<CallApi>;
}

type FakeMedia = CallMedia & {
  connect: jest.Mock;
  sessions: (CallMediaSession & { disconnect: jest.Mock })[];
  options: MediaConnectOptions[];
};

function fakeMedia(connectDelay?: Promise<void>): FakeMedia {
  const sessions: FakeMedia['sessions'] = [];
  const options: MediaConnectOptions[] = [];
  return {
    supportsSpeaker: true,
    sessions,
    options,
    ensurePermissions: async () => ({ microphone: true, camera: true }),
    connect: jest.fn(async (opts: MediaConnectOptions) => {
      options.push(opts);
      if (opts.e2ee) {
        const { E2eeUnsupportedError } = require('../src/calls/media/types');
        throw new E2eeUnsupportedError();
      }
      if (connectDelay) await connectDelay;
      const session = {
        setMicrophoneEnabled: jest.fn(async (on: boolean) => on),
        setCameraEnabled: jest.fn(async (on: boolean) => on),
        flipCamera: jest.fn(async (front: boolean) => front),
        setSpeaker: jest.fn(async () => undefined),
        disconnect: jest.fn(async () => undefined),
      };
      sessions.push(session);
      return session;
    }),
  };
}

const engines: CallEngine[] = [];

function makeEngine(api: CallApi, media: CallMedia, live = true) {
  const ringer = { start: jest.fn(), stop: jest.fn() };
  const engine = new CallEngine({
    api,
    loadMedia: async () => media,
    userId: ME,
    deviceId: () => 'device-here-0001',
    ringer,
    isSocketLive: () => live,
    now: () => 1_000,
  });
  engine.setEnabled(true);
  engines.push(engine);
  return { engine, ringer };
}

const flush = async () => {
  for (let i = 0; i < 10; i += 1) await Promise.resolve();
};

const INCOMING = {
  isOutgoing: false,
  initiatorUserId: PEER,
  myState: 'ringing',
  participants: [{ userId: PEER, name: 'Sam', state: 'accepted' }],
};

/** A `call.ringing` event; the engine reads the call (still ringing) before it rings. */
async function ring(engine: CallEngine, record: CallRecord = call(INCOMING)) {
  const api = (engine as unknown as { deps: { api: jest.Mocked<CallApi> } }).deps.api;
  api.get.mockImplementationOnce(async () => record);
  engine.handleSocketEvent('call.ringing', {
    callId: 10,
    conversationId: 5,
    kind: 'audio',
    state: 'ringing',
    initiatorUserId: PEER,
  });
  await flush();
}

afterEach(() => {
  engines.splice(0).forEach((engine) => engine.dispose());
  jest.useRealTimers();
});

describe('error codes', () => {
  test('CALL_IN_PROGRESS on start: answers the given call', async () => {
    const api = fakeApi({ start: jest.fn(async () => Promise.reject(apiError(409, { code: 'CALL_IN_PROGRESS', callId: 42 }))) });
    const media = fakeMedia();
    const { engine } = makeEngine(api, media);
    await engine.start(5, 'audio', 'Sam');
    expect(api.accept).toHaveBeenCalledWith(42);
    expect(engine.getSnapshot().session).toMatchObject({ callId: 42, phase: 'joined', media: 'connected' });
    expect(media.connect).toHaveBeenCalledTimes(1);
  });

  test('ALREADY_IN_CALL: no call screen, a notice offering to leave that call', async () => {
    const api = fakeApi({
      start: jest.fn(async () =>
        Promise.reject(apiError(409, { code: 'ALREADY_IN_CALL', callId: 7, conversationId: 3, state: 'active' })),
      ),
    });
    const { engine } = makeEngine(api, fakeMedia());
    await engine.start(5, 'audio', null);
    const state = engine.getSnapshot();
    expect(state.session).toBeNull();
    expect(state.notice).toEqual({ kind: 'alreadyInCall', callId: 7, conversationId: 3 });
    await engine.leaveOtherCall(7);
    expect(api.leave).toHaveBeenCalledWith(7);
    expect(engine.getSnapshot().notice).toBeNull();
  });

  test('CALL_ANSWERED_ELSEWHERE on accept: stops ringing on this device', async () => {
    const api = fakeApi({
      accept: jest.fn(async () => Promise.reject(apiError(409, { code: 'CALL_ANSWERED_ELSEWHERE', callId: 10 }))),
    });
    const { engine, ringer } = makeEngine(api, fakeMedia());
    await ring(engine);
    expect(ringer.start).toHaveBeenCalled();
    await engine.accept();
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'answeredElsewhere' });
    expect(ringer.stop).toHaveBeenCalled();
  });

  test('CALL_ENDED on accept uses the state the server sends', async () => {
    const api = fakeApi({
      accept: jest.fn(async () =>
        Promise.reject(apiError(409, { code: 'CALL_ENDED', callId: 10, state: 'cancelled', endReason: 'cancelled' })),
      ),
    });
    const { engine } = makeEngine(api, fakeMedia());
    await ring(engine);
    await engine.accept();
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'missed' });
  });

  test('USER_BLOCKED and CALLS_DISABLED', async () => {
    const blocked = makeEngine(
      fakeApi({ start: jest.fn(async () => Promise.reject(apiError(403, { code: 'USER_BLOCKED' }))) }),
      fakeMedia(),
    ).engine;
    await blocked.start(5, 'audio', null);
    expect(blocked.getSnapshot().session?.outcome).toBe('blocked');

    const off = makeEngine(
      fakeApi({ start: jest.fn(async () => Promise.reject(apiError(404, { code: 'CALLS_DISABLED' }))) }),
      fakeMedia(),
    ).engine;
    await off.start(5, 'audio', null);
    expect(off.getSnapshot().session?.outcome).toBe('unavailable');
    // The buttons go away.
    expect(off.getSnapshot().enabled).toBe(false);
  });

  test('a network failure on accept keeps ringing so the user can try again', async () => {
    const api = fakeApi({ accept: jest.fn(async () => Promise.reject(new TypeError('Network request failed'))) });
    const { engine } = makeEngine(api, fakeMedia());
    await ring(engine);
    await engine.accept();
    expect(engine.getSnapshot().session?.phase).toBe('ringing');
  });

  test('a 401 on a call request ends the call screen and nothing else', async () => {
    const api = fakeApi({ start: jest.fn(async () => Promise.reject(apiError(401, { code: 'UNAUTHENTICATED' }))) });
    const { engine } = makeEngine(api, fakeMedia());
    await engine.start(5, 'audio', null);
    expect(engine.getSnapshot().session?.outcome).toBe('failed');
    expect(engine.getSnapshot().enabled).toBe(true);
  });
});

describe('hanging up', () => {
  test('caller hangs up while ringing: cancel; answered meanwhile: leave', async () => {
    const api = fakeApi({
      cancel: jest.fn(async () => Promise.reject(apiError(409, { code: 'CALL_ALREADY_ACCEPTED', callId: 10 }))),
    });
    const { engine } = makeEngine(api, fakeMedia());
    await engine.start(5, 'audio', null);
    await engine.hangUp();
    expect(api.cancel).toHaveBeenCalledWith(10);
    expect(api.leave).toHaveBeenCalledWith(10);
  });

  test('hung up before the start request returned: the call is cancelled on the server', async () => {
    let resolveStart!: (value: { call: CallRecord; join: CallJoin }) => void;
    const api = fakeApi({ start: jest.fn(() => new Promise((resolve) => (resolveStart = resolve))) });
    const { engine } = makeEngine(api, fakeMedia());
    const starting = engine.start(5, 'audio', null);
    await flush();
    await engine.hangUp();
    resolveStart({ call: call(), join: JOIN });
    await starting;
    expect(api.cancel).toHaveBeenCalledWith(10);
  });

  test('the call ends while the room is connecting: the late room is dropped', async () => {
    let finishConnect!: () => void;
    const media = fakeMedia(new Promise<void>((resolve) => (finishConnect = resolve)));
    const { engine } = makeEngine(fakeApi(), media);
    await ring(engine);
    const accepting = engine.accept();
    await flush();
    engine.handleSocketEvent('call.ended', { callId: 10, conversationId: 5, state: 'ended', byUserId: PEER });
    finishConnect();
    await accepting;
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', media: 'idle' });
    expect(media.sessions[0].disconnect).toHaveBeenCalled();
  });

  test('the server closes the room: the outcome comes from the call, not the room', async () => {
    const api = fakeApi({ get: jest.fn(async () => call({ state: 'declined', endReason: 'declined' })) });
    const media = fakeMedia();
    const { engine } = makeEngine(api, media);
    await engine.start(5, 'audio', null);
    media.options[0].onEvent({ type: 'disconnected', reason: 'closed' });
    await flush();
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'declined' });
  });

  test('my other device joined the room with my identity: this one stops', async () => {
    const api = fakeApi();
    const media = fakeMedia();
    const { engine } = makeEngine(api, media);
    await ring(engine);
    await engine.accept();
    media.options[0].onEvent({ type: 'disconnected', reason: 'duplicate' });
    expect(engine.getSnapshot().session?.outcome).toBe('answeredElsewhere');
    expect(api.leave).not.toHaveBeenCalled();
  });

  test('a lost room asks for a fresh token and joins again', async () => {
    jest.useFakeTimers();
    const api = fakeApi();
    const media = fakeMedia();
    const { engine } = makeEngine(api, media);
    await ring(engine);
    await engine.accept();
    media.options[0].onEvent({ type: 'disconnected', reason: 'lost' });
    expect(engine.getSnapshot().session?.media).toBe('reconnecting');
    jest.advanceTimersByTime(500);
    await flush();
    expect(api.token).toHaveBeenCalledWith(10);
    expect(media.connect).toHaveBeenCalledTimes(2);
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'joined', media: 'connected' });
  });

  test('sign-out or account switch leaves the call on the server', async () => {
    const api = fakeApi();
    const media = fakeMedia();
    const { engine } = makeEngine(api, media);
    await ring(engine);
    await engine.accept();
    await engine.shutdown();
    expect(api.leave).toHaveBeenCalledWith(10);
    expect(media.sessions[0].disconnect).toHaveBeenCalled();
  });

  test('e2ee seam: a call that asks for encryption this build cannot do is left, not joined in the clear', async () => {
    const api = fakeApi({
      accept: jest.fn(async () => ({
        call: call({ state: 'active', isOutgoing: false, initiatorUserId: PEER }),
        join: { ...JOIN, e2ee: { key: 'k', keyIndex: 0 } },
      })),
    });
    const { engine } = makeEngine(api, fakeMedia());
    await ring(engine);
    await engine.accept();
    expect(engine.getSnapshot().session?.outcome).toBe('updateRequired');
    expect(api.leave).toHaveBeenCalledWith(10);
  });
});

describe('polling', () => {
  test('without a live socket the call is polled until it ends', async () => {
    jest.useFakeTimers();
    const api = fakeApi({ get: jest.fn(async () => call({ state: 'missed', endReason: 'timeout' })) });
    const { engine } = makeEngine(api, fakeMedia(), false);
    await engine.start(5, 'audio', null);
    jest.advanceTimersByTime(POLL_RINGING_MS);
    await flush();
    expect(api.get).toHaveBeenCalledWith(10);
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'noAnswer' });
    engine.dispose();
  });

  test('without a live socket an incoming call is found by polling', async () => {
    jest.useFakeTimers();
    const api = fakeApi({
      recent: jest.fn(async () => [call({ isOutgoing: false, initiatorUserId: PEER, myState: 'ringing' })]),
    });
    const { engine, ringer } = makeEngine(api, fakeMedia(), false);
    jest.advanceTimersByTime(5_000);
    await flush();
    expect(engine.getSnapshot().session).toMatchObject({ direction: 'incoming', phase: 'ringing', peerName: 'Sam' });
    expect(ringer.start).toHaveBeenCalled();
    engine.dispose();
  });
});

describe('review fixes', () => {
  test('a room that connects after dispose is disconnected at once', async () => {
    let finishConnect!: () => void;
    const media = fakeMedia(new Promise<void>((resolve) => (finishConnect = resolve)));
    const { engine } = makeEngine(fakeApi(), media);
    await ring(engine);
    const accepting = engine.accept();
    await flush();
    engine.dispose();
    finishConnect();
    await accepting;
    expect(media.sessions).toHaveLength(1);
    expect(media.sessions[0].disconnect).toHaveBeenCalled();
  });

  test('ring cap: an incoming ring nobody ends locally stops as missed', async () => {
    jest.useFakeTimers();
    const { engine, ringer } = makeEngine(fakeApi(), fakeMedia());
    await ring(engine);
    expect(engine.getSnapshot().session?.phase).toBe('ringing');
    jest.advanceTimersByTime(RING_CAP_MS);
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'missed' });
    expect(ringer.stop).toHaveBeenCalled();
  });

  test('ring cap: an outgoing call nobody answers ends as no answer and is cancelled', async () => {
    jest.useFakeTimers();
    const api = fakeApi();
    const { engine } = makeEngine(api, fakeMedia());
    await engine.start(5, 'audio', 'Sam');
    jest.advanceTimersByTime(RING_CAP_MS);
    await flush();
    expect(engine.getSnapshot().session).toMatchObject({ phase: 'ended', outcome: 'noAnswer' });
    expect(api.cancel).toHaveBeenCalledWith(10);
  });

  test('a late call.ringing for a call that is over never rings', async () => {
    const { engine, ringer } = makeEngine(fakeApi(), fakeMedia());
    await ring(engine, call({ ...INCOMING, state: 'cancelled', endReason: 'cancelled', myState: 'missed' }));
    expect(engine.getSnapshot().session).toBeNull();
    expect(ringer.start).not.toHaveBeenCalled();
  });

  test('a call.ringing the server will not show this user (403) never rings', async () => {
    const api = fakeApi({ get: jest.fn(async () => Promise.reject(apiError(403, { code: 'FORBIDDEN' }))) });
    const { engine, ringer } = makeEngine(api, fakeMedia());
    engine.handleSocketEvent('call.ringing', { callId: 10, conversationId: 5, kind: 'audio', state: 'ringing', initiatorUserId: PEER });
    await flush();
    expect(engine.getSnapshot().session).toBeNull();
    expect(ringer.start).not.toHaveBeenCalled();
  });

  test('microphone denied: the call starts muted with a notice', async () => {
    const media = { ...fakeMedia(), ensurePermissions: async () => ({ microphone: false, camera: false }) };
    const { engine } = makeEngine(fakeApi(), media);
    await engine.start(5, 'audio', 'Sam');
    expect(engine.getSnapshot().controls.muted).toBe(true);
    expect(engine.getSnapshot().notice).toEqual({ kind: 'micUnavailable' });
  });

  test('a call request after an account switch is refused, never sent with the new account', async () => {
    let active: number | null = ME;
    const request = jest.fn(async () => ({}));
    const bound = accountBoundRequest(ME, () => active, request as never);
    await bound('/api/calls/10/cancel', { method: 'POST' });
    active = PEER;
    await expect(bound('/api/calls/10/cancel', { method: 'POST' })).rejects.toMatchObject({ body: { code: 'ACCOUNT_CHANGED' } });
    expect(request).toHaveBeenCalledTimes(1);
  });

  test('e2ee fails closed: any e2ee value that does not parse still asks for encryption', () => {
    const base = { url: 'wss://lk.test', token: 'jwt', room: 'gc_room' };
    expect(parseCallJoin({ ...base, e2ee: null })?.e2ee).toBeNull();
    expect(parseCallJoin({ ...base, e2ee: 'yes' })?.e2ee).not.toBeNull();
    expect(parseCallJoin({ ...base, e2ee: { mode: 'sframe' } })?.e2ee).not.toBeNull();
  });
});

describe('device id', () => {
  test('every call request carries X-Gocha-Device-Id', async () => {
    const seen: { path: string; headers: Record<string, string> }[] = [];
    const request = jest.fn(async (path: string, options?: RequestInit) => {
      seen.push({ path, headers: (options?.headers ?? {}) as Record<string, string> });
      return path.includes('?limit') ? { calls: [] } : { call: call(), join: null };
    });
    const api = createCallApi(request as never);
    await api.start(5, 'video');
    await api.accept(10);
    await api.decline(10);
    await api.cancel(10);
    await api.leave(10);
    await api.token(10);
    await api.get(10);
    await api.recent(1);
    const id = getDeviceId();
    expect(id).toMatch(/^[A-Za-z0-9._:-]{8,128}$/);
    expect(seen.map((entry) => entry.path)).toEqual([
      '/api/conversations/5/calls',
      '/api/calls/10/accept',
      '/api/calls/10/decline',
      '/api/calls/10/cancel',
      '/api/calls/10/leave',
      '/api/calls/10/token',
      '/api/calls/10',
      '/api/calls?limit=1',
    ]);
    seen.forEach((entry) => expect(entry.headers[DEVICE_ID_HEADER]).toBe(id));
    expect(JSON.parse(String((request.mock.calls[0][1] as RequestInit).body))).toEqual({ kind: 'video' });
  });
});
