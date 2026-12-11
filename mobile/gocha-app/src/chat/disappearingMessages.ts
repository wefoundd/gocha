import type { ChatMessage, ChatRecord } from './types';
import { translate, type StringKey } from '../i18n/strings';

export type DisappearingOverride = number | null | undefined;

export function effectiveDisappearingTimerSec(
  override: DisappearingOverride,
  defaultSec: number | null,
): number | null {
  if (override === undefined) {
    return defaultSec;
  }
  return override;
}

export function effectiveDisappearingTimerForChat(
  chat: ChatRecord | undefined,
  defaultSec: number | null,
): number | null {
  if (!chat) {
    return defaultSec;
  }
  return effectiveDisappearingTimerSec(chat.disappearingOverride, defaultSec);
}

/** A translator (`useLanguage().t`); English when none is passed (tests, logs). */
export type Translate = (key: StringKey) => string;

const english: Translate = (key) => translate('en', key);

function withCount(text: string, count: number): string {
  return text.replace('{count}', String(count));
}

export function formatDurationLabel(seconds: number, t: Translate = english): string {
  if (seconds < 60) {
    return withCount(t('chat.duration.seconds'), seconds);
  }
  if (seconds < 3600) {
    const minutes = Math.round(seconds / 60);
    return minutes === 1 ? t('chat.duration.minute') : withCount(t('chat.duration.minutes'), minutes);
  }
  if (seconds < 86400) {
    const hours = Math.round(seconds / 3600);
    return hours === 1 ? t('chat.duration.hour') : withCount(t('chat.duration.hours'), hours);
  }
  const days = Math.round(seconds / 86400);
  return days === 1 ? t('chat.duration.day') : withCount(t('chat.duration.days'), days);
}

export function formatDurationLabelShort(seconds: number, t: Translate = english): string {
  if (seconds < 60) {
    return withCount(t('chat.duration.short.seconds'), seconds);
  }
  if (seconds < 3600) {
    return withCount(t('chat.duration.short.minutes'), Math.round(seconds / 60));
  }
  if (seconds < 86400) {
    return withCount(t('chat.duration.short.hours'), Math.round(seconds / 3600));
  }
  return withCount(t('chat.duration.short.days'), Math.round(seconds / 86400));
}

export function disappearingOverrideLabel(override: DisappearingOverride, t: Translate = english): string {
  if (override === undefined) {
    return t('chat.disappearing.useDefault');
  }
  if (override === null) {
    return t('common.off');
  }
  return formatDurationLabel(override, t);
}

export function disappearingSettingSummary(
  override: DisappearingOverride,
  defaultSec: number | null,
  t: Translate = english,
): string {
  if (override === undefined) {
    const value = defaultSec === null ? t('common.off') : formatDurationLabel(defaultSec, t);
    return t('chat.disappearing.useDefaultWith').replace('{value}', value);
  }
  if (override === null) {
    return t('chat.disappearing.offForChat');
  }
  return formatDurationLabel(override, t);
}

export function messageExpiresAtMs(sentAtMs: number, timerSec: number): number {
  return sentAtMs + timerSec * 1000;
}

export function isMessageExpired(message: ChatMessage, now = Date.now()): boolean {
  return message.expiresAtMs != null && message.expiresAtMs <= now;
}

export function filterExpiredMessages(messages: ChatMessage[], now = Date.now()): ChatMessage[] {
  return messages.filter((message) => !isMessageExpired(message, now));
}

export function applyDisappearingToMessage(
  message: ChatMessage,
  timerSec: number | null,
): ChatMessage {
  if (!timerSec || timerSec <= 0) {
    return message;
  }

  const sentAtMs = message.sentAtMs ?? Date.now();
  return {
    ...message,
    selfDestructSec: timerSec,
    expiresAtMs: messageExpiresAtMs(sentAtMs, timerSec),
  };
}
