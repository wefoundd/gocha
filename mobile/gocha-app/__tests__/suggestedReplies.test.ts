import {
  chatMemoryKey,
  createOpenQuestionHints,
  createUnavailableMemory,
  openQuestionChatIds,
  shouldAskForSuggestedReplies,
  suggestedRepliesFailureScope,
  visibleSuggestedReplies,
  type SuggestedRepliesState,
} from '../src/chat/suggestedReplies';

const chat = { id: '7', suggestedReplies: true };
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
    expect(shouldAskForSuggestedReplies({ id: 'gocha-ai', isGochaAi: true, suggestedReplies: true }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: '7', isBroadcast: true, suggestedReplies: true }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: '7', blocked: true, suggestedReplies: true }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: '7', isSecret: true, suggestedReplies: true }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: 'pending-1', suggestedReplies: true }, incoming, true)).toBe(false);
    // The user's own message is the newest, or it has not reached the server yet.
    expect(shouldAskForSuggestedReplies(chat, { id: '42', isOutgoing: true }, true)).toBe(false);
    expect(shouldAskForSuggestedReplies(chat, { id: 'pending-9', isOutgoing: false }, true)).toBe(false);
  });

  it('asks only for a chat the server flagged, or that Catch Up just showed a question in (PR #125 review)', () => {
    // The chat list says no open question, or says nothing (the feature is off there).
    expect(shouldAskForSuggestedReplies({ id: '7', suggestedReplies: false }, incoming, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: '7' }, incoming, true)).toBe(false);
    // Catch Up showed an open question in it a moment ago.
    expect(shouldAskForSuggestedReplies({ id: '7', suggestedReplies: false }, incoming, true, true)).toBe(true);
    // A hint does not override the other rules.
    expect(shouldAskForSuggestedReplies({ id: '7', blocked: true }, incoming, true, true)).toBe(false);
    expect(shouldAskForSuggestedReplies({ id: '7' }, incoming, false, true)).toBe(false);
  });

  it('reads the open questions out of a Catch Up answer', () => {
    expect(
      openQuestionChatIds({
        needsAttention: [
          { conversationId: 7, signal: 'question' },
          { conversationId: 7, signal: 'question' },
          { conversationId: 8, signal: 'promise' },
          { conversationId: 9, signal: null },
          { conversationId: 10 },
          { conversationId: 0, signal: 'question' },
          { conversationId: 11, signal: 'question' },
        ],
      }),
    ).toEqual(['7', '11']);
    expect(openQuestionChatIds({})).toEqual([]);
    expect(openQuestionChatIds(null)).toEqual([]);
  });

  it('remembers Catch Up questions per account and chat, for a while', () => {
    const hints = createOpenQuestionHints(1000);
    hints.note('5', ['7'], 100);
    expect(hints.has('5', '7', 500)).toBe(true);
    expect(hints.has('5', '8', 500)).toBe(false);
    expect(hints.has('6', '7', 500)).toBe(false);
    expect(hints.has('5', '7', 1100)).toBe(false);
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

  it('backs off account-wide only when the server says the feature is off', () => {
    expect(suggestedRepliesFailureScope(404, 'SUGGESTED_REPLIES_OFF')).toBe('account');
    // No access to that chat, nothing to hide, or an unknown 404: that chat only.
    expect(suggestedRepliesFailureScope(404, 'NOT_FOUND')).toBe('chat');
    expect(suggestedRepliesFailureScope(404, undefined)).toBe('chat');
    // Anything else is asked again next time.
    expect(suggestedRepliesFailureScope(429, 'RATE_LIMITED')).toBe('none');
    expect(suggestedRepliesFailureScope(500, 'SUGGESTED_REPLIES_OFF')).toBe('none');
    expect(suggestedRepliesFailureScope(undefined, undefined)).toBe('none');

    // A chat's 404 is kept apart from the account and from the other chats.
    const memory = createUnavailableMemory(1000);
    memory.mark(chatMemoryKey('5', '7'), 0);
    expect(memory.isUnavailable(chatMemoryKey('5', '7'), 10)).toBe(true);
    expect(memory.isUnavailable(chatMemoryKey('5', '8'), 10)).toBe(false);
    expect(memory.isUnavailable('5', 10)).toBe(false);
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
