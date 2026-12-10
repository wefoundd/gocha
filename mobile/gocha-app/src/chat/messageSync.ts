import { isServerMessageId, type MessageStore } from './messageStore';
import type { ChatMessage } from './types';

/**
 * Bringing one chat's messages up to date over REST (docs/design/realtime.md,
 * section 5). Used for the first load, for catch-up after the socket
 * (re)connects or the app resumes, and for every poll.
 */

export type MessagePage = {
  messages: ChatMessage[];
  /** Null from a server without cursors: `messages` is then the newest 200. */
  paging: {
    hasMore: boolean;
    oldestSequence: number | null;
    newestSequence: number | null;
  } | null;
};

/** `legacy`: ask for the plain newest-200 list, without cursors. */
export type MessagePageQuery = { limit: number; after?: number; legacy?: boolean };

export type FetchMessagePage = (chatId: string, query: MessagePageQuery) => Promise<MessagePage>;

/** First load: as much history as the app showed before cursors existed. */
export const INITIAL_PAGE_SIZE = 200;
/** Newest page refetched on every sync to pick up edits, deletes and receipts. */
export const RECONCILE_PAGE_SIZE = 50;
export const CATCH_UP_PAGE_SIZE = 200;
/** Further behind than this many pages: start again from the newest page. */
export const MAX_CATCH_UP_PAGES = 5;
const FULL_LIST_SIZE = 200;

/**
 * 1. Fetch the newest page. It is the truth for its sequence range.
 * 2. If that page does not reach back to the highest sequence we hold, there
 *    may be messages in between: fetch `after=<highest held>` until `hasMore`
 *    is false. One request is enough in the usual case, which keeps polling
 *    inside the API rate limit.
 * 3. Reconcile the newest page (drop what is missing inside its range, take
 *    sequences from it), then add the catch-up pages.
 *
 * Gaps between sequences are normal for a viewer (blocked senders, hidden or
 * deleted messages) and are never treated as loss. A sequence can also move up
 * after a server repair, which is why step 3 runs on every sync instead of
 * trusting `after=` alone.
 *
 * `wide` rereads as much as the first load did (after a long pause, or when a
 * signed media link has expired) instead of the small newest page.
 *
 * Returns the messages that were not held before.
 */
export async function syncChatMessages(
  store: MessageStore,
  chatId: string,
  fetchPage: FetchMessagePage,
  options: { wide?: boolean } = {},
): Promise<ChatMessage[]> {
  const heldBefore = store.heldIds(chatId);
  const cursor = store.highestSequence(chatId);
  let newest = await fetchPage(chatId, {
    limit: cursor === null || options.wide ? INITIAL_PAGE_SIZE : RECONCILE_PAGE_SIZE,
  });

  if (
    newest.paging &&
    newest.messages.length === 0 &&
    [...heldBefore].some((id) => isServerMessageId(id))
  ) {
    // An empty cursor page for a chat we hold history of. The chat may really
    // be empty now, or the server may be numbering its old messages (they have
    // no sequence until that is done). Trusting the page would drop the
    // history on screen, so this one sync reads the plain list instead.
    newest = await fetchPage(chatId, { limit: FULL_LIST_SIZE, legacy: true });
    if (newest.paging) {
      newest = { messages: newest.messages, paging: null };
    }
  }

  if (!newest.paging) {
    return store.replaceFromFullList(
      chatId,
      newest.messages,
      newest.messages.length < FULL_LIST_SIZE,
      heldBefore,
    );
  }

  const between: ChatMessage[][] = [];
  let tooFarBehind = false;
  const mayHaveMissed =
    cursor !== null &&
    newest.paging.hasMore &&
    newest.paging.oldestSequence !== null &&
    newest.paging.oldestSequence > cursor;

  if (mayHaveMissed) {
    let after = cursor;
    for (;;) {
      if (between.length >= MAX_CATCH_UP_PAGES) {
        tooFarBehind = true;
        break;
      }
      const page = await fetchPage(chatId, { after, limit: CATCH_UP_PAGE_SIZE });
      between.push(page.messages);
      if (!page.paging?.hasMore || page.paging.newestSequence === null) {
        break;
      }
      after = page.paging.newestSequence;
    }
  }

  if (tooFarBehind) {
    // Keeping a window with a hole in it would show a false history.
    store.dropServerMessages(chatId, heldBefore);
    return store.reconcilePage(
      chatId,
      { messages: newest.messages, hasMore: true, oldestSequence: newest.paging.oldestSequence },
      heldBefore,
    );
  }

  const added = store.reconcilePage(
    chatId,
    {
      messages: newest.messages,
      hasMore: newest.paging.hasMore,
      oldestSequence: newest.paging.oldestSequence,
    },
    heldBefore,
  );
  for (const messages of between) {
    added.push(...store.upsert(chatId, messages));
  }
  return added;
}
