import { router } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useAuth } from '../../../lib/auth';
import { useConfDate } from '../../../lib/useConfDate';
import { NeuButton } from '../../../ui/NeuButton';
import { useFindingAction, type Finding } from './api';
import { Line, Panel, Pill, ReasonDialog, useAmount, useErrorText } from './parts';
import { pathWords, giverText, isRemovedRow } from './model';

/**
 * Audit findings (L310.4): the note, the proposed correction, and the step that is the caller's: the treasurer
 * accepts or disputes an open one; the district pastor or an associate confirms the answered one.
 */
export function FindingsList({ findings, openReport, describe }: { findings: readonly Finding[]; openReport?: boolean; describe?: (path: string) => string | null }) {
  return (
    <View>
      {findings.map((f) => <FindingCard key={f.id} finding={f} openReport={openReport} describe={describe} />)}
    </View>
  );
}

const TONE = { open: 'due_soon', accepted: 'draft', disputed: 'returned', closed: 'received' } as const;

function FindingCard({ finding: f, openReport, describe }: { finding: Finding; openReport?: boolean; describe?: (path: string) => string | null }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  const cd = useConfDate();
  const errorText = useErrorText();
  const action = useFindingAction();
  const [asking, setAsking] = useState<'accept' | 'dispute' | 'confirm' | null>(null);
  const words = { loose: t('p11.givers.loose'), removed: t('p11.givers.removed') };
  const { amount } = useAmount();
  // A cash book cell reads as its row and column; without the report's definition another path reads as its words.
  const cell = (path: string) => {
    if (isRemovedRow(path, f.row_removed)) return t('p11.findings.removed_row');
    const named = describe?.(path);
    if (named) return named;
    const m = /^cash_book\.(\d+)\.(.+)$/.exec(path);
    return m ? t('p11.findings.cell_name', { row: Number(m[1]) + 1, column: m[2].replace(/^fund_/, '').replace(/_/g, ' ') }) : pathWords(path);
  };
  const value = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : giverText(v, words) ?? (typeof v === 'object' ? JSON.stringify(v) : typeof v === 'number' ? amount(v) : typeof v === 'boolean' ? t(v ? 'common.yes' : 'common.no') : String(v)));

  const answer = f.status === 'open' && can('audit.findings.answer');
  const confirm = (f.status === 'accepted' || f.status === 'disputed') && can('audit.findings.confirm');
  const run = (note: string) => {
    const done = { onSuccess: () => setAsking(null) };
    if (asking === 'confirm') action.mutate({ id: f.id, action: 'confirm', body: note ? { note } : {} }, done);
    else action.mutate({ id: f.id, action: 'answer', body: { response: asking, note } }, done);
  };

  return (
    <Panel title={f.church?.name} testID={`finding-${f.id}`}>
      <Pill tone={TONE[f.status]} label={t(`p11.findings.status_${f.status}`)} />
      <Line>{f.note}</Line>
      {f.correction ? <Line soft>{t('p11.findings.correction', { path: cell(f.correction.path), from: value(f.correction.old), to: value(f.correction.new) })}</Line> : null}
      <Line soft>{t('p11.findings.raised_by', { name: f.raised_by?.name ?? '', date: cd.dateTime(f.raised_at) })}</Line>
      {f.answer ? <Line soft>{t(`p11.findings.answered_${f.answer.response}`, { name: f.answer.by?.name ?? '', note: f.answer.note })}</Line> : null}
      {f.confirmed ? <Line soft>{t(f.outcome === 'applied' ? 'p11.findings.applied' : 'p11.findings.not_applied', { name: f.confirmed.by?.name ?? '' })}</Line> : null}
      <View style={styles.actions}>
        {openReport ? <NeuButton title={t('p11.findings.open_report')} variant="secondary" size="sm" onPress={() => router.push(`/(app)/reports/${f.submission_id}` as never)} /> : null}
        {answer ? <NeuButton title={t('p11.findings.accept')} size="sm" onPress={() => setAsking('accept')} /> : null}
        {answer ? <NeuButton title={t('p11.findings.dispute')} variant="secondary" size="sm" onPress={() => setAsking('dispute')} /> : null}
        {confirm ? <NeuButton title={t('p11.findings.confirm')} size="sm" onPress={() => setAsking('confirm')} /> : null}
      </View>
      <ReasonDialog
        visible={asking !== null}
        title={asking ? t(`p11.findings.${asking}`) : ''}
        label={t('p11.findings.note')}
        confirmTitle={asking ? t(`p11.findings.${asking}`) : ''}
        optional={asking === 'confirm'}
        busy={action.isPending}
        error={action.error ? errorText(action.error) : null}
        onConfirm={run}
        onClose={() => { setAsking(null); action.reset(); }}
      />
    </Panel>
  );
}

const styles = StyleSheet.create({ actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 10 } });
