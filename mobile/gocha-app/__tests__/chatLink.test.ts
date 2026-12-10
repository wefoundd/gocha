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
    // Keys are decoded as parse decodes them, so an encoded key cannot stay behind.
    expect(stripChatLinkSearch('?%61ccount=3&conversatio%6E=42&a=1')).toBe('?a=1');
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
    expect(first).toEqual({ accountId: 3, conversationId: 42, source: 'app' });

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
    // From the address bar: untrusted, never switches by itself.
    expect(link.getPendingChatLink()).toEqual({ accountId: 3, conversationId: 42, source: 'url' });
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

describe('planChatLink', () => {
  const { planChatLink } = load();
  const accounts = [
    { userId: 3, deviceToken: 'tok-3', displayName: 'Ann', label: 'ann@example.test' },
    { userId: 4, deviceToken: 'tok-4', displayName: '', label: 'ben@example.test' },
    // Linked on another device, never signed in here.
    { userId: 5, deviceToken: '', displayName: 'Cy', label: 'cy@example.test' },
  ];
  const link = (accountId: number, source: 'app' | 'url') => ({ accountId, conversationId: 42, source });

  test('the active account opens the chat, from anywhere', () => {
    expect(planChatLink(link(3, 'url'), 3, accounts)).toEqual({ kind: 'open' });
    expect(planChatLink(link(3, 'app'), 3, accounts)).toEqual({ kind: 'open' });
  });

  test('another saved account: an address asks, the app switches', () => {
    expect(planChatLink(link(4, 'url'), 3, accounts)).toEqual({
      kind: 'confirm',
      accountName: 'ben@example.test',
    });
    expect(planChatLink(link(4, 'app'), 3, accounts)).toEqual({ kind: 'switch' });
  });

  test('an account not signed in on this device goes to the chat list', () => {
    expect(planChatLink(link(99, 'url'), 3, accounts)).toEqual({ kind: 'list' });
    expect(planChatLink(link(99, 'app'), 3, accounts)).toEqual({ kind: 'list' });
    expect(planChatLink(link(5, 'app'), 3, accounts)).toEqual({ kind: 'list' });
  });
});

describe('a switch a link started never removes the account', () => {
  const { ApiError } = require('../src/api/client') as typeof import('../src/api/client');
  const { forgetsAccountAfterFailedSwitch } =
    require('../src/accounts/switchFailure') as typeof import('../src/accounts/switchFailure');
  const refused = (status: number) => new ApiError({ code: 'X', message: 'x' }, status);

  test.each([401, 403, 422])('refused with %p: kept with keepOnFailure', (status) => {
    expect(forgetsAccountAfterFailedSwitch(refused(status), { keepOnFailure: true })).toBe(false);
    // The account switcher keeps today's behaviour.
    expect(forgetsAccountAfterFailedSwitch(refused(status))).toBe(true);
  });

  test('network, 429 and 5xx never remove it', () => {
    expect(forgetsAccountAfterFailedSwitch(new Error('offline'))).toBe(false);
    expect(forgetsAccountAfterFailedSwitch(refused(429))).toBe(false);
    expect(forgetsAccountAfterFailedSwitch(refused(503))).toBe(false);
  });
});

describe('expiry', () => {
  test('a request not carried out in time is dropped, measured from when it was made', () => {
    jest.useFakeTimers();
    try {
      const link = load();
      link.openChatFromNotification({ accountId: 3, conversationId: 42 });
      jest.advanceTimersByTime(link.CHAT_LINK_TIMEOUT_MS - 1);
      expect(link.getPendingChatLink()).not.toBeNull();
      jest.advanceTimersByTime(1);
      expect(link.getPendingChatLink()).toBeNull();
    } finally {
      jest.useRealTimers();
    }
  });
});
