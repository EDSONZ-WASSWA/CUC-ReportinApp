import { getLocales } from 'expo-localization';
import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';

import en from './en.json';
import lg from './lg.json';

export const SUPPORTED_LANGUAGES = ['en', 'lg'] as const;
export type AppLanguage = (typeof SUPPORTED_LANGUAGES)[number];

const deviceTag = getLocales()[0]?.languageTag ?? 'en';
const deviceLanguage: AppLanguage = deviceTag.toLowerCase().startsWith('lg') ? 'lg' : 'en';

// en.json is the source of truth; lg.json mirrors it and keeps English values
// for keys still awaiting confident translations (docs/luganda-review.md).
void i18n.use(initReactI18next).init({
  resources: {
    en: { translation: en },
    lg: { translation: lg },
  },
  lng: deviceLanguage,
  fallbackLng: 'en',
  interpolation: { escapeValue: false },
  returnNull: false,
});

/** Switch language; persists via preferences (local + PATCH when signed in). */
export async function setAppLanguage(language: AppLanguage): Promise<void> {
  await i18n.changeLanguage(language);
}

export default i18n;
