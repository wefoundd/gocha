/**
 * Chat links from notifications: `/?account=<id>&conversation=<id>` on web
 * (push.md, section 7) and `openChatFromNotification` on native. Only valid
 * ids get through; anything else does nothing.
 */
type ChatLinkModule = typeof import('../src/notifications/chatLink');

function load(): ChatLinkModule {
  let module: ChatLinkModule | null = null;
  jest.isolateModules(() => {
    module = require('../src/notifications/chatLink');
  });
  return module as unknown as ChatLinkModule;
}

describe('parseChatLinkTarget', () => {
  const { parseChatLinkTarget } = load();

  test('numbers and digit strings (push data is strings)', () => {
    expect(parseChatLinkTarget({ accountId: 3, conversationId: 42 })).toEqual({
      accountId: 3,
      conversationId: 42,
    });
    expect(parseChatLinkTarget({ accountId: '3', conversationId: '42' })).toEqual({
      accountId: 3,
      conversationId: 42,
    });
  });

  test.each([
    [0, 42],
    [-3, 42],
    [3.5, 42],
    ['03', '42'],
    ['3', '4 2'],
    ['3', '42abc'],
    ['3', ''],
    ['3', '99999999999999999999'],
    [Number.NaN, 42],
    [null, 42],
    [undefined, 42],
    [{}, 42],
    [3, undefined],
  ])('refuses %p / %p', (accountId, conversationId) => {
    expect(parseChatLinkTarget({ accountId, conversationId })).toBeNull();
  });
});

describe('parseChatLinkSearch', () => {
  const { parseChatLinkSearch } = load();

  test('the push link, in any order, with other keys around', () => {
    expect(parseChatLinkSearch('?account=3&conversation=42')).toEqual({
      accountId: 3,
      conversationId: 42,
    });
    expect(parseChatLinkSearch('conversation=42&utm=x&account=3')).toEqual({
      accountId: 3,
      conversationId: 42,
    });
  });

  test.each([
    [''],
    ['?'],
    ['?account=3'],
    ['?conversation=42'],
    ['?account=3&conversation=abc'],
    ['?account=3&account=4&conversation=42'],
    ['?account=3&conversation=42&conversation=43'],
    ['?account=%E0%A4%A&conversation=42'],
    ['?accounts=3&conversation=42'],
  ])('nothing for %p', (search) => {
    expect(parseChatLinkSearch(search)).toBeNull();
  });
});

describe('stripChatLinkSearch', () => {
  const { stripChatLinkSearch } = load();

  test('drops only the link keys', () => {
    expect(stripChatLinkSearch('?account=3&conversation=42')).toBe('');
    expect(stripChatLinkSearch('?a=1&account=3&conversation=42&b=2')).toBe('?a=1&b=2');
    expect(stripChatLinkSearch('?a=1')).toBe('?a=1');
    expect(stripChatLinkSearch('')).toBe('');
  });
});

describe('the pending request', () => {
  test('a valid tap is held until carried out; an invalid one does nothing', () => {
    const link = load();
    const seen: Array<unknown> = [];
    const unsubscribe = link.subscribeChatLink(() => seen.push(link.getPendingChatLink()));

    expect(link.openChatFromNotification({ accountId: 'x', conversationId: 1 })).toBe(false);
    expect(link.getPendingChatLink()).toBeNull();

    expect(link.openChatFromNotification({ accountId: '3', conversationId: '42' })).toBe(true);
    const first = link.getPendingChatLink();
    expect(first).toEqual({ accountId: 3, conversationId: 42 });

    // A newer tap replaces it; finishing the older one leaves the newer in place.
    link.openChatFromNotification({ accountId: 3, conversationId: 43 });
    const second = link.getPendingChatLink();
    link.finishChatLink(first!);
    expect(link.getPendingChatLink()).toBe(second);
    link.finishChatLink(second!);
    expect(link.getPendingChatLink()).toBeNull();

    expect(seen).toHaveLength(3);
    unsubscribe();
  });
});

describe('takeChatLinkFromLocation (web)', () => {
  const realWindow = (globalThis as { window?: unknown }).window;

  afterEach(() => {
    (globalThis as { window?: unknown }).window = realWindow;
  });

  function fakeWindow(search: string) {
    const replaceState = jest.fn();
    (globalThis as { window?: unknown }).window = {
      location: { pathname: '/', search, hash: '' },
      history: { state: null, replaceState },
    };
    return replaceState;
  }

  test('takes the link and cleans the address', () => {
    const replaceState = fakeWindow('?account=3&conversation=42&ref=push');
    const link = load();
    link.takeChatLinkFromLocation();
    expect(link.getPendingChatLink()).toEqual({ accountId: 3, conversationId: 42 });
    expect(replaceState).toHaveBeenCalledWith(null, '', '/?ref=push');
  });

  test('an invalid link is removed from the address but opens nothing', () => {
    const replaceState = fakeWindow('?account=3&conversation=nope');
    const link = load();
    link.takeChatLinkFromLocation();
    expect(link.getPendingChatLink()).toBeNull();
    expect(replaceState).toHaveBeenCalledWith(null, '', '/');
  });

  test('an address without a link is left alone', () => {
    const replaceState = fakeWindow('?ref=x');
    const link = load();
    link.takeChatLinkFromLocation();
    expect(link.getPendingChatLink()).toBeNull();
    expect(replaceState).not.toHaveBeenCalled();
  });

  test('native (no history) does nothing', () => {
    (globalThis as { window?: unknown }).window = {};
    const link = load();
    expect(() => link.takeChatLinkFromLocation()).not.toThrow();
    expect(link.getPendingChatLink()).toBeNull();
  });
});
