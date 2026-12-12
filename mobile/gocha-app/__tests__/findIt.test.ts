import { findItAvailable, foundMessageRoute, normalizeFoundMessages } from '../src/chat/findIt';

const consent = (version: number | null, enabled = true) => ({
  aiFeaturesEnabled: enabled,
  aiConsent: { enabled, version, agreedAt: null, requiredVersion: 2, upToDate: true, reask: false },
});

describe('Find it (4-08)', () => {
  it('is available only when the server has it on and the user agreed to retrieval', () => {
    expect(findItAvailable({ findIt: { enabled: true } }, consent(2))).toBe(true);
    expect(findItAvailable({ findIt: { enabled: true } }, consent(1))).toBe(false);
    expect(findItAvailable({ findIt: { enabled: true } }, consent(null, false))).toBe(false);
    expect(findItAvailable({ findIt: { enabled: false } }, consent(2))).toBe(false);
    // An older API sends no flag: off.
    expect(findItAvailable({}, consent(2))).toBe(false);
    expect(findItAvailable({ findIt: { enabled: true } }, { aiFeaturesEnabled: true })).toBe(false);
    expect(findItAvailable(null, consent(2))).toBe(false);
  });

  it('keeps only well-formed results, once each, up to the cap', () => {
    const good = {
      messageId: '12',
      conversationId: 4,
      conversationName: 'Sara',
      isGroup: false,
      senderName: 'Sara',
      isOutgoing: false,
      type: 'file',
      fileName: 'Lease.pdf',
      snippet: 'Lease.pdf',
      sentAt: '2026-11-03T10:00:00+00:00',
    };
    const out = normalizeFoundMessages([
      good,
      { ...good },
      { ...good, messageId: 'm13' },
      { ...good, messageId: '14', conversationId: 0 },
      { ...good, messageId: '15', conversationId: '4' },
      null,
      'x',
      { ...good, messageId: '16', senderName: '', fileName: 7, isGroup: 'yes' },
    ]);
    expect(out.map((row) => row.messageId)).toEqual(['12', '16']);
    expect(out[1]).toMatchObject({ senderName: null, fileName: null, isGroup: false });
    expect(normalizeFoundMessages({ messages: [good] })).toEqual([]);
    expect(normalizeFoundMessages([good, { ...good, messageId: '13' }], 1)).toHaveLength(1);
  });

  it('opens the chat at the message, like a Catch Up item', () => {
    expect(foundMessageRoute({ conversationId: 4, messageId: '12' }, 99)).toEqual({ chatId: '4', messageId: '12', jumpAt: 99 });
  });
});
