import { router } from 'expo-router';
import { useTranslation } from 'react-i18next';

import { mayOpenAnalysis } from '../../../lib/adminAccess';
import { useAuth } from '../../../lib/auth';
import { NeuButton } from '../../../ui/NeuButton';

/** The way to the Sabbath collections analysis (#20) for whoever the server lets read it (L316.5). Not a menu entry. */
export function AnalysisButton() {
  const { user } = useAuth();
  const { t } = useTranslation();
  if (!mayOpenAnalysis(user)) return null;
  return <NeuButton title={t('p11.analysis.title')} size="sm" variant="secondary" onPress={() => router.push('/(app)/treasury/analysis' as never)} />;
}
