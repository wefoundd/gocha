/**
 * Silent device token rotation (docs/design/auth-tokens.md).
 *
 * What these tests protect: a rotation that fails for any reason leaves the
 * session exactly as it was, and a rotation that succeeds stores the new
 * token on the account it belongs to.
 */

type Modules = {
  client: typeof import('../src/api/client');
  store: typeof import('../src/accounts/accountStore');
  rotation: typeof import('../src/accounts/tokenRotation');
};

const keychain = require('react-native-keychain').__mock as {
  state: { failWrites: boolean };
  reset: () => void;
  valueFor: (key: string) => string | null;
};

const ACCOUNTS_KEY = 'gocha.accounts.v1';
const ROTATE_URL = 'https://app.gocha.ai/api/auth/token/rotate';

const ada = {
  userId: 7,
  label: 'ada@example.com',
  displayName: 'Ada',
  avatarUrl: null,
  deviceToken: 'ada-old',
  primaryLoginChannel: 'email',
};
const bob = { ...ada, userId: 9, label: 'bob@example.com', displayName: 'Bob', deviceToken: 'bob-old' };

const fetchMock = jest.fn();

function respond(status: number, body: unknown, headers: Record<string, string> = {}) {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: { get: (name: string) => headers[name] ?? null },
    json: async () => body,
  };
}

/** A fresh app launch signed in as Ada (active) and Bob. */
async function launch(): Promise<Modules> {
  jest.resetModules();
  const modules: Modules = {
    client: require('../src/api/client'),
    store: require('../src/accounts/accountStore'),
    rotation: require('../src/accounts/tokenRotation'),
  };
  await modules.store.hydrateStoredAccounts();
  modules.store.writeStoredAccounts([ada, bob]);
  modules.store.writeActiveAccountId(ada.userId);
  modules.client.setActiveDeviceToken(ada.deviceToken);
  await settle();
  return modules;
}

function settle(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}

function tokens(modules: Modules): Record<number, string> {
  return Object.fromEntries(
    modules.store.readStoredAccounts().map((account) => [account.userId, account.deviceToken]),
  );
}

function tokensOnDisk(): Record<number, string> {
  const raw = keychain.valueFor(ACCOUNTS_KEY);
  const accounts = raw ? (JSON.parse(raw) as Array<typeof ada>) : [];
  return Object.fromEntries(accounts.map((account) => [account.userId, account.deviceToken]));
}

beforeEach(() => {
  keychain.reset();
  fetchMock.mockReset();
  (globalThis as { fetch: unknown }).fetch = fetchMock;
});

afterEach(() => {
  jest.useRealTimers();
});

test('stores the rotated token on the active account and starts using it', async () => {
  const modules = await launch();
  fetchMock.mockResolvedValueOnce(respond(200, { rotated: true, deviceToken: 'ada-new', userId: 7 }));

  await expect(modules.rotation.rotateDeviceToken('ada-old')).resolves.toBe(true);
  await settle();

  expect(fetchMock).toHaveBeenCalledWith(
    ROTATE_URL,
    expect.objectContaining({
      method: 'POST',
      headers: expect.objectContaining({
        Authorization: 'Bearer ada-old',
        'X-Gocha-Token-Rotation': '1',
      }),
    }),
  );
  expect(tokens(modules)).toEqual({ 7: 'ada-new', 9: 'bob-old' });
  expect(tokensOnDisk()).toEqual({ 7: 'ada-new', 9: 'bob-old' });
  expect(modules.client.getActiveDeviceToken()).toBe('ada-new');
});

test('rotating another saved account leaves the active account alone', async () => {
  const modules = await launch();
  const rotated = jest.fn();
  modules.rotation.subscribeToRotatedAccounts(rotated);
  fetchMock.mockResolvedValueOnce(respond(200, { rotated: true, deviceToken: 'bob-new', userId: 9 }));

  await expect(modules.rotation.rotateDeviceToken('bob-old')).resolves.toBe(true);
  await settle();

  expect(tokens(modules)).toEqual({ 7: 'ada-old', 9: 'bob-new' });
  expect(tokensOnDisk()).toEqual({ 7: 'ada-old', 9: 'bob-new' });
  expect(modules.client.getActiveDeviceToken()).toBe('ada-old');
  expect(rotated).toHaveBeenCalledTimes(1);
});

