import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { formName } from '../../lib/formName';
import { useTheme } from '../../lib/theme';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuTextArea } from '../../ui/NeuTextArea';
import { useWaive } from './api';
import type { RosterEntry } from './departmentModel';
import { WAIVE_REASON, waiverBody, waiveState } from './waive';

/** L225.5 (D64): "Waive" on a report not sent, the reason on a waived one, and the undo. The server says who may. */
export function WaiveControl({ entry, subject }: { entry: RosterEntry; subject: { type: 'district' | 'zone'; id: number; name: string } }) {
  const state = waiveState(entry);
  if (state.kind === 'none') return null;
  return <Control entry={entry} subject={subject} state={state} />;
}

function Control({ entry, subject, state }: {
  entry: RosterEntry;
  subject: { type: 'district' | 'zone'; id: number; name: string };
  state: Exclude<ReturnType<typeof waiveState>, { kind: 'none' }>;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { waive, undo } = useWaive();
  const [asking, setAsking] = useState(false);
  const [reason, setReason] = useState('');
  const body = waiverBody(entry, subject, reason);
  const what = `${formName(entry.form)} · ${subject.name} · ${entry.period.label}`;

  if (state.kind === 'waived') {
    return (
      <View style={styles.row}>
        <Text style={[styles.reason, { color: theme.textSoft }]}>{t('reports.waive_reason_line', { reason: state.reason })}</Text>
        {state.canUndo ? (
          <NeuButton title={t('reports.waive_undo')} variant="secondary" size="sm" disabled={undo.isPending} onPress={() => undo.mutate(state.waiverId)} accessibilityLabel={`${t('reports.waive_undo')}: ${what}`} />
        ) : null}
        {undo.error ? <Text accessibilityRole="alert" style={[styles.reason, { color: theme.danger }]}>{undo.error.message}</Text> : null}
      </View>
    );
  }
  return (
    <View style={styles.row}>
      <NeuButton title={t('reports.waive')} variant="secondary" size="sm" onPress={() => { waive.reset(); setReason(''); setAsking(true); }} accessibilityLabel={`${t('reports.waive')}: ${what}`} />
      <Modal visible={asking} title={t('reports.waive_title')} onClose={() => setAsking(false)}>
        <Text style={[styles.what, { color: theme.text }]}>{what}</Text>
        <NeuTextArea label={t('reports.waive_reason')} value={reason} onChangeText={setReason} maxLength={WAIVE_REASON.max} helper={t('reports.waive_hint')} />
        {waive.error ? <Text accessibilityRole="alert" style={[styles.what, { color: theme.danger }]}>{waive.error.message}</Text> : null}
        <NeuButton title={t('reports.waive')} disabled={!body || waive.isPending} onPress={() => { if (body) waive.mutate(body, { onSuccess: () => setAsking(false) }); }} />
      </Modal>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'flex-end', gap: 10, paddingHorizontal: 4, paddingBottom: 6 },
  reason: { flexGrow: 1, flexShrink: 1, fontSize: FontSize.xs, fontFamily: Fonts.body },
  what: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 10 },
});
