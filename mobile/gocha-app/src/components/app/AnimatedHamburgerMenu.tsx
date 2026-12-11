import { Pressable, View, type ViewStyle } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';

type Props = {
  open: boolean;
  onPress: () => void;
  accessibilityLabel?: string;
  /** Icon colour; defaults to the brand text colour (readable in light and dark). */
  strokeColor?: string;
  size?: number;
  /** Closed-state icon: `menu` (default), `ellipsis-vertical` (overflow) or `create-outline` (new). */
  icon?: keyof typeof Ionicons.glyphMap;
  style?: ViewStyle;
};

export function AnimatedHamburgerMenu({
  open,
  onPress,
  accessibilityLabel = 'Open menu',
  strokeColor,
  size = 48,
  icon = 'menu',
  style,
}: Props) {
  const { theme } = useGochaTheme();
  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      accessibilityLabel={accessibilityLabel}
      accessibilityState={{ expanded: open }}
      style={({ pressed }) => [
        { width: size, height: size, alignItems: 'center', justifyContent: 'center', opacity: pressed ? 0.6 : 1 },
        style,
      ]}>
      <View pointerEvents="none">
        <Ionicons
          name={open ? 'close' : icon}
          size={theme.sizes.iconLg}
          color={strokeColor ?? theme.colors.primaryText}
        />
      </View>
    </Pressable>
  );
}
