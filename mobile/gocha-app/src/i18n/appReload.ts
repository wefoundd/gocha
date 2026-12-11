import { DevSettings, NativeModules, Platform, TurboModuleRegistry } from 'react-native';

type ReloadModule = { reload: (reason: string) => void };
type DevSettingsModule = { reloadWithReason?: (reason: string) => void; reload?: () => void };

/**
 * Reloads the JavaScript bundle so a new layout direction takes effect.
 * Returns false when this build cannot reload itself; the caller then asks
 * the person to restart Gocha.
 *
 * - Android: `GochaAppReload` (MainApplication, `reactHost.reload`), since
 *   React Native's DevSettings reload does nothing in release builds there.
 * - iOS: the core `DevSettings` module, whose reload also works in release
 *   (it triggers the host's reload listener).
 * - Dev builds: `DevSettings.reload()` as a last resort.
 */
export function reloadApp(reason: string): boolean {
  try {
    const own = NativeModules.GochaAppReload as ReloadModule | undefined;
    if (Platform.OS === 'android' && own?.reload) {
      own.reload(reason);
      return true;
    }
    if (Platform.OS === 'ios') {
      const devSettings = TurboModuleRegistry.get('DevSettings') as unknown as DevSettingsModule | null;
      if (devSettings?.reloadWithReason) {
        devSettings.reloadWithReason(reason);
        return true;
      }
    }
    if (__DEV__) {
      DevSettings.reload(reason);
      return true;
    }
  } catch {
    // Fall through to the manual restart prompt.
  }
  return false;
}
