/**
 * Which language the app shows and when the native layout direction must be
 * switched (device test fixes). Pure, so the rules are unit tested.
 *
 * Native layout direction (`I18nManager.forceRTL`) only changes after the
 * JavaScript bundle reloads. Before this, the provider applied the device
 * language while the account was still loading and the account's language
 * right after, but compared both with the direction the app had started
 * with: every cold start saved the opposite direction, so Arabic flipped
 * between right-to-left and left-to-right on each restart.
 */
import { isRtlLanguage, normalizeLanguage, type AppLanguageCode } from './languages';

export type LayoutDirection = 'rtl' | 'ltr';

/**
 * The account's language first, then the language last chosen on this
 * device, and the device language only when nothing was ever chosen.
 */
export function resolveAppLanguage({
  userLanguage,
  savedLanguage,
  deviceLanguage,
}: {
  userLanguage: string | null | undefined;
  savedLanguage: string | null | undefined;
  deviceLanguage: AppLanguageCode;
}): AppLanguageCode {
  return normalizeLanguage(userLanguage) ?? normalizeLanguage(savedLanguage) ?? deviceLanguage;
}

export function directionFor(language: AppLanguageCode): LayoutDirection {
  return isRtlLanguage(language) ? 'rtl' : 'ltr';
}

export type DirectionDecision =
  /** The layout already matches (or it is too early to tell). */
  | { action: 'none'; clearReloadMark: boolean }
  /** Save the new direction and reload the bundle. */
  | { action: 'reload'; direction: LayoutDirection }
  /** A reload for this direction already ran and did not take: ask for a restart. */
  | { action: 'prompt'; direction: LayoutDirection };

export function decideDirection({
  language,
  nativeRtl,
  settled,
  reloadStartedFor,
}: {
  language: AppLanguageCode;
  /** `I18nManager.isRTL`: the direction this run of the app started with. */
  nativeRtl: boolean;
  /**
   * The account's language is known (auth finished loading). Before that the
   * language may be a fallback, and acting on it caused the flip-flop.
   */
  settled: boolean;
  /** The direction a reload was last started for, if any. */
  reloadStartedFor: LayoutDirection | null;
}): DirectionDecision {
  const wanted = directionFor(language);
  const current: LayoutDirection = nativeRtl ? 'rtl' : 'ltr';
  if (wanted === current) {
    return { action: 'none', clearReloadMark: reloadStartedFor !== null };
  }
  if (!settled) {
    return { action: 'none', clearReloadMark: false };
  }
  if (reloadStartedFor === wanted) {
    return { action: 'prompt', direction: wanted };
  }
  return { action: 'reload', direction: wanted };
}
