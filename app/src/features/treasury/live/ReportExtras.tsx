import { useState } from 'react';
import { View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useAuth } from '../../../lib/auth';
import { useConfDate } from '../../../lib/useConfDate';
import { Combobox } from '../../../ui/Combobox';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuInput } from '../../../ui/NeuInput';
import { label, type Submission } from '../../forms/types';
import { useRaiseFinding, useSubmissionFindings } from './api';
import { DepositSlips } from './DepositSlips';
import { FindingsList } from './FindingsList';
import { cashBookSection, giverColumn, giverText, moneyColumns } from './model';
import { Line, Notice, Panel, useErrorText } from './parts';
import { OfficialUse } from './Receipt';

/** What a sent treasury report shows above the paper (L305, L310): the slips, "Audited", the receipt and the findings. */
export function ReportExtras({ submission }: { submission: Submission }) {
  const { can } = useAuth();
  const { t } = useTranslation();
  const cd = useConfDate();
  const findings = useSubmissionFindings(submission.id);
  const [raising, setRaising] = useState(false);
  const slipField = submission.definition?.sign_off_requires?.find((c) => c.startsWith('attachment:'))?.slice('attachment:'.length);
  const audited = submission.sign_off?.audited;
  const sent = submission.status === 'submitted';
  return (
    <View>
      {audited ? <Notice tone="received" testID="audited">{t('p11.audit.audited_by', { name: audited.by ?? '', date: cd.dateTime(audited.at), period: audited.period ?? '' })}</Notice> : null}
      {slipField ? (
        <Panel title={t('p11.slip.title')}>
          <DepositSlips submission={submission} fieldKey={slipField} mayFill={can('reports.fill.church')} />
        </Panel>
      ) : null}
      {sent ? (
        <Panel title={t('p11.receipt.title')}>
          <OfficialUse submission={submission} />
        </Panel>
      ) : null}
      {(findings.data ?? []).length > 0 ? (
        <View>
          <Line strong>{t('p11.findings.title')}</Line>
          <FindingsList findings={findings.data ?? []} />
        </View>
      ) : null}
      {sent && can('audit.findings.raise') ? (
        <View style={{ marginBottom: 12, alignSelf: 'flex-start' }}>
          <NeuButton title={t('p11.findings.raise')} variant="secondary" onPress={() => setRaising(true)} />
        </View>
      ) : null}
      <Modal visible={raising} title={t('p11.findings.raise')} onClose={() => setRaising(false)}>
        {raising ? <RaiseFinding submission={submission} onDone={() => setRaising(false)} /> : null}
      </Modal>
    </View>
  );
}

/** A note, and optionally a cell of the cash book with its corrected value (L310.4). */
function RaiseFinding({ submission, onDone }: { submission: Submission; onDone: () => void }) {
  const { t } = useTranslation();
  const errorText = useErrorText();
  const raise = useRaiseFinding(submission.id);
  const [note, setNote] = useState('');
  const [row, setRow] = useState<string | null>(null);
  const [column, setColumn] = useState<string | null>(null);
  const [value, setValue] = useState('');
  const book = cashBookSection(submission.definition);
  const rows = (book && Array.isArray(submission.answers?.[book.key]) ? submission.answers![book.key] : []) as Record<string, unknown>[];
  const words = { loose: t('p11.givers.loose'), removed: t('p11.givers.removed') };
  const rowOptions = rows.map((r, i) => ({ value: String(i), label: `${i + 1}. ${giverText(r[giverColumn(book!)!.key], words) ?? ''}` }));
  const columnOptions = book ? [...(book.columns ?? []).filter((c) => c.type === 'integer'), ...moneyColumns(book)].map((c) => ({ value: c.key, label: label(c.label) })) : [];
  const path = book && row !== null && column ? `${book.key}.${row}.${column}` : undefined;
  return (
    <View>
      <NeuInput label={t('p11.findings.note')} value={note} onChangeText={setNote} variant="multiline" />
      {rowOptions.length > 0 ? <Combobox label={t('p11.findings.row')} options={rowOptions} value={row} onChange={setRow} clearable /> : null}
      {row !== null ? <Combobox label={t('p11.findings.cell')} options={columnOptions} value={column} onChange={setColumn} clearable /> : null}
      {path ? <NeuInput label={t('p11.findings.new_value')} value={value} onChangeText={(v) => setValue(v.replace(/[^0-9.]/g, ''))} variant="money" /> : null}
      {raise.error ? <Line>{errorText(raise.error)}</Line> : null}
      <NeuButton
        title={t('p11.findings.raise')}
        loading={raise.isPending}
        disabled={note.trim().length < 2}
        onPress={() => raise.mutate(
          { note: note.trim(), path, correction: path && value !== '' ? { path, value: Number(value) } : undefined },
          { onSuccess: onDone },
        )}
      />
    </View>
  );
}
