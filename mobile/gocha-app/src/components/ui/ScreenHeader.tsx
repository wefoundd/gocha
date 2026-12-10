import type { ReactNode } from 'react';
import { Platform, Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import { useIsRtl } from './internal';

export type ScreenHeaderProps = {
  title: string;
  subtitle?: string;
  /** Shows the back button. Omit on root (tab) screens. */
  onBack?: () => void;
  /** Screen-reader label for the back button; pass `t(...)` whenever `onBack` is set. */
  backLabel?: string;
  /** Trailing actions (one or two icon buttons or a ghost Button). */
  right?: ReactNode;
  /** Hairline under the bar. */
  border?: boolean;
  testID?: string;
};

const IOS = Platform.OS === 'ios';

/**
 * Top bar for a screen. Does not add the status-bar inset: place it inside
 * `ScreenContainer` (which applies the top safe area).
 * iOS: 44 pt bar, centred title, chevron. Android and web: 56 dp, start-aligned
 * title, arrow.
 */
export function ScreenHeader({
  title,
  subtitle,
  onBack,
  backLabel,
  right,
  border = true,
  testID,
}: ScreenHeaderProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const rtl = useIsRtl();
  const font = { fontFamily: theme.typography.sans };
  const backIcon = IOS
    ? rtl
      ? 'chevron-forward'
      : 'chevron-back'
    : rtl
      ? 'arrow-forward'
      : 'arrow-back';

  return (
    <View
      testID={testID}
      style={[
        styles.bar,
        {
          minHeight: IOS ? sizes.touch : sizes.header,
          paddingHorizontal: spacing.xs,
          backgroundColor: colors.background,
          borderBottomColor: colors.border,
          borderBottomWidth: border ? StyleSheet.hairlineWidth : 0,
        },
      ]}>
      <View style={IOS ? styles.side : null}>
        {onBack ? (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={backLabel}
            onPress={onBack}
            style={({ pressed }) => [
              styles.back,
              { width: sizes.touch, height: sizes.touch, opacity: pressed ? 0.6 : 1 },
            ]}>
            <Ionicons name={backIcon} size={sizes.iconLg} color={colors.primaryText} />
          </Pressable>
        ) : null}
      </View>
      <View
        style={[
          IOS ? styles.titleCentered : styles.titleStart,
          { paddingHorizontal: onBack && !IOS ? spacing.xs : spacing.md },
        ]}>
        <Text
          accessibilityRole="header"
          numberOfLines={1}
          style={[theme.text.title, font, { color: colors.cardForeground }]}>
          {title}
        </Text>
        {subtitle ? (
          <Text
            numberOfLines={1}
            style={[theme.text.caption, font, { color: colors.mutedForeground }]}>
            {subtitle}
          </Text>
        ) : null}
      </View>
      <View style={[styles.right, IOS ? styles.side : null, { gap: spacing.xs }]}>
        {right}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  bar: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  // Equal flexible sides keep the iOS title truly centred.
  side: {
    flex: 1,
  },
  back: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  titleCentered: {
    flexShrink: 1,
    alignItems: 'center',
  },
  titleStart: {
    flex: 1,
    alignItems: 'flex-start',
  },
  right: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'flex-end',
  },
});
