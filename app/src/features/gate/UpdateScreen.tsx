import { Linking } from 'react-native';
import { useTranslation } from 'react-i18next';

import type { UpdateNeeded } from '../../lib/appGate';
import { BlockingScreen } from '../../ui/BlockingScreen';
import { NeuButton } from '../../ui/NeuButton';

/** L274.4: this build is too old for the server; the only way on is the store. */
export function UpdateScreen({ update, version }: { update: UpdateNeeded; version: string | null }) {
  const { t } = useTranslation();
  const url = update.store_url;
  return (
    <BlockingScreen
      title={t('app_update.title')}
      lines={[
        t('app_update.body'),
        ...(version && update.min_version ? [t('app_update.versions', { version: version.split('+')[0], min: update.min_version })] : []),
        t('app_update.kept'),
        ...(url ? [] : [t('app_update.no_store')]),
      ]}
    >
      {url ? <NeuButton title={t('app_update.open_store')} onPress={() => void Linking.openURL(url).catch(() => undefined)} /> : null}
    </BlockingScreen>
  );
}
