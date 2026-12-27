import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../constants/theme';
import { unsentCount } from '../offline/person';
import { Modal } from '../ui/Modal';
import { NeuButton } from '../ui/NeuButton';
import { useAuth } from './auth';
import { useTheme } from './theme';

/**
 * L206: signing out with unsent changes asks first. `ask` signs out (then runs `after`); render `dialog` once on
 * the screen.
 */
export function useConfirmedSignOut(after: () => void) {
  const { user, signOut } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [unsent, setUnsent] = useState(0);

  const go = async () => {
    setUnsent(0);
    await signOut();
    after();
  };
  const ask = async () => {
    const n = user ? await unsentCount(user.id) : 0;
    if (n > 0) setUnsent(n);
    else await go();
  };

  const dialog = (
    <Modal visible={unsent > 0} title={t('auth.sign_out_unsent_title')} onClose={() => setUnsent(0)}>
      <Text style={[styles.body, { color: theme.text }]}>{t('auth.sign_out_unsent', { count: unsent })}</Text>
      <View style={styles.actions}>
        <NeuButton title={t('common.sign_out')} variant="danger" onPress={() => void go()} />
        <NeuButton title={t('common.cancel')} variant="secondary" onPress={() => setUnsent(0)} />
      </View>
    </Modal>
  );
  return { ask: () => void ask(), dialog };
}

const styles = StyleSheet.create({
  body: { fontFamily: Fonts.body, fontSize: FontSize.base, marginBottom: 12 },
  actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
});
