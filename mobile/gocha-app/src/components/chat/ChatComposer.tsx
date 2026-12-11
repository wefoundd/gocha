import { useCallback, useEffect, useRef, useState } from 'react';
import {
  Image,
  Text,
  View,
  TextInput,
  Pressable,
  StyleSheet,
  Platform,
  type TextStyle,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';

import { filesFromClipboardData, pickedMediaFromImageFile } from '../../chat/clipboardImage';
import type { PickedMedia } from '../../chat/pickMedia';
import { MEDIA_PICKING_SUPPORTED, pickCameraPhoto, pickDocument } from '../../chat/pickMedia';
import { VOICE_RECORDING_SUPPORTED } from '../../chat/voiceRecording';
import type { RecordedVoice } from '../../chat/voiceRecording';
import { EmojiStickerPickerPanel } from './EmojiStickerPickerPanel';
import { VoiceRecorderBar } from './VoiceRecorderBar';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { useIsRtl } from '../ui/internal';

type Panel = 'none' | 'sticker' | 'voice';

export type ComposerAttachmentKind = 'image' | 'video' | 'file';

export type ComposerAttachment = {
  kind: ComposerAttachmentKind;
  media: PickedMedia;
};

export type ComposerSendPayload = {
  text: string;
  attachment?: ComposerAttachment;
};

type Props = {
  value: string;
  onChangeText: (text: string) => void;
  onSend?: (payload: ComposerSendPayload) => void;
  onSendEmoji?: (emoji: string) => void;
  onSendSticker?: (key: string) => void;
  onSendVoice?: (voice: RecordedVoice) => void;
  onOpenGroupPosts?: () => void;
  /** Customer in a business chat (3-11): order from the catalog or book a service. */
  onOpenCommerce?: () => void;
  replyLabel?: string;
  /** Who wrote the message being answered ("You" or a name). */
  replySender?: string;
  onCancelReply?: () => void;
  onDraftBlur?: () => void;
  onTypingActivity?: (active: boolean) => void;
};

export function ChatComposer({
  value,
  onChangeText,
  onSend,
  onSendEmoji,
  onSendSticker,
  onSendVoice,
  onOpenGroupPosts,
  onOpenCommerce,
  replyLabel,
  replySender,
  onCancelReply,
  onDraftBlur,
  onTypingActivity,
}: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const rtl = useIsRtl();
  const insets = useSafeAreaInsets();
  const { colors, spacing, sizes, radii } = theme;
  const font = { fontFamily: theme.typography.sans };
  const inlineIcon = sizes.iconLg - 2;
  const [focused, setFocused] = useState(false);
  const [panel, setPanel] = useState<Panel>('none');
  const [pendingAttachment, setPendingAttachment] = useState<ComposerAttachment | null>(null);
  const lastPasteAt = useRef(0);

  const stageAttachment = useCallback((kind: ComposerAttachmentKind, media: PickedMedia) => {
    setPendingAttachment({ kind, media });
  }, []);

  const attachPastedImages = useCallback(
    (files: File[]) => {
      if (files.length === 0) {
        return false;
      }
      const now = Date.now();
      if (now - lastPasteAt.current < 200) {
        return true;
      }
      lastPasteAt.current = now;
      const file = files[files.length - 1];
      stageAttachment('image', pickedMediaFromImageFile(file));
      return true;
    },
    [stageAttachment],
  );

  useEffect(() => {
    if (!focused || typeof document === 'undefined') {
      return;
    }
    const onPaste = (event: ClipboardEvent) => {
      const files = filesFromClipboardData(event.clipboardData);
      if (attachPastedImages(files)) {
        event.preventDefault();
      }
    };
    document.addEventListener('paste', onPaste);
    return () => document.removeEventListener('paste', onPaste);
  }, [attachPastedImages, focused]);

  const webInputReset =
    Platform.OS === 'web'
      ? ({
          outlineStyle: 'none',
          outlineWidth: 0,
          boxSizing: 'border-box',
          width: '100%',
          maxWidth: '100%',
        } as unknown as TextStyle)
      : null;

  const webActionStyle =
    Platform.OS === 'web' ? ({ cursor: 'pointer' } as object) : null;

  function submitMessage() {
    const trimmed = value.trim();
    if (!trimmed && !pendingAttachment) {
      return;
    }
    onTypingActivity?.(false);
    onSend?.({
      text: trimmed,
      attachment: pendingAttachment ?? undefined,
    });
    onChangeText('');
    setPendingAttachment(null);
  }

  const canSend = Boolean(value.trim() || pendingAttachment);

  const webSendButtonStyle =
    Platform.OS === 'web'
      ? ({
          border: 0,
          background: 'transparent',
          padding: 0,
          margin: 0,
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'center',
          width: sizes.touch,
          height: sizes.touch,
          flexShrink: 0,
          cursor: 'pointer',
        } as const)
      : null;

  async function handleCameraPress() {
    setPanel('none');
    const media = await pickCameraPhoto({
      offTitle: t('chat.camera.offTitle'),
      offBody: t('chat.camera.offBody'),
      deniedTitle: t('chat.camera.deniedTitle'),
      deniedBody: t('chat.camera.deniedBody'),
      openSettings: t('chat.camera.openSettings'),
      notNow: t('chat.camera.notNow'),
    });
    if (media) {
      stageAttachment('image', media);
    }
  }

  async function handleFilePress() {
    setPanel('none');
    const media = await pickDocument();
    if (!media) {
      return;
    }

    if (media.mimeType.startsWith('image/')) {
      stageAttachment('image', media);
      return;
    }

    if (media.mimeType.startsWith('video/')) {
      stageAttachment('video', media);
      return;
    }

    stageAttachment('file', media);
  }

  if (panel === 'voice') {
    return (
      <VoiceRecorderBar
        onComplete={(voice) => {
          onSendVoice?.(voice);
          setPanel('none');
        }}
        onCancel={() => setPanel('none')}
      />
    );
  }

  const sendIcon = (
    <View
      style={[
        styles.sendCircle,
        {
          width: sizes.controlSm,
          height: sizes.controlSm,
          borderRadius: sizes.controlSm / 2,
          backgroundColor: colors.primary,
        },
      ]}>
      <Ionicons
        name="send"
        size={sizes.icon - 2}
        color={colors.onPrimary}
        // The paper plane points forward: mirror it in right-to-left layouts.
        style={rtl ? styles.mirrored : null}
      />
    </View>
  );

  return (
    <View style={styles.root}>
      {replyLabel ? (
        <View
          style={[
            styles.replyBar,
            {
              gap: spacing.sm,
              paddingStart: spacing.md,
              paddingEnd: spacing.xs,
              paddingVertical: spacing.xs,
              backgroundColor: colors.surface,
              borderTopColor: colors.border,
            },
          ]}>
          <View
            style={[
              styles.replyTextWrap,
              {
                paddingStart: spacing.sm,
                paddingVertical: spacing.xs / 2,
                borderStartColor: colors.primaryText,
              },
            ]}>
            <Text numberOfLines={1} style={[theme.text.small, font, { color: colors.primaryText }]}>
              {replySender ? t('chat.replyingTo').replace('{name}', replySender) : t('chat.msg.reply')}
            </Text>
            <Text numberOfLines={1} style={[theme.text.caption, font, { color: colors.textSecondary }]}>
              {replyLabel}
            </Text>
          </View>
          <Pressable
            onPress={onCancelReply}
            hitSlop={spacing.xs}
            accessibilityRole="button"
            accessibilityLabel={t('chat.cancelReply')}
            style={[styles.outsideAction, { width: sizes.touch, height: sizes.touch }, webActionStyle]}>
            <Ionicons name="close" size={sizes.icon} color={colors.textSecondary} />
          </Pressable>
        </View>
      ) : null}

      {panel === 'sticker' ? (
        <EmojiStickerPickerPanel
          onPickEmoji={(emoji) => {
            onSendEmoji?.(emoji);
            setPanel('none');
          }}
          onPickSticker={(key) => {
            onSendSticker?.(key);
            setPanel('none');
          }}
        />
      ) : null}

      {pendingAttachment ? (
        <View
          style={[
            styles.attachmentBar,
            {
              gap: spacing.md,
              paddingStart: spacing.md,
              paddingEnd: spacing.xs,
              paddingVertical: spacing.sm,
              backgroundColor: colors.surface,
              borderTopColor: colors.border,
            },
          ]}>
          {pendingAttachment.kind === 'image' ? (
            <Image
              source={{ uri: pendingAttachment.media.uri }}
              style={[styles.attachmentThumb, { borderRadius: radii.control, backgroundColor: colors.surfaceAlt }]}
              resizeMode="cover"
            />
          ) : (
            <View
              style={[
                styles.attachmentThumb,
                styles.attachmentIconWrap,
                { borderRadius: radii.control, backgroundColor: colors.primarySoft },
              ]}>
              <Ionicons
                name={pendingAttachment.kind === 'video' ? 'videocam-outline' : 'document-outline'}
                size={sizes.iconLg}
                color={colors.primaryText}
              />
            </View>
          )}
          <View style={styles.attachmentMeta}>
            <Text numberOfLines={1} style={[theme.text.label, font, { color: colors.text }]}>
              {pendingAttachment.kind === 'image'
                ? t('chat.photo')
                : pendingAttachment.kind === 'video'
                  ? t('chat.video')
                  : t('chat.file')}
            </Text>
            <Text numberOfLines={1} style={[theme.text.caption, font, { color: colors.textSecondary }]}>
              {pendingAttachment.media.fileName}
            </Text>
          </View>
          <Pressable
            hitSlop={spacing.xs}
            accessibilityRole="button"
            accessibilityLabel={t('chat.removeAttachment')}
            onPress={() => setPendingAttachment(null)}
            style={[styles.outsideAction, { width: sizes.touch, height: sizes.touch }, webActionStyle]}>
            <Ionicons name="close-circle" size={sizes.iconLg} color={colors.textSecondary} />
          </Pressable>
        </View>
      ) : null}

      <View
        style={[
          styles.bar,
          {
            gap: spacing.xs,
            paddingHorizontal: spacing.sm,
            paddingTop: spacing.sm,
            borderTopColor: colors.border,
            backgroundColor: colors.surface,
            paddingBottom: Math.max(insets.bottom, spacing.sm),
          },
        ]}>
        <View
          style={[
            styles.fieldShell,
            {
              minHeight: sizes.touch,
              paddingHorizontal: spacing.xs,
              backgroundColor: colors.surfaceAlt,
              borderRadius: radii.pill,
              borderColor: focused ? colors.primaryText : 'transparent',
              borderWidth: 1,
            },
          ]}>
          <Pressable
            hitSlop={spacing.xs}
            style={[styles.inlineAction, { width: sizes.controlSm, height: sizes.controlSm }, webActionStyle]}
            accessibilityRole="button"
            accessibilityLabel={t('chat.emojiStickers')}
            accessibilityState={{ expanded: panel === 'sticker' }}
            onPress={() => setPanel(panel === 'sticker' ? 'none' : 'sticker')}>
            <Ionicons
              name={panel === 'sticker' ? 'happy' : 'happy-outline'}
              size={inlineIcon}
              color={panel === 'sticker' ? colors.primaryText : colors.textSecondary}
            />
          </Pressable>
          <View style={styles.inputWrap}>
            <TextInput
              value={value}
              onChangeText={(text) => {
                onChangeText(text);
                onTypingActivity?.(text.trim().length > 0);
              }}
              onFocus={() => setFocused(true)}
              onBlur={() => {
                setFocused(false);
                onTypingActivity?.(false);
                onDraftBlur?.();
              }}
              placeholder={t('chat.placeholder')}
              placeholderTextColor={colors.textSecondary}
              selectionColor={colors.primaryText}
              accessibilityLabel={t('chat.placeholder')}
              returnKeyType="send"
              blurOnSubmit={false}
              onSubmitEditing={submitMessage}
              {...(Platform.OS === 'web'
                ? {
                    onKeyDown: (event: {
                      key?: string;
                      shiftKey?: boolean;
                      preventDefault?: () => void;
                    }) => {
                      if (event.key === 'Enter' && !event.shiftKey) {
                        event.preventDefault?.();
                        submitMessage();
                      }
                    },
                    onPaste: (event: {
                      clipboardData?: DataTransfer | null;
                      nativeEvent?: { clipboardData?: DataTransfer | null };
                      preventDefault?: () => void;
                    }) => {
                      const data = event.clipboardData ?? event.nativeEvent?.clipboardData;
                      const files = filesFromClipboardData(data);
                      if (attachPastedImages(files)) {
                        event.preventDefault?.();
                      }
                    },
                  }
                : {})}
              style={[
                theme.text.body,
                styles.input,
                webInputReset,
                {
                  minHeight: sizes.controlSm,
                  paddingVertical: spacing.sm,
                  color: colors.text,
                  fontFamily: theme.typography.sans,
                },
              ]}
            />
          </View>
          {onOpenGroupPosts ? (
            <Pressable
              hitSlop={spacing.xs}
              style={[styles.inlineAction, { width: sizes.controlSm, height: sizes.controlSm }, webActionStyle]}
              accessibilityRole="button"
              accessibilityLabel={t('chat.groupPosts')}
              onPress={onOpenGroupPosts}>
              <Ionicons name="add-circle-outline" size={inlineIcon} color={colors.textSecondary} />
            </Pressable>
          ) : null}
          {onOpenCommerce ? (
            <Pressable
              hitSlop={spacing.xs}
              style={[styles.inlineAction, { width: sizes.controlSm, height: sizes.controlSm }, webActionStyle]}
              accessibilityRole="button"
              accessibilityLabel={t('commerce.entry.a11y')}
              testID="composer-commerce"
              onPress={onOpenCommerce}>
              <Ionicons name="bag-handle-outline" size={inlineIcon} color={colors.textSecondary} />
            </Pressable>
          ) : null}
          {MEDIA_PICKING_SUPPORTED ? (
            <Pressable
              hitSlop={spacing.xs}
              style={[styles.inlineAction, { width: sizes.controlSm, height: sizes.controlSm }, webActionStyle]}
              accessibilityRole="button"
              accessibilityLabel={t('chat.attachFile')}
              onPress={handleFilePress}>
              <Ionicons name="attach" size={inlineIcon} color={colors.textSecondary} />
            </Pressable>
          ) : null}
          {MEDIA_PICKING_SUPPORTED ? (
            <Pressable
              hitSlop={spacing.xs}
              style={[styles.inlineAction, { width: sizes.controlSm, height: sizes.controlSm }, webActionStyle]}
              accessibilityRole="button"
              accessibilityLabel={t('chat.camera')}
              onPress={handleCameraPress}>
              <Ionicons name="camera-outline" size={inlineIcon} color={colors.textSecondary} />
            </Pressable>
          ) : null}
        </View>

        {canSend ? (
          Platform.OS === 'web' ? (
            <button
              type="button"
              aria-label={t('chat.send')}
              style={webSendButtonStyle ?? undefined}
              onClick={submitMessage}>
              {sendIcon}
            </button>
          ) : (
            <Pressable
              hitSlop={spacing.xs}
              accessibilityRole="button"
              accessibilityLabel={t('chat.send')}
              style={[styles.outsideAction, { width: sizes.touch, height: sizes.touch }]}
              onPress={submitMessage}>
              {sendIcon}
            </Pressable>
          )
        ) : VOICE_RECORDING_SUPPORTED ? (
          <Pressable
            hitSlop={spacing.xs}
            style={[styles.outsideAction, { width: sizes.touch, height: sizes.touch }, webActionStyle]}
            accessibilityRole="button"
            accessibilityLabel={t('chat.recordVoice')}
            onPress={() => setPanel('voice')}>
            <Ionicons name="mic-outline" size={sizes.iconLg} color={colors.primaryText} />
          </Pressable>
        ) : (
          <View
            style={[styles.outsideAction, { width: sizes.touch, height: sizes.touch, opacity: 0.4 }]}
            accessibilityLabel={t('chat.send')}>
            {sendIcon}
          </View>
        )}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  root: {
    width: '100%',
    maxWidth: '100%',
    alignSelf: 'stretch',
    flexShrink: 0,
    zIndex: 2,
  },
  bar: {
    flexDirection: 'row',
    alignItems: 'flex-end',
    borderTopWidth: StyleSheet.hairlineWidth,
    width: '100%',
    maxWidth: '100%',
  },
  fieldShell: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'flex-end',
    minWidth: 0,
  },
  inlineAction: {
    alignItems: 'center',
    justifyContent: 'center',
    flexShrink: 0,
    alignSelf: 'center',
  },
  inputWrap: {
    flex: 1,
    minWidth: 0,
    alignSelf: 'center',
  },
  input: {
    paddingHorizontal: 0,
  },
  outsideAction: {
    alignItems: 'center',
    justifyContent: 'center',
    flexShrink: 0,
  },
  sendCircle: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  mirrored: {
    transform: [{ scaleX: -1 }],
  },
  replyBar: {
    flexDirection: 'row',
    alignItems: 'center',
    borderTopWidth: StyleSheet.hairlineWidth,
    width: '100%',
  },
  replyTextWrap: {
    flex: 1,
    minWidth: 0,
    borderStartWidth: 3,
  },
  attachmentBar: {
    flexDirection: 'row',
    alignItems: 'center',
    borderTopWidth: StyleSheet.hairlineWidth,
    width: '100%',
  },
  attachmentThumb: {
    width: 48,
    height: 48,
  },
  attachmentIconWrap: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  attachmentMeta: {
    flex: 1,
    minWidth: 0,
  },
});
