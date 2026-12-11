import type { ConversationMessageRecord } from '../api/client';
import { notifyCommerceChanged } from '../commerce/commerceEvents';
import type { RealtimeEventName } from '../realtime/userSocket';
import type { MessageStore } from './messageStore';
import { syncChatMessages, type FetchMessagePage } from './messageSync';
import type { ChatMessage } from './types';
import type { TypingStore } from './typingStore';

/**
 * Applies realtime events and REST catch-up to the message store in the order
 * the contract asks for (docs/design/realtime.md, section 5):
 *
 *   subscribe first, buffer events, fetch, then apply the buffer.
 *
 * The socket is only a fast path. An event is applied to a chat's messages
 * only when that chat is `fresh`: it was fetched while the current socket
 * subscription was already up, so nothing can have been missed in between.
 * Otherwise the event is ignored and the chat is fetched the next time it is
 * opened or polled; its highest held sequence stays a valid `after=` cursor.
 * While a chat's fetch is running its events wait in a buffer and are applied
 * afterwards (dedupe by id makes the overlap harmless).
 */

export type ChatSyncDeps = {
  store: MessageStore;
  typing: TypingStore;
  fetchPage: FetchMessagePage;
  mapMessage: (record: ConversationMessageRecord) => ChatMessage;
  /** Chats on screen right now. */
  openChatIds: () => string[];
  isBlockedUser: (userId: number) => boolean;
  /** A fetch or its buffered events changed the chat's messages. */
  onMessagesChanged: (chatId: string, added: ChatMessage[]) => void;
  /**
   * A new message arrived by socket: update the chat's list row from it.
   * Returns false when the chat is not in the list yet.
   */
  applyMessageToRow: (chatId: string, message: ChatMessage, countUnread: boolean) => boolean;
  /** An incoming message arrived in a chat that is on screen. */
  markRead: (chatId: string) => void;
  /** An incoming message arrived in a chat that is not on screen. */
  acknowledgeDelivery: () => void;
  /** Same moment as `acknowledgeDelivery`, with the message (the in-app banner). */
  onIncoming?: (chatId: string, message: ChatMessage) => void;
  /** Refetch one list row; a 403/404 answer removes it. */
  refreshConversation: (chatId: string) => void;
  removeConversation: (chatId: string) => void;
  retryDelayMs?: number;
};

type RunningSync = {
  promise: Promise<void>;
  /** Events that arrived during the fetch. `fetched` is false when the fetch failed. */
  buffer: Array<(fetched: boolean) => void>;
  again: Promise<void> | null;
};

class StaleSync extends Error {}

function isChatId(value: string): boolean {
  return /^\d+$/.test(value);
}

export class ChatSync {
  private live = false;
  /** Changes whenever the subscription goes up or down. */
  private epoch = 0;
  /** Changes on account switch: results of older requests are thrown away. */
  private generation = 0;
  private fresh = new Set<string>();
  private loaded = new Set<string>();
  private running = new Map<string, RunningSync>();
  private listRefreshes = 0;
  private listBuffer: Array<() => void> = [];
  /** Per chat: highest sequence already counted as unread from an event. */
  private counted = new Map<string, number>();
  private retryTimers = new Map<string, ReturnType<typeof setTimeout>>();

  constructor(private readonly deps: ChatSyncDeps) {}

  isLive(): boolean {
    return this.live;
  }

  /** Synced under the current subscription: events keep it current. */
  isFresh(chatId: string): boolean {
    return this.fresh.has(chatId);
  }

  /** Fetched at least once for this account. */
  hasLoaded(chatId: string): boolean {
    return this.loaded.has(chatId);
  }

  /** The socket is connected and subscribed (true) or not (false). */
  setLive(live: boolean): void {
    if (this.live === live) {
      return;
    }
    this.live = live;
    this.epoch += 1;
    this.fresh.clear();
    // Polled entries never expire and socket entries cannot be trusted after a drop.
    this.deps.typing.reset();
  }

  /** Account switched: forget everything and ignore answers still on their way. */
  reset(): void {
    this.generation += 1;
    this.epoch += 1;
    this.live = false;
    this.fresh.clear();
    this.loaded.clear();
    this.running.clear();
    this.listRefreshes = 0;
    this.listBuffer = [];
    this.counted.clear();
    this.retryTimers.forEach((timer) => clearTimeout(timer));
    this.retryTimers.clear();
    this.deps.typing.reset();
  }

