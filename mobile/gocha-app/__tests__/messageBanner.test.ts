import type { ChatRecord } from '../src/chat/types';
import {
  POLLED_MESSAGE_MAX_AGE_MS,
  decideMessageBanner,
  newestIncomingRow,
  type BannerChat,
  type IncomingMessageNotice,
} from '../src/notifications/messageBanner';

/** Which incoming message gets an in-app banner, and what it may say (push.md, sections 4 and 5). */

const NOW = 1_800_000_000_000;

const chat: BannerChat = {
  name: 'Ada',
  isGroup: false,
  muted: false,
  muteUntil: null,
  hidden: false,
  locked: false,
  blocked: false,
};

const notice: IncomingMessageNotice = {
  accountId: 7,
  chatId: '42',
  key: 'm1',
  preview: 'See you at 8',
  senderName: 'Ada',
};

function decide(overrides: {
  notice?: Partial<IncomingMessageNotice>;
  chat?: Partial<BannerChat> | null;
  activeAccountId?: number | null;
  openChatIds?: string[];
  mutedByList?: boolean;
  settings?: Partial<{ messages: boolean; previews: boolean }>;
  settingsLoaded?: boolean;
}) {
  return decideMessageBanner({
    notice: { ...notice, ...overrides.notice },
    chat: overrides.chat === null ? undefined : { ...chat, ...overrides.chat },
    activeAccountId: overrides.activeAccountId === undefined ? 7 : overrides.activeAccountId,
    openChatIds: overrides.openChatIds ?? [],
    mutedByList: overrides.mutedByList,
    settings: { messages: true, previews: true, ...overrides.settings },
    settingsLoaded: overrides.settingsLoaded ?? true,
    now: NOW,
  });
}

describe('decideMessageBanner', () => {
  test('shows the chat name and the preview', () => {
    expect(decide({})).toEqual({ kind: 'show', title: 'Ada', body: 'See you at 8' });
  });

  test('a group names the sender in the body', () => {
    expect(decide({ chat: { name: 'Team', isGroup: true } })).toEqual({
      kind: 'show',
      title: 'Team',
      body: 'Ada: See you at 8',
    });
    // A polled row has no sender: the preview as it is.
    expect(decide({ chat: { name: 'Team', isGroup: true }, notice: { senderName: undefined } })).toEqual({
      kind: 'show',
      title: 'Team',
      body: 'See you at 8',
    });
  });

  test('long or multi-line text is cut to one short line', () => {
    const result = decide({ notice: { preview: `line one\n\n${'x'.repeat(300)}` } });
    expect(result.kind).toBe('show');
    if (result.kind === 'show') {
      expect(result.body.length).toBeLessThanOrEqual(120);
      expect(result.body).not.toContain('\n');
      expect(result.body.endsWith('…')).toBe(true);
    }
  });

  test.each([
    ['own message', { notice: { outgoing: true } }],
    ['message notifications off', { settings: { messages: false } }],
    ['the chat is on screen', { openChatIds: ['42'] }],
    ['another account (switched meanwhile)', { activeAccountId: 9 }],
    ['nobody signed in', { activeAccountId: null }],
    ['muted until turned off', { chat: { muted: true, muteUntil: null } }],
    ['muted for another hour', { chat: { muted: true, muteUntil: NOW + 3_600_000 } }],
    ['in a muted list', { mutedByList: true }],
    ['blocked', { chat: { blocked: true } }],
    ['the device-only assistant', { chat: { isOrderAssistant: true } }],
    ['not a server chat id', { notice: { chatId: 'order-assistant' } }],
  ])('no banner: %s', (_label, overrides) => {
    expect(decide(overrides as Parameters<typeof decide>[0])).toEqual({ kind: 'suppress' });
  });

  test('a timed mute that has ended does not hold the banner back', () => {
    expect(decide({ chat: { muted: true, muteUntil: NOW - 1 } }).kind).toBe('show');
  });

  test.each([
    ['hidden chat', { chat: { hidden: true } }],
    ['locked chat', { chat: { locked: true } }],
    ['previews off', { settings: { previews: false } }],
    ['settings not loaded yet (previews may be off)', { settingsLoaded: false }],
    ['chat not in the list yet', { chat: null }],
  ])('generic "New message", nothing from the chat: %s', (_label, overrides) => {
    expect(decide(overrides as Parameters<typeof decide>[0])).toEqual({ kind: 'generic' });
  });

  test('mute wins over hidden: a muted hidden chat stays silent', () => {
    expect(decide({ chat: { hidden: true, muted: true } })).toEqual({ kind: 'suppress' });
  });
});

function row(id: string, unreadCount: number, lastActivityAt: number): ChatRecord {
  return {
    id,
    name: `Chat ${id}`,
    avatarLabel: 'C',
    avatarColor: '#000',
    preview: `latest in ${id}`,
    dateLabel: '',
    lastActivityAt,
    unreadCount,
    pinned: false,
    archived: false,
    muted: false,
    blocked: false,
    locked: false,
    hidden: false,
    favorite: false,
    markedUnread: false,
    isGroup: false,
    isBusiness: false,
    isSecret: false,
    listIds: [],
    labelIds: [],
  };
}

describe('newestIncomingRow (polling, no socket)', () => {
  const options = { openChatIds: [] as string[], now: NOW };

  test('a row whose unread count and activity both went up', () => {
    const before = [row('1', 0, NOW - 60_000), row('2', 1, NOW - 50_000)];
    const after = [row('1', 1, NOW - 5_000), row('2', 1, NOW - 50_000)];
    expect(newestIncomingRow(before, after, options)?.id).toBe('1');
  });

  test('the newest of several wins', () => {
    const before = [row('1', 0, NOW - 60_000), row('2', 0, NOW - 60_000)];
    const after = [row('1', 1, NOW - 9_000), row('2', 2, NOW - 3_000)];
    expect(newestIncomingRow(before, after, options)?.id).toBe('2');
  });

  test('a chat new to the list counts', () => {
    expect(newestIncomingRow([], [row('5', 1, NOW - 1_000)], options)?.id).toBe('5');
  });

  test('nothing for own messages, reads, stale answers, open chats or old messages', () => {
    const before = [row('1', 2, NOW - 10_000)];
    // Own message from another device: activity up, unread not.
    expect(newestIncomingRow(before, [row('1', 0, NOW - 1_000)], options)).toBeNull();
    // An older answer after a local mark-read: unread up, activity not.
    expect(newestIncomingRow([row('1', 0, NOW - 10_000)], before, options)).toBeNull();
    // The chat is on screen.
    expect(
      newestIncomingRow(before, [row('1', 3, NOW - 1_000)], { ...options, openChatIds: ['1'] }),
    ).toBeNull();
    // Older than the window (app back after a long time in the background).
    expect(
      newestIncomingRow([], [row('1', 1, NOW - POLLED_MESSAGE_MAX_AGE_MS - 1)], options),
    ).toBeNull();
    // The device-only assistant row.
    expect(newestIncomingRow([], [row('order-assistant', 1, NOW)], options)).toBeNull();
  });
});
