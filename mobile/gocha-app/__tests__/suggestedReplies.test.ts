import {
  createUnavailableMemory,
  shouldAskForSuggestedReplies,
  visibleSuggestedReplies,
  type SuggestedRepliesState,
} from '../src/chat/suggestedReplies';

const chat = { id: '7' };
const incoming = { id: '41', isOutgoing: false };

function state(extra: Partial<SuggestedRepliesState> = {}): SuggestedRepliesState {
  return {
    chatId: '7',
    newestMessageId: '41',
    suggestions: [
      { id: '9:0', text: 'Yes, that works.' },
      { id: '9:1', text: 'Sorry, I cannot.' },
      { id: '9:2', text: 'What time?' },
    ],
    ...extra,
  };
}

describe('suggested replies (4-07)', () => {
  it('asks only for a server chat the user can write in, with AI on, after someone else wrote', () => {
    expect(shouldAskForSuggestedReplies(chat, incoming, true)).toBe(true);

    expect(shouldAskForSuggestedReplies(chat, incoming, false)).toBe(false);
    expect(shouldAskForSuggestedReplies(undefined, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies(chat, undefined, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: 'gocha-ai', isGochaAi: true }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: '7', isBroadcast: true }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: '7', blocked: true }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: '7', isSecret: true }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: 'pending-1' }, incoming, true)).toBe(false);
    // The user's own message is the newest, or it has not reached the server yet.
    expect(shouldAskForSuggestedReplies(chat, { id: '42', isOutgoing: true }, true)).toBe(false);
    expect(shouldAskForSuggestedReplies(chat, { id: 'pending-9', isOutgoing: false }, true)).toBe(false);
  });

  it('shows what was fetched only while the newest message is the one it was fetched for', () => {
    expect(visibleSuggestedReplies(state(), '7', incoming, null).map((item) => item.text)).toEqual([
      'Yes, that works.',
      'Sorry, I cannot.',
      'What time?',
    ]);

    // Nothing fetched, another chat, a newer message, the user's own message, or hidden.
    expect(visibleSuggestedReplies(null, '7', incoming, null)).toEqual([]);
    expect(visibleSuggestedReplies(state(), '8', incoming, null)).toEqual([]);
    expect(visibleSuggestedReplies(state(), '7', { id: '42', isOutgoing: false }, null)).toEqual([]);
    expect(visibleSuggestedReplies(state(), '7', { id: 'pending-1', isOutgoing: true }, null)).toEqual([]);
    expect(visibleSuggestedReplies(state(), '7', undefined, null)).toEqual([]);
    expect(visibleSuggestedReplies(state(), '7', incoming, '41')).toEqual([]);
    // Hidden for an earlier fetch does not hide a later one.
    expect(visibleSuggestedReplies(state(), '7', incoming, '40')).toHaveLength(3);
  });

  it('never shows more than three, an empty one or the same one twice', () => {
    const many = state({
      suggestions: [
        { id: 'a', text: 'One' },
        { id: 'b', text: '  ' },
        { id: 'c', text: 'One' },
        { id: 'd', text: 'Two' },
        { id: 'e', text: 'Three' },
        { id: 'f', text: 'Four' },
      ],
    });
    expect(visibleSuggestedReplies(many, '7', incoming, null).map((item) => item.text)).toEqual(['One', 'Two', 'Three']);
  });

  it('stops asking an account whose server answered 404, for a while', () => {
    const memory = createUnavailableMemory(1000);
    expect(memory.isUnavailable('5', 0)).toBe(false);
    memory.mark('5', 100);
    expect(memory.isUnavailable('5', 500)).toBe(true);
    // Another account on the same device is asked on its own.
    expect(memory.isUnavailable('6', 500)).toBe(false);
    expect(memory.isUnavailable('5', 1100)).toBe(false);
  });
});
