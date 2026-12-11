import { useState } from 'react';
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
import { useGochaTheme } from '../../theme';

type Props = {
  message: ChatMessage;
  replyPreview?: string;
  onLongPress?: () => void;
  showSender?: boolean;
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

function ChatBubble({ message, replyPreview, onLongPress, showSender, onAct, onRetry, onMediaError }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { stickerEmoji } = useChat();
  const [showOriginal, setShowOriginal] = useState(false);
  const outgoing = message.isOutgoing;
  // An upload in progress or failed has not been sent, so it gets no receipt tick.
  const ticks = outgoing && !message.sendState ? receiptTicks(message.status) : null;
  const uploadPercent = Math.round((message.uploadProgress ?? 0) * 100);
  const canToggleOriginal =
    !outgoing &&
    Boolean(message.isTranslated) &&
    Boolean(message.originalText) &&
    message.originalText !== message.text;
  const displayText = canToggleOriginal && showOriginal ? message.originalText : message.text;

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
                  width: 220,
                  maxWidth: '100%',
                  borderRadius: 12,
                  display: 'block',
                }}
              />
            );
          }
          return (
            <View style={styles.mediaBox}>
              <Ionicons name="videocam" size={32} color={theme.colors.primaryForeground} />
              <Text
                numberOfLines={1}
                style={{ color: theme.colors.primaryForeground, fontSize: 13 }}>
                {message.fileName ?? 'Video'}
              </Text>
            </View>
          );
        }
        return (
          <View style={styles.mediaBox}>
            <Ionicons name="videocam" size={32} color={theme.colors.primaryForeground} />
            <Text style={{ color: theme.colors.primaryForeground, fontSize: 13 }}>Video</Text>
          </View>
        );
      case 'image': {
        const caption = message.text?.trim();
        if (message.mediaUrl) {
          return (
            <View style={styles.mediaCard}>
              <Image
                accessibilityLabel={message.fileName ?? 'Photo'}
                source={{ uri: message.mediaUrl }}
                onError={() => message.mediaUrl && onMediaError?.(message.mediaUrl)}
                style={[styles.mediaImage, caption ? styles.mediaImageWithCaption : null]}
                resizeMode="cover"
              />
              {caption ? (
                <View
                  style={[
                    styles.mediaCaption,
                    {
                      backgroundColor: outgoing
                        ? theme.colors.primary
                        : theme.colors.muted,
                    },
                  ]}>
                  <Text
                    style={{
                      color: outgoing
                        ? theme.colors.primaryForeground
                        : theme.colors.cardForeground,
                      fontFamily: theme.typography.sans,
                      fontSize: 15,
                      lineHeight: 21,
                    }}>
                    {caption}
                  </Text>
                </View>
              ) : null}
            </View>
          );
        }
        return (
          <View style={[styles.mediaBox, { backgroundColor: theme.colors.secondary }]}>
            <Ionicons name="image" size={32} color={theme.colors.primaryForeground} />
            <Text style={{ color: theme.colors.primaryForeground, fontSize: 13 }}>Photo</Text>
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
          <Text style={{ fontSize: 48 }}>
            {stickerEmoji[message.stickerKey ?? ''] ?? '⭐'}
          </Text>
        );
      case 'emoji':
        return <Text style={{ fontSize: 40 }}>{message.text}</Text>;
      default:
        // Every post with a server card (offer, poll, RSVP, and types this
        // build does not know, which get the read-only fallback) is drawn by
        // the structured card (2-05).
        if (message.card) {
          return <StructuredCard card={message.card} onAct={onAct} onMediaError={onMediaError} />;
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
          <Text
            style={{
              color: outgoing
                ? theme.colors.primaryForeground
                : theme.colors.cardForeground,
              fontFamily: theme.typography.sans,
              fontSize: 16,
              lineHeight: 22,
            }}>
            {displayText}
          </Text>
        );
    }
  })();

  const isMediaPreview =
    (message.type === 'image' || message.type === 'video') && Boolean(message.mediaUrl);
  const isPost =
    message.type === 'offer' || message.type === 'poll' || message.type === 'rsvp' || Boolean(message.card);

  return (
    <View style={[styles.row, outgoing ? styles.rowOutgoing : styles.rowIncoming]}>
    <Pressable
      onLongPress={onLongPress}
      style={styles.wrap}>
      {showSender && !outgoing && message.senderName ? (
        <Text
          style={{
            color: theme.colors.primary,
            fontFamily: theme.typography.sans,
            fontSize: 12,
            marginBottom: 4,
            paddingHorizontal: 4,
          }}>
          {message.senderName}
        </Text>
      ) : null}
      {replyPreview ? (
        <View
          style={[
            styles.reply,
            {
              backgroundColor: theme.colors.background,
              borderColor: theme.colors.border,
            },
          ]}>
          <Text
            numberOfLines={1}
            style={{
              color: theme.colors.mutedForeground,
              fontFamily: theme.typography.sans,
              fontSize: 12,
            }}>
            {replyPreview}
          </Text>
        </View>
      ) : null}
      <View
        style={[
          styles.bubble,
          message.type === 'sticker' || message.type === 'emoji'
            ? styles.stickerBubble
            : null,
          isMediaPreview || isPost ? styles.mediaBubble : null,
          {
            backgroundColor:
              message.type === 'sticker' || message.type === 'emoji' || isMediaPreview || isPost
                ? 'transparent'
                : outgoing
                  ? theme.colors.primary
                  : theme.colors.muted,
            borderRadius: theme.radii.card,
          },
        ]}>
        {bubbleContent}
      </View>
      {canToggleOriginal ? (
        <Pressable
          onPress={() => setShowOriginal((value) => !value)}
          accessibilityRole="button"
          style={styles.originalToggle}>
          <Text
            style={{
              color: theme.colors.primary,
              fontFamily: theme.typography.sans,
              fontSize: 12,
            }}>
            {showOriginal ? t('chat.showTranslation') : t('chat.showOriginal')}
          </Text>
        </Pressable>
      ) : null}
      {message.sendState === 'sending' ? (
        <Text
          accessibilityLiveRegion="polite"
          style={[
            theme.text.caption,
            styles.sendStatus,
            { color: theme.colors.mutedForeground, fontFamily: theme.typography.sans },
          ]}>
          {uploadPercent > 0 ? `Sending… ${uploadPercent}%` : 'Sending…'}
        </Text>
      ) : null}
      {message.sendState === 'failed' ? (
        <View style={styles.sendStatus}>
          <Text
            style={[
              theme.text.caption,
              { color: theme.colors.destructive, fontFamily: theme.typography.sans },
            ]}>
            {message.sendError ?? 'Not sent.'}
          </Text>
          {message.canRetry !== false && onRetry ? (
            <Pressable
              onPress={onRetry}
              hitSlop={8}
              accessibilityRole="button"
              accessibilityLabel="Try sending again"
              style={styles.retry}>
              <Ionicons name="refresh" size={14} color={theme.colors.primaryText} />
              <Text
                style={[
                  theme.text.caption,
                  { color: theme.colors.primaryText, fontFamily: theme.typography.sans, fontWeight: '600' },
                ]}>
                Try again
              </Text>
            </Pressable>
          ) : null}
        </View>
      ) : null}
      <View style={styles.meta}>
        {message.starred ? (
          <Ionicons name="star" size={12} color={theme.colors.accent} />
        ) : null}
        <Text
          style={{
            color: theme.colors.mutedForeground,
            fontFamily: theme.typography.sans,
            fontSize: 11,
          }}>
          {message.sentAt}
        </Text>
        {ticks ? (
          <Ionicons
            name={ticks.icon}
            size={14}
            color={
              ticks.tone === 'highlight'
                ? theme.colors.primary
                : theme.colors.mutedForeground
            }
          />
        ) : null}
      </View>
    </Pressable>
    </View>
  );
}

