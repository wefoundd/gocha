/**
 * The Gocha AI chat: a device-only chat pinned at the top of the list that
 * talks to `POST /api/gocha-ai/chat` (stateless, consent-gated). It used to be
 * named "order assistant"; nothing in it is mock data any more (3-01).
 */
import type { ChatMessage, ChatRecord } from './types';

export const GOCHA_AI_CHAT_ID = 'gocha-ai';

export const GOCHA_AI_NAME = 'Gocha AI';

export const GOCHA_AI_SUGGESTIONS = [
  'What can you help me with?',
  'Plan my week',
  'Write a friendly reply',
  'Find something fun nearby',
];

export function isGochaAiChat(chatId: string): boolean {
  return chatId === GOCHA_AI_CHAT_ID;
}

export function createGochaAiChat(): ChatRecord {
  return {
    id: GOCHA_AI_CHAT_ID,
    name: GOCHA_AI_NAME,
    avatarLabel: 'GA',
    avatarColor: '#5b42f3',
    preview: 'Ask me anything. I am here to help.',
    dateLabel: 'Today',
    lastActivityAt: Date.now() + 1000,
    unreadCount: 0,
    pinned: true,
    archived: false,
    muted: false,
    blocked: false,
    locked: false,
    hidden: false,
    favorite: false,
    markedUnread: false,
    isGroup: false,
    isBusiness: false,
    isGochaAi: true,
    isSecret: false,
    listIds: [],
    labelIds: [],
  };
}

export function createGochaAiWelcomeMessages(): ChatMessage[] {
  return [
    {
      id: 'welcome',
      type: 'text',
      text:
        'Hi. I am Gocha AI. Ask me questions, get help planning, writing, or finding local options.',
      sentAt: 'Now',
      isOutgoing: false,
    },
  ];
}
