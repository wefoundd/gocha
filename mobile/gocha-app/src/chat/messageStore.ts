import { isMessageExpired } from './disappearingMessages';
import type { ChatMessage, MessageStatus } from './types';

/**
 * Messages of every loaded chat, outside React state.
 *
 * A screen subscribes to one chat (`useSyncExternalStore`), so a new message,
 * a receipt or upload progress in one chat redraws that chat only, not every
 * consumer of ChatContext.
 *
 * Rules (docs/design/realtime.md):
 * - one copy per message id; the latest copy from the server replaces the old;
 * - order is the server's `sequence`, always taken from the latest copy;
 *   messages that only exist on this device (still sending, never sent) come last;
 * - a message deleted here is never brought back by a later copy.
 */

type Listener = () => void;

const EMPTY: ChatMessage[] = [];
const STATUS_RANK: Record<MessageStatus, number> = { sent: 0, delivered: 1, read: 2 };

/** True for an id the server gave out; false for one made on this device. */
export function isServerMessageId(id: string): boolean {
  return /^\d+$/.test(id);
}

/** A page of the newest messages, as returned by `GET messages?limit`. */
export type ReconcilePage = {
  messages: ChatMessage[];
  /** False when the page holds the whole conversation. */
  hasMore: boolean;
  oldestSequence: number | null;
};

function ordered(list: ChatMessage[]): ChatMessage[] {
  const sequenced: ChatMessage[] = [];
  const local: ChatMessage[] = [];
  for (const message of list) {
    (message.sequence != null ? sequenced : local).push(message);
  }
  // Array.prototype.sort is stable, so equal sequences keep their order.
  sequenced.sort((a, b) => (a.sequence as number) - (b.sequence as number));
  return [...sequenced, ...local];
}

function sameContent(a: ChatMessage, b: ChatMessage): boolean {
  return a === b || JSON.stringify(a) === JSON.stringify(b);
}

export class MessageStore {
  private lists = new Map<string, ChatMessage[]>();
  private listeners = new Map<string, Set<Listener>>();
  /** Ids deleted on this device. A later server copy must not bring them back. */
  private deleted = new Set<string>();
  /** Per chat: ids of optimistic messages whose send has not been answered. */
  private sending = new Map<string, Set<string>>();
  /** Per chat: our own messages echoed by the socket while a send was unanswered. */
  private heldEchoes = new Map<string, ChatMessage[]>();

  subscribe(chatId: string, listener: Listener): () => void {
    let set = this.listeners.get(chatId);
    if (!set) {
      set = new Set();
      this.listeners.set(chatId, set);
    }
    set.add(listener);
    return () => {
      set.delete(listener);
    };
  }

  /** The chat's messages in display order. The array is replaced, never mutated. */
  get(chatId: string): ChatMessage[] {
    return this.lists.get(chatId) ?? EMPTY;
  }

  has(chatId: string): boolean {
    return this.lists.has(chatId);
  }

  /** Ids held right now. Taken before a fetch so a reconcile spares newer arrivals. */
  heldIds(chatId: string): Set<string> {
    return new Set(this.get(chatId).map((message) => message.id));
  }

  /** The highest sequence held: the cursor for `after=`. Null when none is numbered. */
  highestSequence(chatId: string): number | null {
    let highest: number | null = null;
    for (const message of this.get(chatId)) {
      if (message.sequence != null && (highest === null || message.sequence > highest)) {
        highest = message.sequence;
      }
    }
    return highest;
  }

  /** Drop everything (account switch). `seed` is what the new account starts with. */
  reset(seed: Record<string, ChatMessage[]> = {}): void {
    const touched = new Set([...this.lists.keys(), ...Object.keys(seed)]);
    this.lists = new Map(Object.entries(seed));
    this.deleted = new Set();
    this.sending = new Map();
    this.heldEchoes = new Map();
    touched.forEach((chatId) => this.notify(chatId));
  }

  /** Make sure the chat has a (possibly empty) list. */
  ensure(chatId: string): void {
    if (!this.lists.has(chatId)) {
      this.lists.set(chatId, EMPTY);
    }
  }

  /**
   * Add or replace server copies. Returns the messages that were not held
   * before. `echo` marks copies that arrived by socket: our own message echoed
   * while its send is still unanswered is held back, because the pending
   * bubble already shows it and the send's answer will name it.
   */
  upsert(chatId: string, incoming: ChatMessage[], options: { echo?: boolean } = {}): ChatMessage[] {
    const current = this.get(chatId);
    const index = new Map(current.map((message, position) => [message.id, position]));
    const next = [...current];
    const added: ChatMessage[] = [];
    let changed = false;

    for (const message of incoming) {
      if (this.deleted.has(message.id)) {
        continue;
      }
      const position = index.get(message.id);
      if (position !== undefined) {
        const prior = next[position];
        const merged: ChatMessage = {
          ...message,
          ...(prior.starred ? { starred: true } : {}),
          ...(prior.replyToId ? { replyToId: prior.replyToId } : {}),
        };
        if (!sameContent(prior, merged)) {
          next[position] = merged;
          changed = true;
        }
        continue;
      }
      if (options.echo && message.isOutgoing && this.couldBePendingSend(chatId, message, current)) {
        const held = this.heldEchoes.get(chatId) ?? [];
        this.heldEchoes.set(chatId, [...held.filter((item) => item.id !== message.id), message]);
        continue;
      }
      index.set(message.id, next.length);
      next.push(message);
      added.push(message);
      changed = true;
    }

    if (changed || !this.lists.has(chatId)) {
      this.commit(chatId, changed ? ordered(next) : current);
    }
    return added;
  }

