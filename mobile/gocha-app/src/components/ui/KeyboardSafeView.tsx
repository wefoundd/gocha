import type { ReactNode } from 'react';
import { KeyboardAvoidingView, Platform, View, type StyleProp, type ViewStyle } from 'react-native';

import { useKeyboardInset } from './useKeyboardInset';

/**
 * A screen body that stays above the keyboard. iOS keeps
 * `KeyboardAvoidingView` (padding). Android draws edge-to-edge, where the
 * window no longer resizes for the keyboard, so the body is padded by the
 * keyboard's height instead. Web: a plain View (the browser handles it).
 */
export function KeyboardSafeView({ style, children }: { style?: StyleProp<ViewStyle>; children: ReactNode }) {
  const keyboardInset = useKeyboardInset();
  if (Platform.OS === 'ios') {
    return (
      <KeyboardAvoidingView behavior="padding" style={style}>
        {children}
      </KeyboardAvoidingView>
    );
  }
  return <View style={[style, { paddingBottom: keyboardInset }]}>{children}</View>;
}
