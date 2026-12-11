/**
 * "An order or reservation card changed" (3-11): the chat sync calls
 * `notifyCommerceChanged` when a realtime `message.created` / `message.updated`
 * carries an order or reservation card, and the 3-12 order list refreshes on
 * it while it is on screen. Carries no data: listeners read the API again.
 */
type Listener = () => void;

const listeners = new Set<Listener>();

export function notifyCommerceChanged(): void {
  listeners.forEach((listener) => listener());
}

/** Returns the unsubscribe. */
export function onCommerceChanged(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}
