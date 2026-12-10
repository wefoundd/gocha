import {
  readStoredChatDrafts,
  withChatDraft,
  withoutChatDraft,
  writeStoredChatDrafts,
} from '../src/chat/chatDraftsStore';

describe('chatDraftsStore', () => {
  let store: Map<string, string>;

  beforeEach(() => {
    store = new Map<string, string>();
    Object.defineProperty(global, 'localStorage', {
      value: {
        getItem: (key: string) => store.get(key) ?? null,
        setItem: (key: string, value: string) => {
          store.set(key, value);
        },
        removeItem: (key: string) => {
          store.delete(key);
        },
        clear: () => {
          store.clear();
        },
      },
      configurable: true,
    });
  });

  test('stores and reads a draft for a chat', () => {
    writeStoredChatDrafts(7, withChatDraft({}, '42', 'Hello there'));
    expect(readStoredChatDrafts(7)['42']?.text).toBe('Hello there');
  });

  test('removes a draft when text is blank', () => {
    const drafts = withChatDraft({}, '42', 'Hello there');
    expect(withChatDraft(drafts, '42', '   ')['42']).toBeUndefined();
    expect(withChatDraft(drafts, '42', 'Hello there')).toBe(drafts);
  });

  test('withoutChatDraft clears one chat draft', () => {
    const drafts = withChatDraft(withChatDraft({}, '42', 'Hi'), '7', 'Yo');
    expect(Object.keys(withoutChatDraft(drafts, '42'))).toEqual(['7']);
  });

  test('drafts saved before per-account keys move to the first account that reads them', () => {
    store.set('gocha.chat.drafts.v1', JSON.stringify({ '42': { text: 'old', updatedAt: 1 } }));

    expect(readStoredChatDrafts(11)['42']?.text).toBe('old');
    expect(store.has('gocha.chat.drafts.v1')).toBe(false);
    expect(readStoredChatDrafts(12)).toEqual({});
  });
});
