/**
 * Reservation start times (3-11). The sheet picks a local date (`YYYY-MM-DD`)
 * and time (`HH:mm`); the API wants ISO 8601 with the device's offset
 * (orders.md section 7), which the server also keeps to write the chat-list
 * line ("Reservation: Fri 7:30 PM") in the customer's time.
 */

function pad(value: number): string {
  return String(Math.trunc(Math.abs(value))).padStart(2, '0');
}

/** The local moment, or null when the parts are not a real date and time. */
export function localMoment(date: string, time: string): Date | null {
  const d = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);
  const t = /^(\d{2}):(\d{2})$/.exec(time);
  if (!d || !t) return null;
  const [year, month, day, hour, minute] = [Number(d[1]), Number(d[2]), Number(d[3]), Number(t[1]), Number(t[2])];
  const moment = new Date(year, month - 1, day, hour, minute, 0, 0);
  // new Date rolls 31 Feb into March: refuse anything that did not stay put.
  if (moment.getFullYear() !== year || moment.getMonth() !== month - 1 || moment.getDate() !== day) return null;
  if (hour > 23 || minute > 59) return null;
  return moment;
}

/** "2027-01-05T19:30:00+02:00" for a local moment. */
export function isoWithOffset(moment: Date): string {
  const offset = -moment.getTimezoneOffset();
  const sign = offset >= 0 ? '+' : '-';
  return (
    `${moment.getFullYear()}-${pad(moment.getMonth() + 1)}-${pad(moment.getDate())}` +
    `T${pad(moment.getHours())}:${pad(moment.getMinutes())}:00` +
    `${sign}${pad(offset / 60)}:${pad(offset % 60)}`
  );
}

export type SlotProblem = 'missing' | 'past';

/** The request's `startsAt`, or why it cannot be sent yet. */
export function reservationStartsAt(
  date: string,
  time: string,
  now: Date = new Date(),
): { ok: true; startsAt: string } | { ok: false; error: SlotProblem } {
  const moment = localMoment(date, time);
  if (!moment) return { ok: false, error: 'missing' };
  if (moment.getTime() <= now.getTime()) return { ok: false, error: 'past' };
  return { ok: true, startsAt: isoWithOffset(moment) };
}
