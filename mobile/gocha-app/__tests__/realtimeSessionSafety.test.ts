/**
 * Session rule (.cursor/rules/auth-session-stability.mdc): a socket error or a
 * refused channel authorisation must never sign the user out. Only `/api/me`
 * decides that. These tests drive the real socket wrapper and the real channel
 * authoriser against a fake transport and a failing server.
 */
import { authorizeRealtimeChannel } from '../src/api/chatSyncApi';
import { getActiveDeviceToken, setActiveDeviceToken } from '../src/api/client';
import {
  readActiveAccountId,
  readStoredAccounts,
  writeActiveAccountId,
  writeStoredAccounts,
} from '../src/accounts/accountStore';
import { parseRealtimeConfig, type RealtimeConfig } from '../src/realtime/realtimeConfig';
import {
  STABLE_AFTER_MS,
  UserSocket,
  retryDelayMs,
  type AuthorizeChannel,
  type RealtimeStatus,
} from '../src/realtime/userSocket';

const CONFIG = parseRealtimeConfig({
  key: 'local-key',
  host: '127.0.0.1',
  port: 8091,
  scheme: 'http',
  path: '',
}) as RealtimeConfig;

type Handler = (data: unknown) => void;

/** Stands in for pusher-js: it authorises a subscription the way the library does. */
class FakeClient {
  connection = {
    state: 'initialized',
    handlers: new Map<string, Handler>(),
    bind: (event: string, handler: Handler) => {
      this.connection.handlers.set(event, handler);
    },
  };
  channelHandlers = new Map<string, Handler>();
  global: ((event: string, data: unknown) => void) | null = null;
  connects = 0;
  disconnects = 0;
  subscribes = 0;

  constructor(private readonly authorize: AuthorizeChannel) {}

  setState(current: string): void {
    this.connection.state = current;
    this.connection.handlers.get('state_change')?.({ current });
  }

  subscribe(channelName: string) {
    this.subscribes += 1;
    this.channelHandlers = new Map();
    this.global = null;
    const channel = {
      bind: (event: string, handler: Handler) => {
        this.channelHandlers.set(event, handler);
      },
      bind_global: (handler: (event: string, data: unknown) => void) => {
        this.global = handler;
      },
      unbind_all: () => undefined,
    };
    if (this.connection.state === 'connected') {
      void this.authorizeNow(channelName);
    }
    return channel;
  }

  async authorizeNow(channelName: string): Promise<void> {
    try {
      await this.authorize('1.1', channelName);
      this.channelHandlers.get('pusher:subscription_succeeded')?.({});
    } catch (error) {
      this.channelHandlers.get('pusher:subscription_error')?.({ type: 'AuthError', error });
    }
  }

  unsubscribe(): void {}

  connect(): void {
    this.connects += 1;
  }

  disconnect(): void {
    this.disconnects += 1;
    this.connection.state = 'disconnected';
  }
}

function jsonResponse(status: number, body: unknown): Response {
  return { ok: status >= 200 && status < 300, status, json: async () => body } as Response;
}

const account = {
  userId: 5,
  label: 'ada@example.com',
  displayName: 'Ada',
  avatarUrl: null,
  deviceToken: 'device-token-5',
  primaryLoginChannel: 'email',
};

