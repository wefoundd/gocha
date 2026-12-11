import { Text, View } from 'react-native';

import type { StatusTone } from '../../business/orderActions';
import { useGochaTheme } from '../../theme';

type Props = { label: string; tone: StatusTone };

/** A small status pill for orders and reservations (3-12). Not a count badge. */
export function OrderStatusBadge({ label, tone }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii } = theme;
  const palette = {
    primary: { bg: colors.primarySoft, fg: colors.primaryText },
    success: { bg: colors.successSoft, fg: colors.success },
    warning: { bg: colors.warningSoft, fg: colors.warning },
    danger: { bg: colors.dangerSoft, fg: colors.dangerText },
    neutral: { bg: colors.surfaceAlt, fg: colors.textSecondary },
  }[tone];
  return (
    <View
      style={{
        alignSelf: 'flex-start',
        backgroundColor: palette.bg,
        borderRadius: radii.pill,
        paddingHorizontal: spacing.sm,
        paddingVertical: 2,
      }}>
      <Text
        maxFontSizeMultiplier={1.6}
        style={[theme.text.small, { color: palette.fg, fontFamily: theme.typography.sans }]}>
        {label}
      </Text>
    </View>
  );
}
