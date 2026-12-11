import { StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import { Button } from './Button';
import type { IconName } from './internal';

export type EmptyStateProps = {
  /** Short headline: what is empty. Pass it through `t()`. */
  title: string;
  /** One or two sentences: why, or what to do next. */
  message?: string;
  /** Outline Ionicon above the title. */
  icon?: IconName;
  /** One optional next step, shown as a primary button. */
  actionLabel?: string;
  onAction?: () => void;
  testID?: string;
};

/** Centred placeholder for an empty list, search with no results or a first run. */
export function EmptyState({
  title,
  message,
  icon,
  actionLabel,
  onAction,
  testID,
}: EmptyStateProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };

  return (
    <View
      testID={testID}
      style={[styles.wrap, { padding: spacing.xl, gap: spacing.sm }]}>
      {icon ? (
        <Ionicons
          name={icon}
          size={sizes.avatarMd}
          color={colors.textSecondary}
          style={{ marginBottom: spacing.xs }}
        />
      ) : null}
      <Text accessibilityRole="header" style={[theme.text.title, font, styles.center, { color: colors.text }]}>
        {title}
      </Text>
      {message ? (
        <Text style={[theme.text.body, font, styles.center, { color: colors.textSecondary }]}>
          {message}
        </Text>
      ) : null}
      {actionLabel && onAction ? (
        <View style={{ marginTop: spacing.md }}>
          <Button label={actionLabel} onPress={onAction} />
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { flex: 1, alignItems: 'center', justifyContent: 'center', maxWidth: 420, alignSelf: 'center' },
  center: { textAlign: 'center' },
});
