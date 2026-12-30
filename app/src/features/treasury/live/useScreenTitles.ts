import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';

import type { FormDefinition } from '../../forms/types';
import { screenTitles } from './model';

/** The definition as the screens show it: the weekly report's untitled parts named (`screenTitles`). */
export function useScreenTitles<T extends FormDefinition | undefined>(definition: T): T {
  const { t } = useTranslation();
  return useMemo(
    () => (definition
      ? (screenTitles(definition, { cashBook: t('p11.sections.cash_book'), cashCount: t('p11.sections.cash_count'), totals: t('p11.sections.totals'), signatures: t('p11.sections.signatures') }) as T)
      : definition),
    [definition, t],
  );
}
