import { Pressable, Text, View, StyleSheet } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';
import type { BottomTabBarProps } from '@react-navigation/bottom-tabs';

import { useLanguage } from '../i18n/LanguageContext';
import type { StringKey } from '../i18n/strings';
import { useGochaTheme } from '../theme';

type IconName = keyof typeof Ionicons.glyphMap;

/** Outline icon when idle, filled when selected (iOS tab bar and Material navigation bar). */
const TAB_META: Record<
  string,
  { labelKey: StringKey; icon: IconName; activeIcon: IconName; rootScreen?: string }
> = {
  ChatsTab: { labelKey: 'tabs.chats', icon: 'chatbubble-outline', activeIcon: 'chatbubble', rootScreen: 'ChatsList' },
  CatchUpTab: { labelKey: 'tabs.catchUp', icon: 'sparkles-outline', activeIcon: 'sparkles' },
  DiscoverTab: { labelKey: 'tabs.discover', icon: 'compass-outline', activeIcon: 'compass', rootScreen: 'DiscoverHub' },
  CallsTab: { labelKey: 'tabs.calls', icon: 'call-outline', activeIcon: 'call' },
  SettingsTab: { labelKey: 'tabs.settings', icon: 'settings-outline', activeIcon: 'settings', rootScreen: 'SettingsHome' },
};

export function MainTabBar({ state, descriptors, navigation }: BottomTabBarProps) {
  const insets = useSafeAreaInsets();
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const { t } = useLanguage();

  const focusedRoute = state.routes[state.index];
  const tabBarStyle = descriptors[focusedRoute.key]?.options?.tabBarStyle;

  if (
    tabBarStyle &&
    typeof tabBarStyle === 'object' &&
    'display' in tabBarStyle &&
    tabBarStyle.display === 'none'
  ) {
    return null;
  }

  return (
    <View
      style={[
        styles.bar,
        {
          paddingTop: spacing.xs,
          paddingBottom: Math.max(insets.bottom, spacing.xs),
          backgroundColor: colors.surface,
          borderTopColor: colors.border,
        },
      ]}>
      {state.routes.map((route, index) => {
        const { options } = descriptors[route.key];
        const meta = TAB_META[route.name];
        const isFocused = state.index === index;

        const onPress = () => {
          const event = navigation.emit({
            type: 'tabPress',
            target: route.key,
            canPreventDefault: true,
          });
          if (event.defaultPrevented) {
            return;
          }

          if (meta?.rootScreen) {
            navigation.navigate(route.name, { screen: meta.rootScreen });
            return;
          }

          if (!isFocused) {
            navigation.navigate(route.name);
          }
        };

        // Brand text colour, not the brand fill: #1B00D8 is unreadable on the dark bar.
        const tint = isFocused ? colors.primaryText : colors.textSecondary;
        return (
          <Pressable
            key={route.key}
            testID={`tab-${route.name}`}
            accessibilityRole="button"
            accessibilityState={isFocused ? { selected: true } : {}}
            accessibilityLabel={options.tabBarAccessibilityLabel}
            onPress={onPress}
            style={({ pressed }) => [
              styles.tab,
              { minHeight: sizes.touch + spacing.xs, gap: spacing.xs / 2, opacity: pressed ? 0.6 : 1 },
            ]}>
            <Ionicons
              name={meta ? (isFocused ? meta.activeIcon : meta.icon) : 'ellipse-outline'}
              size={sizes.iconLg}
              color={tint}
            />
            <Text
              numberOfLines={1}
              maxFontSizeMultiplier={1.3}
              style={[
                theme.text.small,
                { color: tint, fontFamily: theme.typography.sans, fontWeight: isFocused ? '600' : '400' },
              ]}>
              {meta ? t(meta.labelKey) : route.name}
            </Text>
          </Pressable>
        );
      })}
    </View>
  );
}

const styles = StyleSheet.create({
  bar: {
    flexDirection: 'row',
    borderTopWidth: StyleSheet.hairlineWidth,
  },
  tab: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
});