  /**
   * True when an echoed message of ours may be one of the sends still waiting
   * for its answer: same type as a pending bubble. A text sent from another
   * device during a long upload here is therefore shown at once.
   */
  private couldBePendingSend(chatId: string, echo: ChatMessage, current: ChatMessage[]): boolean {
    const pending = this.sending.get(chatId);
    if (!pending || pending.size === 0) {
      return false;
    }
    for (const clientId of pending) {
      const bubble = current.find((message) => message.id === clientId);
      // A pending send with no bubble to compare: hold, to be safe.
      if (!bubble || bubble.type === echo.type) {
        return true;
      }
    }
    return false;
  }

  /** Add a message that only exists on this device (assistant chat, unsent media). */
  append(chatId: string, message: ChatMessage): void {
    this.commit(chatId, ordered([...this.get(chatId).filter((item) => item.id !== message.id), message]));
  }

  /** Show a message that is being sent. Its id is the client id until the server answers. */
  addOptimistic(chatId: string, message: ChatMessage): void {
    this.beginSend(chatId, message.id);
    this.append(chatId, message);
  }

  /** A send (or a retry of one) is on its way. */
  beginSend(chatId: string, clientId: string): void {
    const set = this.sending.get(chatId) ?? new Set<string>();
    set.add(clientId);
    this.sending.set(chatId, set);
  }

  /** The send was answered (saved or failed). Echoes held meanwhile are applied. */
  endSend(chatId: string, clientId: string): void {
    const set = this.sending.get(chatId);
    if (!set) {
      return;
    }
    set.delete(clientId);
    if (set.size > 0) {
      return;
    }
    this.sending.delete(chatId);
    const held = this.heldEchoes.get(chatId);
    if (held) {
      this.heldEchoes.delete(chatId);
      // Anything already held (the send's own answer) is the newer copy and stays.
      const heldNow = this.heldIds(chatId);
      this.upsert(chatId, held.filter((message) => !heldNow.has(message.id)));
    }
  }

  /**
   * The server saved an optimistic message: swap the pending bubble for the
   * server copy. Works whether or not the socket echo got here first.
   */
  resolveOptimistic(chatId: string, clientId: string, saved: ChatMessage): void {
    const current = this.get(chatId);
    const optimistic = current.find((message) => message.id === clientId);
    const prior = current.find((message) => message.id === saved.id);
    const merged: ChatMessage = {
      ...saved,
      ...(prior?.starred ? { starred: true } : {}),
      ...((optimistic?.replyToId ?? prior?.replyToId)
        ? { replyToId: optimistic?.replyToId ?? prior?.replyToId }
        : {}),
    };
    const rest = current.filter((message) => message.id !== clientId && message.id !== saved.id);
    this.commit(chatId, ordered([...rest, merged]));
    this.endSend(chatId, clientId);
  }

  patch(chatId: string, messageId: string, patch: Partial<ChatMessage>): void {
    const current = this.lists.get(chatId);
    if (!current || !current.some((message) => message.id === messageId)) {
      return;
    }
    this.commit(
      chatId,
      current.map((message) => (message.id === messageId ? { ...message, ...patch } : message)),
    );
  }

  /** Remove a message for good: a later server copy will not bring it back. */
  remove(chatId: string, messageId: string): void {
    this.deleted.add(messageId);
    const held = this.heldEchoes.get(chatId);
    if (held) {
      this.heldEchoes.set(chatId, held.filter((message) => message.id !== messageId));
    }
    const current = this.lists.get(chatId);
    if (current?.some((message) => message.id === messageId)) {
      this.commit(chatId, current.filter((message) => message.id !== messageId));
    }
  }

  /** Undo `remove` when the server refused the delete; the next sync restores it. */
  allowAgain(messageId: string): void {
    this.deleted.delete(messageId);
  }

  /** Drop messages without remembering them (a blocked sender: the server stops sending them). */
  removeWhere(chatId: string, predicate: (message: ChatMessage) => boolean): void {
    const current = this.lists.get(chatId);
    if (!current) {
      return;
    }
    const next = current.filter((message) => !predicate(message));
    if (next.length !== current.length) {
      this.commit(chatId, next);
    }
  }

  /** "Clear chat": empty the chat and keep its messages from coming back. */
  clearChat(chatId: string): void {
    for (const message of this.get(chatId)) {
      this.deleted.add(message.id);
    }
    this.commit(chatId, EMPTY);
  }

