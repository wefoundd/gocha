import { Pressable, View, Text, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { Avatar } from '../app/Avatar';
import { Badge } from '../ui/Badge';
import { StatusRing } from '../status/StatusRing';
import { chatListAvatarBadge } from '../../chat/chatListPresentation';
import type { ChatRecord } from '../../chat/types';
import { useChat } from '../../chat/ChatContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { statusRingTone } from '../../status/statusLogic';
import { useGochaTheme } from '../../theme';
import { formatActivityLabel } from '../../utils/formatDateTime';

function formatDraftDateLabel(timestamp: number): string {
  return formatActivityLabel(timestamp);
}

type Props = {
  chat: ChatRecord;
  selected?: boolean;
  onPress: () => void;
  onLongPress?: () => void;
  onAvatarPress?: () => void;
  /** Hairline under the row. Off for the last row inside a grouped card. */
  divider?: boolean;
};

export function ChatListItem({
  chat,
  selected,
  onPress,
  onLongPress,
  onAvatarPress,
  divider = true,
}: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const { t } = useLanguage();
  const { labels, preferences, getChatDraft, getChatDraftUpdatedAt } = useChat();
  const font = { fontFamily: theme.typography.sans };
  // Row avatar: between the medium (40) and large (56) sizes, as in most chat apps.
  const avatarSize = sizes.touch + spacing.xs;

  const draftText = getChatDraft(chat.id).trim();
  const draftUpdatedAt = getChatDraftUpdatedAt(chat.id);
  const hasDraft = draftText.length > 0;
  const dateLabel =
    hasDraft && draftUpdatedAt ? formatDraftDateLabel(draftUpdatedAt) : chat.dateLabel;
  const unread = chat.unreadCount > 0 || Boolean(chat.markedUnread);

  const chatLabels = preferences.labelsEnabled
    ? labels.filter((label) => chat.labelIds.includes(label.id))
    : [];

  const flagIcon = (name: keyof typeof Ionicons.glyphMap, color = colors.textSecondary) => (
    <Ionicons name={name} size={sizes.icon - 6} color={color} />
  );

  const unreadLabel =
    chat.unreadCount > 0
      ? t('chats.unreadCount').replace('{count}', String(chat.unreadCount))
      : t('chats.markedUnread');
  const spokenLabel = [
    chat.name,
    unread ? unreadLabel : null,
    hasDraft ? `${t('chats.draft')} ${draftText}` : chat.preview,
    dateLabel,
  ]
    .filter(Boolean)
    .join(', ');

  return (
    <Pressable
      onPress={onPress}
      onLongPress={onLongPress}
      accessibilityRole="button"
      accessibilityLabel={spokenLabel}
      accessibilityHint={onLongPress ? t('chats.rowHint') : undefined}
      style={({ pressed }) => [
        styles.row,
        {
          gap: spacing.md,
          paddingStart: spacing.lg,
          backgroundColor: selected || pressed ? colors.surfaceAlt : colors.surface,
        },
      ]}>
      <Pressable
        onPress={onAvatarPress ?? onPress}
        hitSlop={spacing.sm}
        accessibilityRole="button"
        accessibilityLabel={chat.hasStatus ? t('chats.viewStatus').replace('{name}', chat.name) : chat.name}
        style={{ paddingVertical: spacing.md }}>
        <StatusRing
          tone={statusRingTone(Boolean(chat.hasStatus), Boolean(chat.statusUnseen))}
          size={avatarSize}>
          <Avatar
            label={chat.avatarLabel}
            color={chat.avatarColor}
            size={avatarSize}
            badge={chatListAvatarBadge(chat)}
          />
        </StatusRing>
      </Pressable>
      <View
        style={[
          styles.content,
          {
            gap: spacing.xs / 2,
            paddingVertical: spacing.md,
            paddingEnd: spacing.lg,
            borderBottomColor: colors.border,
            borderBottomWidth: divider ? StyleSheet.hairlineWidth : 0,
          },
        ]}>
        <View style={[styles.topRow, { gap: spacing.sm }]}>
          <View style={[styles.nameRow, { gap: spacing.xs }]}>
            <Text
              numberOfLines={1}
              style={[theme.text.label, font, styles.name, { color: colors.text }]}>
              {chat.name}
            </Text>
            {chat.isSecret ? flagIcon('shield-checkmark-outline', colors.success) : null}
            {chat.isGochaAi ? flagIcon('sparkles-outline', colors.primaryText) : null}
            {chat.isBusiness ? flagIcon('storefront-outline', colors.primaryText) : null}
            {chat.businessRole === 'owner' ? flagIcon('bag-handle-outline', colors.primaryText) : null}
            {chat.locked ? flagIcon('lock-closed-outline') : null}
          </View>
          <Text
            numberOfLines={1}
            style={[
              theme.text.small,
              font,
              {
                color: unread ? colors.primaryText : colors.textSecondary,
                fontWeight: unread ? '600' : '400',
              },
            ]}>
            {dateLabel}
          </Text>
        </View>
        <View style={[styles.previewRow, { gap: spacing.sm }]}>
          <Text
            numberOfLines={1}
            style={[theme.text.caption, font, styles.preview, { color: colors.textSecondary }]}>
            {hasDraft ? (
              <Text style={{ color: colors.primaryText, fontWeight: '600' }}>{`${t('chats.draft')} `}</Text>
            ) : null}
            {hasDraft ? draftText : chat.preview}
          </Text>
          <View style={[styles.trailing, { gap: spacing.xs }]}>
            {chat.favorite ? flagIcon('heart', colors.dangerText) : null}
            {chat.muted ? flagIcon('volume-mute') : null}
            {chat.pinned ? flagIcon('pin') : null}
            {chat.unreadCount > 0 ? (
              <Badge count={chat.unreadCount} tone={chat.muted ? 'neutral' : 'alert'} />
            ) : chat.markedUnread ? (
              <Badge dot tone={chat.muted ? 'neutral' : 'alert'} />
            ) : null}
          </View>
        </View>
        {chatLabels.length > 0 ? (
          <View style={[styles.labelRow, { gap: spacing.xs, marginTop: spacing.xs / 2 }]}>
            {chatLabels.map((label) => (
              <View
                key={label.id}
                style={[
                  styles.labelChip,
                  {
                    gap: spacing.xs,
                    paddingHorizontal: spacing.sm,
                    backgroundColor: colors.surfaceAlt,
                    borderRadius: theme.radii.pill,
                  },
                ]}>
                <View style={[styles.labelDot, { backgroundColor: label.color }]} />
                <Text
                  numberOfLines={1}
                  style={[theme.text.small, font, { color: colors.textSecondary }]}>
                  {label.name}
                </Text>
              </View>
            ))}
          </View>
        ) : null}
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  content: {
    flex: 1,
    minWidth: 0,
    alignSelf: 'stretch',
    justifyContent: 'center',
  },
  topRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  nameRow: {
    flexDirection: 'row',
    alignItems: 'center',
    flex: 1,
    minWidth: 0,
  },
  name: {
    flexShrink: 1,
  },
  previewRow: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  preview: {
    flex: 1,
    minWidth: 0,
  },
  trailing: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  labelRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
  },
  labelChip: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 2,
  },
  labelDot: {
    width: 8,
    height: 8,
    borderRadius: 4,
  },
});
