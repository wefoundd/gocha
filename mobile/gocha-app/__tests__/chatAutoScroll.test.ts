import {
  distanceFromBottom,
  isNearBottom,
  isOwnNewMessage,
  NEAR_BOTTOM_DISTANCE,
  shouldAutoScroll,
} from '../src/chat/chatAutoScroll';

describe('chat auto-scroll', () => {
  it('measures the space below the visible part of the list', () => {
    expect(distanceFromBottom(2000, 600, 1400)).toBe(0);
    expect(distanceFromBottom(2000, 600, 1000)).toBe(400);
    expect(distanceFromBottom(300, 600, 0)).toBe(0);
  });

  it('counts the last few rows as "at the bottom"', () => {
    expect(isNearBottom(2000, 600, 1400 - NEAR_BOTTOM_DISTANCE)).toBe(true);
    expect(isNearBottom(2000, 600, 1400 - NEAR_BOTTOM_DISTANCE - 1)).toBe(false);
  });

  it('follows the newest message only for a reader at the bottom', () => {
    expect(shouldAutoScroll({ wasNearBottom: true, ownMessageSent: false, searching: false })).toBe(true);
    // Reading older messages: a card changing height must not pull them down.
    expect(shouldAutoScroll({ wasNearBottom: false, ownMessageSent: false, searching: false })).toBe(false);
  });

  it('always shows a message the reader just sent', () => {
    expect(shouldAutoScroll({ wasNearBottom: false, ownMessageSent: true, searching: false })).toBe(true);
  });

  it('never jumps while searching', () => {
    expect(shouldAutoScroll({ wasNearBottom: true, ownMessageSent: true, searching: true })).toBe(false);
  });

  it('spots a newly sent message', () => {
    expect(isOwnNewMessage('1', { id: '2', isOutgoing: true })).toBe(true);
    expect(isOwnNewMessage('1', { id: '2', isOutgoing: false })).toBe(false);
    expect(isOwnNewMessage('2', { id: '2', isOutgoing: true })).toBe(false);
    expect(isOwnNewMessage('1', undefined)).toBe(false);
  });
});
