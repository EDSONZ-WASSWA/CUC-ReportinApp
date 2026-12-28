import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { clearQueue } from '../../offline/queue';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';

/** "Discard these changes" (L208.1): counted and confirmed, the only way queued work is thrown away by hand. */
export function DiscardQueued({ submissionId, count, onDiscarded }: { submissionId: number; count: number; onDiscarded?: () => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [asking, setAsking] = useState(false);
  return (
    <>
      <NeuButton title={t('fill.unsent_discard')} variant="secondary" size="sm" onPress={() => setAsking(true)} />
      <Modal visible={asking} title={t('fill.unsent_discard_title')} onClose={() => setAsking(false)}>
        <Text style={[styles.text, { color: theme.text }]}>{t('fill.unsent_discard_confirm', { count })}</Text>
        <View style={styles.actions}>
          <NeuButton title={t('common.cancel')} variant="secondary" onPress={() => setAsking(false)} />
          <NeuButton title={t('fill.unsent_discard')} onPress={() => { setAsking(false); void clearQueue(submissionId).then(onDiscarded); }} />
        </View>
      </Modal>
    </>
  );
}

const styles = StyleSheet.create({
  text: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 8 },
  actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 10, marginTop: 4 },
});
