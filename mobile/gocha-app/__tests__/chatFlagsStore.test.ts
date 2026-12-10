import AsyncStorage from '@react-native-async-storage/async-storage';

import type { ChatFlags } from '../src/chat/types';

/**
 * Mute, hidden and locked are owned by the server (1A-09). The store shows a
 * change at once, undoes it when the save fails, and keeps a copy on the
 * device for each account. The lock PINs stay on the device.
 */
type Modules = {
  kv: typeof import('../src/chat/accountScopedKv');
  store: typeof import('../src/chat/chatPreferencesStore');
  save: jest.Mock;
};

const OFF: ChatFlags = {
  muted: false,
  muteUntil: null,
  hidden: false,
  locked: false,
};

beforeEach(async () => {
  await AsyncStorage.clear();
});

// Each isolated require is a fresh app launch sharing the same "disk".
async function launch(
  run: (modules: Modules) => Promise<void> | void,
): Promise<void> {
  await jest.isolateModulesAsync(async () => {
    const save = jest.fn();
    jest.doMock('@react-native-async-storage/async-storage', () => ({
      __esModule: true,
      default: AsyncStorage,
    }));
    jest.doMock('../src/api/client', () => ({
      __esModule: true,
      updateConversationPreferences: save,
    }));
    await run({
      kv: require('../src/chat/accountScopedKv'),
      store: require('../src/chat/chatPreferencesStore'),
      save,
    });
  });
  await new Promise(resolve => setImmediate(resolve));
}

test('a change shows at once, is saved on the server and survives a restart per account', async () => {
  await launch(async ({ kv, store, save }) => {
    await kv.hydrateAccountState([7, 9]);
    save.mockResolvedValue({
      muted: false,
      mutedUntil: null,
      hidden: false,
      locked: true,
    });
    const seen: ChatFlags[] = [];

    const saved = store.saveChatFlags({
      userId: 7,
      chatId: '42',
      current: OFF,
      patch: { locked: true },
      apply: (_id, flags) => seen.push(flags),
    });

    // Shown before the server answers, and a list refresh in between cannot undo it.
    expect(seen).toEqual([{ ...OFF, locked: true }]);
    expect(
      store.withPendingChatFlags(7, [{ id: '42', ...OFF }])[0].locked,
    ).toBe(true);
    expect(
      store.withPendingChatFlags(9, [{ id: '42', ...OFF }])[0].locked,
    ).toBe(false);

    expect(await saved).toBe(true);
    expect(save).toHaveBeenCalledWith(42, { locked: true });
    expect(
      store.withPendingChatFlags(7, [{ id: '42', ...OFF }])[0].locked,
    ).toBe(false);
  });

  await launch(async ({ kv, store }) => {
    await kv.hydrateAccountState([7, 9]);
    expect(store.readCachedChatFlags(7)).toEqual({
      '42': { ...OFF, locked: true },
    });
    expect(store.readCachedChatFlags(9)).toEqual({});
  });
});

test('a failed save puts the last confirmed state back', async () => {
  await launch(async ({ kv, store, save }) => {
    await kv.hydrateAccountState([7]);
    save.mockRejectedValue(new Error('offline'));
    const seen: ChatFlags[] = [];

    const saved = await store.saveChatFlags({
      userId: 7,
      chatId: '42',
      current: OFF,
      patch: { muted: true, muteUntil: Date.UTC(2026, 11, 11, 12) },
      apply: (_id, flags) => seen.push(flags),
    });

    expect(saved).toBe(false);
    expect(save).toHaveBeenCalledWith(42, {
      muted: true,
      mutedUntil: '2026-12-11T12:00:00.000Z',
    });
    expect(seen.map(flags => flags.muted)).toEqual([true, false]);
    expect(store.readCachedChatFlags(7)).toEqual({});
  });
});

test('when two changes overlap, only the newest answer decides what is shown', async () => {
  await launch(async ({ kv, store, save }) => {
    await kv.hydrateAccountState([7]);
    let answerFirst: (value: unknown) => void = () => undefined;
    save
      .mockImplementationOnce(
        () => new Promise(resolve => (answerFirst = resolve)),
      )
      .mockResolvedValueOnce({
        muted: false,
        mutedUntil: null,
        hidden: false,
        locked: false,
      });
    const seen: ChatFlags[] = [];
    const apply = (_id: string, flags: ChatFlags) => seen.push(flags);

    const hide = store.saveChatFlags({
      userId: 7,
      chatId: '42',
      current: OFF,
      patch: { hidden: true },
      apply,
    });
    const unhide = store.saveChatFlags({
      userId: 7,
      chatId: '42',
      current: { ...OFF, hidden: true },
      patch: { hidden: false },
      apply,
    });
    await unhide;
    // The slow first answer arrives last and must not bring "hidden" back.
    answerFirst({
      muted: false,
      mutedUntil: null,
      hidden: true,
      locked: false,
    });
    await hide;

    expect(seen[seen.length - 1].hidden).toBe(false);
    expect(store.readCachedChatFlags(7)).toEqual({});
  });
});

test('the lock PINs stay on the device: one shared web copy goes to the first account, once', async () => {
  await launch(async ({ kv, store }) => {
    await kv.hydrateAccountState([7, 9]);
    store.writeStoredChatPreferences(7, {
      ...store.DEFAULT_CHAT_PREFERENCES,
      chatLockPin: '4821',
    });
  });

  await launch(async ({ kv, store, save }) => {
    await kv.hydrateAccountState([7, 9]);
    // Kept across a restart on native, for that account only, and never sent anywhere.
    expect(store.readStoredChatPreferences(7).chatLockPin).toBe('4821');
    expect(store.readStoredChatPreferences(9).chatLockPin).toBeNull();
    expect(save).not.toHaveBeenCalled();
  });

  // Web builds before 1A-09 kept one copy for every account under the bare key.
  const storage = new Map<string, string>([
    [
      'gocha.chat.preferences.v1',
      JSON.stringify({ chatLockPin: '1357', hiddenChatsPin: '2468' }),
    ],
  ]);
  Object.defineProperty(globalThis, 'localStorage', {
    configurable: true,
    value: {
      getItem: (key: string) => storage.get(key) ?? null,
      setItem: (key: string, value: string) => void storage.set(key, value),
      removeItem: (key: string) => void storage.delete(key),
    },
  });
  try {
    await launch(({ store }) => {
      expect(store.readStoredChatPreferences(7).chatLockPin).toBe('1357');
      expect(store.readStoredChatPreferences(7).hiddenChatsPin).toBe('2468');
      expect(store.readStoredChatPreferences(9).chatLockPin).toBeNull();
      expect(storage.has('gocha.chat.preferences.v1')).toBe(false);
    });
  } finally {
    delete (globalThis as { localStorage?: unknown }).localStorage;
  }
});
