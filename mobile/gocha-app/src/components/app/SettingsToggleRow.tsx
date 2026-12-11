import { View, Text, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import { Switch } from '../ui/Switch';

type Props = {
  icon: keyof typeof Ionicons.glyphMap;
  label: string;
  value: boolean;
  onValueChange: (value: boolean) => void;
};

/**
 * Icon + label + switch inside a padded card. Kept for older screens (groups,
 * onboarding, post composer). New code: `ListRow` with `right={<Switch />}`.
 */
export function SettingsToggleRow({ icon, label, value, onValueChange }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;

  return (
    <View style={[styles.row, { minHeight: sizes.touch, paddingVertical: spacing.sm, gap: spacing.md }]}>
      <View style={[styles.left, { gap: spacing.md }]}>
        <Ionicons name={icon} size={sizes.icon} color={colors.textSecondary} />
        <Text style={[theme.text.body, styles.label, { color: colors.text, fontFamily: theme.typography.sans }]}>
          {label}
        </Text>
      </View>
      <Switch value={value} onValueChange={onValueChange} accessibilityLabel={label} />
    </View>
  );
}

const styles = StyleSheet.create({
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
  },
  left: {
    flexDirection: 'row',
    alignItems: 'center',
    flex: 1,
  },
  label: {
    flexShrink: 1,
  },
});
