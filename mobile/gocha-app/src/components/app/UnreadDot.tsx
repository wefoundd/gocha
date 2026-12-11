import { View, StyleSheet } from 'react-native';

import { useGochaTheme } from '../../theme';
import { UNREAD_DOT_BORDER_WIDTH, UNREAD_DOT_SIZE } from './unreadDotSize';

export { UNREAD_DOT_BORDER_WIDTH, UNREAD_DOT_SIZE } from './unreadDotSize';

type Props = {
  /** Ring colour: the surface the dot sits on, so it cuts out of an avatar. */
  borderColor?: string;
};

/**
 * Unread marker on the account logo and account switcher. Same fill as the
 * design-system `Badge` dot (`colors.badge`); it keeps its own view only for
 * the ring that separates it from the avatar under it. Use `Badge dot`
 * anywhere a ring is not needed.
 */
export function UnreadDot({ borderColor }: Props) {
  const { theme } = useGochaTheme();

  return (
    <View
      style={[
        styles.dot,
        {
          backgroundColor: theme.colors.badge,
          borderColor: borderColor ?? theme.colors.surface,
        },
      ]}
    />
  );
}

const styles = StyleSheet.create({
  dot: {
    width: UNREAD_DOT_SIZE,
    height: UNREAD_DOT_SIZE,
    borderRadius: UNREAD_DOT_SIZE / 2,
    borderWidth: UNREAD_DOT_BORDER_WIDTH,
  },
});
