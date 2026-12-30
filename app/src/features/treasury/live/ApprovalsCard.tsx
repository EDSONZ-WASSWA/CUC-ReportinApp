import { router } from 'expo-router';
import { useTranslation } from 'react-i18next';

import { useAuth } from '../../../lib/auth';
import { NeuButton } from '../../../ui/NeuButton';
import { useTreasurerRegistrations } from './api';
import { Line, Panel } from './parts';

/** The pastor's Home card while treasurer registrations wait (L301); nothing is drawn when none does. */
export function ApprovalsCard() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const list = useTreasurerRegistrations(can('treasurers.approve'));
  const n = list.data?.length ?? 0;
  if (n === 0) return null;
  return (
    <Panel testID="approvals-card" title={t('p11.approvals.card_title')} actions={<NeuButton title={t('p11.approvals.card_open')} size="sm" onPress={() => router.push('/(app)/treasurer-approvals' as never)} />}>
      <Line>{t('p11.approvals.card_text', { count: n })}</Line>
    </Panel>
  );
}
