import AsyncStorage from '@react-native-async-storage/async-storage';

/**
 * Saved accounts (with their device tokens) live in the Keychain / Keystore
 * on native. These tests cover the one-time move out of AsyncStorage and the
 * rule that a storage problem never costs the session.
 */

const keychain = require('react-native-keychain').__mock as {
  state: {
    failWrites: boolean;
    failReads: boolean;
    hangReads: boolean;
    readDelayMs: number;
    writes: number;
    store: Map<string, unknown>;
  };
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

// Launches with an unreadable keychain wait through the read retries.
jest.setTimeout(30_000);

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

describe('a keychain that cannot be read is "unknown", not "signed out"', () => {
  const again = { ...account, deviceToken: 'device-token-7-new' };

  async function saveTwoAccounts(): Promise<void> {
    await launch((store) => {
      store.writeStoredAccounts([account, second]);
      store.writeActiveAccountId(7);
    });
  }

  test('a read error is reported as unread and nothing is deleted', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch((store) => {
      expect(store.readStoredAccounts()).toEqual([]);
      expect(store.isStoredAccountsUnread()).toBe(true);
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account, second]);

    keychain.state.failReads = false;
    await launch((store) => {
      expect(store.isStoredAccountsUnread()).toBe(false);
      expect(store.readStoredAccounts()).toEqual([account, second]);
    });
  });

  test('a real empty keychain is not unread', async () => {
    await launch((store) => {
      expect(store.readStoredAccounts()).toEqual([]);
      expect(store.isStoredAccountsUnread()).toBe(false);
    });
  });

  test('the accounts appear as soon as a retry can read them', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch(async (store) => {
      const recovered = jest.fn();
      store.subscribeToRecoveredAccounts(recovered);

      await expect(store.retryStoredAccountsRead()).resolves.toBe(false);
      expect(store.readStoredAccounts()).toEqual([]);
      expect(recovered).not.toHaveBeenCalled();

      keychain.state.failReads = false;
      await expect(store.retryStoredAccountsRead()).resolves.toBe(true);

      expect(store.isStoredAccountsUnread()).toBe(false);
      expect(store.readStoredAccounts()).toEqual([account, second]);
      expect(store.readActiveAccountId()).toBe(7);
      expect(recovered).toHaveBeenCalledTimes(1);
    });
  });

  test('signing in again while unread does not overwrite the other accounts', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch(async (store) => {
      // The app shows the sign-in screen and the user signs in to one account.
      store.writeStoredAccounts([again]);
      await flush();
      expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account, second]);

      keychain.state.failReads = false;
      await expect(store.retryStoredAccountsRead()).resolves.toBe(true);

      // The new token for account 7, and account 9 is back.
      expect(store.readStoredAccounts()).toEqual([again, second]);
    });

    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([again, second]);
    expect(await AsyncStorage.getItem(FALLBACK_KEY)).toBeNull();
  });

  test('a sign-in made while unread is merged at the next launch too', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch((store) => {
      store.writeStoredAccounts([again]);
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account, second]);

    // Still signed in when the keychain stays unreadable...
    await launch((store) => {
      expect(store.readStoredAccounts()).toEqual([again]);
      expect(store.isStoredAccountsUnread()).toBe(true);
    });

    // ...and complete again once it answers.
    keychain.state.failReads = false;
    await launch((store) => {
      expect(store.readStoredAccounts()).toEqual([again, second]);
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([again, second]);
  });

  test('the first write after the keychain recovers keeps what it holds', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch(async (store) => {
      keychain.state.failReads = false;
      store.writeStoredAccounts([again]);
      await flush();

      expect(store.isStoredAccountsUnread()).toBe(false);
      expect(store.readStoredAccounts()).toEqual([again, second]);
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([again, second]);
  });

  test('a sign-in queued behind a retry is not lost when the retry recovers', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch(async (store) => {
      keychain.state.failReads = false;
      const retry = store.retryStoredAccountsRead();
      // Written after the retry started: its disk write is queued behind it.
      store.writeStoredAccounts([again]);
      await expect(retry).resolves.toBe(true);
      await flush();

      expect(store.readStoredAccounts()).toEqual([again, second]);
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([again, second]);

    await launch((store) => {
      expect(store.readStoredAccounts()).toEqual([again, second]);
    });
  });

  test('a sign-in during a slow retry read is merged, not replaced', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch(async (store) => {
      keychain.state.failReads = false;
      keychain.state.readDelayMs = 50;
      const retry = store.retryStoredAccountsRead();
      await flush();
      // The keychain read is in flight; the user signs in meanwhile.
      store.writeStoredAccounts([again]);
      await expect(retry).resolves.toBe(true);
      keychain.state.readDelayMs = 0;
      await new Promise((resolve) => setTimeout(resolve, 200));

      expect(store.readStoredAccounts()).toEqual([again, second]);
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([again, second]);
    expect(await AsyncStorage.getItem(FALLBACK_KEY)).toBeNull();
  });

  test('an account signed out while unread stays signed out after recovery', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch(async (store) => {
      store.writeStoredAccounts([again]);
      store.clearAllStoredAccounts();
      await flush();
      // Nothing was destroyed while the keychain could not be read.
      expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account, second]);

      keychain.state.failReads = false;
      await expect(store.retryStoredAccountsRead()).resolves.toBe(true);
      await flush();

      // Account 7 was signed out and does not come back with its old token.
      expect(store.readStoredAccounts()).toEqual([second]);
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([second]);
  });

  test('a sign-out while unread is remembered across a restart', async () => {
    await saveTwoAccounts();

    keychain.state.failReads = true;
    await launch((store) => {
      store.writeStoredAccounts([again]);
      store.clearAllStoredAccounts();
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account, second]);

    // Still unreadable: signed out, nothing resurrected from plain storage.
    await launch((store) => {
      expect(store.readStoredAccounts()).toEqual([]);
      expect(store.isStoredAccountsUnread()).toBe(true);
    });

    keychain.state.failReads = false;
    await launch((store) => {
      expect(store.readStoredAccounts()).toEqual([second]);
    });
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([second]);
    expect(await AsyncStorage.getItem(FALLBACK_KEY)).toBeNull();
  });

  test('a keychain that never answers is unread, and hydration still finishes', async () => {
    await saveTwoAccounts();

    keychain.state.hangReads = true;
    jest.useFakeTimers();
    try {
      await jest.isolateModulesAsync(async () => {
        jest.doMock('@react-native-async-storage/async-storage', () => ({
          __esModule: true,
          default: AsyncStorage,
        }));
        const store = require('../src/accounts/accountStore');
        const hydration = store.hydrateStoredAccounts();
        await jest.advanceTimersByTimeAsync(15_000);
        await hydration;

        expect(store.isStoredAccountsUnread()).toBe(true);
        expect(store.readStoredAccounts()).toEqual([]);
      });
    } finally {
      jest.useRealTimers();
    }
    expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account, second]);
  });
});

