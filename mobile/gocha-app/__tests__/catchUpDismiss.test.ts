import { dismissTarget, hideDismissed, restoreAfterFailure } from '../src/catchup/catchUpDismiss';
import type { CatchUpItem, CatchUpPayload } from '../src/api/client';

const item = (over: Partial<CatchUpItem>): CatchUpItem => ({
  id: '3:0',
  kind: 'needs_attention',
  reason: 'Bob asked about the hotel.',
  conversationId: 7,
  conversationName: 'Trip',
  messageId: '41',
  tone: 'warning',
  signal: 'question',
  dueOn: null,
  dismissKey: 'question',
  ...over,
});

function payload(): CatchUpPayload {
  return {
    briefing: '',
    generatedAt: null,
    attention: [
      { id: '3:0', conversationId: 7, tone: 'warning', text: 'Bob asked about the hotel.' },
      { id: '4:0', conversationId: 8, tone: 'warning', text: 'Ana asked for the file.' },
    ],
    conversations: [
      { id: 7, name: 'Trip', avatarUrl: null, avatarLabel: 'T', unreadCount: 0, priority: 'High', summary: 's', plans: [], needsAttentionCount: 1, followUpCount: 1 },
      { id: 8, name: 'Ana', avatarUrl: null, avatarLabel: 'A', unreadCount: 0, priority: 'Low', summary: 's', plans: [], needsAttentionCount: 1, followUpCount: 0 },
    ],
    schemaVersion: 2,
    needsAttention: [item({}), item({ id: '4:0', conversationId: 8, conversationName: 'Ana', messageId: '52' })],
    followUp: [item({ id: '3:1', kind: 'follow_up', signal: 'deadline', dismissKey: 'deadline', dueOn: '2026-03-20' })],
  };
}

test('an item can be dismissed only with a message and a key from the server', () => {
  expect(dismissTarget(item({}))).toEqual({ messageId: '41', dismissKey: 'question', id: '41:question' });
  expect(dismissTarget(item({ messageId: null }))).toBeNull();
  // An older server, or detection off: no key, no dismiss action.
  expect(dismissTarget(item({ dismissKey: undefined }))).toBeNull();
  expect(dismissTarget(item({ dismissKey: null }))).toBeNull();
});

test('a hidden item leaves its section, the older list and the chat counts; the same message under another key stays', () => {
  const shown = hideDismissed(payload(), new Set(['41:question']));
  expect(shown.needsAttention?.map((entry) => entry.id)).toEqual(['4:0']);
  expect(shown.followUp?.map((entry) => entry.id)).toEqual(['3:1']);
  expect(shown.attention.map((entry) => entry.id)).toEqual(['4:0']);
  expect(shown.conversations[0]).toMatchObject({ needsAttentionCount: 0, followUpCount: 1 });
  expect(shown.conversations[1]).toMatchObject({ needsAttentionCount: 1 });
});

test('nothing hidden, or an id that is not there, returns the payload as it is', () => {
  const original = payload();
  expect(hideDismissed(original, new Set())).toBe(original);
  expect(hideDismissed(original, new Set(['99:question']))).toBe(original);
});

test('a failed dismiss shows the item again, except when the server says it is gone', () => {
  expect(restoreAfterFailure(500)).toBe(true);
  expect(restoreAfterFailure(null)).toBe(true);
  expect(restoreAfterFailure(429)).toBe(true);
  expect(restoreAfterFailure(404)).toBe(false);
});