  /**
   * After the socket (re)subscribed: every chat on screen is fetched again
   * with its events buffered. Chats not on screen are fetched when opened.
   * The caller refreshes the conversation list alongside (`trackListRefresh`).
   */
  catchUp(): Promise<void> {
    return Promise.all(
      this.deps.openChatIds().map((chatId) => this.syncChat(chatId, { force: true })),
    ).then(() => undefined);
  }

  /**
   * Bring one chat up to date over REST. Used for the first load, every poll
   * and catch-up. `force` is for catch-up: a fetch that began before the
   * subscription may have missed events, so another one runs after it.
   */
  syncChat(chatId: string, options: { force?: boolean; wide?: boolean } = {}): Promise<void> {
    if (!isChatId(chatId)) {
      return Promise.resolve();
    }
    const current = this.running.get(chatId);
    if (current) {
      if (!options.force) {
        return current.promise;
      }
      current.again ??= current.promise.then(() => this.syncChat(chatId, { wide: options.wide }));
      return current.again;
    }

    const entry: RunningSync = { promise: Promise.resolve(), buffer: [], again: null };
    this.running.set(chatId, entry);
    entry.promise = this.runSync(chatId, entry, options.wide === true).finally(() => {
      if (this.running.get(chatId) === entry) {
        this.running.delete(chatId);
      }
    });
    return entry.promise;
  }

  private async runSync(chatId: string, entry: RunningSync, wide: boolean): Promise<void> {
    const { store } = this.deps;
    const generation = this.generation;
    const epoch = this.epoch;
    const before = store.get(chatId);
    let added: ChatMessage[] = [];
    let fetched = false;

    try {
      // Without a live socket nothing else refreshes the older messages on
      // screen (translations, ticks, votes), so every poll rereads the full
      // window exactly as it did before realtime existed.
      added = await syncChatMessages(store, chatId, async (id, query) => {
        const page = await this.deps.fetchPage(id, query);
        if (generation !== this.generation) {
          throw new StaleSync();
        }
        return page;
      }, { wide: wide || !this.live });
      fetched = true;
    } catch {
      // Transient (network, 429, 5xx) or stale: keep what we have. Never a session matter.
    }

    if (generation !== this.generation) {
      return;
    }

    // Detach the buffer first so events from here on are applied directly.
    this.running.delete(chatId);
    if (fetched) {
      this.loaded.add(chatId);
      if (this.live && epoch === this.epoch) {
        this.fresh.add(chatId);
      }
    }
    const heldBeforeBuffer = store.heldIds(chatId);
    for (const apply of entry.buffer) {
      apply(fetched);
    }
    for (const message of store.get(chatId)) {
      if (!heldBeforeBuffer.has(message.id)) {
        added.push(message);
      }
    }

    if (store.get(chatId) !== before) {
      this.deps.onMessagesChanged(chatId, added);
    }

    if (!fetched && this.live) {
      // Live but not caught up: try again soon instead of waiting for the slow poll.
      this.scheduleRetry(chatId);
    }
  }

  private scheduleRetry(chatId: string): void {
    if (this.retryTimers.has(chatId)) {
      return;
    }
    this.retryTimers.set(
      chatId,
      setTimeout(() => {
        this.retryTimers.delete(chatId);
        if (this.live && this.deps.openChatIds().includes(chatId)) {
          void this.syncChat(chatId);
        }
      }, this.deps.retryDelayMs ?? 3_000),
    );
  }

  /**
   * Wrap every conversation list fetch. Row changes that arrive by socket
   * while a list fetch is running wait until it has been applied: an older
   * answer would otherwise overwrite the newer row.
   */
  async trackListRefresh<T>(run: () => Promise<T>): Promise<T> {
    const generation = this.generation;
    this.listRefreshes += 1;
    try {
      return await run();
    } finally {
      if (generation === this.generation) {
        this.listRefreshes -= 1;
        if (this.listRefreshes === 0) {
          const buffer = this.listBuffer;
          this.listBuffer = [];
          buffer.forEach((apply) => apply());
        }
      }
    }
  }

  /** One event from the account's private channel. */
  handleEvent(event: RealtimeEventName, payload: unknown): void {
    if (!payload || typeof payload !== 'object') {
      return;
    }
    const data = payload as Record<string, unknown>;
    const chatId = String(data.conversationId ?? '');
    if (!isChatId(chatId)) {
      return;
    }

    switch (event) {
      case 'message.created':
      case 'message.updated':
        this.onMessage(chatId, data, event === 'message.created');
        return;
      case 'message.deleted':
        this.onMessageDeleted(chatId, String(data.messageId ?? ''));
        return;
      case 'conversation.updated':
        this.onConversationUpdated(chatId, String(data.reason ?? ''));
        return;
      case 'typing':
        this.onTyping(chatId, data);
        return;
      case 'receipt':
        this.onReceipt(chatId, data);
        return;
    }
  }