test('a session written by an older build after this one is kept, with the other accounts', async () => {
  await launch((store) => {
    store.writeStoredAccounts([account, second]);
  });

  // The user went back to a build that only knows AsyncStorage and signed in there.
  const fromOlderBuild = { ...account, deviceToken: 'device-token-7-older-build' };
  await AsyncStorage.setItem(ACCOUNTS_KEY, JSON.stringify([fromOlderBuild]));

  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([fromOlderBuild, second]);
  });

  expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([fromOlderBuild, second]);
  expect(await AsyncStorage.getItem(ACCOUNTS_KEY)).toBeNull();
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

test('a sign-out the keychain refuses is retried at the next launch', async () => {
  await launch((store) => {
    store.writeStoredAccounts([account]);
  });

  await launch((store) => {
    keychain.state.failWrites = true;
    store.clearAllStoredAccounts();
  });
  // The keychain kept the old value, but a newer empty copy overrides it.
  expect(JSON.parse(keychain.valueFor(ACCOUNTS_KEY) ?? 'null')).toEqual([account]);

  keychain.state.failWrites = false;
  await launch((store) => {
    expect(store.readStoredAccounts()).toEqual([]);
  });
  expect(keychain.valueFor(ACCOUNTS_KEY) || null).toBeNull();
  expect(await AsyncStorage.getItem(FALLBACK_KEY)).toBeNull();
});
