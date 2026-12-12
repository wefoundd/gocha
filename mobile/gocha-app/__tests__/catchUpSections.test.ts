import { catchUpItemRoute, catchUpSections } from '../src/catchup/catchUpSections';
import { mergeCatchUp } from '../src/catchup/mergeCatchUp';
import type { CatchUpPayload } from '../src/api/client';

const brief = {
  id: 7,
  name: 'Trip',
  avatarUrl: null,
  avatarLabel: 'T',
  unreadCount: 2,
  priority: 'High',
  summary: 'Hotel is not booked.',
  plans: [],
};

function oldServer(): CatchUpPayload {
  return {
    briefing: 'Reply about the hotel',
    generatedAt: '2026-12-12T10:00:00Z',
    attention: [{ id: '3:0', conversationId: 7, tone: 'critical', text: 'Reply about the hotel' }],
    conversations: [brief],
  };
}

test('an older server: briefing becomes the overall text, attention becomes needs attention without a jump', () => {
  const sections = catchUpSections(oldServer());
  expect(sections.overall?.summary).toBe('Reply about the hotel');
  expect(sections.needsAttention).toEqual([
    {
      id: '3:0',
      kind: 'needs_attention',
      reason: 'Reply about the hotel',
      conversationId: 7,
      conversationName: 'Trip',
      messageId: null,
      tone: 'critical',
    },
  ]);
  expect(sections.followUp).toEqual([]);
});

test('a 4-05 server: overall and both sections are used as sent', () => {
  const payload: CatchUpPayload = {
    ...oldServer(),
    schemaVersion: 2,
    overall: { summary: 'Two chats want you.', generatedAt: null, conversationCount: 2 },
    needsAttention: [
      { id: '3:0', kind: 'needs_attention', reason: 'Hotel', conversationId: 7, conversationName: 'Trip', messageId: '41', tone: 'critical' },
    ],
    followUp: [
      { id: '3:1', kind: 'follow_up', reason: 'Send the photos', conversationId: 7, conversationName: 'Trip', messageId: '42', tone: 'info' },
      { id: '3:2', kind: 'follow_up', reason: '  ', conversationId: 7, conversationName: 'Trip', messageId: '43', tone: 'info' },
    ],
  };
  const sections = catchUpSections(payload);
  expect(sections.overall).toEqual({ summary: 'Two chats want you.', conversationCount: 2, generatedAt: null });
  expect(sections.needsAttention.map((item) => item.messageId)).toEqual(['41']);
  expect(sections.followUp.map((item) => item.messageId)).toEqual(['42']);
});

test('items open the chat at their message, old ones just the chat', () => {
  expect(catchUpItemRoute({ conversationId: 7, messageId: '41' }, 5)).toEqual({ chatId: '7', messageId: '41', jumpAt: 5 });
  expect(catchUpItemRoute({ conversationId: 7, messageId: null })).toEqual({ chatId: '7' });
});

test('mergeCatchUp keeps the new fields of the next payload', () => {
  const next: CatchUpPayload = { ...oldServer(), overall: { summary: 'New', generatedAt: null, conversationCount: 2 }, needsAttention: [], followUp: [] };
  const merged = mergeCatchUp(oldServer(), next);
  expect(merged.overall?.summary).toBe('New');
  expect(merged.needsAttention).toEqual([]);
});
