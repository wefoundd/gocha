import { Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import type { FoundMessage } from '../../api/client';
import { foundMessageIcon } from '../../chat/findIt';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { formatShortMonthDay } from '../../utils/formatDateTime';
import { useIsRtl } from '../ui/internal';

/**
 * One "Find it" result (4-08): the chat, who sent it, when, and its own words.
 * Tapping opens the chat at the message. Used as a row in the search section
 * (`variant="row"`) and as a card under a Gocha AI answer (`variant="card"`).
 * The text is shown as plain text: never turned into links.
 */
export function FoundMessageCard({
  found,
  onPress,
  variant = 'row',
  divider = false,
}: {
  found: FoundMessage;
  onPress: () => void;
  variant?: 'row' | 'card';
  divider?: boolean;
}) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const { t } = useLanguage();
  const rtl = useIsRtl();
  // Names and text may be in another script than the app language.
  const font = { fontFamily: theme.typography.sans, writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  const sentLabel = found.sentAt ? formatShortMonthDay(new Date(found.sentAt)) : '';
  const who = found.isOutgoing ? t('chats.search.you') : found.senderName && found.isGroup ? `${found.senderName}:` : '';
  const body = found.fileName && found.snippet === found.fileName ? found.fileName : found.snippet || found.fileName || '';
  const card = variant === 'card';

  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      accessibilityLabel={[found.conversationName, who, body, sentLabel].filter(Boolean).join(', ')}
      accessibilityHint={t('findIt.openHint')}
      style={({ pressed }) => [
        styles.row,
        {
          gap: spacing.md,
          paddingHorizontal: card ? spacing.md : spacing.lg,
          paddingVertical: card ? spacing.sm : spacing.md,
          minHeight: sizes.touch,
          backgroundColor: pressed ? colors.surfaceAlt : card ? colors.surface : 'transparent',
        },
        card
          ? { borderRadius: radii.card, borderWidth: StyleSheet.hairlineWidth, borderColor: colors.border }
          : divider
            ? { borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: colors.border }
            : null,
      ]}>
      <View
        style={[
          styles.icon,
          {
            width: card ? sizes.avatarSm : sizes.avatarMd,
            height: card ? sizes.avatarSm : sizes.avatarMd,
            borderRadius: radii.control,
            backgroundColor: colors.primarySoft,
          },
        ]}>
        <Ionicons name={foundMessageIcon(found.type)} size={sizes.icon - 2} color={colors.primaryText} />
      </View>
      <View style={[styles.flex, { gap: spacing.xs / 2 }]}>
        <View style={[styles.meta, { gap: spacing.sm }]}>
          <Text numberOfLines={1} style={[theme.text.body, font, styles.flex, { color: colors.text, fontWeight: '600' }]}>
            {found.conversationName}
          </Text>
          {sentLabel ? (
            <Text style={[theme.text.small, font, { color: colors.textSecondary }]}>{sentLabel}</Text>
          ) : null}
        </View>
        <Text numberOfLines={2} style={[theme.text.caption, font, { color: colors.textSecondary }]}>
          {who ? `${who} ` : ''}
          {body}
        </Text>
      </View>
      <Ionicons name={rtl ? 'chevron-back' : 'chevron-forward'} size={sizes.icon - 4} color={colors.textSecondary} />
    </Pressable>
  );
}

/** The cards under a Gocha AI answer. */
export function FoundMessageCards({
  messages,
  onOpen,
}: {
  messages: FoundMessage[];
  onOpen: (found: FoundMessage) => void;
}) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  if (messages.length === 0) {
    return null;
  }

  return (
    <View
      accessibilityLabel={t('findIt.cards')}
      style={[styles.cards, { gap: theme.spacing.xs, marginTop: theme.spacing.xs, marginBottom: theme.spacing.sm }]}>
      {messages.map((found) => (
        <FoundMessageCard key={found.messageId} found={found} variant="card" onPress={() => onOpen(found)} />
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1, minWidth: 0 },
  row: { alignItems: 'center', flexDirection: 'row' },
  icon: { alignItems: 'center', justifyContent: 'center' },
  meta: { alignItems: 'center', flexDirection: 'row' },
  cards: { alignSelf: 'flex-start', maxWidth: '88%', width: 340 },
});
