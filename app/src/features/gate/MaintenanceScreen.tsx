import { useTranslation } from 'react-i18next';

import type { Maintenance } from '../../lib/appGate';
import { useConfig } from '../../lib/ConfigProvider';
import { formatDateTime } from '../../lib/format';
import { BlockingScreen } from '../../ui/BlockingScreen';
import { NeuButton } from '../../ui/NeuButton';

/** L274.3: the message in the app's language (English when no Luganda was written) and the expected end. */
export function MaintenanceScreen({ maintenance, onStaffSignIn }: { maintenance: Maintenance; onStaffSignIn?: () => void }) {
  const { t, i18n } = useTranslation();
  const { config } = useConfig();
  const message = (i18n.language === 'lg' ? maintenance.message.lg : null) ?? maintenance.message.en;
  const until = maintenance.expected_end_at
    ? t('maintenance.expected', { when: formatDateTime(maintenance.expected_end_at, i18n.language, config.signed_in?.calendar.timezone) })
    : null;
  return (
    <BlockingScreen title={t('maintenance.title')} lines={[message, ...(until ? [until] : []), t('maintenance.kept'), t('maintenance.checking')].filter(Boolean)}>
      {onStaffSignIn ? <NeuButton title={t('maintenance.staff_sign_in')} variant="ghost" onPress={onStaffSignIn} /> : null}
    </BlockingScreen>
  );
}
