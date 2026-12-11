import { Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { formatCallDuration } from '../../calls/types';
import type { ChatMessage } from '../../chat/types';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

type Props = {
  message: ChatMessage;
  /** Absent when calls are off or this chat cannot be called: the row is not tappable. */
  onCallBack?: (kind: 'audio' | 'video') => void;
  onLongPress?: () => void;
};

/**
 * A finished call in the chat (message type `call`, written by the server):
 * "Voice call · 2:14", "Missed voice call". Tap to call back.
 */
export function CallLogRow({ message, onCallBack, onLongPress }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const call = message.call;
  if (!call) return null;

  const video = call.kind === 'video';
  const answered = call.state === 'ended' && call.durationSec !== null;
  const missed = !answered && !message.isOutgoing;
  const label = t(video ? 'calls.videoCall' : 'calls.voiceCall');
  // "Voice call · 2:14", "Voice call · Not answered", "Missed voice call".
  const title = missed
    ? t(video ? 'calls.missedVideo' : 'calls.missedVoice')
    : `${label} · ${answered ? formatCallDuration(call.durationSec ?? 0) : t('calls.notAnswered')}`;
  const iconColor = missed ? theme.colors.destructive : theme.colors.mutedForeground;
  const icon = video ? 'videocam-outline' : missed ? 'call-outline' : message.isOutgoing ? 'arrow-up-outline' : 'arrow-down-outline';

  return (
    <View style={[styles.row, message.isOutgoing ? styles.end : styles.start, { paddingVertical: theme.spacing.xs }]}>
      <Pressable
        accessibilityRole={onCallBack ? 'button' : undefined}
        accessibilityLabel={`${title}, ${message.sentAt}`}
        accessibilityHint={onCallBack ? t('calls.callBack') : undefined}
        disabled={!onCallBack && !onLongPress}
        onPress={onCallBack ? () => onCallBack(call.kind) : undefined}
        onLongPress={onLongPress}
        style={({ pressed }) => [
          styles.card,
          {
            backgroundColor: pressed ? theme.colors.muted : theme.colors.background,
            borderColor: theme.colors.border,
            borderRadius: theme.radii.card,
            paddingHorizontal: theme.spacing.md,
            paddingVertical: theme.spacing.sm,
            gap: theme.spacing.sm,
            minHeight: theme.sizes.touch,
          },
        ]}>
        <Ionicons name={icon} size={theme.sizes.icon} color={iconColor} />
        <View style={styles.text}>
          <Text
            numberOfLines={1}
            style={[
              theme.text.label,
              { color: missed ? theme.colors.destructive : theme.colors.cardForeground, fontFamily: theme.typography.sans },
            ]}>
            {title}
          </Text>
          <Text
            numberOfLines={1}
            style={[theme.text.caption, { color: theme.colors.mutedForeground, fontFamily: theme.typography.sans }]}>
            {message.sentAt}
          </Text>
        </View>
        {onCallBack ? (
          <Ionicons name={video ? 'videocam' : 'call'} size={theme.sizes.icon} color={theme.colors.primaryText} />
        ) : null}
      </Pressable>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row' },
  start: { justifyContent: 'flex-start' },
  end: { justifyContent: 'flex-end' },
  card: {
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: StyleSheet.hairlineWidth,
    maxWidth: '80%',
  },
  text: { flexShrink: 1 },
});
