import { Platform, Switch as RNSwitch, type SwitchProps as RNSwitchProps } from 'react-native';

import { useGochaTheme } from '../../theme';

export type SwitchProps = Omit<RNSwitchProps, 'trackColor' | 'thumbColor' | 'ios_backgroundColor'>;

/**
 * Themed on/off switch: brand track when on, white thumb in both states.
 * react-native-web paints the "on" thumb teal unless `activeThumbColor` is
 * given, so it is set here once instead of in every screen.
 * Inside a `ListRow` give it the row title as `accessibilityLabel`.
 */
export function Switch(props: SwitchProps) {
  const { theme } = useGochaTheme();
  const { colors } = theme;
  const webColors =
    Platform.OS === 'web'
      ? ({ activeThumbColor: colors.onPrimary, activeTrackColor: colors.primary } as object)
      : null;

  return (
    <RNSwitch
      {...props}
      {...webColors}
      trackColor={{ false: colors.border, true: colors.primary }}
      thumbColor={colors.onPrimary}
      ios_backgroundColor={colors.border}
    />
  );
}
