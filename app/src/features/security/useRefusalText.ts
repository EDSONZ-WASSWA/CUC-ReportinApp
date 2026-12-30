import { useTranslation } from 'react-i18next';

import { useConfig } from '../../lib/ConfigProvider';
import { formatDateTime } from '../../lib/format';
import { refusal } from '../../lib/secondStep';
import { withReference } from '../../lib/requestRef';

/** A second-step refusal as one sentence, with the time it lifts when the server names one. */
export function useRefusalText(): (error: unknown) => string {
  const { t, i18n } = useTranslation();
  const { config } = useConfig();
  return (error) => {
    if ((error as { code?: string } | null)?.code === 'temporary_password_expired') return t('auth.temporary_password_expired');
    const r = refusal(error);
    if (!r.key) return error instanceof Error ? error.message : t('common.error_generic');
    const text = t(`second_step.error.${r.key}`, r.params);
    return withReference(r.until ? `${text} ${t('second_step.error.until', { date: formatDateTime(r.until, i18n.language, config.signed_in?.calendar.timezone) })}` : text, error);
  };
}
