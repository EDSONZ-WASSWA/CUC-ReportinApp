import { useTranslation } from 'react-i18next';

import { errorKey, leftParts, timeLeftMs } from './model';
import { withReference } from '../../lib/requestRef';

/** The words of an intervention: the time a grant has left, and a refusal. */
export function useInterventionText() {
  const { t } = useTranslation();
  return {
    left: (expiresAt: string | null | undefined, now: number): string => {
      const parts = leftParts(timeLeftMs(expiresAt, now));
      return parts ? t(`access.left.${parts.key}`, { hours: parts.hours, minutes: parts.minutes }) : '';
    },
    refusal: (error: unknown): string => {
      const key = errorKey(error);
      return key ? withReference(t(`access.error.${key}`), error) : error instanceof Error ? error.message : t('common.error_generic');
    },
  };
}
