import { ApiError, type ConversationMessageRecord } from '../src/api/client';
import {
  baseMimeType,
  describeSendFailure,
  formatFileSize,
  formatVoiceDuration,
  voiceUploadName,
} from '../src/chat/attachments';
import {
  listPreviewForMessage,
  mapMessageRecord,
  mergeMessages,
} from '../src/chat/messageMapping';
import type { ChatMessage } from '../src/chat/types';

const base: ConversationMessageRecord = {
  id: '42',
  type: 'voice',
  text: '',
  sentAt: '2026-12-10T12:00:00.000Z',
  senderUserId: 7,
  isOutgoing: false,
  status: 'sent',
};

describe('voice and file messages', () => {
  it('maps a voice note with its duration and previews it in words', () => {
    const mapped = mapMessageRecord(
      {
        ...base,
        mediaUrl: 'https://app.gocha.ai/storage/conversation-media/7/abc.m4a',
        fileName: 'voice-message.m4a',
        mimeType: 'audio/mp4',
        fileSize: 48_000,
        durationSec: 65,
      },
      9,
    );

    expect(mapped.type).toBe('voice');
    expect(mapped.durationSec).toBe(65);
    expect(mapped.fileSize).toBe(48_000);
    expect(mapped.sendState).toBeUndefined();
    expect(listPreviewForMessage(mapped)).toBe('Voice message (1:05)');
    expect(listPreviewForMessage({ ...mapped, isOutgoing: true })).toBe('You: Voice message (1:05)');
  });

  it('previews a file by its caption, then its name', () => {
    const file = mapMessageRecord(
      { ...base, type: 'file', fileName: 'Quote.pdf', mimeType: 'application/pdf', fileSize: 2_500_000 },
      9,
    );

    expect(file.type).toBe('file');
    expect(listPreviewForMessage(file)).toBe('Quote.pdf');
    expect(listPreviewForMessage({ ...file, text: 'The quote' })).toBe('The quote');
    expect(listPreviewForMessage({ ...file, fileName: undefined })).toBe('File');
  });

  it('keeps an upload that is still sending or failed when the server list refreshes', () => {
    const failed: ChatMessage = {
      id: 'pending-1',
      type: 'voice',
      sentAt: '12:00',
      isOutgoing: true,
      sendState: 'failed',
      canRetry: true,
    };
    const server = [mapMessageRecord({ ...base, id: '50' }, 7)];

    const merged = mergeMessages([failed], server, new Set());

    expect(merged.map((message) => message.id)).toEqual(['50', 'pending-1']);
    expect(merged[1].sendState).toBe('failed');
  });

  it('names a recording by the format the device made', () => {
    expect(voiceUploadName('audio/mp4', 1700000000000)).toBe('voice-1700000000000.m4a');
    expect(voiceUploadName('audio/webm;codecs=opus', 5)).toBe('voice-5.webm');
    expect(voiceUploadName('audio/ogg', 5)).toBe('voice-5.ogg');
    expect(voiceUploadName(undefined, 5)).toBe('voice-5.m4a');
    expect(baseMimeType('audio/webm;codecs=opus', 'audio/mp4')).toBe('audio/webm');
    expect(baseMimeType('', 'audio/mp4')).toBe('audio/mp4');
  });

  it('formats durations and sizes', () => {
    expect(formatVoiceDuration(5)).toBe('0:05');
    expect(formatVoiceDuration(125)).toBe('2:05');
    expect(formatVoiceDuration(undefined)).toBe('0:00');
    expect(formatFileSize(512)).toBe('512 B');
    expect(formatFileSize(340 * 1024)).toBe('340 KB');
    expect(formatFileSize(2.44 * 1024 * 1024)).toBe('2.4 MB');
    expect(formatFileSize(undefined)).toBe('');
  });

  it('offers a retry only when sending again can work', () => {
    expect(describeSendFailure(new TypeError('Network request failed'))).toEqual({
      sendError: 'Not sent. Check your connection.',
      canRetry: true,
    });
    expect(describeSendFailure(new ApiError({ code: 'SERVER_ERROR', message: 'Oops' }, 500)).canRetry).toBe(true);

    const tooLarge = new ApiError(
      {
        code: 'VALIDATION_ERROR',
        message: 'This file is too large. The limit is 20 MB.',
        errors: { file: ['This file is too large. The limit is 20 MB.'] },
      },
      422,
    );
    expect(describeSendFailure(tooLarge)).toEqual({
      sendError: 'This file is too large. The limit is 20 MB.',
      canRetry: false,
    });
    expect(
      describeSendFailure(
        new ApiError({ code: 'UNSUPPORTED_FILE_TYPE', message: 'This type of file cannot be sent.' }, 422),
      ),
    ).toEqual({ sendError: 'This type of file cannot be sent.', canRetry: false });
    expect(
      describeSendFailure(new ApiError({ code: 'USER_BLOCKED', message: "You can't message this person." }, 403))
        .canRetry,
    ).toBe(false);
  });
});
