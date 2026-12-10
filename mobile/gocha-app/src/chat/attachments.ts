import { ApiError } from '../api/client';

/** Upload limits, kept in step with `config/gocha.php` (`chat_media`). The server enforces them. */
export const VOICE_MAX_BYTES = 10 * 1024 * 1024;
export const FILE_MAX_BYTES = 20 * 1024 * 1024;

/** `1:05` for a voice note of 65 seconds. */
export function formatVoiceDuration(durationSec: number | undefined): string {
  const total = Math.max(0, Math.round(durationSec ?? 0));
  const minutes = Math.floor(total / 60);
  const seconds = total % 60;
  return `${minutes}:${seconds < 10 ? '0' : ''}${seconds}`;
}

/** `340 KB`, `2.4 MB`. Empty when the size is unknown. */
export function formatFileSize(bytes: number | undefined): string {
  if (bytes == null || !Number.isFinite(bytes) || bytes < 0) {
    return '';
  }
  if (bytes < 1024) {
    return `${bytes} B`;
  }
  if (bytes < 1024 * 1024) {
    return `${Math.round(bytes / 1024)} KB`;
  }
  const megabytes = bytes / (1024 * 1024);
  return `${megabytes >= 10 ? Math.round(megabytes) : Math.round(megabytes * 10) / 10} MB`;
}

/**
 * The upload name of a recording. Phones record AAC (`.m4a`); browsers other
 * than Safari record Opus in WebM or Ogg.
 */
export function voiceUploadName(mimeType: string | undefined, now = Date.now()): string {
  const type = (mimeType ?? '').toLowerCase();
  const extension = type.includes('webm') ? 'webm' : type.includes('ogg') ? 'ogg' : 'm4a';
  return `voice-${now}.${extension}`;
}

/** The MIME type to send, without recorder parameters such as `;codecs=opus`. */
export function baseMimeType(mimeType: string | undefined, fallback: string): string {
  const base = (mimeType ?? '').split(';')[0].trim();
  return base || fallback;
}

export type SendFailure = {
  sendError: string;
  /** False when the same upload can never succeed. */
  canRetry: boolean;
};

/**
 * What to tell the sender when an upload fails. The server's own words are
 * used when it refused the file (too large, wrong type); anything else is
 * treated as a connection problem that a retry can fix.
 */
export function describeSendFailure(error: unknown): SendFailure {
  if (error instanceof ApiError) {
    if (error.status === 413) {
      return { sendError: 'This file is too large to send.', canRetry: false };
    }
    if (error.status === 422) {
      const fileError = error.body.errors?.file?.[0];
      return { sendError: fileError ?? error.body.message ?? 'This could not be sent.', canRetry: false };
    }
    if (error.status === 403 || error.status === 404) {
      return { sendError: error.body.message ?? 'You can\'t send messages here.', canRetry: false };
    }
  }
  return { sendError: 'Not sent. Check your connection.', canRetry: true };
}
