/**
 * One status change on the order screens (3-12), with no optimistic UI: the
 * screen shows the server's copy. A 409 means the row moved under us (a
 * second tap, the customer cancelled, the payment expired): reload it and say
 * so in a short line (docs/design/orders.md section 8).
 */
import { ApiError } from '../api/client';
import { formatApiError } from '../api/formatApiError';

export type ActionOutcome<T> =
  | { ok: true; row: T }
  | { ok: false; row: T | null; message: string; conflict: boolean };

const STALE = new Set(['ALREADY_IN_STATUS', 'INVALID_TRANSITION']);

export async function runOrderAction<T>(
  action: () => Promise<T>,
  reload: () => Promise<T>,
  words: { conflict: string; failed: string },
): Promise<ActionOutcome<T>> {
  try {
    return { ok: true, row: await action() };
  } catch (err) {
    if (err instanceof ApiError && err.status === 409) {
      const row = await reload().catch(() => null);
      const message = STALE.has(err.body.code) ? words.conflict : formatApiError(err, words.conflict);
      return { ok: false, row, message, conflict: true };
    }
    return { ok: false, row: null, message: formatApiError(err, words.failed), conflict: false };
  }
}
