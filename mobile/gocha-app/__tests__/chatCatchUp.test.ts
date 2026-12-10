import type { ConversationMessageRecord } from '../src/api/client';
import { ChatSync, type ChatSyncDeps } from '../src/chat/chatSync';
import { MessageStore } from '../src/chat/messageStore';
import {
  syncChatMessages,
  type MessagePage,
  type MessagePageQuery,
} from '../src/chat/messageSync';
import { TypingStore } from '../src/chat/typingStore';
import type { ChatMessage } from '../src/chat/types';

const CHAT = '7';

function msg(id: string, sequence: number, extra: Partial<ChatMessage> = {}): ChatMessage {
  return {
    id,
    sequence,
    type: 'text',
    text: `m${id}`,
    sentAt: '10:00',
    isOutgoing: false,
    status: 'sent',
    ...extra,
  };
}

function record(id: string, sequence: number, extra: Partial<ConversationMessageRecord> = {}) {
  return {
    id,
    sequence,
    type: 'text',
    text: `m${id}`,
    sentAt: null,
    isOutgoing: false,
    senderUserId: 2,
    ...extra,
  } as ConversationMessageRecord;
}

function page(messages: ChatMessage[], hasMore: boolean): MessagePage {
  return {
    messages,
    paging: {
      hasMore,
      oldestSequence: messages[0]?.sequence ?? null,
      newestSequence: messages[messages.length - 1]?.sequence ?? null,
    },
  };
}

function ids(store: MessageStore): string[] {
  return store.get(CHAT).map((message) => message.id);
}

describe('syncChatMessages', () => {
  it('does not treat gaps between sequences as loss', async () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1), msg('2', 4)]);
    const queries: MessagePageQuery[] = [];

    // The viewer never sees 2, 3, 5 and 6 (blocked senders, hidden messages).
    await syncChatMessages(store, CHAT, async (_id, query) => {
      queries.push(query);
      return page([msg('1', 1), msg('2', 4), msg('3', 7)], false);
    });

    expect(ids(store)).toEqual(['1', '2', '3']);
    // One request: no refetch to "fill" the gaps.
    expect(queries).toEqual([{ limit: 50 }]);
  });

  it('drops held messages missing inside the newest page and keeps older ones', async () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1), msg('2', 2), msg('3', 3), msg('4', 4)]);

    // The page starts at sequence 2. Message 3 was deleted for everyone.
    await syncChatMessages(store, CHAT, async () => page([msg('2', 2), msg('4', 4), msg('5', 5)], true));

    // 1 is older than the page, so the page says nothing about it.
    expect(ids(store)).toEqual(['1', '2', '4', '5']);
  });

  it('takes sequences from a resequenced page', async () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('10', 5), msg('11', 6)]);

    // A server repair numbered message 12 and moved the others up. `after=6`
    // alone would miss 12 and keep the old numbers on 10 and 11.
    const added = await syncChatMessages(store, CHAT, async () =>
      page([msg('12', 6), msg('10', 7), msg('11', 8)], false),
    );

    expect(added.map((message) => message.id)).toEqual(['12']);
    expect(store.get(CHAT).map((message) => [message.id, message.sequence])).toEqual([
      ['12', 6],
      ['10', 7],
      ['11', 8],
    ]);
  });

  it('pages with after= when the newest page does not reach the cursor', async () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1), msg('2', 2)]);
    const queries: MessagePageQuery[] = [];

    await syncChatMessages(store, CHAT, async (_id, query) => {
      queries.push(query);
      if (query.after === undefined) {
        return page([msg('8', 8), msg('9', 9)], true);
      }
      if (query.after === 2) {
        return page([msg('3', 3), msg('5', 5)], true);
      }
      return page([msg('8', 8), msg('9', 9)], false);
    });

    expect(queries).toEqual([{ limit: 50 }, { after: 2, limit: 200 }, { after: 5, limit: 200 }]);
    expect(ids(store)).toEqual(['1', '2', '3', '5', '8', '9']);
  });

  it('keeps a message that arrived while the fetch was running', async () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1)]);

    await syncChatMessages(store, CHAT, async () => {
      // Sent and saved after the server built its answer.
      store.upsert(CHAT, [msg('3', 3)]);
      return page([msg('1', 1), msg('2', 2)], false);
    });

    expect(ids(store)).toEqual(['1', '2', '3']);
  });

  it('refreshes signed media links from the page', async () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1, { type: 'image', mediaUrl: 'https://x/api/media/a?expires=1' })]);

    await syncChatMessages(
      store,
      CHAT,
      async () => page([msg('1', 1, { type: 'image', mediaUrl: 'https://x/api/media/a?expires=2' })], false),
      { wide: true },
    );

    expect(store.get(CHAT)[0].mediaUrl).toBe('https://x/api/media/a?expires=2');
  });

  it('falls back to the plain list from a server without cursors', async () => {
    const store = new MessageStore();
    const plain = (id: string): ChatMessage => ({ ...msg(id, 0), sequence: undefined });
    store.upsert(CHAT, [plain('1'), plain('2')]);
    store.addOptimistic(CHAT, { ...plain('pending-1'), isOutgoing: true });

    await syncChatMessages(store, CHAT, async () => ({
      messages: [plain('1'), plain('3')],
      paging: null,
    }));

    expect(ids(store)).toEqual(['1', '3', 'pending-1']);
  });
});

