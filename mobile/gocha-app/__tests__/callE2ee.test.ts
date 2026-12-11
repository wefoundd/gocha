import { ApiError } from '../src/api/client';
import { createCallApi, type CallApi } from '../src/calls/callApi';
import { CallEngine } from '../src/calls/callEngine';
import {
  E2EE_READY_TIMEOUT_MS,
  createLiveKitMedia,
  type E2eeSetup,
  type PlatformHooks,
} from '../src/calls/media/livekitMedia';
import {
  E2eeSetupError,
  E2eeUnsupportedError,
  type CallMedia,
  type CallMediaSession,
  type MediaConnectOptions,
  type MediaEvent,
} from '../src/calls/media/types';
import {
  CALL_E2EE_HEADER,
  isUsableCallE2ee,
  parseCallJoin,
  parseCallRecord,
  type CallJoin,
  type CallRecord,
} from '../src/calls/types';

/**
 * End-to-end media encryption for calls (1B-07): what the app accepts as a
 * key, the capability header, and that a call which asks for encryption is
 * never joined in the clear, whatever fails.
 */

// base64 of 32 bytes, as the server sends it. Not a real key.
const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';
const E2EE = { key: KEY, keyIndex: 0 };

const flush = async () => {
  for (let i = 0; i < 20; i += 1) await Promise.resolve();
};

describe('join.e2ee parsing', () => {
  const base = { url: 'wss://x', token: 't', room: 'r' };

  test('null or absent means a plain call', () => {
    expect(parseCallJoin({ ...base, e2ee: null })?.e2ee).toBeNull();
    expect(parseCallJoin(base)?.e2ee).toBeNull();
  });

  test('the server format parses and is usable', () => {
    const e2ee = parseCallJoin({ ...base, e2ee: E2EE })?.e2ee;
    expect(e2ee).toEqual(E2EE);
    expect(isUsableCallE2ee(e2ee!)).toBe(true);
  });

  test('anything else still asks for encryption and is not usable', () => {
    const odd: unknown[] = [
      'yes',
      true,
      {},
      { mode: 'sframe' },
      { key: '', keyIndex: 0 },
      { key: 'short', keyIndex: 0 },
      { key: KEY },
      { key: KEY, keyIndex: '0' },
      { key: KEY, keyIndex: 1 },
      { key: `${KEY}A`, keyIndex: 0 },
      { key: 12345, keyIndex: 0 },
    ];
    for (const value of odd) {
      const e2ee = parseCallJoin({ ...base, e2ee: value })?.e2ee;
      expect(e2ee).not.toBeNull();
      expect(isUsableCallE2ee(e2ee!)).toBe(false);
    }
  });
});

describe('capability header', () => {
  test('every call request says this build can join an encrypted call', async () => {
    const seen: { path: string; headers: Record<string, string> }[] = [];
    const api = createCallApi((async (path: string, options?: RequestInit) => {
      seen.push({ path, headers: (options?.headers ?? {}) as Record<string, string> });
      return { call: null, calls: [] };
    }) as never);

    await api.start(5, 'audio').catch(() => undefined);
    await api.accept(10).catch(() => undefined);
    await api.token(10).catch(() => undefined);
    await api.decline(10);
    await api.cancel(10);
    await api.leave(10);
    await api.get(10);
    await api.recent(1);
    await api.history(null);
    await api.active(5);

    expect(seen).toHaveLength(10);
    for (const request of seen) {
      expect(request.headers[CALL_E2EE_HEADER]).toBe('1');
    }
    expect(CALL_E2EE_HEADER).toBe('X-Gocha-Call-E2EE');
  });
});

// ---- the LiveKit room logic, against a fake SDK ---------------------------

type FakePublication = { isEncrypted: boolean; trackSid: string; kind: string; isMuted: boolean; track: object };

function publication(isEncrypted: boolean, sid = 'TR_1'): FakePublication {
  return { isEncrypted, trackSid: sid, kind: 'audio', isMuted: false, track: {} };
}

type FakeRoomBehaviour = {
  /** What `setE2EEEnabled(true)` does to the room. Default: encryption comes on. */
  onEnable?: (room: FakeRoom) => void | Promise<void>;
  /** Runs when the room connected, before encryption is turned on. */
  onConnect?: (room: FakeRoom) => void;
  /** Whether a published local track is marked encrypted. Default: as the room says. */
  publishEncrypted?: boolean;
};

