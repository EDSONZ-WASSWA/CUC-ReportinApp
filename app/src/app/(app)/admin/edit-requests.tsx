/** "Ask to edit" requests (L247.2, D35): a paged queue, metadata only; grant, refuse or end a live grant. */
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useEditRequests, useWrite, type EditRequestRow } from '../../../features/accounts/api';
import { editHours, pageOf } from '../../../features/accounts/model';
import { Buttons, ConfirmDialog, Heading, Line, Pager, useFailText, type Ask } from '../../../features/accounts/parts';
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

const STATUSES = ['pending', 'granted', 'refused', 'expired'];

export default function EditRequests() {
  const { t } = useTranslation();
  const date = useConfDate();
  const [status, setStatus] = useState('pending');
  const [page, setPage] = useState(1);
  const list = useEditRequests(status, page);
  const { rows, last, total, page: shown } = pageOf(list.data);
  const [deciding, setDeciding] = useState<{ row: EditRequestRow; action: 'grant' | 'refuse' } | null>(null);
  const [ask, setAsk] = useState<Ask | null>(null);
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(null);
  const write = useWrite();
  const failText = useFailText();

  const send = (id: number, action: string, ok: string, body?: unknown) => {
    setMessage(null);
    void write
      .mutateAsync({ path: `admin/edit-requests/${id}/${action}`, body })
      .then(() => setMessage({ ok: true, text: ok }))
      .catch((e) => setMessage({ ok: false, text: failText(e) }));
  };

  return (
    <Screen>
      <PageHeader title={t('edit_requests.title')} description={t('edit_requests.hint')} />
      <SegmentedControl options={STATUSES.map((s) => ({ value: s, label: t(`edit_requests.tab_${s}`) }))} value={status} onChange={(s) => { setStatus(s); setPage(1); setMessage(null); }} />
      <View style={{ height: 8 }} />
      {message ? <InlineMessage kind={message.ok ? 'ok' : 'error'}>{message.text}</InlineMessage> : null}
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={4} /> : null}
      {list.data && rows.length === 0 ? <EmptyState title={t('edit_requests.none')} /> : null}
      {rows.map((r) => (
        <GlassCard key={r.id} style={styles.card}>
          <Heading>{[r.form_display_name ?? r.form, r.subject, r.period].filter(Boolean).join(' · ')}</Heading>
          {r.reference_no ? <Line>{r.reference_no}</Line> : null}
          <Line soft={false}>{t('edit_requests.asked_by', { name: r.requester?.name ?? '—', date: date.dateTime(r.requested_at) })}</Line>
          <Line soft={false}>{t('accounts.reason_line', { reason: r.reason })}</Line>
          {r.decided_by ? <Line>{t('edit_requests.decided_by', { name: r.decided_by.name, date: date.dateTime(r.decided_at) })}</Line> : null}
          {r.decision_note ? <Line>{t('edit_requests.note_line', { note: r.decision_note })}</Line> : null}
          {r.grant_hours ? <Line>{t('edit_requests.hours_granted', { count: r.grant_hours })}</Line> : null}
          {r.grant_ends_at ? <Line>{t(r.status === 'granted' ? 'edit_requests.open_until' : r.ended_early ? 'edit_requests.ended_early' : 'edit_requests.ended', { date: date.dateTime(r.grant_ends_at) })}</Line> : null}
          {r.status === 'pending' ? (
            <Buttons>
              <NeuButton title={t('edit_requests.grant')} onPress={() => { setMessage(null); setDeciding({ row: r, action: 'grant' }); }} />
              <NeuButton title={t('edit_requests.refuse')} variant="secondary" onPress={() => { setMessage(null); setDeciding({ row: r, action: 'refuse' }); }} />
            </Buttons>
          ) : null}
          {r.status === 'granted' ? (
            <Buttons>
              <NeuButton
                title={t('edit_requests.end_now')}
                variant="danger"
                onPress={() => setAsk({ title: t('edit_requests.end_now'), body: t('edit_requests.end_body', { name: r.requester?.name ?? '—' }), action: t('edit_requests.end_now'), danger: true, run: () => send(r.id, 'end', t('edit_requests.done_end')) })}
              />
            </Buttons>
          ) : null}
        </GlassCard>
      ))}
      <Pager page={shown} last={last} total={total} onPage={setPage} />
      <Modal visible={deciding !== null} title={deciding ? t(`edit_requests.${deciding.action}`) : ''} onClose={() => setDeciding(null)}>
        {deciding ? (
          <Decision
            key={`${deciding.action}-${deciding.row.id}`}
            action={deciding.action}
            onSend={(body) => {
              const { row, action } = deciding;
              setDeciding(null);
              send(row.id, action, t(`edit_requests.done_${action}`), body);
            }}
          />
        ) : null}
      </Modal>
      <ConfirmDialog ask={ask} onClose={() => setAsk(null)} />
    </Screen>
  );
}

function Decision({ action, onSend }: { action: 'grant' | 'refuse'; onSend: (body: unknown) => void }) {
  const { t } = useTranslation();
  const [hours, setHours] = useState('24');
  const [note, setNote] = useState('');
  if (action === 'grant') {
    const value = editHours(hours);
    return (
      <>
        <NeuInput label={t('edit_requests.hours')} variant="number" value={hours} onChangeText={setHours} helper={t('edit_requests.hours_hint')} />
        <NeuButton title={t('edit_requests.grant')} disabled={value === null} onPress={() => onSend({ hours: value })} />
      </>
    );
  }
  return (
    <>
      <NeuInput label={t('edit_requests.note')} variant="multiline" value={note} onChangeText={setNote} maxLength={500} />
      <NeuButton title={t('edit_requests.refuse')} variant="danger" onPress={() => onSend({ note: note.trim() || undefined })} />
    </>
  );
}

const styles = StyleSheet.create({ card: { marginTop: 8 } });
