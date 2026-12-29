import { router } from 'expo-router';
import { useState } from 'react';
import { View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useConfDate } from '../../../lib/useConfDate';
import { Combobox } from '../../../ui/Combobox';
import { DataTable, type DataColumn } from '../../../ui/DataTable';
import { NeuButton } from '../../../ui/NeuButton';
import { LoadNotice, SkeletonTable } from '../../../ui/states';
import { useExceptions, useWeekly, type ExceptionRow, type Range, type WeekRow } from './api';
import { EXCEPTION_TYPES } from './model';
import { Line, useAmount } from './parts';

const openReport = (id: number | null) => { if (id !== null) router.push(`/(app)/reports/${id}` as never); };

export function Pager({ page, total, perPage, onPage }: { page: number; total: number; perPage: number; onPage: (p: number) => void }) {
  const { t } = useTranslation();
  const pages = Math.max(1, Math.ceil(total / Math.max(1, perPage)));
  if (pages <= 1) return null;
  return (
    <View style={{ flexDirection: 'row', justifyContent: 'center', alignItems: 'center', gap: 12, marginTop: 8 }}>
      <NeuButton title={t('common.back')} size="sm" variant="secondary" disabled={page <= 1} onPress={() => onPage(page - 1)} />
      <Line>{t('p11.common.page', { page, pages })}</Line>
      <NeuButton title={t('common.next')} size="sm" variant="secondary" disabled={page >= pages} onPress={() => onPage(page + 1)} />
    </View>
  );
}

/** Every church's weekly reports, one row per church and Sabbath (L309); a row opens the paper. */
export function WeeklyList({ range, audit, showStatus = true }: { range: Range; audit?: number; showStatus?: boolean }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const { amount } = useAmount();
  const [status, setStatus] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const list = useWeekly({ ...range, page, status: status ?? undefined }, true, audit);
  const columns: DataColumn<WeekRow>[] = [
    { key: 'church', label: t('p11.columns.church'), value: (r) => r.church.name, flex: 1.5 },
    { key: 'sabbath', label: t('p11.columns.sabbath'), value: (r) => cd.day(r.sabbath, true) },
    { key: 'status', label: t('p11.columns.status'), value: (r) => t(`p11.weekly.${r.status}`) },
    { key: 'total', label: t('p11.columns.total'), value: (r) => amount(r.total), numeric: true },
    { key: 'slip', label: t('p11.slip.title'), value: (r) => (r.deposit_slip_missing ? t('p11.slip.missing') : r.deposit_slip_missing === false ? '✓' : '') },
    { key: 'sent', label: t('p11.columns.sent_by'), value: (r) => r.sent_by?.name ?? '' },
  ];
  return (
    <View>
      {showStatus ? (
        <Combobox
          label={t('p11.columns.status')}
          clearable
          value={status}
          onChange={(v) => { setStatus(v); setPage(1); }}
          options={['draft', 'sent', 'final', 'returned', 'not_sent'].map((v) => ({ value: v, label: t(`p11.weekly.${v}`) }))}
        />
      ) : null}
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <DataTable columns={columns} rows={list.data?.data ?? []} rowKey={(r) => `${r.church.id}-${r.sabbath}`} onRowPress={(r) => openReport(r.submission_id)} sortable={false} emptyTitle={t('p11.weekly.empty')} />}
      {list.data ? <Pager page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} /> : null}
    </View>
  );
}

/** The exceptions list (L305.5, L306, L309), filtered by type; a row with a report opens it. */
export function ExceptionsList({ range, audit }: { range: Range; audit?: number }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const [type, setType] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const list = useExceptions({ ...range, page, type: type ?? undefined }, true, audit);
  const columns: DataColumn<ExceptionRow>[] = [
    { key: 'type', label: t('p11.columns.type'), value: (r) => t(`p11.exceptions.${r.type}`), flex: 1.6 },
    { key: 'church', label: t('p11.columns.church'), value: (r) => r.church.name, flex: 1.5 },
    { key: 'sabbath', label: t('p11.columns.sabbath'), value: (r) => cd.day(r.sabbath, true), sortValue: (r) => r.sabbath },
    { key: 'note', label: t('p11.columns.acknowledged_note'), value: (r) => r.acknowledged_note ?? '' },
  ];
  return (
    <View>
      <Combobox label={t('p11.columns.type')} clearable value={type} onChange={(v) => { setType(v); setPage(1); }} options={EXCEPTION_TYPES.map((v) => ({ value: v, label: t(`p11.exceptions.${v}`) }))} />
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <DataTable columns={columns} rows={list.data?.data ?? []} rowKey={(r) => `${r.type}-${r.church.id}-${r.sabbath}`} onRowPress={(r) => openReport(r.submission_id)} defaultSortKey="sabbath" defaultSortDesc emptyTitle={t('p11.exceptions.empty')} />}
      {list.data ? <Pager page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} /> : null}
    </View>
  );
}
