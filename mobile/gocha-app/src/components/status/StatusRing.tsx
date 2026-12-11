import { View, StyleSheet } from 'react-native';

import type { StatusRingTone } from '../../status/statusLogic';
import { useGochaTheme } from '../../theme';

type Props = {
  tone: StatusRingTone;
  size: number;
  children: React.ReactNode;
};

const GAP = 3;
const STROKE = 2;

/**
 * Ring around an avatar: brand colour for an unseen status, grey once seen.
 * `primaryText` (not the `primary` fill) so the ring still shows on dark.
 */
export function StatusRing({ tone, size, children }: Props) {
  const { theme } = useGochaTheme();
  const pad = tone ? GAP : 0;
  const borderColor =
    tone === 'unseen' ? theme.colors.primaryText : tone === 'seen' ? theme.colors.textSecondary : 'transparent';

  return (
    <View
      style={[
        styles.ring,
        {
          width: size + pad * 2,
          height: size + pad * 2,
          padding: pad,
          borderRadius: (size + pad * 2) / 2,
          borderWidth: tone ? STROKE : 0,
          borderColor,
        },
      ]}>
      {children}
    </View>
  );
}

const styles = StyleSheet.create({
  ring: {
    alignItems: 'center',
    justifyContent: 'center',
  },
});