test('a token answered for a different user is never stored', async () => {
  const modules = await launch();
  fetchMock.mockResolvedValueOnce(respond(200, { rotated: true, deviceToken: 'bob-new', userId: 9 }));

  await expect(modules.rotation.rotateDeviceToken('ada-old')).resolves.toBe(false);

  expect(tokens(modules)).toEqual({ 7: 'ada-old', 9: 'bob-old' });
  expect(modules.client.getActiveDeviceToken()).toBe('ada-old');
});

describe('a failed rotation never touches the session', () => {
  const failures: Array<[string, () => void]> = [
    ['429', () => fetchMock.mockResolvedValueOnce(respond(429, { code: 'RATE_LIMITED', message: 'Slow down.' }))],
    ['500', () => fetchMock.mockResolvedValueOnce(respond(500, { code: 'INTERNAL', message: 'Boom.' }))],
    ['503 without a JSON body', () =>
      fetchMock.mockResolvedValueOnce({
        ok: false,
        status: 503,
        headers: { get: () => null },
        json: async () => {
          throw new Error('not json');
        },
      })],
    ['401', () => fetchMock.mockResolvedValueOnce(respond(401, { code: 'UNAUTHENTICATED', message: 'Sign in required.' }))],
    ['a network error', () => fetchMock.mockRejectedValueOnce(new TypeError('Network request failed'))],
    ['a timeout', () => fetchMock.mockRejectedValueOnce(Object.assign(new Error('Aborted'), { name: 'AbortError' }))],
    ['a response without a token', () => fetchMock.mockResolvedValueOnce(respond(200, { rotated: true }))],
    ['rotation not being due', () => fetchMock.mockResolvedValueOnce(respond(200, { rotated: false }))],
  ];

  test.each(failures)('%s', async (_name, arrange) => {
    const modules = await launch();
    const rotated = jest.fn();
    modules.rotation.subscribeToRotatedAccounts(rotated);
    arrange();

    await expect(modules.rotation.rotateDeviceToken('ada-old')).resolves.toBe(false);
    await settle();

    expect(tokens(modules)).toEqual({ 7: 'ada-old', 9: 'bob-old' });
    expect(tokensOnDisk()).toEqual({ 7: 'ada-old', 9: 'bob-old' });
    expect(modules.store.readActiveAccountId()).toBe(7);
    expect(modules.client.getActiveDeviceToken()).toBe('ada-old');
    expect(rotated).not.toHaveBeenCalled();
  });
});

test('a new token that cannot be written to disk is not used', async () => {
  const modules = await launch();
  const asyncStorage = require('@react-native-async-storage/async-storage').default;
  // Neither the secure store nor the plain fallback accepts the write.
  keychain.state.failWrites = true;
  jest.spyOn(asyncStorage, 'setItem').mockRejectedValue(new Error('disk full'));
  fetchMock.mockResolvedValueOnce(respond(200, { rotated: true, deviceToken: 'ada-new', userId: 7 }));

  await expect(modules.rotation.rotateDeviceToken('ada-old')).resolves.toBe(false);

  expect(tokens(modules)).toEqual({ 7: 'ada-old', 9: 'bob-old' });
  expect(tokensOnDisk()).toEqual({ 7: 'ada-old', 9: 'bob-old' });
  expect(modules.client.getActiveDeviceToken()).toBe('ada-old');
});

test('an account signed out while its rotation was in flight does not come back', async () => {
  const modules = await launch();
  let answer: (value: unknown) => void = () => undefined;
  fetchMock.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));

  const pending = modules.rotation.rotateDeviceToken('bob-old');
  modules.store.writeStoredAccounts([ada]);
  answer(respond(200, { rotated: true, deviceToken: 'bob-new', userId: 9 }));

  await expect(pending).resolves.toBe(false);
  await settle();
  expect(tokens(modules)).toEqual({ 7: 'ada-old' });
  expect(tokensOnDisk()).toEqual({ 7: 'ada-old' });
});

