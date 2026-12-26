import { useTranslation } from 'react-i18next';

/** The `locale` the API takes for labels it draws (D43): English or Luganda; anything else is left to the server's default. */
export function localeParam(language: string | undefined): 'en' | 'lg' | undefined {
  return language === 'en' || language === 'lg' ? language : undefined;
}

export function useLocaleParam() {
  const { i18n } = useTranslation();
  return localeParam(i18n.language);
}
