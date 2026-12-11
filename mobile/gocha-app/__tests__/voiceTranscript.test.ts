import { mapTranscript } from '../src/chat/voiceTranscript';
import { mapMessageRecord, sameMessageList } from '../src/chat/messageMapping';

describe('voice transcript mapping (2-08)', () => {
  it('shows "Transcribing…" only while pending', () => {
    expect(mapTranscript({ status: 'pending', text: null })).toEqual({ state: 'pending' });
  });

  it('maps a done transcript, translated or not', () => {
    expect(mapTranscript({ status: 'done', text: 'Hola', originalText: 'Hello', isTranslated: true, language: 'en' })).toEqual({
      state: 'done',
      text: 'Hola',
      originalText: 'Hello',
      isTranslated: true,
    });
    expect(mapTranscript({ status: 'done', text: 'Hello', originalText: 'Hello', isTranslated: false })).toEqual({
      state: 'done',
      text: 'Hello',
      originalText: 'Hello',
      isTranslated: false,
    });
  });

  it('shows nothing for failed, unavailable, unknown, empty or missing transcripts', () => {
    expect(mapTranscript({ status: 'failed', text: null })).toBeUndefined();
    expect(mapTranscript({ status: 'unavailable', text: null })).toBeUndefined();
    expect(mapTranscript({ status: 'later', text: 'x' })).toBeUndefined();
    expect(mapTranscript({ status: 'done', text: '  ' })).toBeUndefined();
    expect(mapTranscript(null)).toBeUndefined();
    expect(mapTranscript(undefined)).toBeUndefined();
  });

  it('treats a transcript arriving as a change, so a message.updated is not dropped', () => {
    const base = { id: '7', type: 'voice', text: '', sentAt: '2026-12-11T10:00:00Z', isOutgoing: false };
    const before = mapMessageRecord({ ...base, transcript: { status: 'pending' } });
    const after = mapMessageRecord({ ...base, transcript: { status: 'done', text: 'Hi', originalText: 'Hi' } });
    expect(before.transcript).toEqual({ state: 'pending' });
    expect(sameMessageList([before], [after])).toBe(false);
    expect(mapMessageRecord(base).transcript).toBeUndefined();
  });
});
