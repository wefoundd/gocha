/**
 * Dates and times written for the viewer's app language (task 2-07), from
 * the raw values the server keeps (`YYYY-MM-DD`, `HH:mm`). A value that is
 * not in that form, or an Intl that cannot format it, gives the raw value
 * back, so nothing is ever lost.
 *
 * The raw date is a calendar day, not an instant: it is built at local noon
 * and formatted without a time zone shift, so "2026-12-13" stays the 13th in
 * every zone.
 */

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;
const CLOCK = /^([01]\d|2[0-3]):([0-5]\d)$/;

/** BCP 47 tag Intl should use for an app language code. */
export function intlLocale(language: string): string {
  // Norwegian is "no" in the app; Intl knows Bokmål as "nb".
  return language === 'no' ? 'nb' : language;
}

function calendarDay(raw: string): Date | null {
  const match = ISO_DATE.exec(raw.trim());
  if (!match) return null;
  const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])];
  const date = new Date(year, month - 1, day, 12, 0, 0, 0);
  if (date.getFullYear() !== year || date.getMonth() !== month - 1 || date.getDate() !== day) {
    return null;
  }
  return date;
}

function format(date: Date, language: string, options: Intl.DateTimeFormatOptions): string | null {
  try {
    const text = new Intl.DateTimeFormat(intlLocale(language), options).format(date);
    return text.trim() !== '' ? text : null;
  } catch {
    return null;
  }
}

/**
 * "Sat, Dec 13" (or "sáb, 13 dic" ...); the year is added when it is not
 * the current one. Raw value when it cannot be read.
 */
export function formatIsoDate(raw: string, language: string, now: Date = new Date()): string {
  const date = calendarDay(raw);
  if (!date) return raw;
  const options: Intl.DateTimeFormatOptions = { weekday: 'short', day: 'numeric', month: 'short' };
  if (date.getFullYear() !== now.getFullYear()) {
    options.year = 'numeric';
  }
  return format(date, language, options) ?? raw;
}

/** "8:30 AM" in English, "08:30" in German ...; raw value when it cannot be read. */
/**
 * An instant (ISO 8601 with offset) in the device's timezone: "Fri, Jan 5,
 * 7:30 PM" in English (3-11 reservation cards). Raw value back when it
 * cannot be read.
 */
export function formatInstant(iso: string, language: string): string {
  const ms = Date.parse(iso);
  if (Number.isNaN(ms)) return iso;
  return (
    format(new Date(ms), language, {
      weekday: 'short',
      month: 'short',
      day: 'numeric',
      hour: 'numeric',
      minute: '2-digit',
    }) ?? iso
  );
}

export function formatClock(raw: string, language: string): string {
  const match = CLOCK.exec(raw.trim());
  if (!match) return raw;
  const date = new Date(2000, 0, 1, Number(match[1]), Number(match[2]), 0, 0);
  // `timeStyle` gives each locale its own clock ("8:30 AM", "08:30"); older Intl lacks it.
  return (
    format(date, language, { timeStyle: 'short' }) ??
    format(date, language, { hour: 'numeric', minute: '2-digit' }) ??
    raw
  );
}

/** "December 2026": the month title of a date picker. */
export function formatMonthYear(year: number, monthIndex: number, language: string): string {
  const date = new Date(year, monthIndex, 1, 12);
  return format(date, language, { month: 'long', year: 'numeric' }) ?? `${year}-${String(monthIndex + 1).padStart(2, '0')}`;
}

/** One-letter (narrow) weekday names, Sunday first. */
export function narrowWeekdays(language: string): string[] {
  // 2023-01-01 was a Sunday.
  return Array.from({ length: 7 }, (_, index) => {
    const date = new Date(2023, 0, 1 + index, 12);
    return format(date, language, { weekday: 'narrow' }) ?? ['S', 'M', 'T', 'W', 'T', 'F', 'S'][index]!;
  });
}

/** Locale-formatted hour alone ("8 AM", "08"), for the hour column of a time picker. */
export function formatHour(hour: number, language: string): string {
  const date = new Date(2000, 0, 1, hour, 0, 0, 0);
  return format(date, language, { hour: 'numeric' }) ?? String(hour).padStart(2, '0');
}

/**
 * First day of the week shown in a month grid: 0 = Sunday, 1 = Monday,
 * 6 = Saturday. Intl's week info is not available everywhere, so it is a
 * short list for the app's languages; Monday otherwise.
 */
export function firstDayOfWeek(language: string): 0 | 1 | 6 {
  if (['ar', 'fa'].includes(language)) return 6;
  if (['en', 'he', 'pt', 'ja', 'ko', 'zh', 'hi', 'th', 'id', 'bn'].includes(language)) return 0;
  return 1;
}
