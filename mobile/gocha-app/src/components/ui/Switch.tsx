import { useContext } from 'react';
import { Platform, Switch as RNSwitch, type SwitchProps as RNSwitchProps } from 'react-native';

import { useGochaTheme } from '../../theme';
import { UiDirectionContext } from './internal';

export type SwitchProps = Omit<RNSwitchProps, 'trackColor' | 'thumbColor' | 'ios_backgroundColor'>;

/**
 * Themed on/off switch: brand track when on, white thumb in both states.
 * react-native-web paints the "on" thumb teal unless `activeThumbColor` is
 * given, so it is set here once instead of in every screen.
 * The web switch also places its thumb with a physical `left` offset, which
 * breaks inside an RTL row, so on web it is laid out LTR and mirrored in RTL
 * (thumb on the left when on, as native RTL switches do).
 * Inside a `ListRow` give it the row title as `accessibilityLabel`.
 */
export function Switch({ style, ...props }: SwitchProps) {
  const { theme } = useGochaTheme();
  const { colors } = theme;
  const web = Platform.OS === 'web';
  // Web only: the language provider keeps `document.dir` in sync. Read it
  // directly so the switch also renders outside a LanguageProvider.
  const forced = useContext(UiDirectionContext);
  const rtl =
    web &&
    (forced !== null
      ? forced === 'rtl'
      : typeof document !== 'undefined' && document.documentElement.dir === 'rtl');
  const webColors = web
    ? ({ activeThumbColor: colors.onPrimary, activeTrackColor: colors.primary } as object)
    : null;
  const webDirection = web
    ? ({ direction: 'ltr', transform: rtl ? [{ scaleX: -1 }] : undefined } as object)
    : null;
  // Since 2-07 `DirectionScope.web` gives react-native-web an RTL context, and
  // the web switch places its thumb with `marginStart` / `insetInlineStart`,
  // which then resolve to the right and push the "on" thumb out of the track.
  // `dir="ltr"` (passed through to the switch's root View) keeps the inside LTR.
  const webDir = web ? ({ dir: 'ltr' } as object) : null;

  return (
    <RNSwitch
      {...props}
      {...webColors}
      {...webDir}
      style={[webDirection, style]}
      trackColor={{ false: colors.border, true: colors.primary }}
      thumbColor={colors.onPrimary}
      ios_backgroundColor={colors.border}
    />
  );
}
