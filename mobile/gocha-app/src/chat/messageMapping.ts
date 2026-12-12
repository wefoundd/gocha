import type { ConversationMessageRecord } from '../api/client';
import type { ChatMessage } from './types';
import { formatIsoClockTime } from '../utils/formatDateTime';
import { formatVoiceDuration } from './attachments';
import { parseStructuredCard } from '../components/ui/structuredCardModel';
import { mapTranscript } from './voiceTranscript';

function formatTimeLabel(iso: string | null | undefined): string {
  return formatIsoClockTime(iso);
}

export function resolveIsOutgoing(
  record: ConversationMessageRecord,
  viewerUserId?: number | null,
): boolean {
  if (viewerUserId != null && record.senderUserId != null) {
    return record.senderUserId === viewerUserId;
  }

  if (typeof record.isOutgoing === 'boolean') {
    return record.isOutgoing;
  }

  if (typeof record.isOutgoing === 'string') {
    return record.isOutgoing === 'true' || record.isOutgoing === '1';
  }

  return false;
}

function parseSentAtMs(iso: string | null | undefined): number | undefined {
  if (!iso) return undefined;
  const ms = new Date(iso).getTime();
  return Number.isNaN(ms) ? undefined : ms;
}

function mapMessageType(type: string, hasCall: boolean): ChatMessage['type'] {
  if (type === 'call') {
    // Without the call details it is drawn as the plain label in `text`.
    return hasCall ? 'call' : 'text';
  }
  if (
    type === 'emoji' ||
    type === 'offer' ||
    type === 'poll' ||
    type === 'rsvp' ||
    type === 'ride' ||
    type === 'order' ||
    type === 'reservation' ||
    type === 'image' ||
    type === 'video' ||
    type === 'voice' ||
    type === 'sticker' ||
    type === 'file'
  ) {
    return type;
  }
  return 'text';
}

export function mapMessageRecord(
  record: ConversationMessageRecord,
  viewerUserId?: number | null,
): ChatMessage {
  const card = parseStructuredCard(record.card);
  return {
    id: String(record.id),
    ...(typeof record.sequence === 'number' ? { sequence: record.sequence } : {}),
    type: mapMessageType(record.type, Boolean(record.call)),
    text: record.text ?? undefined,
    originalText: record.originalText ?? record.text ?? undefined,
    isTranslated: Boolean(record.isTranslated),
    sourceLanguage: record.sourceLanguage ?? undefined,
    sentAt: formatTimeLabel(record.sentAt),
    sentAtMs: parseSentAtMs(record.sentAt),
    isOutgoing: resolveIsOutgoing(record, viewerUserId),
    status: record.status ?? 'sent',
    senderName: record.senderName ?? undefined,
    senderUserId: record.senderUserId ?? undefined,
    senderAvatarLabel: record.senderAvatarLabel ?? undefined,
    mediaUrl: record.mediaUrl ?? undefined,
    fileName: record.fileName ?? undefined,
    mimeType: record.mimeType ?? undefined,
    fileSize: record.fileSize ?? undefined,
    durationSec: record.durationSec ?? undefined,
    ...(record.transcript ? { transcript: mapTranscript(record.transcript) } : {}),
    post: record.post,
    ...(card ? { card } : {}),
    ...(record.call ? { call: record.call } : {}),
    ...(record.automated === true ? { automated: true } : {}),
  };
}

export function previewForMessage(message: ChatMessage): string {
  switch (message.type) {
    case 'voice':
      return message.durationSec
        ? `Voice message (${formatVoiceDuration(message.durationSec)})`
        : 'Voice message';
    case 'video':
      return message.text?.trim() ? message.text.trim() : 'Video';
    case 'image':
      return message.text?.trim() ? message.text.trim() : 'Photo';
    case 'file':
      return message.text?.trim() || message.fileName || 'File';
    case 'sticker':
      return message.stickerKey ?? 'Sticker';
    case 'emoji':
      return message.text ?? '';
    case 'offer':
      return message.post?.offer?.title ? `Offer: ${message.post.offer.title}` : 'Offer';
    case 'poll':
      return message.post?.poll?.question ? `Poll: ${message.post.poll.question}` : 'Poll';
    case 'rsvp':
      return message.post?.rsvp?.title ? `RSVP: ${message.post.rsvp.title}` : 'RSVP';
    case 'ride':
      return message.text?.trim() ? `Ride: ${message.text.trim()}` : 'Ride';
    // 3-11: the server's words ("Order: 2 items · $24.50", "Reservation: Fri 7:30 PM").
    case 'order':
      return message.text?.trim() ? `Order: ${message.text.trim()}` : 'Order';
    case 'reservation':
      return message.text?.trim() ? `Reservation: ${message.text.trim()}` : 'Reservation';
    default:
      return message.text ?? '';
  }
}

export function listPreviewForMessage(message: ChatMessage): string {
  const body = previewForMessage(message);
  return message.isOutgoing ? `You: ${body}` : body;
}

/**
 * Merges server records with local state so a refresh never destroys
 * optimistic sends, device-local media messages, local deletions, or local
 * flags such as starred/reply metadata.
 */
export function mergeMessages(
  previous: ChatMessage[],
  server: ChatMessage[],
  deletedIds: ReadonlySet<string>,
): ChatMessage[] {
  const previousById = new Map(previous.map((message) => [message.id, message]));
  const serverIds = new Set(server.map((record) => record.id));

  const merged = server
    .filter((record) => !deletedIds.has(record.id))
    .map((record) => {
      const prior = previousById.get(record.id);
      if (!prior) return record;
      return {
        ...record,
        ...(prior.starred ? { starred: true } : {}),
        ...(prior.replyToId ? { replyToId: prior.replyToId } : {}),
      };
    });

  const localOnly = previous.filter((message) => !serverIds.has(message.id));
  return localOnly.length > 0 ? [...merged, ...localOnly] : merged;
}

/**
 * Compares two message lists by identity AND viewer-relative content. Ids
 * alone are not enough: after an account switch the same ids come back with
 * flipped isOutgoing, and that change must not be discarded as a no-op.
 */
export function sameMessageList(previous: ChatMessage[], next: ChatMessage[]): boolean {
  if (previous.length !== next.length) {
    return false;
  }

  return previous.every((message, index) => {
    const other = next[index];
    return (
      other !== undefined &&
      message.id === other.id &&
      message.isOutgoing === other.isOutgoing &&
      message.text === other.text &&
      message.originalText === other.originalText &&
      message.isTranslated === other.isTranslated &&
      Boolean(message.automated) === Boolean(other.automated) &&
      message.status === other.status &&
      message.mediaUrl === other.mediaUrl &&
      JSON.stringify(message.transcript ?? null) === JSON.stringify(other.transcript ?? null) &&
      JSON.stringify(message.post ?? null) === JSON.stringify(other.post ?? null) &&
      JSON.stringify(message.card ?? null) === JSON.stringify(other.card ?? null)
    );
  });
}

export function previewFromMessages(messages: ChatMessage[]): string {
  const last = messages[messages.length - 1];
  if (!last) {
    return 'No messages yet';
  }
  return listPreviewForMessage(last);
}
