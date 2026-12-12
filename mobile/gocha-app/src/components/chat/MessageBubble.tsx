import { useMemo, useState } from 'react';
import { Image, Pressable, View, Text, StyleSheet, Platform } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import type { ChatMessage } from '../../chat/types';
import { receiptTicks } from '../../chat/receiptTicks';
import { useChat } from '../../chat/ChatContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { FileAttachment } from './FileAttachment';
import { OfferCard, PollCard, RsvpCard } from './GroupPostCards';
import { VoiceMessagePlayer } from './VoiceMessagePlayer';
import { VoiceTranscriptView } from './VoiceTranscriptView';
import { CallLogRow } from '../calls/CallLogRow';
import { StructuredCard } from '../ui/StructuredCard';
import type { CardActRequest } from '../ui/structuredCardModel';
import { localizeCardRows } from '../../chat/cardLocale';
import { COMMERCE_CARD_TYPES } from '../../commerce/commerceCard';
import { CommerceCard } from '../commerce/CommerceCard';
import { useGochaTheme } from '../../theme';

type Props = {
  message: ChatMessage;
  /** The chat it is in: order and reservation cards (3-11) read it again after a button. */
  chatId?: string;
  replyPreview?: string;
  /** Who wrote the quoted message ("You" or a name). */
  replySender?: string;
  onLongPress?: () => void;
  showSender?: boolean;
  /** Follows a message from the same sender: less space above, no repeated name. */
  grouped?: boolean;
  /** A card button or choice was tapped; the promise settles when the server answered. */
  onAct?: (request: CardActRequest) => Promise<unknown> | void;
  /** Sends again a photo, voice note or file whose upload failed. */
  onRetry?: () => void;
  /** A photo, video, voice note or offer image failed to load (its signed link may have expired). */
  onMediaError?: (mediaUrl: string) => void;
  /** Call-log rows only: call back with the same kind. Absent when calls are off. */
  onCallBack?: (kind: 'audio' | 'video') => void;
};

export function MessageBubble(props: Props) {
  if (props.message.type === 'call' && props.message.call) {
    return <CallLogRow message={props.message} onCallBack={props.onCallBack} onLongPress={props.onLongPress} />;
  }
  return <ChatBubble {...props} />;
}

