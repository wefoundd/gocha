import AsyncStorage from '@react-native-async-storage/async-storage';

/**
 * Saved accounts (with their device tokens) live in the Keychain / Keystore
 * on native. These tests cover the one-time move out of AsyncStorage and the
 * rule that a storage problem never costs the session.
 */

const keychain = require('react-native-keychain').__mock as {
  state: { failWrites: boolean; failReads: boolean; writes: number; store: Map<string, unknown> };
  reset: () => void;
  valueFor: (key: string) => string | null;
};

const ACCOUNTS_KEY = 'gocha.accounts.v1';
const ACTIVE_KEY = 'gocha.accounts.active.v1';
const FALLBACK_KEY = 'gocha.accounts.v1.fallback';

const account = {
  userId: 7,
  label: 'ada@example.com',
  displayName: 'Ada',
  avatarUrl: null,
  deviceToken: 'device-token-7',
  primaryLoginChannel: 'email',
};
const second = { ...account, userId: 9, label: 'bob@example.com', deviceToken: 'device-token-9' };

function flush(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 10));
}

/** One app launch sharing the same "disk"; resolves after pending writes. */
async function launch<T>(
  run: (store: typeof import('../src/accounts/accountStore')) => T | Promise<T>,
): Promise<T> {
  let result!: T;
  await jest.isolateModulesAsync(async () => {
    jest.doMock('@react-native-async-storage/async-storage', () => ({
      __esModule: true,
      default: AsyncStorage,
    }));
    const store = require('../src/accounts/accountStore');
    await store.hydrateStoredAccounts();
    result = await run(store);
    await flush();
  });
  return result;
}

beforeEach(async () => {
  await AsyncStorage.clear();
  keychain.reset();
});

test('accounts saved by an older build move to the keychain once and stay signed in', async () => {
  await AsyncStorage.setItem(ACCOUNTS_KEY, JSON.stringify([account, second]));
  await AsyncStorage.setItem(ACTIVE_KEY, '9');

  await launch((store) => {
    // Both accounts and the active one are there on the very first launch.
    expect(store.readStoredAccounts()).toEqual([account, second]);
    expect(store.readActiveAccountId()).toBe(9);
  });

  expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account, second]);
  expect(await AsyncStorage.getItem(ACCOUNTS_KEY)).toBeNull();
  expect(await AsyncStorage.getItem(ACTIVE_KEY)).toBe('9');
  const writesAfterMigration = keychain.state.writes;
  expect(writesAfterMigration).toBe(1);

  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([account, second]);
    expect(store.readActiveAccountId()).toBe(9);
  });

  // Nothing left to migrate on later launches.
  expect(keychain.state.writes).toBe(writesAfterMigration);
});

test('new sign-ins are written to the keychain, not to AsyncStorage', async () => {
  await launch((store) => {
    store.writeStoredAccounts([account]);
    store.writeActiveAccountId(7);
  });

  expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account]);
  const plain = await AsyncStorage.getMany([ACCOUNTS_KEY, FALLBACK_KEY]);
  expect(plain[ACCOUNTS_KEY]).toBeNull();
  expect(plain[FALLBACK_KEY]).toBeNull();
});

test('the plain copy is kept when the keychain refuses the migration', async () => {
  await AsyncStorage.setItem(ACCOUNTS_KEY, JSON.stringify([account]));
  keychain.state.failWrites = true;

  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([account]);
  });

  expect(keychain.valueFor(ACCOUNTS_KEY)).toBeNull();
  expect(await AsyncStorage.getItem(ACCOUNTS_KEY)).toBe(JSON.stringify([account]));

  // Still signed in at the next launch, and the migration is retried.
  keychain.state.failWrites = false;
  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([account]);
  });

  expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account]);
  expect(await AsyncStorage.getItem(ACCOUNTS_KEY)).toBeNull();
  expect(await AsyncStorage.getItem(FALLBACK_KEY)).toBeNull();
});

test('a write the keychain refuses still survives a restart', async () => {
  await launch((store) => {
    store.writeStoredAccounts([account]);
  });

  const rotated = { ...account, deviceToken: 'device-token-7-rotated' };
  await launch(async (store) => {
    keychain.state.failWrites = true;
    store.writeStoredAccounts([rotated]);
  });

  // The keychain still holds the older list; the newer one is in the fallback.
  expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account]);
  expect(await AsyncStorage.getItem(FALLBACK_KEY)).not.toBeNull();

  keychain.state.failWrites = false;
  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([rotated]);
  });

  expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([rotated]);
  expect(await AsyncStorage.getItem(FALLBACK_KEY)).toBeNull();
});

test('an unreadable keychain deletes nothing', async () => {
  await launch((store) => {
    store.writeStoredAccounts([account]);
  });

  keychain.state.failReads = true;
  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([]);
  });

  // The saved session is still there once the keychain answers again.
  keychain.state.failReads = false;
  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([account]);
  });
});

test('signing out removes the accounts from the keychain and from plain storage', async () => {
  await AsyncStorage.setItem(ACCOUNTS_KEY, JSON.stringify([account]));
  await AsyncStorage.setItem(ACTIVE_KEY, '7');

  await launch((store) => {
    store.clearAllStoredAccounts();
  });

  expect(keychain.valueFor(ACCOUNTS_KEY)).toBeNull();
  expect(await AsyncStorage.getItem(ACCOUNTS_KEY)).toBeNull();
  expect(await AsyncStorage.getItem(FALLBACK_KEY)).toBeNull();
  expect(await AsyncStorage.getItem(ACTIVE_KEY)).toBeNull();

  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([]);
  });
});
