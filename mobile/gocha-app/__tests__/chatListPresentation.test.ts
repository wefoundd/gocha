import { chatListAvatarBadge, chatListDateLabel } from '../src/chat/chatListPresentation';

describe('chatListAvatarBadge', () => {
  it('does not show group member count as an unread-style badge', () => {
    expect(
      chatListAvatarBadge({
        isGroup: true,
        groupCount: 3,
        unreadCount: 0,
      }),
    ).toBeUndefined();
  });

  it('does not move unread onto the avatar', () => {
    expect(
      chatListAvatarBadge({
        isGroup: false,
        groupCount: undefined,
        unreadCount: 4,
      }),
    ).toBeUndefined();
  });
});

describe('chatListDateLabel', () => {
  const now = new Date(2026, 11, 11, 16, 20).getTime();
  const today = new Date(2026, 11, 11, 15, 59).getTime();
  const yesterday = new Date(2026, 11, 10, 18, 40).getTime();
  const row = (lastActivityAt: number) => ({ lastActivityAt, dateLabel: 'mapped', isOrderAssistant: false });

  it('shows the clock time for activity today', () => {
    expect(chatListDateLabel(row(today), null, now)).toMatch(/^\d{1,2}:\d{2}\s?(AM|PM)$/);
  });

  it('shows the date for activity before today', () => {
    expect(chatListDateLabel(row(yesterday), null, now)).toMatch(/^12\/10\/26$/);
  });

  it('follows the clock: a time from yesterday turns into a date', () => {
    expect(chatListDateLabel(row(today), null, now)).not.toEqual(
      chatListDateLabel(row(today), null, now + 24 * 60 * 60 * 1000),
    );
  });

  it('keeps the mapped label without a usable timestamp', () => {
    expect(chatListDateLabel(row(0), null, now)).toBe('mapped');
    expect(chatListDateLabel(row(Number.NaN), null, now)).toBe('mapped');
  });

  it('uses the draft time when there is a draft', () => {
    expect(chatListDateLabel(row(yesterday), today, now)).toMatch(/^\d{1,2}:\d{2}\s?(AM|PM)$/);
  });

  it('keeps the fixed Gocha AI label', () => {
    expect(chatListDateLabel({ lastActivityAt: now, dateLabel: 'Today', isOrderAssistant: true }, null, now)).toBe('Today');
  });
});