class FakeRoom {
  static made: FakeRoom[] = [];
  static behaviour: FakeRoomBehaviour = {};
  static log: string[] = [];

  isE2EEEnabled = false;
  activeSpeakers: unknown[] = [];
  remoteParticipants = new Map<string, { identity: string; trackPublications: Map<string, FakePublication> }>();
  handlers = new Map<string, ((...args: unknown[]) => void)[]>();
  disconnect = jest.fn(async () => {
    FakeRoom.log.push('disconnect');
  });
  startAudio = jest.fn(async () => undefined);
  localParticipant = {
    identity: '1',
    isE2EEEnabled: false,
    connectionQuality: 'good',
    trackPublications: new Map<string, FakePublication>(),
    getTrackPublication: () => undefined,
    setMicrophoneEnabled: jest.fn(async () => {
      FakeRoom.log.push('publishMic');
      const encrypted = FakeRoom.behaviour.publishEncrypted ?? this.localParticipant.isE2EEEnabled;
      this.localParticipant.trackPublications.set('TR_mic', publication(encrypted, 'TR_mic'));
      this.fire('localTrackPublished');
    }),
    setCameraEnabled: jest.fn(async () => undefined),
  };

  constructor(public options: Record<string, unknown>) {
    FakeRoom.made.push(this);
  }

  on(event: string, handler: (...args: unknown[]) => void) {
    this.handlers.set(event, [...(this.handlers.get(event) ?? []), handler]);
    return this;
  }

  removeAllListeners() {
    this.handlers.clear();
  }

  fire(event: string, ...args: unknown[]) {
    (this.handlers.get(event) ?? []).forEach((handler) => handler(...args));
  }

  async connect() {
    FakeRoom.log.push('connect');
    FakeRoom.behaviour.onConnect?.(this);
  }

  async setE2EEEnabled(enabled: boolean) {
    FakeRoom.log.push(`setE2EEEnabled:${enabled}`);
    if (FakeRoom.behaviour.onEnable) {
      await FakeRoom.behaviour.onEnable(this);
      return;
    }
    this.localParticipant.isE2EEEnabled = enabled;
    this.isE2EEEnabled = enabled;
  }
}

const fakeLk = {
  Room: FakeRoom,
  RoomEvent: {
    TrackSubscribed: 'trackSubscribed',
    TrackPublished: 'trackPublished',
    TrackUnpublished: 'trackUnpublished',
    ParticipantEncryptionStatusChanged: 'participantEncryptionStatusChanged',
    EncryptionError: 'encryptionError',
    ParticipantConnected: 'participantConnected',
    ActiveSpeakersChanged: 'activeSpeakersChanged',
    TrackUnsubscribed: 'trackUnsubscribed',
    TrackMuted: 'trackMuted',
    TrackUnmuted: 'trackUnmuted',
    LocalTrackPublished: 'localTrackPublished',
    LocalTrackUnpublished: 'localTrackUnpublished',
    ParticipantDisconnected: 'participantDisconnected',
    ConnectionQualityChanged: 'connectionQualityChanged',
    Reconnecting: 'reconnecting',
    Reconnected: 'reconnected',
    Disconnected: 'disconnected',
  },
  Track: { Source: { Camera: 'camera' }, Kind: { Audio: 'audio', Video: 'video' } },
  ConnectionQuality: { Poor: 'poor', Lost: 'lost' },
  DisconnectReason: {},
};

function setup(overrides: Partial<E2eeSetup> = {}) {
  const made: (E2eeSetup & { setKey: jest.Mock; dispose: jest.Mock; onFatal: () => void })[] = [];
  const createE2ee = jest.fn(async (_e2ee: unknown, onFatal: () => void) => {
    const one = {
      encryption: { marker: 'e2ee-options' } as never,
      setKey: jest.fn(async () => {
        FakeRoom.log.push('setKey');
      }),
      dispose: jest.fn(),
      ...overrides,
      onFatal,
    };
    made.push(one as never);
    return one;
  });
  return { createE2ee, made };
}

function media(hooks: Partial<PlatformHooks> = {}): CallMedia {
  return createLiveKitMedia(fakeLk as never, {
    supportsSpeaker: false,
    ensurePermissions: async () => ({ microphone: true, camera: false }),
    beforeConnect: async () => undefined,
    afterDisconnect: async () => undefined,
    setSpeaker: async () => undefined,
    ...hooks,
  });
}

