import { StyleSheet, Text, View } from 'react-native';

import { useGochaTheme } from '../../theme';

export type BadgeTone = 'alert' | 'primary' | 'neutral';

export type BadgeProps = {
  /** Number to show. Hidden when 0 or less, unless `dot`. */
  count?: number;
  /** Shown as `max+` above this. */
  max?: number;
  /** A small dot with no number (e.g. "something new"). */
  dot?: boolean;
  /** `alert` red (unread), `primary` brand, `neutral` grey (muted chats). */
  tone?: BadgeTone;
  /** Spoken text, e.g. t('chats.unreadCount'). Without it the badge is hidden from screen readers. */
  accessibilityLabel?: string;
  testID?: string;
};

const DOT = 8;
const MIN = 20;

/** Count pill or dot. Place it with the parent's layout (row end, icon corner). */
export function Badge({
  count = 0,
  max = 99,
  dot = false,
  tone = 'alert',
  accessibilityLabel,
  testID,
}: BadgeProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing } = theme;
  const fill = {
    alert: { bg: colors.badge, fg: colors.onBadge },
    primary: { bg: colors.primary, fg: colors.onPrimary },
    neutral: { bg: colors.textSecondary, fg: colors.surface },
  }[tone];

  if (!dot && count <= 0) {
    return null;
  }

  const a11y = accessibilityLabel
    ? { accessible: true, accessibilityLabel }
    : { accessible: false, importantForAccessibility: 'no-hide-descendants' as const };

  if (dot) {
    return (
      <View
        {...a11y}
        testID={testID}
        style={{ width: DOT, height: DOT, borderRadius: DOT / 2, backgroundColor: fill.bg }}
      />
    );
  }

  return (
    <View
      {...a11y}
      testID={testID}
      style={[
        styles.pill,
        {
          minWidth: MIN,
          minHeight: MIN,
          borderRadius: MIN / 2,
          paddingHorizontal: spacing.xs,
          backgroundColor: fill.bg,
        },
      ]}>
      <Text
        maxFontSizeMultiplier={1.4}
        style={[theme.text.small, { color: fill.fg, fontFamily: theme.typography.sans }]}>
        {count > max ? `${max}+` : String(count)}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  pill: { alignItems: 'center', justifyContent: 'center', alignSelf: 'flex-start' },
});
