import { Switch as RNSwitch, type SwitchProps as RNSwitchProps } from 'react-native';

import { useGochaTheme } from '../../theme';

export type SwitchProps = Omit<RNSwitchProps, 'trackColor' | 'thumbColor'> & {
  /** Spoken label; the row text is not read with the switch. Pass `t(...)`. */
  accessibilityLabel: string;
};

/**
 * Brand-coloured on/off switch: primary track when on, white thumb on every
 * platform (react-native-web's default "on" thumb is teal). Put it in a
 * `ListRow` `right` slot and leave the row's `onPress` unset.
 */
export function Switch(props: SwitchProps) {
  const { theme } = useGochaTheme();
  const { colors } = theme;
  // `activeThumbColor` is a react-native-web prop; native ignores it.
  const webThumb = { activeThumbColor: colors.onPrimary } as object;
  return (
    <RNSwitch
      trackColor={{ false: colors.border, true: colors.primary }}
      thumbColor={colors.onPrimary}
      {...webThumb}
      {...props}
    />
  );
}