function ChatBubble({
  message,
  chatId,
  replyPreview,
  replySender,
  onLongPress,
  showSender,
  grouped,
  onAct,
  onRetry,
  onMediaError,
}: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii, sizes } = theme;
  const { t, language } = useLanguage();
  const { stickerEmoji } = useChat();
  // Ride date and time in the viewer's language, from the raw post values (2-07).
  const card = useMemo(
    () => (message.card ? localizeCardRows(message.card, message.post, language) : undefined),
    [message.card, message.post, language],
  );
  const [showOriginal, setShowOriginal] = useState(false);
  const outgoing = message.isOutgoing;
  const font = { fontFamily: theme.typography.sans };
  // An upload in progress or failed has not been sent, so it gets no receipt tick.
  const ticks = outgoing && !message.sendState ? receiptTicks(message.status) : null;
  const uploadPercent = Math.round((message.uploadProgress ?? 0) * 100);
  const canToggleOriginal =
    !outgoing &&
    Boolean(message.isTranslated) &&
    Boolean(message.originalText) &&
    message.originalText !== message.text;
  const displayText = canToggleOriginal && showOriginal ? message.originalText : message.text;
  // Text on the bubble: white on the brand fill (outgoing), normal text on the surface (incoming).
  const onBubble = outgoing ? colors.onPrimary : colors.text;

  const bubbleContent = (() => {
    switch (message.type) {
      case 'voice':
        return (
          <View>
            <VoiceMessagePlayer
              mediaUrl={message.mediaUrl}
              durationSec={message.durationSec}
              onLoadError={onMediaError}
              outgoing={outgoing}
            />
            <VoiceTranscriptView transcript={message.transcript} outgoing={outgoing} />
          </View>
        );
      case 'video':
        if (message.mediaUrl) {
          if (Platform.OS === 'web') {
            return (
              <video
                src={message.mediaUrl}
                controls
                onError={() => message.mediaUrl && onMediaError?.(message.mediaUrl)}
                style={{
                  width: MEDIA_SIZE,
                  maxWidth: '100%',
                  borderRadius: radii.card,
                  display: 'block',
                }}
              />
            );
          }
          return (
            <View style={[styles.mediaBox, { gap: spacing.xs, borderRadius: radii.card, backgroundColor: colors.primary }]}>
              <Ionicons name="videocam" size={sizes.avatarSm} color={colors.onPrimary} />
              <Text numberOfLines={1} style={[theme.text.caption, font, { color: colors.onPrimary }]}>
                {message.fileName ?? t('chat.video')}
              </Text>
            </View>
          );
        }
        return (
          <View style={[styles.mediaBox, { gap: spacing.xs, borderRadius: radii.card, backgroundColor: colors.primary }]}>
            <Ionicons name="videocam" size={sizes.avatarSm} color={colors.onPrimary} />
            <Text style={[theme.text.caption, font, { color: colors.onPrimary }]}>{t('chat.video')}</Text>
          </View>
        );
      case 'image': {
        const caption = message.text?.trim();
        if (message.mediaUrl) {
          return (
            <View
              style={[
                styles.mediaCard,
                {
                  borderRadius: radii.card,
                  backgroundColor: outgoing ? colors.primary : colors.surface,
                },
              ]}>
              <Image
                accessibilityLabel={message.fileName ?? t('chat.photo')}
                source={{ uri: message.mediaUrl }}
                onError={() => message.mediaUrl && onMediaError?.(message.mediaUrl)}
                style={[styles.mediaImage, { backgroundColor: colors.surfaceAlt }]}
                resizeMode="cover"
              />
              {caption ? (
                <View style={{ paddingHorizontal: spacing.md, paddingVertical: spacing.sm }}>
                  <Text style={[theme.text.body, font, { color: onBubble }]}>{caption}</Text>
                </View>
              ) : null}
            </View>
          );
        }
        return (
          <View style={[styles.mediaBox, { gap: spacing.xs, borderRadius: radii.card, backgroundColor: colors.surfaceAlt }]}>
            <Ionicons name="image-outline" size={sizes.avatarSm} color={colors.textSecondary} />
            <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{t('chat.photo')}</Text>
          </View>
        );
      }
      case 'file':
        return (
          <FileAttachment
            fileName={message.fileName}
            mimeType={message.mimeType}
            fileSize={message.fileSize}
            mediaUrl={message.mediaUrl}
            caption={displayText?.trim() || undefined}
            outgoing={outgoing}
          />
        );
      case 'sticker':
        return (
          <Text style={styles.sticker}>
            {stickerEmoji[message.stickerKey ?? ''] ?? '⭐'}
          </Text>
        );
      case 'emoji':
        return <Text style={styles.bigEmoji}>{message.text}</Text>;
      default:
        // Every post with a server card (offer, poll, RSVP, and types this
        // build does not know, which get the read-only fallback) is drawn by
        // the structured card (2-05).
        if (card && chatId && card.subject && COMMERCE_CARD_TYPES.includes(card.type)) {
          // Order and reservation cards (3-11): buttons go to the order API.
          return <CommerceCard chatId={chatId} card={card} />;
        }
        if (card) {
          return <StructuredCard card={card} onAct={onAct} onMediaError={onMediaError} />;
        }
        // A post with no card: cached from a server older than 2-02.
        if (message.type === 'offer' || message.type === 'poll' || message.type === 'rsvp') {
          const legacyAct = (action: string, choice?: string) => {
            void onAct?.({ action, choice });
          };
          if (message.type === 'offer') {
            return <OfferCard message={message} onAct={legacyAct} onMediaError={onMediaError} />;
          }
          return message.type === 'poll'
            ? <PollCard message={message} onAct={legacyAct} />
            : <RsvpCard message={message} onAct={legacyAct} />;
        }
        return (
          <Text selectable={Platform.OS === 'web'} style={[theme.text.body, font, { color: onBubble }]}>
            {displayText}
          </Text>
        );
    }
  })();

  const isBare = message.type === 'sticker' || message.type === 'emoji';
  const isMediaPreview =
    (message.type === 'image' || message.type === 'video') && Boolean(message.mediaUrl);
  const isPost =
    message.type === 'offer' || message.type === 'poll' || message.type === 'rsvp' || Boolean(message.card);
  const filled = !isBare && !isMediaPreview && !isPost;
  // The corner nearest the sender is tighter, like a speech tail. The list is
  // always laid out left to right (outgoing on the right), so physical corners are right here.
  const tail = outgoing ? { borderBottomRightRadius: spacing.xs } : { borderBottomLeftRadius: spacing.xs };
  const metaColor = colors.textSecondary;

  return (
    <View
      style={[
        styles.row,
        outgoing ? styles.rowOutgoing : styles.rowIncoming,
        { marginTop: grouped ? spacing.xs / 2 : spacing.sm },
      ]}>
    <Pressable
      onLongPress={onLongPress}
      accessibilityHint={onLongPress ? t('chat.msg.hint') : undefined}
      style={[styles.wrap, outgoing ? styles.wrapOutgoing : null]}>
      {showSender && !outgoing && message.senderName ? (
        <Text
          numberOfLines={1}
          style={[
            theme.text.small,
            font,
            { color: colors.primaryText, marginBottom: spacing.xs / 2, paddingHorizontal: spacing.xs },
          ]}>
          {message.senderName}
        </Text>
      ) : null}
      {message.automated ? (
        // 4-10: written by the business assistant, shown the same on both sides.
        <View
          accessible
          accessibilityLabel={t('chat.automatedReply')}
          style={[
            styles.automated,
            {
              gap: spacing.xs / 2,
              marginBottom: spacing.xs / 2,
              paddingHorizontal: spacing.xs,
              alignSelf: outgoing ? 'flex-end' : 'flex-start',
            },
          ]}>
          <Ionicons name="sparkles-outline" size={sizes.icon - 8} color={colors.primaryText} />
          <Text style={[theme.text.small, font, { color: colors.primaryText }]}>{t('chat.automatedReply')}</Text>
        </View>
      ) : null}
      {replyPreview ? (
        <View
          style={[
            styles.reply,
            {
              gap: spacing.xs / 2,
              marginBottom: spacing.xs,
              paddingHorizontal: spacing.sm,
              paddingVertical: spacing.xs,
              borderRadius: radii.control,
              backgroundColor: colors.surfaceAlt,
              borderStartColor: colors.primaryText,
            },
          ]}>
          {replySender ? (
            <Text numberOfLines={1} style={[theme.text.small, font, { color: colors.primaryText }]}>
              {replySender}
            </Text>
          ) : null}
          <Text numberOfLines={1} style={[theme.text.caption, font, { color: colors.textSecondary }]}>
            {replyPreview}
          </Text>
        </View>
      ) : null}
      <View
        style={[
          filled ? { paddingHorizontal: spacing.md, paddingVertical: spacing.sm } : null,
          {
            backgroundColor: filled ? (outgoing ? colors.primary : colors.surface) : 'transparent',
            borderRadius: radii.card,
          },
          filled ? tail : null,
        ]}>
        {bubbleContent}
      </View>
      {canToggleOriginal ? (
        <Pressable
          onPress={() => setShowOriginal((value) => !value)}
          accessibilityRole="button"
          hitSlop={spacing.sm}
          style={{ marginTop: spacing.xs, paddingHorizontal: spacing.xs, alignSelf: 'flex-start' }}>
          <Text style={[theme.text.small, font, { color: colors.primaryText }]}>
            {showOriginal ? t('chat.showTranslation') : t('chat.showOriginal')}
          </Text>
        </Pressable>
      ) : null}
      {message.sendState === 'sending' ? (
        <Text
          accessibilityLiveRegion="polite"
          style={[
            theme.text.caption,
            font,
            { marginTop: spacing.xs, paddingHorizontal: spacing.xs, color: colors.textSecondary },
          ]}>
          {uploadPercent > 0
            ? t('chat.sendingPercent').replace('{percent}', String(uploadPercent))
            : t('chat.sending')}
        </Text>
      ) : null}
      {message.sendState === 'failed' ? (
        <View style={{ marginTop: spacing.xs, paddingHorizontal: spacing.xs, gap: spacing.xs }}>
          <Text style={[theme.text.caption, font, { color: colors.dangerText }]}>
            {message.sendError ?? t('chat.notSent')}
          </Text>
          {message.canRetry !== false && onRetry ? (
            <Pressable
              onPress={onRetry}
              hitSlop={spacing.sm}
              accessibilityRole="button"
              accessibilityLabel={t('chat.retryLabel')}
              style={[styles.retry, { gap: spacing.xs }]}>
              <Ionicons name="refresh" size={sizes.icon - 6} color={colors.primaryText} />
              <Text style={[theme.text.caption, font, { color: colors.primaryText, fontWeight: '600' }]}>
                {t('chat.retry')}
              </Text>
            </Pressable>
          ) : null}
        </View>
      ) : null}
      <View
        style={[
          styles.meta,
          {
            gap: spacing.xs,
            marginTop: spacing.xs / 2,
            paddingHorizontal: spacing.xs,
            alignSelf: outgoing ? 'flex-end' : 'flex-start',
          },
        ]}>
        {message.starred ? (
          <Ionicons name="star" size={sizes.icon - 8} color={colors.warning} />
        ) : null}
        <Text style={[theme.text.small, font, { color: metaColor, fontWeight: '400' }]}>
          {message.sentAt}
        </Text>
        {ticks ? (
          <Ionicons
            name={ticks.icon}
            size={sizes.icon - 6}
            color={ticks.tone === 'highlight' ? colors.primaryText : metaColor}
          />
        ) : null}
      </View>
    </Pressable>
    </View>
  );
}

/** Photo and video previews in a bubble. */
const MEDIA_SIZE = 220;

const styles = StyleSheet.create({
  automated: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  row: {
    width: '100%',
    flexDirection: 'row',
  },
  rowIncoming: {
    justifyContent: 'flex-start',
  },
  rowOutgoing: {
    justifyContent: 'flex-end',
  },
  wrap: {
    maxWidth: '82%',
  },
  wrapOutgoing: {
    alignItems: 'flex-end',
  },
  reply: {
    borderStartWidth: 3,
    alignSelf: 'stretch',
  },
  // Big emoji and stickers are pictures, not text, so they keep fixed sizes.
  sticker: {
    fontSize: 48,
  },
  bigEmoji: {
    fontSize: 40,
  },
  meta: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  mediaBox: {
    width: 160,
    height: 100,
    alignItems: 'center',
    justifyContent: 'center',
  },
  mediaCard: {
    overflow: 'hidden',
    maxWidth: '100%',
    width: MEDIA_SIZE,
  },
  mediaImage: {
    width: MEDIA_SIZE,
    maxWidth: '100%',
    height: MEDIA_SIZE,
  },
  retry: {
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'flex-start',
  },
});