describe('realtime never signs the user out', () => {
  const fetchMock = jest.fn();
  let client: FakeClient;
  let statuses: RealtimeStatus[];
  let socket: UserSocket;

  beforeEach(() => {
    jest.useFakeTimers();
    fetchMock.mockReset();
    (globalThis as { fetch: unknown }).fetch = fetchMock;
    writeStoredAccounts([account]);
    writeActiveAccountId(account.userId);
    setActiveDeviceToken(account.deviceToken);
    statuses = [];
    socket = new UserSocket({
      config: CONFIG,
      userId: account.userId,
      authorize: authorizeRealtimeChannel,
      createClient: (_config, authorize) => {
        client = new FakeClient(authorize);
        return client;
      },
      onEvent: jest.fn(),
      onStatus: (status) => statuses.push(status),
      random: () => 0,
    });
  });

  afterEach(() => {
    socket.stop();
    jest.useRealTimers();
  });

  function expectSessionUntouched(): void {
    expect(getActiveDeviceToken()).toBe(account.deviceToken);
    expect(readActiveAccountId()).toBe(account.userId);
    expect(readStoredAccounts()).toEqual([account]);
    const urls = fetchMock.mock.calls.map(([url]) => String(url));
    // Nothing but the channel-auth endpoint (and the CSRF cookie a POST needs)
    // is ever called: no session check, no logout, no session clearing.
    for (const url of urls) {
      expect(url).toMatch(/\/api\/broadcasting\/auth$|\/sanctum\/csrf-cookie$/);
    }
  }

  it.each([
    [401, 'UNAUTHENTICATED'],
    [403, 'FORBIDDEN'],
    [419, 'CSRF_MISMATCH'],
    [429, 'RATE_LIMITED'],
    [500, 'INTERNAL'],
  ])('keeps the session when channel auth answers %i', async (status, code) => {
    fetchMock.mockImplementation(async () => jsonResponse(status, { code, message: 'no' }));

    socket.start();
    client.setState('connected');
    await client.authorizeNow('private-user.5');

    expect(statuses).not.toContain('live');
    expect(socket.getStatus()).toBe('down');
    expectSessionUntouched();

    // It tries again later, by itself, and the session is still untouched.
    const subscribesBefore = client.subscribes;
    await jest.advanceTimersByTimeAsync(retryDelayMs(0, () => 0) + 10);
    expect(client.subscribes).toBe(subscribesBefore + 1);
    expectSessionUntouched();
  });

  it('keeps the session when channel auth cannot reach the server', async () => {
    fetchMock.mockRejectedValue(new TypeError('Network request failed'));

    socket.start();
    client.setState('connected');
    await client.authorizeNow('private-user.5');

    expect(socket.getStatus()).toBe('down');
    expectSessionUntouched();
  });

  it('keeps the session when the socket fails, and reconnects with a growing delay', async () => {
    socket.start();
    client.connection.handlers.get('error')?.({ type: 'WebSocketError', error: { data: { code: 4001 } } });
    client.setState('unavailable');

    expect(socket.getStatus()).toBe('down');
    expect(client.disconnects).toBe(1);
    expectSessionUntouched();

    await jest.advanceTimersByTimeAsync(retryDelayMs(0, () => 0) + 10);
    expect(client.connects).toBe(1);

    // Still refused: the next wait is longer.
    client.setState('failed');
    await jest.advanceTimersByTimeAsync(retryDelayMs(0, () => 0) + 10);
    expect(client.connects).toBe(1);
    await jest.advanceTimersByTimeAsync(retryDelayMs(1, () => 0));
    expect(client.connects).toBe(2);
    expectSessionUntouched();
  });

  it('goes live after a successful subscription, and pauses without retrying', async () => {
    fetchMock.mockImplementation(async (url: string) =>
      String(url).endsWith('/api/broadcasting/auth')
        ? jsonResponse(200, { auth: 'local-key:signature' })
        : jsonResponse(204, {}),
    );

    socket.start();
    client.setState('connected');
    await client.authorizeNow('private-user.5');
    expect(socket.getStatus()).toBe('live');
    const authCall = fetchMock.mock.calls.find(([url]) => String(url).endsWith('/api/broadcasting/auth'));
    expect(authCall?.[1].headers.Authorization).toBe(`Bearer ${account.deviceToken}`);
    expect(JSON.parse(authCall?.[1].body)).toEqual({
      socket_id: '1.1',
      channel_name: 'private-user.5',
    });

    socket.pause();
    expect(socket.getStatus()).toBe('idle');
    await jest.advanceTimersByTimeAsync(120_000);
    expect(client.connects).toBe(0);

    socket.resume();
    expect(client.connects).toBe(1);
  });

  it('keeps the growing delay when a connection drops before it proved stable', async () => {
    fetchMock.mockImplementation(async (url: string) =>
      String(url).endsWith('/api/broadcasting/auth')
        ? jsonResponse(200, { auth: 'local-key:signature' })
        : jsonResponse(204, {}),
    );
    const goLive = async () => {
      client.setState('connected');
      await client.authorizeNow('private-user.5');
      expect(socket.getStatus()).toBe('live');
    };

    socket.start();
    await goLive();

    // Accepted, then dropped at once. The library would retry within a second;
    // the wrapper takes over instead.
    client.setState('connecting');
    expect(socket.getStatus()).toBe('down');
    expect(client.disconnects).toBe(1);
    await jest.advanceTimersByTimeAsync(retryDelayMs(0, () => 0) + 10);
    expect(client.connects).toBe(1);

    // Connects and drops again: the wait has grown, it did not start over.
    await goLive();
    client.setState('connecting');
    await jest.advanceTimersByTimeAsync(retryDelayMs(0, () => 0) + 10);
    expect(client.connects).toBe(1);
    await jest.advanceTimersByTimeAsync(retryDelayMs(1, () => 0));
    expect(client.connects).toBe(2);

    // A connection that stays up is stable: the next drop starts from the short wait.
    await goLive();
    await jest.advanceTimersByTimeAsync(STABLE_AFTER_MS + 10);
    client.setState('connecting');
    expect(socket.getStatus()).toBe('connecting');
    client.setState('unavailable');
    await jest.advanceTimersByTimeAsync(retryDelayMs(0, () => 0) + 10);
    expect(client.connects).toBe(3);
    expectSessionUntouched();
  });

  it('is off without a key or host', () => {
    expect(parseRealtimeConfig(null)).toBeNull();
    expect(parseRealtimeConfig(undefined)).toBeNull();
    expect(parseRealtimeConfig({ key: '', host: 'app.gocha.ai' })).toBeNull();
    expect(parseRealtimeConfig({ key: 'k', host: '' })).toBeNull();
    expect(parseRealtimeConfig({ key: 'k', host: 'app.gocha.ai', path: 'ws/' })).toEqual({
      key: 'k',
      host: 'app.gocha.ai',
      port: 443,
      scheme: 'https',
      path: '/ws',
    });
  });
});
