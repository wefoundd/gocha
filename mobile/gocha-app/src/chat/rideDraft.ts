/**
 * Community ride composer rules (task 2-07). The server is the authority
 * (`ConversationController::storeGroupPost` + `GroupPostService::rideMetadata`);
 * this only catches what it would refuse before the request goes out, and maps
 * its 422 answer back onto the fields.
 *
 * Server rules: origin and destination required (trimmed, max 120); date
 * `Y-m-d`, not before yesterday on the server clock; time `H:i`; seats an
 * integer 1 to 8. The app asks for "not before today" on the device clock:
 * yesterday exists on the server only as time-zone slack.
 */

/** `GroupPostService::RIDE_MAX_SEATS`. */
export const RIDE_MIN_SEATS = 1;
export const RIDE_MAX_SEATS = 8;
/** Max length of origin and destination (server `max:120`). */
export const RIDE_PLACE_MAX = 120;

export type RideField = 'origin' | 'destination' | 'date' | 'time' | 'seats';

export type RideDraft = {
  origin: string;
  destination: string;
  /** `YYYY-MM-DD`, or '' while not picked. */
  date: string;
  /** `HH:mm` (24 h), or '' while not picked. */
  time: string;
  seats: number;
};

/** i18n keys (chatStrings.ts) of the client-side messages. */
export type RideErrorKey =
  | 'chat.ride.originRequired'
  | 'chat.ride.destinationRequired'
  | 'chat.ride.placeTooLong'
  | 'chat.ride.dateRequired'
  | 'chat.ride.datePast'
  | 'chat.ride.timeRequired'
  | 'chat.ride.seatsRange';

export type RideErrors = Partial<Record<RideField, RideErrorKey>>;

export const RIDE_FIELDS: readonly RideField[] = ['origin', 'destination', 'date', 'time', 'seats'];

export function emptyRideDraft(): RideDraft {
  return { origin: '', destination: '', date: '', time: '', seats: 3 };
}

function pad2(value: number): string {
  return value < 10 ? `0${value}` : String(value);
}

/** `YYYY-MM-DD` of `date` on the device clock. */
export function localIsoDate(date: Date): string {
  return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())}`;
}

/** True for a real calendar day written `YYYY-MM-DD` (2026-02-30 is not). */
export function isIsoDate(value: string): boolean {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  if (!match) return false;
  const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])];
  const date = new Date(year, month - 1, day);
  return date.getFullYear() === year && date.getMonth() === month - 1 && date.getDate() === day;
}

/** True for `HH:mm`, 00:00 to 23:59 (the server's `H:i`). */
export function isClockTime(value: string): boolean {
  return /^([01]\d|2[0-3]):[0-5]\d$/.test(value);
}

/** Keeps seats inside 1..8 (the stepper's bounds). */
export function clampSeats(value: number): number {
  if (!Number.isFinite(value)) return RIDE_MIN_SEATS;
  return Math.min(RIDE_MAX_SEATS, Math.max(RIDE_MIN_SEATS, Math.round(value)));
}

/**
 * Field errors for a draft, empty when it may be sent. `now` is the device
 * clock; a date before today (local) is refused.
 */
export function validateRideDraft(draft: RideDraft, now: Date = new Date()): RideErrors {
  const errors: RideErrors = {};
  const origin = draft.origin.trim();
  const destination = draft.destination.trim();

  if (!origin) errors.origin = 'chat.ride.originRequired';
  else if (origin.length > RIDE_PLACE_MAX) errors.origin = 'chat.ride.placeTooLong';

  if (!destination) errors.destination = 'chat.ride.destinationRequired';
  else if (destination.length > RIDE_PLACE_MAX) errors.destination = 'chat.ride.placeTooLong';

  if (!draft.date) errors.date = 'chat.ride.dateRequired';
  else if (!isIsoDate(draft.date)) errors.date = 'chat.ride.dateRequired';
  else if (draft.date < localIsoDate(now)) errors.date = 'chat.ride.datePast';

  if (!draft.time || !isClockTime(draft.time)) errors.time = 'chat.ride.timeRequired';

  if (
    !Number.isInteger(draft.seats) ||
    draft.seats < RIDE_MIN_SEATS ||
    draft.seats > RIDE_MAX_SEATS
  ) {
    errors.seats = 'chat.ride.seatsRange';
  }

  return errors;
}

export function hasRideErrors(errors: RideErrors): boolean {
  return Object.keys(errors).length > 0;
}

/** The request fields `sendGroupPost` sends for a ride (trimmed). */
export function rideRequest(draft: RideDraft): {
  type: 'ride';
  origin: string;
  destination: string;
  date: string;
  time: string;
  seats: number;
} {
  return {
    type: 'ride',
    origin: draft.origin.trim(),
    destination: draft.destination.trim(),
    date: draft.date,
    time: draft.time,
    seats: draft.seats,
  };
}

/**
 * Splits a 422 `errors` object into the ride fields it names (the server's
 * own words, shown as they are) and the rest (`other`, first message only).
 */
export function rideServerErrors(errors: Record<string, string[] | string> | null | undefined): {
  fields: Partial<Record<RideField, string>>;
  other: string | null;
} {
  const fields: Partial<Record<RideField, string>> = {};
  let other: string | null = null;
  if (!errors || typeof errors !== 'object') {
    return { fields, other };
  }
  for (const [key, value] of Object.entries(errors)) {
    const first = Array.isArray(value) ? value.find((item) => typeof item === 'string') : value;
    if (typeof first !== 'string' || first === '') continue;
    if ((RIDE_FIELDS as readonly string[]).includes(key)) {
      fields[key as RideField] ??= first;
    } else if (other === null) {
      other = first;
    }
  }
  return { fields, other };
}