function connect(target: CallMedia, e2ee: MediaConnectOptions['e2ee'], events: MediaEvent[] = []) {
  return target.connect({
    url: 'wss://lk.test',
    token: 'jwt',
    kind: 'audio',
    e2ee,
    microphone: true,
    camera: false,
    speaker: false,
    onEvent: (event) => events.push(event),
  });
}

describe('room encryption (fails closed)', () => {
  beforeEach(() => {
    FakeRoom.made = [];
    FakeRoom.behaviour = {};
    FakeRoom.log = [];
  });

  test('a plain call makes a plain room and never touches encryption', async () => {
    const { createE2ee } = setup();
    await connect(media({ createE2ee }), null);
    expect(createE2ee).not.toHaveBeenCalled();
    expect(FakeRoom.made[0].options.encryption).toBeUndefined();
    expect(FakeRoom.log).toEqual(['connect', 'publishMic']);
  });

  test('an encrypted call: key first, then connect, then encryption on, then publish', async () => {
    const { createE2ee, made } = setup();
    const events: MediaEvent[] = [];
    await connect(media({ createE2ee }), E2EE, events);

    expect(createE2ee).toHaveBeenCalledWith(E2EE, expect.any(Function));
    expect(FakeRoom.made[0].options.encryption).toEqual({ marker: 'e2ee-options' });
    expect(FakeRoom.log).toEqual(['setKey', 'connect', 'setE2EEEnabled:true', 'publishMic']);
    expect(events).toContainEqual({ type: 'encryption', active: true });
    expect(made[0].dispose).not.toHaveBeenCalled();
  });

  test('joining a room where others already publish: their early events do not count as a failure', async () => {
    FakeRoom.behaviour.onConnect = (room) => {
      const remote = {
        identity: '2',
        trackPublications: new Map([['TR_a', publication(true, 'TR_a')]]),
        getTrackPublication: () => undefined,
      };
      room.remoteParticipants.set('2', remote);
      room.fire('participantConnected');
      room.fire('trackPublished', remote.trackPublications.get('TR_a'));
      room.fire('trackSubscribed', { kind: 'video' }, remote.trackPublications.get('TR_a'));
    };
    const { createE2ee } = setup();
    const events: MediaEvent[] = [];
    await connect(media({ createE2ee }), E2EE, events);
    expect(FakeRoom.made[0].disconnect).not.toHaveBeenCalled();
    expect(events).toContainEqual({ type: 'encryption', active: true });
  });

  test('a key this build does not understand: no room at all', async () => {
    const { createE2ee } = setup();
    for (const e2ee of [{ key: '', keyIndex: 0 }, { key: 'k', keyIndex: 0 }, { key: KEY, keyIndex: 2 }]) {
      await expect(connect(media({ createE2ee }), e2ee)).rejects.toBeInstanceOf(E2eeUnsupportedError);
    }
    expect(createE2ee).not.toHaveBeenCalled();
    expect(FakeRoom.made).toHaveLength(0);
  });

  test('a platform without encryption: no room at all', async () => {
    await expect(connect(media(), E2EE)).rejects.toBeInstanceOf(E2eeSetupError);
    expect(FakeRoom.made).toHaveLength(0);
  });

  test('encryption cannot be made (no browser support, no worker): no room at all', async () => {
    const createE2ee = jest.fn(async () => {
      throw new Error('This browser cannot encrypt call media.');
    });
    await expect(connect(media({ createE2ee }), E2EE)).rejects.toBeInstanceOf(E2eeSetupError);
    expect(FakeRoom.made).toHaveLength(0);
  });

  test('the key is refused: nothing connects and the provider is freed', async () => {
    const { createE2ee, made } = setup({
      setKey: jest.fn(async () => {
        throw new Error('bad key');
      }),
    });
    await expect(connect(media({ createE2ee }), E2EE)).rejects.toBeInstanceOf(E2eeSetupError);
    expect(FakeRoom.made).toHaveLength(0);
    expect(made[0].dispose).toHaveBeenCalled();
  });

  test('turning encryption on throws: the room is left before anything is published', async () => {
    FakeRoom.behaviour.onEnable = () => {
      throw new Error('e2ee not configured');
    };
    const { createE2ee, made } = setup();
    await expect(connect(media({ createE2ee }), E2EE)).rejects.toBeInstanceOf(E2eeSetupError);
    const room = FakeRoom.made[0];
    expect(room.disconnect).toHaveBeenCalled();
    expect(room.localParticipant.setMicrophoneEnabled).not.toHaveBeenCalled();
    expect(made[0].dispose).toHaveBeenCalled();
  });

  test('encryption never reports on (a dead worker): the room is left after the wait, nothing published', async () => {
    jest.useFakeTimers();
    try {
      FakeRoom.behaviour.onEnable = (room) => {
        // The SDK marks the participant, but the worker never answers.
        room.localParticipant.isE2EEEnabled = true;
      };
      const { createE2ee, made } = setup();
      const result = connect(media({ createE2ee }), E2EE).catch((error) => error);
      await jest.advanceTimersByTimeAsync(E2EE_READY_TIMEOUT_MS + 200);
      expect(await result).toBeInstanceOf(E2eeSetupError);
      const room = FakeRoom.made[0];
      expect(room.disconnect).toHaveBeenCalled();
      expect(room.localParticipant.setMicrophoneEnabled).not.toHaveBeenCalled();
      expect(made[0].dispose).toHaveBeenCalled();
    } finally {
      jest.useRealTimers();
    }
  });

  test('the worker fails while joining: the room is left, nothing published', async () => {
    jest.useFakeTimers();
    try {
      const { createE2ee, made } = setup();
      FakeRoom.behaviour.onEnable = (room) => {
        room.localParticipant.isE2EEEnabled = true;
        made[0].onFatal();
      };
      const result = connect(media({ createE2ee }), E2EE).catch((error) => error);
      await jest.advanceTimersByTimeAsync(200);
      expect(await result).toBeInstanceOf(E2eeSetupError);
      expect(FakeRoom.made[0].disconnect).toHaveBeenCalled();
      expect(FakeRoom.made[0].localParticipant.setMicrophoneEnabled).not.toHaveBeenCalled();
    } finally {
      jest.useRealTimers();
    }
  });

  test('a local track that comes out unencrypted: the room is left and the join fails', async () => {
    FakeRoom.behaviour.publishEncrypted = false;
    const { createE2ee, made } = setup();
    const events: MediaEvent[] = [];
    await expect(connect(media({ createE2ee }), E2EE, events)).rejects.toBeInstanceOf(E2eeSetupError);
    expect(FakeRoom.made[0].disconnect).toHaveBeenCalled();
    expect(made[0].dispose).toHaveBeenCalled();
    expect(events).not.toContainEqual({ type: 'encryption', active: true });
  });

  test('after the join: a worker failure leaves the room and tells the engine', async () => {
    const { createE2ee, made } = setup();
    const events: MediaEvent[] = [];
    await connect(media({ createE2ee }), E2EE, events);
    made[0].onFatal();
    await flush();
    expect(events).toContainEqual({ type: 'e2eeFailed' });
    expect(FakeRoom.made[0].disconnect).toHaveBeenCalled();
    expect(made[0].dispose).toHaveBeenCalled();
  });

  test('after the join: a later local track without encryption leaves the room', async () => {
    const { createE2ee } = setup();
    const events: MediaEvent[] = [];
    await connect(media({ createE2ee }), E2EE, events);
    const room = FakeRoom.made[0];
    room.localParticipant.trackPublications.set('TR_cam', publication(false, 'TR_cam'));
    room.fire('localTrackPublished');
    await flush();
    expect(events).toContainEqual({ type: 'e2eeFailed' });
    expect(room.disconnect).toHaveBeenCalled();
  });

  test('"encrypted" is only reported while everyone else\'s tracks are encrypted too', async () => {
    const { createE2ee } = setup();
    const events: MediaEvent[] = [];
    await connect(media({ createE2ee }), E2EE, events);
    const room = FakeRoom.made[0];
    const last = () => events.filter((event) => event.type === 'encryption').pop();
    expect(last()).toEqual({ type: 'encryption', active: true });

    const remote = { identity: '2', trackPublications: new Map([['TR_a', publication(true, 'TR_a')]]) };
    room.remoteParticipants.set('2', remote);
    room.fire('trackPublished', remote.trackPublications.get('TR_a'));
    expect(last()).toEqual({ type: 'encryption', active: true });

    remote.trackPublications.set('TR_b', publication(false, 'TR_b'));
    room.fire('trackPublished', remote.trackPublications.get('TR_b'));
    expect(last()).toEqual({ type: 'encryption', active: false });
    // Someone else's plain track is theirs: this device stays in the call, still encrypting.
    expect(room.disconnect).not.toHaveBeenCalled();
    expect(events).not.toContainEqual({ type: 'e2eeFailed' });

    remote.trackPublications.delete('TR_b');
    room.fire('trackUnpublished');
    expect(last()).toEqual({ type: 'encryption', active: true });
  });

  test('a plain call never reports "encrypted"', async () => {
    const events: MediaEvent[] = [];
    await connect(media(), null, events);
    expect(events.some((event) => event.type === 'encryption')).toBe(false);
  });
});

