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
import { formatClock, formatIsoDate } from '../utils/localeDateTime';

export function localizeCardRows(
  card: StructuredCardData,
  post: MessagePost | undefined,
  language: string,
  now: Date = new Date(),
): StructuredCardData {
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
