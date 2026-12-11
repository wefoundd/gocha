/**
 * Voice-note transcripts (2-08). The server sends `transcript` on voice
 * messages: {status: pending|done|failed|unavailable, text, originalText,
 * isTranslated, language}. The app shows only two states: "Transcribing…"
 * while pending, and the text once done. Failed, unavailable (no AI consent,
 * budget, switched off) and anything unknown show nothing.
 */
export type TranscriptRecord = {
  status?: string | null;
  text?: string | null;
  originalText?: string | null;
  isTranslated?: boolean | null;
  language?: string | null;
};

export type VoiceTranscript =
  | { state: 'pending' }
  | { state: 'done'; text: string; originalText: string; isTranslated: boolean };

export function mapTranscript(record: TranscriptRecord | null | undefined): VoiceTranscript | undefined {
  if (!record || typeof record !== 'object') {
    return undefined;
  }
  if (record.status === 'pending') {
    return { state: 'pending' };
  }
  if (record.status !== 'done') {
    return undefined;
  }
  const text = typeof record.text === 'string' ? record.text.trim() : '';
  if (text === '') {
    return undefined;
  }
  const original = typeof record.originalText === 'string' && record.originalText.trim() !== ''
    ? record.originalText.trim()
    : text;
  return {
    state: 'done',
    text,
    originalText: original,
    isTranslated: Boolean(record.isTranslated) && original !== text,
  };
}