// ---- the engine -----------------------------------------------------------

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

const JOIN: CallJoin = { url: 'wss://lk.test', token: 'jwt', room: 'gc_room', e2ee: E2EE };

function fakeApi(overrides: Partial<CallApi> = {}): jest.Mocked<CallApi> {
  return {
    start: jest.fn(async () => ({ call: call(), join: JOIN })),
    accept: jest.fn(async () => ({ call: call({ state: 'active' }), join: JOIN })),
    decline: jest.fn(async () => null),
    cancel: jest.fn(async () => null),
    leave: jest.fn(async () => null),
    token: jest.fn(async () => ({ call: call({ state: 'active' }), join: JOIN })),
    get: jest.fn(async () => call()),
    recent: jest.fn(async () => []),
    history: jest.fn(async () => ({ calls: [], nextCursor: null })),
    active: jest.fn(async () => null),
    ...overrides,
  } as jest.Mocked<CallApi>;
}

function engineMedia(connectImpl: (options: MediaConnectOptions) => Promise<CallMediaSession>) {
  const options: MediaConnectOptions[] = [];
  const target: CallMedia & { connect: jest.Mock } = {
    supportsSpeaker: false,
    ensurePermissions: async () => ({ microphone: true, camera: false }),
    connect: jest.fn(async (opts: MediaConnectOptions) => {
      options.push(opts);
      return connectImpl(opts);
    }),
  };
  return { target, options };
}

