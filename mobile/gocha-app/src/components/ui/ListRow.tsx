import type { ReactNode } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import { useIsRtl, type IconName } from './internal';

export type ListRowProps = {
  title: string;
  subtitle?: string;
  /** Leading Ionicon. Use `left` instead for an avatar or custom element. */
  icon?: IconName;
  left?: ReactNode;
  /** Short trailing text, e.g. the current setting ("English", "On"). */
  value?: string;
  /** Trailing element, e.g. a Switch or badge. Leave `onPress` unset for a Switch. */
  right?: ReactNode;
  /** Disclosure chevron: the row opens another screen. */
  chevron?: boolean;
  /** Makes the whole row a button. */
  onPress?: () => void;
  /** Red title and icon (Delete account, Leave group). */
  destructive?: boolean;
  disabled?: boolean;
  /** Hairline under the row. Turn off on the last row of a group. */
  divider?: boolean;
  /** Cut the title and subtitle to this many lines each (e.g. 1 for a banner). */
  numberOfLines?: number;
  accessibilityLabel?: string;
  accessibilityHint?: string;
  testID?: string;
};

export function ListRow({
  title,
  subtitle,
  icon,
  left,
  value,
  right,
  chevron = false,
  onPress,
  destructive = false,
  disabled = false,
  divider = true,
  numberOfLines,
  accessibilityLabel,
  accessibilityHint,
  testID,
}: ListRowProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const rtl = useIsRtl();
  const titleColor = destructive ? colors.destructive : colors.cardForeground;
  const font = { fontFamily: theme.typography.sans };

  const rowStyle = [
    styles.row,
    {
      minHeight: sizes.touch,
      paddingHorizontal: spacing.lg,
      paddingVertical: spacing.sm,
      gap: spacing.md,
      borderBottomColor: colors.border,
      borderBottomWidth: divider ? StyleSheet.hairlineWidth : 0,
      opacity: disabled ? 0.5 : 1,
    },
  ];

  const content = (
    <>
      {left ??
        (icon ? (
          <Ionicons
            name={icon}
            size={sizes.icon}
            color={destructive ? colors.destructive : colors.mutedForeground}
          />
        ) : null)}
      <View style={styles.text}>
        <Text numberOfLines={numberOfLines} style={[theme.text.body, font, { color: titleColor }]}>
          {title}
        </Text>
        {subtitle ? (
          <Text
            numberOfLines={numberOfLines}
            style={[theme.text.caption, font, { color: colors.mutedForeground }]}>
            {subtitle}
          </Text>
        ) : null}
      </View>
      {value ? (
        <Text
          numberOfLines={1}
          style={[theme.text.body, font, styles.value, { color: colors.mutedForeground }]}>
          {value}
        </Text>
      ) : null}
      {right}
      {chevron ? (
        <Ionicons
          name={rtl ? 'chevron-back' : 'chevron-forward'}
          size={sizes.icon}
          color={colors.mutedForeground}
        />
      ) : null}
    </>
  );

  if (!onPress) {
    return (
      <View style={rowStyle} testID={testID}>
        {content}
      </View>
    );
  }

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={
        accessibilityLabel ?? [title, subtitle, value].filter(Boolean).join(', ')
      }
      accessibilityHint={accessibilityHint}
      accessibilityState={{ disabled }}
      disabled={disabled}
      onPress={onPress}
      testID={testID}
      style={({ pressed }) => [
        rowStyle,
        pressed ? { backgroundColor: colors.muted } : null,
      ]}>
      {content}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  text: {
    flex: 1,
  },
  value: {
    flexShrink: 1,
    maxWidth: '45%',
  },
});
