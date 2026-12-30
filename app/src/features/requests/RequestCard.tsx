/**
 * One form request of the owner's unit (D4): what was asked, where it stands (open, building, in review,
 * approved, published), the paper scans attached, and what the owner may still do. Phone-first: the
 * timeline wraps, buttons are 44 px.
 */
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../constants/theme';
import { ApiError } from '../../lib/api';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { InlineMessage } from '../../ui/InlineMessage';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { useDay } from '../../hooks/use-day';
import { downloadExport } from '../reports/download';
import type { FormRequest } from '../builder/api';
import { useRemoveRequestFile, useWithdrawRequest } from './api';
import { canAddScans, isClosed, timeline } from './model';
import { MAX_SCANS, pickAndUploadScan } from './scans';
import { formName } from '../../lib/formName';
import { useQueryClient } from '@tanstack/react-query';
import { withReference } from '../../lib/requestRef';

const kb = (n: number) => (n >= 1024 * 1024 ? `${(n / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);

export function RequestCard({ request: r }: { request: FormRequest }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const qc = useQueryClient();
  const withdraw = useWithdrawRequest();
  const removeFile = useRemoveRequestFile();
  const day = useDay();
  const [busy, setBusy] = useState(false);
  const [confirmWithdraw, setConfirmWithdraw] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const closed = isClosed(r.status);
  const steps = timeline(r.status);

  const addScan = async () => {
    setError(null);
    setBusy(true);
    try {
      await pickAndUploadScan(r.id);
      await qc.invalidateQueries({ queryKey: ['form-requests'] });
    } catch (e) {
      if (!(e instanceof ApiError && e.code === 'cancelled')) setError(e instanceof ApiError ? withReference(t(`builder.err.${e.code}`, { defaultValue: e.message }), e) : t('builder.req.scan_failed'));
    } finally {
      setBusy(false);
    }
  };

  const openFile = async (id: number, name: string) => {
    setError(null);
    try { await downloadExport(`form-requests/${r.id}/files/${id}`, name); } catch (e) { setError(withReference(t('builder.req.scan_failed'), e)); }
  };

  return (
    <GlassCard style={styles.card}>
      <View style={styles.head}>
        <Text style={[styles.title, { color: theme.text }]}>{r.title}</Text>
        <Text style={[styles.kind, { color: theme.accent, borderColor: theme.accent }]}>{t(`builder.req.kind.${r.kind}`)}</Text>
      </View>
      <Text style={[styles.meta, { color: theme.textSoft }]}>
        {r.unit.name}{r.form ? ` · ${formName(r.form)}` : ''} · {day(r.created_at)}
      </Text>
      {r.details ? <Text style={[styles.details, { color: theme.text }]}>{r.details}</Text> : null}

      {r.status === 'declined' || r.status === 'withdrawn' ? (
        <Text style={[styles.exit, { color: r.status === 'declined' ? theme.danger : theme.textSoft }]}>
          {t(`builder.req.status.${r.status}`)}{r.decision_note ? `: ${r.decision_note}` : ''}
        </Text>
      ) : (
        <View style={styles.steps} accessibilityRole="progressbar" accessibilityLabel={t('builder.req.progress')} accessibilityValue={{ text: t(`builder.req.status.${r.status}`) }}>
          {steps.map(({ step, state }) => (
            <View key={step} style={styles.step}>
              <View style={[styles.dot, { borderColor: state === 'todo' ? theme.borderStrong : theme.accent, backgroundColor: state === 'done' ? theme.accent : state === 'current' ? theme.surface1 : 'transparent' }]} />
              <Text style={[styles.stepText, { color: state === 'todo' ? theme.textSoft : theme.text, fontWeight: state === 'current' ? '800' : '500' }]}>{t(`builder.req.status.${step}`)}</Text>
            </View>
          ))}
        </View>
      )}

      <Text style={[styles.sub, { color: theme.text }]}>{t('builder.req.scans', { count: r.files.length })}</Text>
      {r.files.map((f) => (
        <View key={f.id} style={styles.file}>
          <Text style={[styles.fileName, { color: theme.link }]} numberOfLines={1} accessibilityRole="link" onPress={() => void openFile(f.id, f.name)}>{f.name}</Text>
          <Text style={[styles.meta, { color: theme.textSoft }]}>{kb(f.size)}</Text>
          {r.status === 'open' ? <NeuButton title={t('common.delete')} variant="ghost" size="sm" onPress={() => { setError(null); removeFile.mutate({ id: r.id, file: f.id }, { onError: () => setError(t('builder.req.scan_remove_failed')) }); }} /> : null}
        </View>
      ))}
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <View style={styles.buttons}>
        {canAddScans(r.status) ? <NeuButton title={t('builder.req.add_scan')} variant="secondary" onPress={() => void addScan()} loading={busy} disabled={r.files.length >= MAX_SCANS} /> : null}
        {!closed ? <NeuButton title={t('builder.req.withdraw')} variant="ghost" size="sm" flushStart={!canAddScans(r.status)} onPress={() => setConfirmWithdraw(true)} loading={withdraw.isPending} /> : null}
      </View>
      {canAddScans(r.status) ? <Text style={[styles.meta, { color: theme.textSoft }]}>{t('builder.req.scan_hint', { max: MAX_SCANS })}</Text> : null}
      <Modal visible={confirmWithdraw} onClose={() => setConfirmWithdraw(false)} title={t('builder.req.withdraw')}>
        <Text style={[styles.details, { color: theme.text }]}>{t('builder.req.withdraw_confirm')}</Text>
        <View style={styles.buttons}>
          <NeuButton
            title={t('builder.req.withdraw')}
            variant="danger"
            loading={withdraw.isPending}
            onPress={() => {
              setError(null);
              withdraw.mutate(r.id, {
                onSuccess: () => setConfirmWithdraw(false),
                onError: (e) => { setConfirmWithdraw(false); setError(e instanceof ApiError ? withReference(t(`builder.err.${e.code}`, { defaultValue: e.message }), e) : t('builder.actions.failed')); },
              });
            }}
          />
          <NeuButton title={t('common.cancel')} variant="secondary" onPress={() => setConfirmWithdraw(false)} />
        </View>
      </Modal>
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  head: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: 8 },
  title: { flex: 1, fontSize: FontSize.base, fontWeight: '800' },
  kind: { fontSize: FontSize.xs, fontWeight: '800', borderWidth: 1, paddingHorizontal: 8, paddingVertical: 2 },
  meta: { fontSize: FontSize.sm, marginTop: 2 },
  details: { fontSize: FontSize.sm, marginVertical: 8 },
  exit: { fontSize: FontSize.sm, fontWeight: '700', marginVertical: 8 },
  steps: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, marginVertical: 10 },
  step: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  dot: { width: 14, height: 14, borderRadius: 7, borderWidth: 2 },
  stepText: { fontSize: FontSize.sm },
  sub: { fontSize: FontSize.sm, fontWeight: '800', marginTop: 6 },
  file: { flexDirection: 'row', alignItems: 'center', gap: 8, minHeight: 44 },
  fileName: { flex: 1, fontSize: FontSize.sm, fontWeight: '600' },
  buttons: { flexDirection: 'row', gap: 8, marginTop: 8, flexWrap: 'wrap' },
});
