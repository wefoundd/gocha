import type { ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';

/**
 * Web twin of `DirectionScope` (2-07). react-native-web turns `paddingStart`,
 * `marginStart`, `borderStart*` and `start` / `end` into left or right from
 * its own locale context, not from the page's `dir`. The app never set that
 * context, so in Arabic every "start" landed on the left while flex rows
 * mirrored (chat list avatars against the right edge, sheet titles with no
 * padding). A `View` with `dir` sets the context for everything under it,
 * modals included, the same as `I18nManager` does on native.
 */
export function DirectionScope({ rtl, children }: { rtl: boolean; children: ReactNode }) {
  // `dir` is a react-native-web View prop; React Native's types do not list it.
  const webProps = { dir: rtl ? 'rtl' : 'ltr' } as object;
  return (
    <View {...webProps} style={styles.fill}>
      {children}
    </View>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
});
