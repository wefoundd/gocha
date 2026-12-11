/**
 * Idempotency keys for creating orders and reservations (orders.md section
 * 5: 8 to 64 characters of `[A-Za-z0-9._:-]`). One key per sheet submission:
 * a retry of the same submission reuses it, so a lost answer never places a
 * second order.
 */
export function newIdempotencyKey(prefix: 'ord' | 'res', random: () => number = Math.random): string {
  let tail = '';
  while (tail.length < 16) {
    tail += Math.floor(random() * 36 ** 4)
      .toString(36)
      .padStart(4, '0');
  }
  return `${prefix}-${Date.now().toString(36)}-${tail.slice(0, 16)}`;
}
