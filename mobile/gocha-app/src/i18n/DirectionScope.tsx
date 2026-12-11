import type { ReactNode } from 'react';

/**
 * Native: nothing to do. `I18nManager` (set by `LanguageProvider`) already
 * resolves `paddingStart`, `marginStart`, `start` ... to the right side in
 * Arabic, Hebrew, Persian and Urdu. The web twin does the same for
 * react-native-web.
 */
export function DirectionScope({ children }: { rtl: boolean; children: ReactNode }) {
  return <>{children}</>;
}
