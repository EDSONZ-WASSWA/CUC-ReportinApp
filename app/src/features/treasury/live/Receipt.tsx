import { useState } from 'react';
import { View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useAuth } from '../../../lib/auth';
import { useConfig } from '../../../lib/ConfigProvider';
import { useConfDate } from '../../../lib/useConfDate';
import { todayIn } from '../../../lib/calendar';
import { DatePicker } from '../../../ui/DatePicker';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuInput } from '../../../ui/NeuInput';
import type { Submission } from '../../forms/types';
import { useConferenceReceipt } from './api';
import { Line, useErrorText } from './parts';

/** The "For Official Use Only" record (L305.4): shown to everyone who reads the report; the treasury office records it. */
export function OfficialUse({ submission }: { submission: Submission }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  const cd = useConfDate();
  const errorText = useErrorText();
  const save = useConferenceReceipt(submission.id);
  const [open, setOpen] = useState(false);
  const r = submission.sign_off?.conference_receipt;
  const manages = can('treasury.manage') && submission.status === 'submitted';
  return (
    <View testID="official-use">
      <Line>{r ? t('p11.receipt.recorded', { by: r.received_by ?? '', date: cd.day(r.date ?? '', true), no: r.receipt_no ?? '' }) : t('p11.receipt.none')}</Line>
      {manages ? (
        <View style={{ flexDirection: 'row', gap: 8, marginTop: 8, flexWrap: 'wrap' }}>
          <NeuButton title={t(r ? 'p11.receipt.change' : 'p11.receipt.record')} size="sm" variant="secondary" onPress={() => setOpen(true)} />
          {r ? <NeuButton title={t('p11.receipt.clear')} size="sm" variant="ghost" onPress={() => save.mutate(null)} /> : null}
        </View>
      ) : null}
      {save.error && !open ? <Line>{errorText(save.error)}</Line> : null}
      <Modal visible={open} title={t('p11.receipt.record')} onClose={() => setOpen(false)}>
        {open ? <ReceiptForm submission={submission} busy={save.isPending} error={save.error ? errorText(save.error) : null} onSave={(body) => save.mutate(body, { onSuccess: () => setOpen(false) })} /> : null}
      </Modal>
    </View>
  );
}

function ReceiptForm({ submission, busy, error, onSave }: { submission: Submission; busy: boolean; error: string | null; onSave: (b: { received_by: string; date: string; receipt_no: string }) => void }) {
  const { t } = useTranslation();
  const { user } = useAuth();
  const { calendar } = useConfig();
  const r = submission.sign_off?.conference_receipt;
  const [by, setBy] = useState(r?.received_by ?? user?.name ?? '');
  const [date, setDate] = useState(r?.date ?? todayIn(calendar.timezone));
  const [no, setNo] = useState(r?.receipt_no ?? '');
  return (
    <View>
      <NeuInput label={t('p11.receipt.received_by')} value={by} onChangeText={setBy} />
      <DatePicker label={t('p11.receipt.date')} value={date} onChange={setDate} max={todayIn(calendar.timezone)} />
      <NeuInput label={t('p11.receipt.number')} value={no} onChangeText={setNo} />
      {error ? <Line>{error}</Line> : null}
      <NeuButton title={t('common.save')} loading={busy} disabled={by.trim().length < 2 || !no.trim() || !/^\d{4}-\d{2}-\d{2}$/.test(date)} onPress={() => onSave({ received_by: by.trim(), date, receipt_no: no.trim() })} />
    </View>
  );
}
