/**
 * Who is typing in each chat, outside React state so a typing change redraws
 * only the open chat. Entries from the socket expire by themselves after the
 * server's TTL; entries from the polling fallback are replaced by each poll.
 */

type Listener = () => void;
type Entry = { userId: number; name: string; timer: ReturnType<typeof setTimeout> | null };

const NO_NAMES: string[] = [];

export class TypingStore {
  private chats = new Map<string, Entry[]>();
  private names = new Map<string, string[]>();
  private listeners = new Map<string, Set<Listener>>();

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

  /** Names of the people typing. The same array until it changes. */
  namesFor(chatId: string): string[] {
    return this.names.get(chatId) ?? NO_NAMES;
  }

  /** One person started or stopped typing. `ttlMs` null: until told otherwise. */
  set(chatId: string, userId: number, name: string, typing: boolean, ttlMs: number | null): void {
    const current = this.chats.get(chatId) ?? [];
    const prior = current.find((entry) => entry.userId === userId);
    if (prior?.timer) {
      clearTimeout(prior.timer);
    }
    const rest = current.filter((entry) => entry.userId !== userId);
    if (!typing) {
      this.commit(chatId, rest);
      return;
    }
    const timer =
      ttlMs === null ? null : setTimeout(() => this.set(chatId, userId, name, false, null), ttlMs);
    this.commit(chatId, [...rest, { userId, name, timer }]);
  }

  /** The polling fallback's answer: everyone typing right now, except `keepUserId`. */
  replace(chatId: string, typing: { userId: number; name: string }[], keepUserId?: number): void {
    const current = this.chats.get(chatId) ?? [];
    const kept = current.filter((entry) => entry.userId === keepUserId);
    for (const entry of current) {
      if (entry.timer && entry.userId !== keepUserId) {
        clearTimeout(entry.timer);
      }
    }
    this.commit(chatId, [
      ...kept,
      ...typing
        .filter((entry) => entry.userId !== keepUserId)
        .map((entry) => ({ userId: entry.userId, name: entry.name, timer: null })),
    ]);
  }

  clearChat(chatId: string): void {
    this.replace(chatId, []);
  }

  reset(): void {
    for (const chatId of [...this.chats.keys()]) {
      this.clearChat(chatId);
    }
  }

  private commit(chatId: string, entries: Entry[]): void {
    this.chats.set(chatId, entries);
    const names = entries.map((entry) => entry.name);
    const before = this.namesFor(chatId);
    if (before.length === names.length && before.every((name, index) => name === names[index])) {
      return;
    }
    this.names.set(chatId, names.length > 0 ? names : NO_NAMES);
    this.listeners.get(chatId)?.forEach((listener) => listener());
  }
}
