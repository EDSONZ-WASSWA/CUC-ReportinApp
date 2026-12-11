import AsyncStorage from '@react-native-async-storage/async-storage';

import { api } from './api';

export type ThemeMode = 'light' | 'dark' | 'system';
export type AppLanguage = 'en' | 'lg';

export type Preferences = {
  language?: AppLanguage;
  theme?: ThemeMode;
  lite_look?: boolean;
};

/**
 * Look-and-feel preferences (spec 7). Before sign-in they live in AsyncStorage
 * (localStorage on web); after sign-in the same keys persist server-side through
 * PATCH me/preferences so they follow the account across devices.
 */
const KEYS = {
  language: 'cuc_pref_language',
  theme: 'cuc_pref_theme',
  lite_look: 'cuc_pref_lite_look',
} as const;

export async function getLocalPreferences(): Promise<Preferences> {
  try {
    const [[, language], [, theme], [, liteLook]] = await AsyncStorage.multiGet([
      KEYS.language,
      KEYS.theme,
      KEYS.lite_look,
    ]);
    return {
      ...(language === 'en' || language === 'lg' ? { language } : {}),
      ...(theme === 'light' || theme === 'dark' || theme === 'system' ? { theme } : {}),
      ...(liteLook === '1' || liteLook === '0' ? { lite_look: liteLook === '1' } : {}),
    };
  } catch {
    return {};
  }
}

export async function setLocalPreferences(prefs: Preferences): Promise<void> {
  const pairs: [string, string][] = [];
  if (prefs.language !== undefined) pairs.push([KEYS.language, prefs.language]);
  if (prefs.theme !== undefined) pairs.push([KEYS.theme, prefs.theme]);
  if (prefs.lite_look !== undefined) pairs.push([KEYS.lite_look, prefs.lite_look ? '1' : '0']);
  if (pairs.length === 0) return;
  try {
    await AsyncStorage.multiSet(pairs);
  } catch {
    // storage unavailable — session-only preference, acceptable
  }
}

/** PATCH me/preferences. Throws ApiError — callers decide whether to surface it. */
export async function pushPreferences(prefs: Preferences): Promise<void> {
  await api('me/preferences', { method: 'PATCH', body: prefs });
}
