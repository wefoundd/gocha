import { formatClock, formatIsoDate, firstDayOfWeek, intlLocale } from '../src/utils/localeDateTime';
import { localizeCardRows } from '../src/chat/cardLocale';
import type { StructuredCardData } from '../src/components/ui/structuredCardModel';
import type { MessagePost } from '../src/chat/types';

const NOW = new Date(2026, 11, 11, 10, 0, 0);

describe('formatIsoDate / formatClock', () => {
  it('writes the date in the app language and keeps the calendar day', () => {
    expect(formatIsoDate('2026-12-13', 'en', NOW)).toBe('Sun, Dec 13');
    expect(formatIsoDate('2026-12-13', 'de', NOW)).toBe('So., 13. Dez.');
    expect(formatIsoDate('2026-12-13', 'fr', NOW)).toMatch(/^dim\.? 13 déc\.?$/);
    // Not the raw value, and a different script, in Arabic.
    expect(formatIsoDate('2026-12-13', 'ar', NOW)).not.toBe('2026-12-13');
  });

  it('adds the year only when it is not the current one', () => {
    expect(formatIsoDate('2027-01-02', 'en', NOW)).toBe('Sat, Jan 2, 2027');
  });

  it('writes the time in the app language', () => {
    expect(formatClock('08:30', 'en').replace(/\s/g, ' ')).toBe('8:30 AM');
    expect(formatClock('18:05', 'en').replace(/\s/g, ' ')).toBe('6:05 PM');
    expect(formatClock('08:30', 'de')).toBe('08:30');
    expect(formatClock('08:30', 'ru')).toBe('08:30');
  });

  it('gives the raw value back when it cannot be read', () => {
    expect(formatIsoDate('Saturday 7pm', 'en', NOW)).toBe('Saturday 7pm');
    expect(formatIsoDate('2026-02-30', 'en', NOW)).toBe('2026-02-30');
    expect(formatClock('7pm', 'en')).toBe('7pm');
    expect(formatClock('25:00', 'en')).toBe('25:00');
  });

  it('maps app codes Intl spells differently, and picks the week start', () => {
    expect(intlLocale('no')).toBe('nb');
    expect(intlLocale('he')).toBe('he');
    expect(firstDayOfWeek('en')).toBe(0);
    expect(firstDayOfWeek('de')).toBe(1);
    expect(firstDayOfWeek('ar')).toBe(6);
  });
});

describe('localizeCardRows', () => {
  const card = (rows: StructuredCardData['rows'], type = 'ride'): StructuredCardData => ({
    version: 1,
    type,
    media: null,
    title: 'Woodmere → JFK',
    body: null,
    rows,
    choices: [],
    choiceMode: 'single',
    primaryAction: null,
    secondaryAction: null,
    extraActions: [],
    statusBadge: null,
    footnote: null,
    compact: false,
    subject: null,
  });
  const post = { ride: { date: '2026-12-13', time: '08:30' } } as MessagePost;

  it('rewrites the raw date and time rows of a ride', () => {
    const rows = localizeCardRows(
      card([
        { icon: 'calendar', labelKey: null, label: null, text: '2026-12-13' },
        { icon: 'time', labelKey: null, label: null, text: '08:30' },
        { icon: 'people', labelKey: null, label: null, text: 'Bob, Carol' },
      ]),
      post,
      'en',
      NOW,
    ).rows.map((row) => row.text.replace(/\s/g, ' '));
    expect(rows).toEqual(['Sun, Dec 13', '8:30 AM', 'Bob, Carol']);
  });

  it('leaves other cards, other rows and text that is not the raw value alone', () => {
    const rsvp = card([{ icon: 'calendar', labelKey: null, label: null, text: '2026-12-13' }], 'rsvp');
    expect(localizeCardRows(rsvp, post, 'en', NOW)).toBe(rsvp);

    const edited = card([{ icon: 'calendar', labelKey: null, label: null, text: 'Sunday' }]);
    expect(localizeCardRows(edited, post, 'en', NOW)).toBe(edited);

    const noPost = card([{ icon: 'calendar', labelKey: null, label: null, text: '2026-12-13' }]);
    expect(localizeCardRows(noPost, undefined, 'en', NOW)).toBe(noPost);
  });
});