function session(): CallMediaSession & { disconnect: jest.Mock } {
  return {
    setMicrophoneEnabled: jest.fn(async (on: boolean) => on),
    setCameraEnabled: jest.fn(async (on: boolean) => on),
    flipCamera: jest.fn(async (front: boolean) => front),
    setSpeaker: jest.fn(async () => undefined),
    disconnect: jest.fn(async () => undefined),
  };
}

const engines: CallEngine[] = [];

function makeEngine(api: CallApi, target: CallMedia) {
  const engine = new CallEngine({
    api,
    loadMedia: async () => target,
    userId: ME,
    deviceId: () => 'device-here-0001',
    ringer: { start: jest.fn(), stop: jest.fn() },
    isSocketLive: () => true,
    now: () => 1_000,
  });
  engine.setEnabled(true);
  engines.push(engine);
  return engine;
}

describe('engine: an encrypted call is never joined in the clear', () => {
  afterEach(() => {
    engines.splice(0).forEach((engine) => engine.dispose());
    jest.useRealTimers();
  });

  test('the key from the join goes to the media layer, and "encrypted" follows the room', async () => {
    const live = session();
    const { target, options } = engineMedia(async () => live);
    const engine = makeEngine(fakeApi(), target);
    await engine.start(5, 'audio', 'Sam');
    await flush();

    expect(options[0].e2ee).toEqual(E2EE);
    expect(engine.getSnapshot().encrypted).toBe(false);

    options[0].onEvent({ type: 'encryption', active: true });
    expect(engine.getSnapshot().encrypted).toBe(true);
    options[0].onEvent({ type: 'encryption', active: false });
    expect(engine.getSnapshot().encrypted).toBe(false);
    options[0].onEvent({ type: 'encryption', active: true });

    await engine.hangUp();
    expect(engine.getSnapshot().encrypted).toBe(false);
  });

  test('encryption cannot be set up here: the call is left with a message and not retried', async () => {
    jest.useFakeTimers();
    const { target } = engineMedia(async () => {
      throw new E2eeSetupError();
    });
    const api = fakeApi();
    const engine = makeEngine(api, target);
    await engine.start(5, 'audio', 'Sam');
    await jest.advanceTimersByTimeAsync(1_000);

    expect(engine.getSnapshot().session?.outcome).toBe('encryptionFailed');
    expect(api.cancel).toHaveBeenCalledWith(10);
    // No recover: no new token, no second connect.
    await jest.advanceTimersByTimeAsync(10_000);
    expect(api.token).not.toHaveBeenCalled();
    expect(target.connect).toHaveBeenCalledTimes(1);
  });

  test('a key format this build does not know: "update" and out', async () => {
    const { target } = engineMedia(async () => {
      throw new E2eeUnsupportedError();
    });
    const api = fakeApi();
    const engine = makeEngine(api, target);
    await engine.start(5, 'audio', 'Sam');
    await flush();
    expect(engine.getSnapshot().session?.outcome).toBe('updateRequired');
    expect(target.connect).toHaveBeenCalledTimes(1);
  });

  test('encryption breaks during the call: the call is left, with no reconnect', async () => {
    jest.useFakeTimers();
    const live = session();
    const { target, options } = engineMedia(async () => live);
    const api = fakeApi({ start: jest.fn(async () => ({ call: call({ state: 'active' }), join: JOIN })) });
    const engine = makeEngine(api, target);
    await engine.start(5, 'audio', 'Sam');
    await jest.advanceTimersByTimeAsync(100);
    options[0].onEvent({ type: 'encryption', active: true });

    options[0].onEvent({ type: 'e2eeFailed' });
    await jest.advanceTimersByTimeAsync(10_000);

    expect(engine.getSnapshot().encrypted).toBe(false);
    expect(api.leave).toHaveBeenCalledWith(10);
    expect(api.token).not.toHaveBeenCalled();
    expect(target.connect).toHaveBeenCalledTimes(1);
  });

  test('joined encrypted, then a new token without a key: the call is left, never rejoined in the clear', async () => {
    jest.useFakeTimers();
    const live = session();
    const { target, options } = engineMedia(async () => live);
    const api = fakeApi({
      start: jest.fn(async () => ({ call: call({ state: 'active' }), join: JOIN })),
      token: jest.fn(async () => ({ call: call({ state: 'active' }), join: { ...JOIN, e2ee: null } })),
    });
    const engine = makeEngine(api, target);
    await engine.start(5, 'audio', 'Sam');
    await jest.advanceTimersByTimeAsync(100);
    expect(engine.getSnapshot().session?.e2ee).toBe(true);

    options[0].onEvent({ type: 'disconnected', reason: 'lost' });
    await jest.advanceTimersByTimeAsync(1_000);

    expect(api.token).toHaveBeenCalledTimes(1);
    expect(engine.getSnapshot().session?.outcome).toBe('encryptionFailed');
    expect(api.leave).toHaveBeenCalledWith(10);
    await jest.advanceTimersByTimeAsync(10_000);
    expect(api.token).toHaveBeenCalledTimes(1);
    expect(target.connect).toHaveBeenCalledTimes(1);
  });

  test('the server refuses a build that cannot encrypt, or has lost the key', () => {
    const engine = makeEngine(fakeApi(), engineMedia(async () => session()).target);
    const refused = (code: string, status: number) => ({
      code,
      status,
      callId: 10,
      conversationId: null,
      state: null,
      endReason: null,
    });
    expect(engine.outcomeForError(refused('CALL_UPDATE_REQUIRED', 426))).toBe('updateRequired');
    expect(engine.outcomeForError(refused('CALL_ENCRYPTION_UNAVAILABLE', 409))).toBe('encryptionFailed');
  });

  test('CALL_UPDATE_REQUIRED on start ends the call here and nothing connects', async () => {
    const { target } = engineMedia(async () => session());
    const api = fakeApi({
      start: jest.fn(async () => {
        throw new ApiError({ code: 'CALL_UPDATE_REQUIRED', message: 'Update Gocha to use calls.' } as never, 426);
      }),
    });
    const engine = makeEngine(api, target);
    await engine.start(5, 'audio', 'Sam');
    await flush();
    expect(engine.getSnapshot().session?.outcome).toBe('updateRequired');
    expect(target.connect).not.toHaveBeenCalled();
  });
});
