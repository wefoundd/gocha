import {
  DEFAULT_THEME_PREFERENCE,
  resolveThemeMode,
  themePreferenceFromStored,
} from '../src/theme/themeStore';

describe('theme preference (System / Light / Dark)', () => {
  it('uses the default when nothing (or something unknown) was saved', () => {
    expect(themePreferenceFromStored(null)).toBe(DEFAULT_THEME_PREFERENCE);
    expect(themePreferenceFromStored(undefined)).toBe(DEFAULT_THEME_PREFERENCE);
    expect(themePreferenceFromStored('')).toBe(DEFAULT_THEME_PREFERENCE);
    expect(themePreferenceFromStored('sepia')).toBe(DEFAULT_THEME_PREFERENCE);
  });

  it('keeps the choice saved by older versions (the "Light mode" switch)', () => {
    expect(themePreferenceFromStored('dark')).toBe('dark');
    expect(themePreferenceFromStored('light')).toBe('light');
    expect(themePreferenceFromStored('system')).toBe('system');
  });

  it('draws the device scheme only for System', () => {
    expect(resolveThemeMode('system', 'dark')).toBe('dark');
    expect(resolveThemeMode('system', 'light')).toBe('light');
    expect(resolveThemeMode('system', null)).toBe('light');
    expect(resolveThemeMode('light', 'dark')).toBe('light');
    expect(resolveThemeMode('dark', 'light')).toBe('dark');
  });
});
