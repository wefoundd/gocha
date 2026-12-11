/**
 * When the open chat follows the newest message (device test fixes).
 *
 * The list used to jump to the newest message on every content size change,
 * so someone reading older messages was pulled down whenever a card or an
 * image changed height. Now it follows only when the reader is already at
 * (or near) the bottom, or when they just sent a message themselves.
 */

/** How close to the bottom (dp / px) still counts as "reading the newest". */
export const NEAR_BOTTOM_DISTANCE = 120;

/** Space left below the visible part of the list. */
export function distanceFromBottom(contentHeight: number, viewportHeight: number, offset: number): number {
  return Math.max(0, contentHeight - viewportHeight - offset);
}

export function isNearBottom(
  contentHeight: number,
  viewportHeight: number,
  offset: number,
  threshold: number = NEAR_BOTTOM_DISTANCE,
): boolean {
  return distanceFromBottom(contentHeight, viewportHeight, offset) <= threshold;
}

/**
 * Whether the newest message is one this person just sent: its id differs
 * from the newest message seen before and it is outgoing.
 */
export function isOwnNewMessage(
  previousLastId: string | null,
  last: { id: string; isOutgoing: boolean } | undefined,
): boolean {
  return Boolean(last && last.isOutgoing && last.id !== previousLastId);
}

/** Scroll to the newest message after the content or the viewport changed size? */
export function shouldAutoScroll({
  wasNearBottom,
  ownMessageSent,
  searching,
}: {
  /** The reader was at the bottom before this change (true until they scroll away). */
  wasNearBottom: boolean;
  /** They just sent a message (it shows even if they had scrolled up). */
  ownMessageSent: boolean;
  /** In-chat search is open: the list shows matches, never jump. */
  searching: boolean;
}): boolean {
  if (searching) {
    return false;
  }
  return ownMessageSent || wasNearBottom;
}
