/**
 * Opening a chat from outside the app's own navigation: a notification tap
 * (1A-10 part B calls `openChatFromNotification`), the in-app banner, and on
 * web the link a web push opens, `/?account=<id>&conversation=<id>`
 * (docs/design/push.md, section 7).
 *
 * This file validates and holds the request and decides what to do with it
 * (`planChatLink`). `ChatLinkRouter` carries it out once the app can. Nothing
 * here signs anyone out, adds an account or removes one.
 */

export type ChatLinkTarget = { accountId: number; conversationId: number };

/**
 * `app`: raised inside the app (notification tap, in-app banner). `url`: read
 * from the address bar, so anyone could have crafted it.
 */
export type ChatLinkSource = 'app' | 'url';

export type PendingChatLink = ChatLinkTarget & { source: ChatLinkSource };

/** A request that cannot be carried out by then (account never loads, onboarding) is dropped. */
export const CHAT_LINK_TIMEOUT_MS = 20_000;

const ACCOUNT_PARAM = 'account';
const CONVERSATION_PARAM = 'conversation';

function positiveId(value: unknown): number | null {
  if (typeof value === 'number') {
    return Number.isSafeInteger(value) && value > 0 ? value : null;
  }
  if (typeof value !== 'string' || !/^[1-9]\d{0,15}$/.test(value)) {
    return null;
  }
  const id = Number(value);
  return Number.isSafeInteger(id) ? id : null;
}

/** Both ids as positive integers (numbers or digit strings, as push data carries them), or null. */
export function parseChatLinkTarget(input: {
  accountId: unknown;
  conversationId: unknown;
}): ChatLinkTarget | null {
  const accountId = positiveId(input.accountId);
  const conversationId = positiveId(input.conversationId);
  return accountId && conversationId ? { accountId, conversationId } : null;
}

function splitQuery(search: string): Array<[string, string]> {
  return search
    .replace(/^\?/, '')
    .split('&')
    .filter(Boolean)
    .map((part) => {
      const [rawKey, ...rest] = part.split('=');
      const decode = (text: string) => {
        try {
          return decodeURIComponent(text.replace(/\+/g, ' '));
        } catch {
          return '';
        }
      };
      return [decode(rawKey), decode(rest.join('='))];
    });
}

/** The target in a query string such as `?account=3&conversation=42`. A repeated key is refused. */
export function parseChatLinkSearch(search: string): ChatLinkTarget | null {
  const pairs = splitQuery(search);
  const accounts = pairs.filter(([key]) => key === ACCOUNT_PARAM);
  const conversations = pairs.filter(([key]) => key === CONVERSATION_PARAM);
  if (accounts.length !== 1 || conversations.length !== 1) {
    return null;
  }
  return parseChatLinkTarget({ accountId: accounts[0][1], conversationId: conversations[0][1] });
}

/** The query string without the link's two keys (other keys kept), `''` when nothing is left. */
export function stripChatLinkSearch(search: string): string {
  const kept = search
    .replace(/^\?/, '')
    .split('&')
    .filter((part) => {
      if (!part) {
        return false;
      }
      const [key] = splitQuery(part)[0];
      return key !== ACCOUNT_PARAM && key !== CONVERSATION_PARAM;
    });
  return kept.length > 0 ? `?${kept.join('&')}` : '';
}

export type ChatLinkPlan =
  /** The account is the active one: open the chat (lock and PIN rules apply). */
  | { kind: 'open' }
  /** Another account saved on this device, from inside the app: switch, then open. */
  | { kind: 'switch' }
  /** Another saved account, from an address: ask before switching. */
  | { kind: 'confirm'; accountName: string }
  /** The account is not signed in on this device: show the chat list, nothing else. */
  | { kind: 'list' };

export function planChatLink(
  link: PendingChatLink,
  activeAccountId: number | null,
  accounts: ReadonlyArray<{ userId: number; deviceToken: string; displayName: string; label: string }>,
): ChatLinkPlan {
  if (link.accountId === activeAccountId) {
    return { kind: 'open' };
  }
  const account = accounts.find(
    (entry) => entry.userId === link.accountId && Boolean(entry.deviceToken),
  );
  if (!account) {
    return { kind: 'list' };
  }
  if (link.source === 'url') {
    return { kind: 'confirm', accountName: account.displayName || account.label };
  }
  return { kind: 'switch' };
}

let pending: PendingChatLink | null = null;
let expiry: ReturnType<typeof setTimeout> | null = null;
const listeners = new Set<() => void>();

function setPending(next: PendingChatLink | null): void {
  pending = next;
  // The clock belongs to the request, not to whoever is showing it.
  if (expiry) {
    clearTimeout(expiry);
    expiry = null;
  }
  if (next) {
    expiry = setTimeout(() => finishChatLink(next), CHAT_LINK_TIMEOUT_MS);
  }
  listeners.forEach((listener) => listener());
}

/**
 * Asks the app to open a chat of an account on this device. Returns false
 * (and does nothing) when the ids are not valid. A newer request replaces one
 * that has not been carried out yet.
 */
export function openChatFromNotification(target: {
  accountId: unknown;
  conversationId: unknown;
}): boolean {
  const parsed = parseChatLinkTarget(target);
  if (!parsed) {
    return false;
  }
  setPending({ ...parsed, source: 'app' });
  return true;
}

export function getPendingChatLink(): PendingChatLink | null {
  return pending;
}

/** Drops the request, unless a newer one replaced it meanwhile. */
export function finishChatLink(target: PendingChatLink): void {
  if (pending === target) {
    setPending(null);
  }
}

export function subscribeChatLink(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/**
 * Web: takes a chat link from the address bar, once, at startup. The keys are
 * removed from the address at once so a reload or a shared URL does not open
 * the chat again. No-op elsewhere.
 */
export function takeChatLinkFromLocation(): void {
  if (typeof window === 'undefined' || typeof window.history?.replaceState !== 'function') {
    return;
  }
  try {
    const { pathname, search, hash } = window.location;
    const target = parseChatLinkSearch(search);
    const cleaned = stripChatLinkSearch(search);
    if (cleaned !== search) {
      window.history.replaceState(window.history.state, '', `${pathname}${cleaned}${hash}`);
    }
    if (target) {
      setPending({ ...target, source: 'url' });
    }
  } catch {
    // A malformed address must not stop the app.
  }
}
