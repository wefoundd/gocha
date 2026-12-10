import AsyncStorage from '@react-native-async-storage/async-storage';

/**
 * On native, drafts, lists, labels and disappearing settings used to live only
 * in memory. They are now saved per account and survive a restart.
 */
type Modules = {
  kv: typeof import('../src/chat/accountScopedKv');
  drafts: typeof import('../src/chat/chatDraftsStore');
  lists: typeof import('../src/chat/chatListsStore');
};

beforeEach(async () => {
  await AsyncStorage.clear();
});

// Each isolated require is a fresh app launch sharing the same "disk".
async function launch(run: (modules: Modules) => Promise<void> | void): Promise<void> {
  await jest.isolateModulesAsync(async () => {
    jest.doMock('@react-native-async-storage/async-storage', () => ({
      __esModule: true,
      default: AsyncStorage,
    }));
    await run({
      kv: require('../src/chat/accountScopedKv'),
      drafts: require('../src/chat/chatDraftsStore'),
      lists: require('../src/chat/chatListsStore'),
    });
  });
  await new Promise((resolve) => setImmediate(resolve));
}

test('each account keeps its own state across a restart, and sign-out clears only that account', async () => {
  await launch(async ({ kv, drafts, lists }) => {
    await kv.hydrateAccountState([7, 9]);
    drafts.writeStoredChatDrafts(7, { '42': { text: 'from Ada', updatedAt: 1 } });
    drafts.writeStoredChatDrafts(9, { '42': { text: 'from Ben', updatedAt: 2 } });
    lists.writeStoredChatLists(7, [{ id: 'l1', name: 'Work', chatIds: ['42'], muted: false }]);
  });

  await launch(async ({ kv, drafts, lists }) => {
    // Nothing is read before the disk copy is loaded.
    expect(drafts.readStoredChatDrafts(7)).toEqual({});
    await kv.hydrateAccountState([7, 9]);

    expect(drafts.readStoredChatDrafts(7)['42']?.text).toBe('from Ada');
    expect(drafts.readStoredChatDrafts(9)['42']?.text).toBe('from Ben');
    expect(lists.readStoredChatLists(7).map((list) => list.name)).toEqual(['Work']);
    expect(lists.readStoredChatLists(9)).toEqual([]);

    kv.clearAccountState(7);
    expect(drafts.readStoredChatDrafts(7)).toEqual({});
  });

  expect(await AsyncStorage.getItem('gocha.chat.drafts.v1:7')).toBeNull();
  expect(await AsyncStorage.getItem('gocha.chat.lists.v1:7')).toBeNull();
  expect(await AsyncStorage.getItem('gocha.chat.drafts.v1:9')).not.toBeNull();
});