describe('syncChatMessages while the server is numbering old messages', () => {
  it('reads the plain list instead of trusting an empty cursor page', async () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1), msg('2', 2)]);
    const queries: MessagePageQuery[] = [];

    await syncChatMessages(store, CHAT, async (_id, query) => {
      queries.push(query);
      return query.legacy
        ? { messages: [msg('1', 1), msg('2', 2), msg('3', 3)], paging: null }
        : { messages: [], paging: { hasMore: false, oldestSequence: null, newestSequence: null } };
    });

    expect(queries).toEqual([{ limit: 50 }, { limit: 200, legacy: true }]);
    // The history on screen is kept, and the plain list still brings what is new.
    expect(ids(store)).toEqual(['1', '2', '3']);
  });

  it('empties a chat whose plain list is empty too', async () => {
    const store = new MessageStore();
    store.upsert(CHAT, [msg('1', 1)]);

    await syncChatMessages(store, CHAT, async (_id, query) =>
      query.legacy
        ? { messages: [], paging: null }
        : { messages: [], paging: { hasMore: false, oldestSequence: null, newestSequence: null } },
    );

    expect(ids(store)).toEqual([]);
  });

  it('asks once for an empty chat that holds nothing', async () => {
    const store = new MessageStore();
    const fetchPage = jest.fn(async () => ({
      messages: [],
      paging: { hasMore: false, oldestSequence: null, newestSequence: null },
    }));

    await syncChatMessages(store, CHAT, fetchPage);

    expect(fetchPage).toHaveBeenCalledTimes(1);
  });
});

