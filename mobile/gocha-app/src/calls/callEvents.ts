/**
 * Hands `call.*` socket events and the socket's live state from the chat
 * socket (ChatContext owns the one `UserSocket`) to the call engine, without
 * the two contexts depending on each other. One socket per active account, so
 * one listener set is enough.
 */

type EventListener = (name: string, payload: unknown) => void;
type LiveListener = (live: boolean) => void;

const eventListeners = new Set<EventListener>();
const liveListeners = new Set<LiveListener>();
let socketLive = false;

export function emitCallEvent(name: string, payload: unknown): void {
  eventListeners.forEach((listener) => {
    try {
      listener(name, payload);
    } catch {
      // A call bug must never break chat event handling.
    }
  });
}

export function onCallEvent(listener: EventListener): () => void {
  eventListeners.add(listener);
  return () => eventListeners.delete(listener);
}

export function setCallSocketLive(live: boolean): void {
  if (socketLive === live) {
    return;
  }
  socketLive = live;
  liveListeners.forEach((listener) => listener(live));
}

export function isCallSocketLive(): boolean {
  return socketLive;
}

export function onCallSocketLive(listener: LiveListener): () => void {
  liveListeners.add(listener);
  return () => liveListeners.delete(listener);
}

/**
 * Sign-out and account switch hang up first, while the old account's token is
 * still the active one. The call provider registers the hang-up here.
 */
let teardown: (() => Promise<void>) | null = null;

export function registerCallTeardown(handler: (() => Promise<void>) | null): void {
  teardown = handler;
}

/** Leaves any live call. Never throws and never waits more than `timeoutMs`. */
export async function endCallsBeforeSessionChange(timeoutMs = 3000): Promise<void> {
  const handler = teardown;
  if (!handler) {
    return;
  }
  let timer: ReturnType<typeof setTimeout> | null = null;
  try {
    await Promise.race([
      handler().catch(() => undefined),
      new Promise<void>((resolve) => {
        timer = setTimeout(resolve, timeoutMs);
      }),
    ]);
  } finally {
    if (timer) clearTimeout(timer);
  }
}
