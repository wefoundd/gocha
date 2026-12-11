import { decideDirection, resolveAppLanguage } from '../src/i18n/directionPolicy';

describe('resolveAppLanguage', () => {
  it("uses the account's language first", () => {
    expect(resolveAppLanguage({ userLanguage: 'ar', savedLanguage: 'en', deviceLanguage: 'fr' })).toBe('ar');
  });

  it('never lets the device language override a saved choice', () => {
    expect(resolveAppLanguage({ userLanguage: null, savedLanguage: 'ar', deviceLanguage: 'en' })).toBe('ar');
    expect(resolveAppLanguage({ userLanguage: undefined, savedLanguage: 'en', deviceLanguage: 'he' })).toBe('en');
  });

  it('falls back to the device language when nothing was ever chosen', () => {
    expect(resolveAppLanguage({ userLanguage: null, savedLanguage: null, deviceLanguage: 'de' })).toBe('de');
    expect(resolveAppLanguage({ userLanguage: 'xx', savedLanguage: 'zz', deviceLanguage: 'de' })).toBe('de');
  });
});

describe('decideDirection', () => {
  it('does nothing when the layout already matches', () => {
    expect(decideDirection({ language: 'ar', nativeRtl: true, settled: true, reloadStartedFor: null })).toEqual({
      action: 'none',
      clearReloadMark: false,
    });
    expect(decideDirection({ language: 'en', nativeRtl: false, settled: false, reloadStartedFor: null }).action).toBe(
      'none',
    );
  });

  it('clears the reload mark once the reload took effect', () => {
    expect(decideDirection({ language: 'ar', nativeRtl: true, settled: true, reloadStartedFor: 'rtl' })).toEqual({
      action: 'none',
      clearReloadMark: true,
    });
  });

  it('waits until the account language is known (the old flip-flop)', () => {
    // Cold start in RTL, Arabic account still loading, device language English.
    expect(decideDirection({ language: 'en', nativeRtl: true, settled: false, reloadStartedFor: null }).action).toBe(
      'none',
    );
  });

  it('reloads when the settled language needs the other direction', () => {
    expect(decideDirection({ language: 'ar', nativeRtl: false, settled: true, reloadStartedFor: null })).toEqual({
      action: 'reload',
      direction: 'rtl',
    });
    expect(decideDirection({ language: 'en', nativeRtl: true, settled: true, reloadStartedFor: null })).toEqual({
      action: 'reload',
      direction: 'ltr',
    });
    // A stale mark for the other direction does not block a reload.
    expect(decideDirection({ language: 'he', nativeRtl: false, settled: true, reloadStartedFor: 'ltr' }).action).toBe(
      'reload',
    );
  });

  it('asks for a restart instead of reloading in a loop', () => {
    expect(decideDirection({ language: 'fa', nativeRtl: false, settled: true, reloadStartedFor: 'rtl' })).toEqual({
      action: 'prompt',
      direction: 'rtl',
    });
  });
});
