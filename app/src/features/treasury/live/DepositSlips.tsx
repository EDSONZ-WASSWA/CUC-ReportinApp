import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import { useQueryClient } from '@tanstack/react-query';

import { ApiError } from '../../../lib/api';
import { useConfig } from '../../../lib/ConfigProvider';
import { useConfDate } from '../../../lib/useConfDate';
import { todayIn } from '../../../lib/calendar';
import { isOnline } from '../../../offline/net';
import { DatePicker } from '../../../ui/DatePicker';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuInput } from '../../../ui/NeuInput';
import { pickAttachmentFile, uploadAttachment } from '../../forms/upload';
import type { Submission } from '../../forms/types';
import { useRemoveSlip, useUpdateSlip } from './api';
import { Line, Notice, useAmount, useErrorText } from './parts';

type Slip = NonNullable<Submission['attachments']>[number];

/** A slip can be added or changed until the report is final (L305.2), by whoever fills the report. */
export function slipsEditable(submission: Submission, mayFill: boolean): boolean {
  return mayFill && !submission.sign_off?.finalised_at && !submission.sign_off?.audited;
}

/** The deposit slips of a week (L305.2): a photo or a PDF, with the banking date and the amount. */
export function DepositSlips({ submission, fieldKey, mayFill }: { submission: Submission; fieldKey: string; mayFill: boolean }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const { money } = useAmount();
  const errorText = useErrorText();
  const remove = useRemoveSlip(submission.id);
  const [editing, setEditing] = useState<Slip | 'new' | null>(null);
  const slips = (submission.attachments ?? []).filter((a) => a.field_key === fieldKey);
  const editable = slipsEditable(submission, mayFill);
  return (
    <View testID="deposit-slips">
      {slips.length === 0 ? <Notice testID="slip-missing">{t('p11.slip.missing')}</Notice> : null}
      {slips.map((s) => (
        <View key={s.id} style={styles.row}>
          <Line style={styles.text}>
            {[s.mime === 'application/pdf' ? 'PDF' : t('p11.slip.photo'), s.banking_date ? cd.day(s.banking_date, true) : null, s.amount ? money(s.amount) : null].filter(Boolean).join(' · ')}
          </Line>
          {editable ? <NeuButton title={t('p11.slip.edit')} size="sm" variant="ghost" onPress={() => setEditing(s)} /> : null}
          {editable ? <NeuButton title={t('p11.slip.remove')} size="sm" variant="ghost" onPress={() => remove.mutate(s.id)} /> : null}
        </View>
      ))}
      {remove.error ? <Line>{errorText(remove.error)}</Line> : null}
      {editable ? <NeuButton title={t('p11.slip.add')} variant="secondary" onPress={() => setEditing('new')} /> : null}
      <Modal visible={editing !== null} title={t(editing === 'new' ? 'p11.slip.add' : 'p11.slip.edit')} onClose={() => setEditing(null)}>
        {editing !== null ? <SlipForm submission={submission} fieldKey={fieldKey} slip={editing === 'new' ? null : editing} onDone={() => setEditing(null)} /> : null}
      </Modal>
    </View>
  );
}

function SlipForm({ submission, fieldKey, slip, onDone }: { submission: Submission; fieldKey: string; slip: Slip | null; onDone: () => void }) {
  const { t } = useTranslation();
  const { calendar } = useConfig();
  const errorText = useErrorText();
  const qc = useQueryClient();
  const update = useUpdateSlip(submission.id);
  const [date, setDate] = useState(slip?.banking_date ?? '');
  const [amount, setAmount] = useState(slip?.amount ? slip.amount.replace(/\.?0+$/, '') : '');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const valid = /^\d{4}-\d{2}-\d{2}$/.test(date) && /^\d{1,16}(\.\d{1,4})?$/.test(amount) && Number(amount) > 0;

  const save = async () => {
    setError(null);
    if (slip) {
      update.mutate({ id: slip.id, banking_date: date, amount }, { onSuccess: onDone, onError: (e) => setError(errorText(e)) });
      return;
    }
    if (!(await isOnline())) { setError(t('fill.attach_offline')); return; }
    setBusy(true);
    try {
      const file = await pickAttachmentFile();
      await uploadAttachment(submission.id, fieldKey, file, { banking_date: date, amount });
      await qc.invalidateQueries({ queryKey: ['submission', submission.id] });
      onDone();
    } catch (e) {
      if (!(e instanceof ApiError && e.code === 'cancelled')) setError(errorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <View>
      <DatePicker label={t('p11.slip.banking_date')} value={date} onChange={setDate} max={todayIn(calendar.timezone)} />
      <NeuInput label={t('p11.slip.amount')} value={amount} onChangeText={(v) => setAmount(v.replace(/[^0-9.]/g, ''))} variant="money" />
      {error ? <Line>{error}</Line> : null}
      <NeuButton title={slip ? t('common.save') : t('p11.slip.choose_file')} loading={busy || update.isPending} disabled={!valid} onPress={() => void save()} />
    </View>
  );
}

const styles = StyleSheet.create({ row: { flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', gap: 8, marginBottom: 6 }, text: { flexGrow: 1 } });