  private onMessage(chatId: string, data: Record<string, unknown>, created: boolean): void {
    const record = data.message as ConversationMessageRecord | undefined;
    if (!record || typeof record !== 'object') {
      return;
    }
    if (record.type === 'order' || record.type === 'reservation') {
      // 3-11: the order screens (3-12) refresh on card changes.
      notifyCommerceChanged();
    }
    const mapped = this.deps.mapMessage(record);
    const message: ChatMessage =
      mapped.sequence == null && typeof data.sequence === 'number'
        ? { ...mapped, sequence: data.sequence }
        : mapped;

    const apply = () => {
      const added = this.deps.store.upsert(chatId, [message], { echo: created });
      return added;
    };

    const running = this.running.get(chatId);
    if (running) {
      // Only useful on top of a successful fetch; otherwise the cursor must stay put.
      running.buffer.push((fetched) => {
        if (fetched) {
          apply();
        }
      });
    } else if (this.fresh.has(chatId)) {
      apply();
    }

    if (!created) {
      return;
    }

    if (message.senderUserId != null) {
      // Whoever just sent a message has stopped typing.
      this.deps.typing.set(chatId, message.senderUserId, '', false, null);
    }

    const open = this.deps.openChatIds().includes(chatId);
    if (!message.isOutgoing) {
      if (open) {
        this.deps.markRead(chatId);
      } else {
        this.deps.acknowledgeDelivery();
        this.deps.onIncoming?.(chatId, message);
      }
    }

    this.whenListIdle(
      () => {
        const countUnread = !message.isOutgoing && !open && this.countOnce(chatId, message);
        if (!this.deps.applyMessageToRow(chatId, message, countUnread)) {
          this.deps.refreshConversation(chatId);
        }
      },
      // The list answer in flight may or may not include this message: ask the server.
      () => this.deps.refreshConversation(chatId),
    );
  }

  private onMessageDeleted(chatId: string, messageId: string): void {
    if (!messageId) {
      return;
    }
    const apply = () => this.deps.store.remove(chatId, messageId);
    const running = this.running.get(chatId);
    if (running) {
      running.buffer.push(apply);
    } else if (this.deps.store.has(chatId)) {
      apply();
    }
    // The list preview may have been this message.
    this.whenListIdle(() => this.deps.refreshConversation(chatId));
  }

  private onConversationUpdated(chatId: string, reason: string): void {
    this.whenListIdle(() => {
      if (reason === 'removed') {
        this.fresh.delete(chatId);
        this.loaded.delete(chatId);
        this.deps.removeConversation(chatId);
        return;
      }
      // `preferences`, `read`, `participants`, `created`, …: the refetched row carries it.
      this.deps.refreshConversation(chatId);
    });
  }

  private onTyping(chatId: string, data: Record<string, unknown>): void {
    const userId = Number(data.userId);
    // Only the chat on screen shows typing. A blocked person never shows as typing.
    if (
      !Number.isFinite(userId) ||
      !this.deps.openChatIds().includes(chatId) ||
      this.deps.isBlockedUser(userId)
    ) {
      return;
    }
    const ttlSeconds = Number(data.ttlSeconds);
    this.deps.typing.set(
      chatId,
      userId,
      String(data.name ?? ''),
      data.typing === true,
      (Number.isFinite(ttlSeconds) && ttlSeconds > 0 ? ttlSeconds : 6) * 1000,
    );
  }

  private onReceipt(chatId: string, data: Record<string, unknown>): void {
    const kind = data.kind;
    const upToSequence = Number(data.upToSequence);
    if ((kind !== 'delivered' && kind !== 'read') || !Number.isFinite(upToSequence)) {
      return;
    }
    // "At least delivered/read" is safe to apply to any held copy.
    const apply = () => this.deps.store.applyReceipt(chatId, kind, upToSequence);
    const running = this.running.get(chatId);
    if (running) {
      running.buffer.push(apply);
    } else {
      apply();
    }
  }

  private whenListIdle(apply: () => void, afterRefresh: () => void = apply): void {
    if (this.listRefreshes > 0) {
      this.listBuffer.push(afterRefresh);
    } else {
      apply();
    }
  }

  /** True the first time a message is counted towards a chat's unread badge. */
  private countOnce(chatId: string, message: ChatMessage): boolean {
    if (message.sequence == null) {
      return true;
    }
    if (message.sequence <= (this.counted.get(chatId) ?? 0)) {
      return false;
    }
    this.counted.set(chatId, message.sequence);
    return true;
  }
}
