/**
 * Writes a card's date and time rows in the viewer's app language (2-07).
 *
 * The server keeps rides raw (`post.ride.date` = `YYYY-MM-DD`, `post.ride.time`
 * = `HH:mm`) and its card rows carry the same raw strings. The app formats
 * them here, from `post.ride`, without any change to the API: a row is
 * rewritten only when it is a calendar / time row whose text is exactly the
 * raw value, so user content and rows from a newer server stay as sent.
 */
import type { StructuredCardData } from '../components/ui/structuredCardModel';
import type { MessagePost } from './types';
import { formatClock, formatInstant, formatIsoDate } from '../utils/localeDateTime';
import { formatMinor } from '../business/catalogMoney';
import { parseCommerceSubject } from '../commerce/commerceCard';

/**
 * Order and reservation cards (3-11): the total in the app language's money
 * format, and a reservation's time in the viewer's own timezone (the server
 * writes it in the offset the customer booked from). Both come from
 * `card.subject`; only the total row (`card.order.total`) and the first
 * calendar row are rewritten.
 */
function localizeCommerceRows(card: StructuredCardData, language: string): StructuredCardData {
  const subject = parseCommerceSubject(card.subject);
  if (!subject) return card;
  let changed = false;
  let calendarDone = false;
  const rows = card.rows.map((row) => {
    if (row.icon === 'price' && (row.labelKey === 'card.order.total' || row.labelKey === 'card.reservation.price')) {
      const text = formatMinor(subject.totalMinor, subject.currency, subject.currencyDecimals, language);
      if (text !== row.text) {
        changed = true;
        return { ...row, text };
      }
    }
    if (row.icon === 'calendar' && subject.startsAt && !calendarDone) {
      calendarDone = true;
      const text = formatInstant(subject.startsAt, language);
      if (text !== row.text) {
        changed = true;
        return { ...row, text };
      }
    }
    return row;
  });
  return changed ? { ...card, rows } : card;
}

export function localizeCardRows(
  card: StructuredCardData,
  post: MessagePost | undefined,
  language: string,
  now: Date = new Date(),
): StructuredCardData {
  if (card.type === 'order' || card.type === 'reservation') {
    return localizeCommerceRows(card, language);
  }
  const ride = post?.ride;
  if (card.type !== 'ride' || !ride) {
    return card;
  }
  let changed = false;
  const rows = card.rows.map((row) => {
    if (row.icon === 'calendar' && ride.date && row.text === ride.date) {
      const text = formatIsoDate(ride.date, language, now);
      if (text !== row.text) {
        changed = true;
        return { ...row, text };
      }
    }
    if (row.icon === 'time' && ride.time && row.text === ride.time) {
      const text = formatClock(ride.time, language);
      if (text !== row.text) {
        changed = true;
        return { ...row, text };
      }
    }
    return row;
  });
  return changed ? { ...card, rows } : card;
}
