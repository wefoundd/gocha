import { View, Text, StyleSheet } from 'react-native';

import { useGochaTheme } from '../../theme';
import { Badge } from '../ui/Badge';

type Props = {
  label: string;
  /** Fill sent by the server for a chat (`avatarColor`); white letters on it. */
  color?: string;
  size?: number;
  badge?: number;
};

/**
 * Chat avatar with letters on the chat's own colour. New code: use
 * `Avatar` from `components/ui` (photo or initials, named sizes). This one
 * stays for the chat list, chat header and calls, which pass a server colour
 * and an explicit label.
 */
export function Avatar({ label, color, size = 48, badge }: Props) {
  const { theme } = useGochaTheme();
  const { colors } = theme;

  return (
    <View style={{ width: size, height: size }}>
      <View
        style={[
          styles.avatar,
          {
            width: size,
            height: size,
            borderRadius: theme.radii.avatar,
            backgroundColor: color ?? colors.primarySoft,
          },
        ]}>
        <Text
          allowFontScaling={false}
          numberOfLines={1}
          style={{
            color: color ? colors.onPrimary : colors.primaryText,
            fontFamily: theme.typography.sans,
            fontSize: Math.round(size * 0.36),
            fontWeight: '600',
          }}>
          {label}
        </Text>
      </View>
      {badge != null && badge > 0 ? (
        <View style={styles.badge}>
          <Badge count={badge} tone="primary" />
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  avatar: {
    alignItems: 'center',
    justifyContent: 'center',
    overflow: 'hidden',
  },
  // Corner of the circle; end side so it mirrors in RTL.
  badge: {
    position: 'absolute',
    end: -4,
    bottom: -4,
  },
});
