/**
 * The giving marker of a section (`personal_data: "giving"`, D2): the one thing that keeps members' giving by
 * name from every viewer outside the D2 roles. Turning it on is a plain switch; turning it off asks first,
 * because new reports of the version would then show the section to everyone who sees the form.
 */
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuToggle } from '../../ui/NeuToggle';

export function GivingMarkerField({ label, value, disabled, onChange, marked }: { label: string; value: unknown; disabled?: boolean; onChange: (v: unknown) => void; marked?: boolean }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [asking, setAsking] = useState(false);
  const on = value === 'giving';
  return (
    <View style={marked ? [styles.marked, { borderColor: theme.danger }] : undefined} testID="giving-marker-field">
      <NeuToggle label={label} value={on} disabled={disabled} onChange={(v) => (v ? onChange('giving') : setAsking(true))} />
      <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.giving_marker_hint')}</Text>
      <Modal visible={asking} onClose={() => setAsking(false)} title={t('builder.giving_marker_remove_title')}>
        <Text style={[styles.text, { color: theme.text }]}>{t('builder.giving_marker_remove')}</Text>
        <View style={styles.buttons}>
          <NeuButton title={t('builder.giving_marker_remove_yes')} variant="danger" onPress={() => { setAsking(false); onChange(undefined); }} />
          <NeuButton title={t('common.cancel')} variant="secondary" onPress={() => setAsking(false)} />
        </View>
      </Modal>
    </View>
  );
}

const styles = StyleSheet.create({
  marked: { borderWidth: 2, borderRadius: 8, padding: 6 },
  hint: { fontSize: FontSize.sm, marginBottom: 8 },
  text: { fontSize: FontSize.base, marginBottom: 12 },
  buttons: { flexDirection: 'row', gap: 8, flexWrap: 'wrap' },
});
