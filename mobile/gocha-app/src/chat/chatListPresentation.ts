import type { StringKey } from '../i18n/strings';
import type { ChatRecord } from './types';

/**
 * Chat-list avatars must not show member count. That badge uses the same
 * primary pill as unread mail, so a new group looks like unread messages.
 * Member count stays on the thread header and Chat info.
 */
export function chatListAvatarBadge(
  _chat: Pick<ChatRecord, 'isGroup' | 'groupCount' | 'unreadCount'>,
): number | undefined {
  return undefined;
}

type Translate = (key: StringKey) => string;

const PLACEHOLDER_KEYS: Record<string, StringKey> = {
  'Voice message': 'chat.preview.voice',
  Photo: 'chat.photo',
  Video: 'chat.preview.video',
  File: 'chat.file',
  Sticker: 'chat.preview.sticker',
  Message: 'chat.preview.message',
  'No messages yet': 'chat.preview.noMessages',
  'Messages cleared': 'chat.preview.cleared',
  'Ask me anything. I am here to help.': 'chat.gochaAi.preview',
  Offer: 'chat.preview.offer',
  Poll: 'chat.post.poll',
  RSVP: 'chat.post.rsvp',
  Ride: 'chat.post.ride',
};

const POST_PREFIX = /^(Offer|Poll|RSVP|Ride): ([\s\S]*)$/;
const VOICE_WITH_DURATION = /^Voice message \(([^)]+)\)$/;

function localizeBody(body: string, t: Translate): string {
  const placeholder = PLACEHOLDER_KEYS[body];
  if (placeholder) {
    return t(placeholder);
  }
  const voice = VOICE_WITH_DURATION.exec(body);
  if (voice) {
    return `${t('chat.preview.voice')} (${voice[1]})`;
  }
  const post = POST_PREFIX.exec(body);
  if (post) {
    return `${t(PLACEHOLDER_KEYS[post[1]])}: ${post[2]}`;
  }
  return body;
}

/**
 * The chat-list preview in the app language. The server (`MessagePreview`,
 * "You: ") and the device (`previewForMessage`) write these in English; only
 * those fixed words are translated, never what people wrote.
 */
export function localizeChatPreview(preview: string, t: Translate): string {
  if (preview.startsWith('You: ')) {
    return t('chat.preview.you').replace('{text}', localizeBody(preview.slice('You: '.length), t));
  }
  return localizeBody(preview, t);
}

/** "Today" / "Yesterday" fixed labels (the Gocha AI row) in the app language. */
export function localizeChatDateLabel(label: string, t: Translate): string {
  if (label === 'Today') return t('chat.today');
  if (label === 'Yesterday') return t('chat.yesterday');
  return label;
}
