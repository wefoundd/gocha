import AsyncStorage from '@react-native-async-storage/async-storage';

/**
 * The install's push device id (docs/design/push.md, section 3): valid for the
 * server, the same for the whole install, kept in AsyncStorage (wiped with the
 * app), and never able to break the sign-out it rides along with.
 */
type DeviceIdModule = typeof import('../src/push/deviceId');

const KEY = 'gocha.device.id.v1';
const SERVER_PATTERN = /^[A-Za-z0-9._:-]{8,128}$/;

beforeEach(async () => {
  await AsyncStorage.clear();
});

// Each isolated require is a fresh app launch sharing the same "disk".
async function launch(run: (module: DeviceIdModule) => Promise<void> | void): Promise<void> {
  await jest.isolateModulesAsync(async () => {
    jest.doMock('@react-native-async-storage/async-storage', () => ({
      __esModule: true,
      default: AsyncStorage,
    }));
    await run(require('../src/push/deviceId'));
  });
  await new Promise((resolve) => setImmediate(resolve));
}

test('a new id is a random v4 UUID the server accepts', async () => {
  await launch(({ createDeviceId, isValidDeviceId }) => {
    const id = createDeviceId();
    expect(id).toMatch(SERVER_PATTERN);
    expect(id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    expect(isValidDeviceId(id)).toBe(true);
    expect(createDeviceId()).not.toBe(id);

    const fixed = createDeviceId((length) => new Uint8Array(length).fill(0xff));
    expect(fixed).toBe('ffffffff-ffff-4fff-bfff-ffffffffffff');
  });
});

test('the server rule is mirrored', async () => {
  await launch(({ isValidDeviceId }) => {
    expect(isValidDeviceId('abc.DEF_1:2-3')).toBe(true);
    expect(isValidDeviceId('short')).toBe(false);
    expect(isValidDeviceId('x'.repeat(129))).toBe(false);
    expect(isValidDeviceId('has space-1234')).toBe(false);
    expect(isValidDeviceId(12345678)).toBe(false);
    expect(isValidDeviceId(null)).toBe(false);
  });
});

test('the id is created once and survives a restart, in AsyncStorage', async () => {
  let first = '';
  await launch(async ({ hydrateDeviceId, getDeviceId }) => {
    await hydrateDeviceId();
    first = getDeviceId() ?? '';
    expect(first).toMatch(SERVER_PATTERN);
    expect(getDeviceId()).toBe(first);
  });

  expect(await AsyncStorage.getItem(KEY)).toBe(first);

  await launch(async ({ hydrateDeviceId, getDeviceId, deviceIdHeaders }) => {
    await hydrateDeviceId();
    expect(getDeviceId()).toBe(first);
    expect(deviceIdHeaders()).toEqual({ 'X-Gocha-Device-Id': first });
  });
});

test('a wiped install gets a new id', async () => {
  let first = '';
  await launch(async ({ hydrateDeviceId, getDeviceId }) => {
    await hydrateDeviceId();
    first = getDeviceId() ?? '';
  });
  await AsyncStorage.clear();
  await launch(async ({ hydrateDeviceId, getDeviceId }) => {
    await hydrateDeviceId();
    const second = getDeviceId();
    expect(second).toMatch(SERVER_PATTERN);
    expect(second).not.toBe(first);
  });
});

test('a stored value the server would refuse is replaced', async () => {
  await AsyncStorage.setItem(KEY, 'bad id');
  await launch(async ({ hydrateDeviceId, getDeviceId }) => {
    await hydrateDeviceId();
    const id = getDeviceId();
    expect(id).toMatch(SERVER_PATTERN);
    expect(id).not.toBe('bad id');
  });
});

test('web keeps the id in localStorage', async () => {
  const data = new Map<string, string>();
  const storage = {
    getItem: (key: string) => data.get(key) ?? null,
    setItem: (key: string, value: string) => void data.set(key, value),
    removeItem: (key: string) => void data.delete(key),
  };
  (globalThis as { localStorage?: unknown }).localStorage = storage;
  try {
    let first = '';
    await launch(({ getDeviceId }) => {
      first = getDeviceId() ?? '';
    });
    expect(data.get(KEY)).toBe(first);
    await launch(({ getDeviceId }) => {
      expect(getDeviceId()).toBe(first);
    });
  } finally {
    delete (globalThis as { localStorage?: unknown }).localStorage;
  }
});

test('broken storage leaves the header out instead of failing the request', async () => {
  await jest.isolateModulesAsync(async () => {
    jest.doMock('../src/accounts/memoryKv', () => ({
      hydrateMemoryKv: async () => undefined,
      memoryKvGet: () => {
        throw new Error('disk');
      },
      memoryKvSet: () => {
        throw new Error('disk');
      },
    }));
    const { getDeviceId, deviceIdHeaders } = require('../src/push/deviceId') as DeviceIdModule;
    expect(getDeviceId()).toBeNull();
    expect(deviceIdHeaders()).toEqual({});
  });
});
