import { useTranslation } from 'react-i18next';

import { BlockingScreen } from '../../ui/BlockingScreen';
import { NeuButton } from '../../ui/NeuButton';
import type { LockScreenKind } from './model';

/** The lock, the "set up a screen lock" shown while signing out (L283.9) and the one warning, with no native module so the gallery can show them. */
export function LockScreen({ kind, onUnlock, onContinue, onSignOut }: {
  kind: Exclude<LockScreenKind, 'open'>;
  onUnlock: () => void;
  onContinue: () => void;
  onSignOut: () => void;
}) {
  const { t } = useTranslation();
  return (
    <BlockingScreen title={t(`app_lock.${kind}_title`)} lines={[t(`app_lock.${kind}_body`)]}>
      {kind === 'locked' ? <NeuButton title={t('app_lock.unlock')} onPress={onUnlock} /> : null}
      {kind === 'warn' ? <NeuButton title={t('common.continue')} onPress={onContinue} /> : null}
      {kind === 'locked' ? <NeuButton title={t('common.sign_out')} variant="ghost" onPress={onSignOut} /> : null}
    </BlockingScreen>
  );
}
