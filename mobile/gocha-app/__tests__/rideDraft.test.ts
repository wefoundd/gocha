import {
  clampSeats,
  emptyRideDraft,
  hasRideErrors,
  isClockTime,
  isIsoDate,
  rideRequest,
  rideServerErrors,
  validateRideDraft,
  type RideDraft,
} from '../src/chat/rideDraft';

// 11 Dec 2026, 22:00 on the device clock.
const NOW = new Date(2026, 11, 11, 22, 0, 0);

const valid: RideDraft = {
  origin: ' Woodmere ',
  destination: 'JFK',
  date: '2026-12-13',
  time: '08:30',
  seats: 3,
};

describe('validateRideDraft (matches the server rules)', () => {
  it('accepts a complete ride', () => {
    expect(validateRideDraft(valid, NOW)).toEqual({});
    expect(hasRideErrors(validateRideDraft(valid, NOW))).toBe(false);
  });

  it('needs every field of an empty draft', () => {
    const errors = validateRideDraft({ ...emptyRideDraft(), seats: 0 }, NOW);
    expect(errors).toEqual({
      origin: 'chat.ride.originRequired',
      destination: 'chat.ride.destinationRequired',
      date: 'chat.ride.dateRequired',
      time: 'chat.ride.timeRequired',
      seats: 'chat.ride.seatsRange',
    });
  });

  it('treats blank places as missing and refuses more than 120 characters', () => {
    expect(validateRideDraft({ ...valid, origin: '   ' }, NOW).origin).toBe('chat.ride.originRequired');
    expect(validateRideDraft({ ...valid, destination: 'x'.repeat(121) }, NOW).destination).toBe(
      'chat.ride.placeTooLong',
    );
    expect(validateRideDraft({ ...valid, destination: 'x'.repeat(120) }, NOW).destination).toBeUndefined();
  });

  it('allows today and later, refuses earlier days and impossible dates', () => {
    expect(validateRideDraft({ ...valid, date: '2026-12-11' }, NOW).date).toBeUndefined();
    expect(validateRideDraft({ ...valid, date: '2026-12-10' }, NOW).date).toBe('chat.ride.datePast');
    expect(validateRideDraft({ ...valid, date: '2027-02-30' }, NOW).date).toBe('chat.ride.dateRequired');
    expect(validateRideDraft({ ...valid, date: '13/12/2026' }, NOW).date).toBe('chat.ride.dateRequired');
  });

  it('needs a 24-hour HH:mm time', () => {
    expect(validateRideDraft({ ...valid, time: '23:59' }, NOW).time).toBeUndefined();
    expect(validateRideDraft({ ...valid, time: '24:00' }, NOW).time).toBe('chat.ride.timeRequired');
    expect(validateRideDraft({ ...valid, time: '8:30' }, NOW).time).toBe('chat.ride.timeRequired');
  });

  it('keeps seats between 1 and 8 whole seats', () => {
    expect(validateRideDraft({ ...valid, seats: 1 }, NOW).seats).toBeUndefined();
    expect(validateRideDraft({ ...valid, seats: 8 }, NOW).seats).toBeUndefined();
    expect(validateRideDraft({ ...valid, seats: 9 }, NOW).seats).toBe('chat.ride.seatsRange');
    expect(validateRideDraft({ ...valid, seats: 2.5 }, NOW).seats).toBe('chat.ride.seatsRange');
    expect(clampSeats(0)).toBe(1);
    expect(clampSeats(12)).toBe(8);
    expect(clampSeats(Number.NaN)).toBe(1);
  });
});

describe('ride request and server errors', () => {
  it('sends trimmed places and the raw date and time', () => {
    expect(rideRequest(valid)).toEqual({
      type: 'ride',
      origin: 'Woodmere',
      destination: 'JFK',
      date: '2026-12-13',
      time: '08:30',
      seats: 3,
    });
  });

  it('puts the server 422 messages on their fields, the rest in other', () => {
    expect(
      rideServerErrors({
        date: ['The date field must be a date after or equal to yesterday.'],
        seats: ['Seats must be between 1 and 8.', 'second'],
        type: ['That post type is not supported.'],
      }),
    ).toEqual({
      fields: {
        date: 'The date field must be a date after or equal to yesterday.',
        seats: 'Seats must be between 1 and 8.',
      },
      other: 'That post type is not supported.',
    });
    expect(rideServerErrors(undefined)).toEqual({ fields: {}, other: null });
  });

  it('checks dates and times strictly', () => {
    expect(isIsoDate('2028-02-29')).toBe(true);
    expect(isIsoDate('2027-02-29')).toBe(false);
    expect(isClockTime('00:00')).toBe(true);
    expect(isClockTime('12:60')).toBe(false);
  });
});
