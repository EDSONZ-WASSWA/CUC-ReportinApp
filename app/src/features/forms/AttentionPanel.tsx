import { useState } from 'react';
import { StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { useConfDate } from '../../lib/useConfDate';
import { clearQueue, type QueuedBatch } from '../../offline/queue';
import { GlassCard } from '../../ui/GlassCard';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { useRequestEdit } from './api';
import { requestReason, showValue, unsentRows } from './attention';
import { editErrorText } from './editErrors';
import type { Submission } from './types';

/**
 * L208.1 "Needs your attention": the unsent values beside the report's current ones, read-only, with "Ask to edit"
 * where the person may ask, and "Discard these changes", the only way queued work is thrown away by hand.
 */
export function AttentionPanel({ submission, queue, names, onReview }: {
  submission: Submission;
  queue: QueuedBatch[];
  names: Record<string, string>;
  onReview: () => void;
}) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const cd = useConfDate();
  const ask = useRequestEdit();
  const [dialog, setDialog] = useState<'ask' | 'discard' | null>(null);
  const [note, setNote] = useState('');

  const rows = unsentRows(submission.definition, submission.answers ?? {}, submission.na_flags, queue, names, t);
  const request = submission.edit_request;
  const soft = [styles.text, { color: theme.textSoft }];

  return (
    <GlassCard style={[styles.card, { borderColor: theme.warnBorder }]}>
      <Text accessibilityRole="header" style={[styles.title, { color: theme.warnText }]}>{t('forms.needs_attention')}</Text>
      <Text style={[styles.text, { color: theme.text }]}>{t('fill.unsent_explain')}</Text>
      {rows.map((r) => (
        <View key={r.path} style={[styles.row, { borderTopColor: theme.border }]}>
          <Text style={[styles.field, { color: theme.text }]}>{r.title}</Text>
          {r.values ? (
            <View style={styles.values}>
              <Text style={[...soft, styles.value]}>{t('fill.unsent_current', { value: showValue(r.current, t, r.field, i18n.language) })}</Text>
              <Text style={[styles.text, styles.value, { color: theme.text }]}>{t('fill.unsent_mine', { value: showValue(r.unsent, t, r.field, i18n.language) })}</Text>
            </View>
          ) : null}
        </View>
      ))}
      {request?.status === 'pending' ? <Text style={soft}>{t('reports.edit_asked_on', { date: cd.dateTime(request.requested_at) })}</Text> : null}
      <View style={styles.actions}>
        {submission.can?.edit ? <NeuButton title={t('fill.unsent_review')} size="sm" onPress={onReview} /> : null}
        {submission.can?.request_edit ? <NeuButton title={t('reports.ask_to_edit')} size="sm" onPress={() => { ask.reset(); setDialog('ask'); }} /> : null}
        <NeuButton title={t('fill.unsent_discard')} variant="secondary" size="sm" onPress={() => setDialog('discard')} />
      </View>

      <Modal visible={dialog === 'ask'} title={t('reports.ask_to_edit_title')} onClose={() => setDialog(null)}>
        <Text style={[...soft, styles.gap]}>{requestReason(rows, '', t)}</Text>
        <TextInput
          value={note}
          onChangeText={setNote}
          accessibilityLabel={t('fill.unsent_request_note')}
          placeholder={t('fill.unsent_request_note')}
          placeholderTextColor={theme.textSoft}
          multiline
          style={[styles.input, { backgroundColor: theme.inputBg, color: theme.text, borderColor: theme.borderStrong }]}
        />
        {ask.error ? <Text accessibilityRole="alert" style={[styles.text, styles.gap, { color: theme.danger }]}>{editErrorText(ask.error, t)}</Text> : null}
        <NeuButton
          title={t('reports.send_request')}
          disabled={ask.isPending}
          onPress={() => ask.mutate({ id: submission.id, reason: requestReason(rows, note, t) }, { onSuccess: () => { setDialog(null); setNote(''); } })}
        />
      </Modal>
      <Modal visible={dialog === 'discard'} title={t('fill.unsent_discard_title')} onClose={() => setDialog(null)}>
        <Text style={[styles.text, styles.gap, { color: theme.text }]}>{t('fill.unsent_discard_confirm', { count: rows.length })}</Text>
        <View style={styles.actions}>
          <NeuButton title={t('common.cancel')} variant="secondary" onPress={() => setDialog(null)} />
          <NeuButton title={t('fill.unsent_discard')} onPress={() => { setDialog(null); void clearQueue(submission.id); }} />
        </View>
      </Modal>
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 10, gap: 8 },
  title: { fontSize: FontSize.base, fontFamily: Fonts.headingSemi },
  text: { fontSize: FontSize.sm, fontFamily: Fonts.body },
  gap: { marginBottom: 8 },
  row: { borderTopWidth: StyleSheet.hairlineWidth, paddingTop: 8, gap: 2 },
  field: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  values: { flexDirection: 'row', flexWrap: 'wrap', columnGap: 16 },
  value: { flexShrink: 1 },
  actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 10, marginTop: 4 },
  input: { borderWidth: 1, borderRadius: Radius.control, padding: 10, minHeight: 80, marginBottom: 8, fontSize: FontSize.sm, fontFamily: Fonts.body },
});
