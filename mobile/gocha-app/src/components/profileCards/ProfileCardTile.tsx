import { Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import type { ProfileCardSummary } from '../../api/client';
import { useLanguage } from '../../i18n/LanguageContext';
import { cardActionKey, profileCardIcon, visibilityLabelKey } from '../../profileCards/profileCardMeta';
import { useGochaTheme } from '../../theme';
import { Button } from '../ui/Button';

type Props = {
  card: ProfileCardSummary;
  onPressAction?: () => void;
  actionLoading?: boolean;
};

/** A profile card someone shares on their chat profile: type, title, lock state, one action. */
export function ProfileCardTile({ card, onPressAction, actionLoading }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, sizes, radii } = theme;
  const action = cardActionKey(card);
  const locked = !card.canView;
  const font = { fontFamily: theme.typography.sans };
  const iconBox = { width: sizes.touch, height: sizes.touch, borderRadius: sizes.touch / 2 };

  return (
    <View
      style={[
        styles.card,
        {
          backgroundColor: colors.surface,
          borderColor: colors.border,
          borderRadius: radii.card,
          padding: spacing.lg,
          marginBottom: spacing.md,
          gap: spacing.md,
        },
      ]}>
      <View style={[styles.header, { gap: spacing.md }]}>
        <View style={[iconBox, styles.center, { backgroundColor: colors.surfaceAlt }]}>
          <Ionicons name={profileCardIcon(card.type)} size={sizes.iconLg} color={colors.textSecondary} />
        </View>
        <View style={styles.flex}>
          <Text style={[theme.text.title, font, { color: colors.text }]}>{card.title}</Text>
          <View style={[styles.header, { gap: spacing.xs }]}>
            <Ionicons
              name={locked ? 'lock-closed' : 'lock-open-outline'}
              size={theme.text.caption.fontSize}
              color={colors.textSecondary}
            />
            <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
              {t(visibilityLabelKey(card.visibility))}
            </Text>
          </View>
        </View>
      </View>

      {action ? (
        <Button
          label={actionLoading ? t('profileCards.working') : t(action)}
          variant="secondary"
          fullWidth
          disabled={actionLoading || action === 'profileCards.requestPending'}
          onPress={onPressAction}
        />
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  card: { borderWidth: StyleSheet.hairlineWidth },
  header: { flexDirection: 'row', alignItems: 'center' },
  center: { alignItems: 'center', justifyContent: 'center' },
  flex: { flex: 1 },
});
