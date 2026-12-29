/** Requests to delete an account (L254.2): close the account, or refuse with a reason (L256.9). */
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useWrite } from '../../../features/accounts/api';
import { Buttons, Heading, Line, Pager, useFailText } from '../../../features/accounts/parts';
import { lengthOk, requesterName, type AdminDeletionRequest } from '../../../features/privacy/model';
import { useTerms } from '../../../i18n/useTerms';
import { api } from '../../../lib/api';
import { useConfDate } from '../../../lib/useConfDate';
import { GlassCard } from '../../../ui/GlassCard';
import { InlineMessage } from '../../../ui/InlineMessage';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuInput } from '../../../ui/NeuInput';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { EmptyState, LoadNotice, SkeletonList } from '../../../ui/states';

const STATUSES = ['pending', 'closed', 'refused', 'withdrawn'] as const;
type Page = { data: AdminDeletionRequest[]; meta: { total: number; current_page: number; last_page: number } };
type Action = { kind: 'close' | 'refuse'; row: AdminDeletionRequest };

function useWho() {
  const { t } = useTranslation();
  return (row: AdminDeletionRequest) => requesterName(row, (id) => t('deletion.former_user', { id }), (id) => t('deletion.unknown_user', { id }));
}

export default function DeletionRequests() {
  const { t } = useTranslation();
  const who = useWho();
  const terms = useTerms();
  const date = useConfDate();
  const [status, setStatus] = useState<(typeof STATUSES)[number]>('pending');
  const [page, setPage] = useState(1);
  const [action, setAction] = useState<Action | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const list = useQuery({
    queryKey: ['admin-deletion-requests', status, page],
    queryFn: () => api<Page>(`admin/deletion-requests?status=${status}&page=${page}`),
    placeholderData: (previous) => previous,
  });
  const meta = list.data?.meta;

  return (
    <Screen>
      <PageHeader title={t('deletion.queue_title')} description={t('deletion.queue_hint')} />
      <SegmentedControl options={STATUSES.map((s) => ({ value: s, label: t(`deletion.status.${s}`) }))} value={status} onChange={(s) => { setStatus(s as typeof status); setPage(1); setDone(null); }} />
      <View style={styles.gap} />
      {done ? <InlineMessage kind="ok">{done}</InlineMessage> : null}
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={3} /> : null}
      {list.data?.data.length === 0 ? <EmptyState title={t('deletion.none')} /> : null}
      {(list.data?.data ?? []).map((r) => (
        <GlassCard key={r.id} style={styles.card}>
          <Heading>{who(r)}</Heading>
          <Line>{(r.account?.roles ?? []).map((role) => terms.role(role)).join(', ')}</Line>
          <Line>{t('deletion.asked_on', { date: date.dateTime(r.requested_at) })}</Line>
          <Line soft={false}>{r.reason}</Line>
          {r.decided_at ? <Line>{[t(`deletion.status.${r.status}`), date.dateTime(r.decided_at), r.decided_by?.name].filter(Boolean).join(' · ')}</Line> : null}
          {r.note ? <Line>{r.note}</Line> : null}
          {r.status === 'pending' ? (
            <Buttons>
              <NeuButton title={t('deletion.close_account')} variant="danger" accessibilityLabel={`${t('deletion.close_account')}: ${who(r)}`} onPress={() => { setDone(null); setAction({ kind: 'close', row: r }); }} />
              <NeuButton title={t('deletion.refuse')} variant="secondary" accessibilityLabel={`${t('deletion.refuse')}: ${who(r)}`} onPress={() => { setDone(null); setAction({ kind: 'refuse', row: r }); }} />
            </Buttons>
          ) : null}
        </GlassCard>
      ))}
      {meta && meta.last_page > 1 ? <Pager page={meta.current_page} last={meta.last_page} total={meta.total} onPage={setPage} /> : null}
      <Modal visible={action !== null} title={action ? t(action.kind === 'close' ? 'deletion.close_account' : 'deletion.refuse') : ''} onClose={() => setAction(null)}>
        {action ? <Decide key={`${action.kind}-${action.row.id}`} action={action} onDone={(text) => { setAction(null); setDone(text); }} /> : null}
      </Modal>
    </Screen>
  );
}

function Decide({ action, onDone }: { action: Action; onDone: (text: string) => void }) {
  const { t } = useTranslation();
  const who = useWho();
  const failText = useFailText();
  const qc = useQueryClient();
  const write = useWrite();
  const [note, setNote] = useState('');
  const [error, setError] = useState<string | null>(null);
  const close = action.kind === 'close';
  const send = () => {
    setError(null);
    write
      .mutateAsync({ path: `admin/deletion-requests/${action.row.id}/${action.kind}`, body: note.trim() ? { note: note.trim() } : {} })
      .then(() => {
        void qc.invalidateQueries({ queryKey: ['admin-deletion-requests'] });
        void qc.invalidateQueries({ queryKey: ['admin-overview'] });
        onDone(t(close ? 'deletion.closed_done' : 'deletion.refused_done'));
      })
      .catch((e) => setError(failText(e)));
  };
  return (
    <View>
      <Line soft={false}>{t(close ? 'deletion.close_body' : 'deletion.refuse_body', { name: who(action.row) })}</Line>
      <NeuInput label={t(close ? 'deletion.note_optional' : 'deletion.refuse_reason')} value={note} onChangeText={setNote} variant="multiline" maxLength={500} />
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <Buttons>
        <NeuButton
          title={t(close ? 'deletion.close_account' : 'deletion.refuse')}
          variant={close ? 'danger' : 'primary'}
          loading={write.isPending}
          disabled={!close && !lengthOk(note, 3, 500)}
          onPress={send}
        />
      </Buttons>
    </View>
  );
}

const styles = StyleSheet.create({
  gap: { height: 12 },
  card: { marginBottom: 12 },
});