test('runs one rotation per token at a time and backs off after a failure', async () => {
  jest.useFakeTimers({ doNotFake: ['setTimeout', 'setImmediate', 'nextTick'] });
  const modules = await launch();
  fetchMock.mockResolvedValueOnce(respond(503, { code: 'INTERNAL', message: 'Down.' }));

  const [first, second] = await Promise.all([
    modules.rotation.rotateDeviceToken('ada-old'),
    modules.rotation.rotateDeviceToken('ada-old'),
  ]);
  expect([first, second]).toEqual([false, false]);
  expect(fetchMock).toHaveBeenCalledTimes(1);

  // Hints keep arriving on every response; they must not hammer the API.
  await modules.rotation.rotateDeviceToken('ada-old');
  expect(fetchMock).toHaveBeenCalledTimes(1);

  jest.setSystemTime(Date.now() + 6 * 60_000);
  fetchMock.mockResolvedValueOnce(respond(200, { rotated: true, deviceToken: 'ada-new', userId: 7 }));
  await expect(modules.rotation.rotateDeviceToken('ada-old')).resolves.toBe(true);
  expect(tokens(modules)).toEqual({ 7: 'ada-new', 9: 'bob-old' });
});

test('a late hint for a token that was already replaced does not ask the API again', async () => {
  const modules = await launch();
  fetchMock.mockResolvedValueOnce(respond(200, { rotated: true, deviceToken: 'ada-new', userId: 7 }));
  await expect(modules.rotation.rotateDeviceToken('ada-old')).resolves.toBe(true);

  // A response to a request sent before the rotation still says "due". Asking
  // again would make the API replace the successor this device just stored.
  await expect(modules.rotation.rotateDeviceToken('ada-old')).resolves.toBe(false);

  expect(fetchMock).toHaveBeenCalledTimes(1);
  expect(tokens(modules)).toEqual({ 7: 'ada-new', 9: 'bob-old' });
});

test('a rotation hint on any response rotates the token that made the request', async () => {
  const modules = await launch();
  modules.rotation.installTokenRotation();
  const user = { id: 7, displayName: 'Ada' };

  fetchMock.mockImplementation(async (url: string) =>
    url === ROTATE_URL
      ? respond(200, { rotated: true, deviceToken: 'ada-new', userId: 7 })
      : respond(200, { user }, { 'X-Gocha-Token-Rotate': 'due' }),
  );

  await expect(modules.client.fetchCurrentUser()).resolves.toEqual(user);
  await settle();
  await settle();

  expect(fetchMock.mock.calls[0][1].headers).toEqual(
    expect.objectContaining({ Authorization: 'Bearer ada-old', 'X-Gocha-Token-Rotation': '1' }),
  );
  expect(tokens(modules)).toEqual({ 7: 'ada-new', 9: 'bob-old' });

  fetchMock.mockClear();
  fetchMock.mockResolvedValueOnce(respond(200, { user }));
  await modules.client.fetchCurrentUser();
  expect(fetchMock.mock.calls[0][1].headers.Authorization).toBe('Bearer ada-new');
});

test('the request that carried the hint succeeds even when rotation then fails', async () => {
  const modules = await launch();
  modules.rotation.installTokenRotation();
  const user = { id: 7, displayName: 'Ada' };

  fetchMock.mockImplementation(async (url: string) => {
    if (url === ROTATE_URL) {
      throw new TypeError('Network request failed');
    }
    return respond(200, { user }, { 'X-Gocha-Token-Rotate': 'due' });
  });

  await expect(modules.client.fetchCurrentUser()).resolves.toEqual(user);
  await settle();

  expect(tokens(modules)).toEqual({ 7: 'ada-old', 9: 'bob-old' });
  expect(modules.client.getActiveDeviceToken()).toBe('ada-old');
  // And the session check still works with the old token afterwards.
  await expect(modules.client.fetchCurrentUser()).resolves.toEqual(user);
});