describe('ChatSync', () => {
  function setup(overrides: Partial<ChatSyncDeps> = {}) {
    const store = new MessageStore();
    const typing = new TypingStore();
    const open = new Set<string>([CHAT]);
    const blocked = new Set<number>();
    let release: (value: MessagePage) => void = () => undefined;
    const fetchPage = jest.fn(
      () =>
        new Promise<MessagePage>((resolve) => {
          release = resolve;
        }),
    );
    const deps: ChatSyncDeps = {
      store,
      typing,
      fetchPage,
      mapMessage: (item) =>
        msg(String(item.id), item.sequence as number, {
          isOutgoing: item.isOutgoing,
          senderUserId: item.senderUserId,
        }),
      openChatIds: () => [...open],
      isBlockedUser: (userId) => blocked.has(userId),
      onMessagesChanged: jest.fn(),
      applyMessageToRow: jest.fn(() => true),
      markRead: jest.fn(),
      acknowledgeDelivery: jest.fn(),
      refreshConversation: jest.fn(),
      removeConversation: jest.fn(),
      ...overrides,
    };
    const sync = new ChatSync(deps);
    return { sync, store, typing, open, blocked, deps, fetchPage, release: (value: MessagePage) => release(value) };
  }

  it('buffers events during the catch-up fetch and applies them after it', async () => {
    const { sync, store, release } = setup();
    store.upsert(CHAT, [msg('1', 1)]);
    sync.setLive(true);

    const caughtUp = sync.catchUp();
    // Arrives between "subscribed" and the fetch answer.
    sync.handleEvent('message.created', { conversationId: 7, sequence: 3, message: record('3', 3) });
    sync.handleEvent('message.deleted', { conversationId: 7, messageId: '2', sequence: 2, scope: 'everyone' });
    expect(ids(store)).toEqual(['1']);

    // The fetch answer still holds 2 (deleted after it was built) and not yet 3.
    release(page([msg('1', 1), msg('2', 2)], false));
    await caughtUp;

    expect(ids(store)).toEqual(['1', '3']);
    expect(sync.isFresh(CHAT)).toBe(true);

    // Caught up: later events are applied at once, and repeats change nothing.
    sync.handleEvent('message.created', { conversationId: 7, sequence: 4, message: record('4', 4) });
    sync.handleEvent('message.created', { conversationId: 7, sequence: 3, message: record('3', 3) });
    expect(ids(store)).toEqual(['1', '3', '4']);
  });

  it('ignores message events for a chat that was not fetched under this subscription', async () => {
    const { sync, store, release, open } = setup();
    open.clear();
    store.upsert(CHAT, [msg('1', 1)]);
    sync.setLive(true);

    // Applying 5 here would move the cursor past 2..4, which were missed while offline.
    sync.handleEvent('message.created', { conversationId: 7, sequence: 5, message: record('5', 5) });
    expect(ids(store)).toEqual(['1']);
    expect(store.highestSequence(CHAT)).toBe(1);

    const opened = sync.syncChat(CHAT);
    release(page([msg('1', 1), msg('2', 2), msg('5', 5)], false));
    await opened;
    expect(ids(store)).toEqual(['1', '2', '5']);
  });

  it('stops applying events when the socket drops, until the next catch-up', async () => {
    const { sync, store, release } = setup();
    sync.setLive(true);
    const first = sync.catchUp();
    release(page([msg('1', 1)], false));
    await first;
    expect(sync.isFresh(CHAT)).toBe(true);

    sync.setLive(false);
    expect(sync.isFresh(CHAT)).toBe(false);
    sync.setLive(true);
    sync.handleEvent('message.created', { conversationId: 7, sequence: 9, message: record('9', 9) });
    expect(ids(store)).toEqual(['1']);
  });

  it('marks an open chat read and acknowledges delivery for a closed one', () => {
    const { sync, deps, open } = setup();
    sync.setLive(true);

    sync.handleEvent('message.created', { conversationId: 7, sequence: 1, message: record('1', 1) });
    expect(deps.markRead).toHaveBeenCalledWith(CHAT);
    expect(deps.applyMessageToRow).toHaveBeenLastCalledWith(CHAT, expect.anything(), false);

    open.clear();
    sync.handleEvent('message.created', { conversationId: 7, sequence: 2, message: record('2', 2) });
    expect(deps.acknowledgeDelivery).toHaveBeenCalledTimes(1);
    expect(deps.applyMessageToRow).toHaveBeenLastCalledWith(CHAT, expect.anything(), true);

    // The same event again must not count as a second unread message.
    sync.handleEvent('message.created', { conversationId: 7, sequence: 2, message: record('2', 2) });
    expect(deps.applyMessageToRow).toHaveBeenLastCalledWith(CHAT, expect.anything(), false);
  });

  it('applies receipts and conversation changes', async () => {
    const { sync, store, deps } = setup();
    store.upsert(CHAT, [msg('1', 1, { isOutgoing: true }), msg('2', 2, { isOutgoing: true })]);
    sync.setLive(true);

    sync.handleEvent('receipt', { conversationId: 7, kind: 'delivered', byUserId: 2, upToSequence: 2 });
    sync.handleEvent('receipt', { conversationId: 7, kind: 'read', byUserId: 2, upToSequence: 1 });
    expect(store.get(CHAT).map((message) => message.status)).toEqual(['read', 'delivered']);

    sync.handleEvent('conversation.updated', { conversationId: 7, reason: 'preferences' });
    expect(deps.refreshConversation).toHaveBeenCalledWith(CHAT);
    sync.handleEvent('conversation.updated', { conversationId: 7, reason: 'removed' });
    expect(deps.removeConversation).toHaveBeenCalledWith(CHAT);
  });

  it('holds row changes until a running list refresh has been applied', async () => {
    const { sync, deps } = setup();
    let finish: () => void = () => undefined;
    const refresh = sync.trackListRefresh(() => new Promise<void>((resolve) => (finish = resolve)));

    sync.handleEvent('conversation.updated', { conversationId: 7, reason: 'read' });
    expect(deps.refreshConversation).not.toHaveBeenCalled();

    finish();
    await refresh;
    expect(deps.refreshConversation).toHaveBeenCalledWith(CHAT);
  });

  it('shows typing for the open chat only, and never from a blocked person', () => {
    jest.useFakeTimers();
    try {
      const { sync, typing, blocked } = setup();
      blocked.add(66);
      const event = (conversationId: number, userId: number, name: string) =>
        sync.handleEvent('typing', { conversationId, userId, name, typing: true, ttlSeconds: 6 });

      event(7, 66, 'Blocked');
      event(8, 3, 'Elsewhere');
      expect(typing.namesFor(CHAT)).toEqual([]);
      expect(typing.namesFor('8')).toEqual([]);

      event(7, 3, 'Ada');
      expect(typing.namesFor(CHAT)).toEqual(['Ada']);

      // No "stopped typing" event: the entry ends with the server's TTL.
      jest.advanceTimersByTime(6000);
      expect(typing.namesFor(CHAT)).toEqual([]);
    } finally {
      jest.useRealTimers();
    }
  });

  it('throws away answers that arrive after an account switch', async () => {
    const { sync, store, release } = setup();
    const running = sync.syncChat(CHAT);
    sync.reset();
    store.reset();

    release(page([msg('1', 1)], false));
    await running;

    expect(ids(store)).toEqual([]);
  });

  it('rereads the full 200-message window on every poll while realtime is off', async () => {
    const { sync, store, fetchPage, release } = setup();
    store.upsert(CHAT, [msg('1', 1)]);

    const poll = sync.syncChat(CHAT);
    release(page([msg('1', 1)], false));
    await poll;

    // Not the first load (a cursor is held), and still the wide page: nothing
    // else refreshes translations, ticks and votes of older messages.
    expect(fetchPage).toHaveBeenCalledTimes(1);
    expect(fetchPage).toHaveBeenLastCalledWith(CHAT, { limit: 200 });
  });

  it('rereads only the newest 50 on a poll while the socket is live', async () => {
    const { sync, store, fetchPage, release } = setup();
    store.upsert(CHAT, [msg('1', 1)]);
    sync.setLive(true);

    const poll = sync.syncChat(CHAT);
    release(page([msg('1', 1)], false));
    await poll;

    expect(fetchPage).toHaveBeenLastCalledWith(CHAT, { limit: 50 });
  });
});
