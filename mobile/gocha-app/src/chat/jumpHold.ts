/**
 * Jump to a message (4-05): after the chat scrolls to a Catch Up item's
 * message it stops following the newest message, or the jump would be undone
 * by the next layout. The hold ends (PR #118 review) when:
 * - a newer message arrives after the jump has settled, so incoming messages
 *   scroll the chat to the bottom again;
 * - the user scrolls the list themselves;
 * - the user sends a message.
 * Rows that are only measured late (no new message) never end it, so the
 * jumped-to message stays in view. Same logic on web and native.
 */
export const JUMP_SETTLE_MS = 1200;

export type JumpHold = {
  /** The jump happened at `now`; `newestId` is the newest loaded message then. */
  start(now: number, newestId: string | undefined): void;
  /** The user scrolled or sent: follow the newest message again. */
  release(): void;
  /** Whether the list should keep its position instead of following the newest message. */
  isHolding(now: number, newestId: string | undefined): boolean;
};

export function createJumpHold(settleMs: number = JUMP_SETTLE_MS): JumpHold {
  let active = false;
  let settledAt = 0;
  let newestAtJump: string | undefined;

  return {
    start(now, newestId) {
      active = true;
      settledAt = now + settleMs;
      newestAtJump = newestId;
    },
    release() {
      active = false;
    },
    isHolding(now, newestId) {
      if (!active) {
        return false;
      }
      if (now >= settledAt && newestId !== newestAtJump) {
        // A message arrived after the jump settled: follow it, and keep following.
        active = false;
        return false;
      }
      return true;
    },
  };
}