const styles = StyleSheet.create({
  row: {
    width: '100%',
    flexDirection: 'row',
    marginBottom: 12,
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
  reply: {
    borderLeftWidth: 3,
    paddingHorizontal: 8,
    paddingVertical: 4,
    marginBottom: 4,
    borderRadius: 4,
  },
  bubble: {
    paddingHorizontal: 14,
    paddingVertical: 10,
  },
  stickerBubble: {
    paddingHorizontal: 0,
    paddingVertical: 0,
  },
  mediaBubble: {
    paddingHorizontal: 0,
    paddingVertical: 0,
  },
  originalToggle: {
    marginTop: 4,
    paddingHorizontal: 4,
  },
  meta: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    marginTop: 4,
    paddingHorizontal: 4,
  },
  voiceRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    minWidth: 140,
  },
  waveform: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 2,
    flex: 1,
  },
  mediaBox: {
    width: 160,
    height: 100,
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    backgroundColor: '#1B00D8',
    borderRadius: 12,
  },
  mediaCard: {
    overflow: 'hidden',
    borderRadius: 12,
    maxWidth: '100%',
  },
  mediaImage: {
    width: 220,
    maxWidth: '100%',
    height: 220,
    borderRadius: 12,
    backgroundColor: '#1B00D8',
  },
  mediaImageWithCaption: {
    borderBottomLeftRadius: 0,
    borderBottomRightRadius: 0,
  },
  mediaCaption: {
    paddingHorizontal: 12,
    paddingVertical: 10,
  },
  sendStatus: {
    marginTop: 4,
    paddingHorizontal: 4,
    gap: 4,
  },
  retry: {
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'flex-start',
    gap: 4,
  },
});
