import { useEffect, useState } from 'react';
import { Keyboard, Platform, type KeyboardEvent } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

/**
 * How far the on-screen keyboard reaches up from the bottom edge of the
 * screen, in dp; 0 when it is hidden. Put it under content that must stay
 * above the keyboard (chat composer, bottom sheets).
 *
 * Why not `KeyboardAvoidingView`: Android draws edge-to-edge
 * (`edgeToEdgeEnabled=true`), so `adjustResize` no longer shrinks the window
 * and `KeyboardAvoidingView` measures against its parent rather than the
 * screen. React Native reports the Android keyboard height without the
 * navigation bar under it, so the bar inset is added back; iOS reports the
 * full height from the bottom edge.
 *
 * Web twin: `useKeyboardInset.web.ts` (the browser moves its own viewport).
 */
export function useKeyboardInset(): number {
  const insets = useSafeAreaInsets();
  const [keyboard, setKeyboard] = useState(0);

  useEffect(() => {
    const ios = Platform.OS === 'ios';
    const onShow = (event: KeyboardEvent) => {
      setKeyboard(Math.max(0, event.endCoordinates?.height ?? 0));
    };
    const onHide = () => setKeyboard(0);
    const subscriptions = [
      Keyboard.addListener(ios ? 'keyboardWillShow' : 'keyboardDidShow', onShow),
      Keyboard.addListener(ios ? 'keyboardWillChangeFrame' : 'keyboardDidChangeFrame', (event) => {
        if (Keyboard.isVisible()) onShow(event);
      }),
      Keyboard.addListener(ios ? 'keyboardWillHide' : 'keyboardDidHide', onHide),
    ];
    // A sheet or screen that opens while the keyboard is already up.
    const metrics = Keyboard.metrics();
    if (Keyboard.isVisible() && metrics) {
      setKeyboard(Math.max(0, metrics.height));
    }
    return () => subscriptions.forEach((subscription) => subscription.remove());
  }, []);

  if (keyboard <= 0) {
    return 0;
  }
  return Platform.OS === 'android' ? keyboard + insets.bottom : keyboard;
}