  /** Forget a chat entirely. */
  deleteChat(chatId: string): void {
    if (this.lists.delete(chatId)) {
      this.notify(chatId);
    }
    this.sending.delete(chatId);
    this.heldEchoes.delete(chatId);
  }

  /** Remove messages whose disappearing timer ran out. */
  purgeExpired(now: number): void {
    for (const [chatId, list] of this.lists) {
      const next = list.filter((message) => !isMessageExpired(message, now));
      if (next.length !== list.length) {
        this.commit(chatId, next);
      }
    }
  }

  /**
   * A `receipt` event: our own messages up to `upToSequence` are at least
   * delivered or read. A status never goes backwards.
   */
  applyReceipt(chatId: string, kind: 'delivered' | 'read', upToSequence: number): void {
    const current = this.lists.get(chatId);
    if (!current) {
      return;
    }
    let changed = false;
    const next = current.map((message) => {
      if (
        !message.isOutgoing ||
        message.sequence == null ||
        message.sequence > upToSequence ||
        STATUS_RANK[message.status ?? 'sent'] >= STATUS_RANK[kind]
      ) {
        return message;
      }
      changed = true;
      return { ...message, status: kind };
    });
    if (changed) {
      this.commit(chatId, next);
    }
  }

  /**
   * Reconcile with the newest page (realtime.md section 5, step 4). From the
   * page's oldest sequence upwards the response is the truth: matching
   * messages are replaced, with their sequence, and server messages we held
   * that are missing (deleted, hidden, blocked) are dropped. `heldBefore` are
   * the ids held when the fetch started; anything that arrived later is newer
   * than the response and is kept. Returns the messages that were not held.
   */
  reconcilePage(chatId: string, page: ReconcilePage, heldBefore: ReadonlySet<string>): ChatMessage[] {
    const inPage = new Set(page.messages.map((message) => message.id));
    const from = page.hasMore ? (page.oldestSequence ?? Infinity) : -Infinity;
    const kept = this.get(chatId).filter((message) => {
      if (inPage.has(message.id) || !heldBefore.has(message.id) || !isServerMessageId(message.id)) {
        return true;
      }
      // A server message with no number yet cannot be placed: keep it unless
      // the page is the whole conversation.
      const sequence = message.sequence ?? (page.hasMore ? -Infinity : Infinity);
      return sequence < from;
    });
    if (kept.length !== this.get(chatId).length) {
      this.lists.set(chatId, kept);
      const added = this.upsert(chatId, page.messages);
      if (this.lists.get(chatId) === kept) {
        this.notify(chatId);
      }
      return added;
    }
    return this.upsert(chatId, page.messages);
  }

  /**
   * The same for a server without cursors (no `paging` in the answer): the
   * list is the newest messages in order, with no usable sequence. Server
   * messages we held that are not older than the list's first and are missing
   * from it are dropped.
   */
  replaceFromFullList(
    chatId: string,
    messages: ChatMessage[],
    complete: boolean,
    heldBefore: ReadonlySet<string>,
  ): ChatMessage[] {
    const inList = new Set(messages.map((message) => message.id));
    const firstId = messages.length > 0 ? Number(messages[0].id) : Infinity;
    const current = this.get(chatId);
    const priorById = new Map(current.map((message) => [message.id, message]));
    const local = current.filter((message) => {
      if (inList.has(message.id)) {
        return false;
      }
      if (!heldBefore.has(message.id) || !isServerMessageId(message.id)) {
        return true;
      }
      return !complete && Number(message.id) < firstId;
    });
    const added: ChatMessage[] = [];
    const fromServer = messages
      .filter((message) => !this.deleted.has(message.id))
      .map((message) => {
        const prior = priorById.get(message.id);
        if (!prior) {
          added.push(message);
          return message;
        }
        const merged: ChatMessage = {
          ...message,
          ...(prior.starred ? { starred: true } : {}),
          ...(prior.replyToId ? { replyToId: prior.replyToId } : {}),
        };
        return sameContent(prior, merged) ? prior : merged;
      });
    // Older kept messages first, then the server's list in its order, then local ones.
    const older = local.filter((message) => isServerMessageId(message.id));
    const deviceOnly = local.filter((message) => !isServerMessageId(message.id));
    this.commit(chatId, [...older, ...fromServer, ...deviceOnly]);
    return added;
  }

  /** Drop every server message held before a fetch (too far behind to catch up page by page). */
  dropServerMessages(chatId: string, heldBefore: ReadonlySet<string>): void {
    this.removeWhere(
      chatId,
      (message) => heldBefore.has(message.id) && isServerMessageId(message.id),
    );
  }

  private commit(chatId: string, next: ChatMessage[]): void {
    const current = this.lists.get(chatId);
    if (
      current &&
      current.length === next.length &&
      current.every((message, position) => message === next[position])
    ) {
      return;
    }
    this.lists.set(chatId, next);
    this.notify(chatId);
  }

  private notify(chatId: string): void {
    this.listeners.get(chatId)?.forEach((listener) => listener());
  }
}
