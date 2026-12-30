import { router } from 'expo-router';
import { useState } from 'react';
import { View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useConfDate } from '../../../lib/useConfDate';
import { DataTable, type DataColumn } from '../../../ui/DataTable';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { LoadNotice, SkeletonTable } from '../../../ui/states';
import { TRUST_LOCAL_KEYS, useLedger, useWorkspace, type Range, type Reconciliation, type Remittances, type TrendRow, type Trends, type TrustLocal } from './api';
import { Line, useAmount } from './parts';
import { Pager } from './WeeklyLists';
import { periodName } from './workspaceRows';

/** A row of a workspace table: the cells by column key, already worded. `open` is the report a row leads to. */
type Cells = { key: string; open?: number; [column: string]: string | number | undefined };
type Column = { key: string; label: string; money?: boolean };

/** The server orders the rows, so none of these tables sorts them; its totals are the last row. */
function Table({ columns, rows }: { columns: Column[]; rows: Cells[] }) {
  const { t } = useTranslation();
  const table: DataColumn<Cells>[] = columns.map((c) => ({ key: c.key, label: c.label, value: (r) => r[c.key] ?? '—', numeric: c.money }));
  return <DataTable columns={table} rows={rows} rowKey={(r) => r.key} sortable={false} emptyTitle={t('p11.workspace.empty')} onRowPress={(r) => { if (r.open) router.push(`/(app)/reports/${r.open}` as never); }} />;
}

/** A 4-place figure in the conference's way, or a dash. */
function useFigure() {
  const { amount } = useAmount();
  return (v: string | null | undefined) => (v === null || v === undefined ? '—' : amount(v));
}

export function LedgerTable({ range }: { range: Range }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const figure = useFigure();
  const [by, setBy] = useState<'fund' | 'church'>('fund');
  const list = useLedger({ ...range, by });
  const money = (key: string, label: string): Column => ({ key, label, money: true });
  let columns: Column[] = [];
  let rows: Cells[] = [];
  const data = list.data;
  if (data?.by === 'fund') {
    columns = [{ key: 'name', label: t('p11.columns.fund') }, ...data.months.map((m) => money(m, periodName(m, cd.month))), money('total', t('p11.columns.total'))];
    const cells = (months: Record<string, string>) => Object.fromEntries(data.months.map((m) => [m, figure(months[m])]));
    rows = data.rows.map((r) => ({ key: r.fund, name: r.label, ...cells(r.months), total: figure(r.total) }));
    if (rows.length) rows.push({ key: '_total', name: t('p11.columns.total'), ...cells(data.totals.months), total: figure(data.totals.total) });
  } else if (data) {
    columns = [{ key: 'name', label: t('p11.columns.church') }, { key: 'district', label: t('p11.columns.district') }, ...data.funds.map((f) => money(`f_${f.fund}`, f.label)), money('total', t('p11.columns.total'))];
    const cells = (funds: Record<string, string>) => Object.fromEntries(data.funds.map((f) => [`f_${f.fund}`, figure(funds[f.fund])]));
    rows = data.rows.map((r) => ({ key: String(r.church.id), name: r.church.name, district: r.district?.name, ...cells(r.funds), total: figure(r.total) }));
    if (rows.length) rows.push({ key: '_total', name: t('p11.columns.total'), district: '', ...cells(data.totals.funds), total: figure(data.totals.total) });
  }
  return (
    <View>
      <SegmentedControl accessibilityLabel={t('p11.workspace.ledger')} value={by} onChange={(v) => setBy(v as 'fund' | 'church')} options={[{ value: 'fund', label: t('p11.workspace.by_fund') }, { value: 'church', label: t('p11.workspace.by_church') }]} />
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <Table columns={columns} rows={rows} />}
    </View>
  );
}

export function TrustLocalTable({ range }: { range: Range }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const figure = useFigure();
  const list = useWorkspace<TrustLocal>('trust-local', range);
  const figures = (row: TrustLocal['totals']) => Object.fromEntries(TRUST_LOCAL_KEYS.map((k) => [k, figure(row[k])]));
  const columns: Column[] = [{ key: 'month', label: t('p11.columns.month') }, ...TRUST_LOCAL_KEYS.map((k) => ({ key: k, label: t(`p11.columns.${k}`), money: true }))];
  const rows: Cells[] = (list.data?.data ?? []).map((r) => ({ key: r.month, ...figures(r), month: periodName(r.month, cd.month) }));
  if (list.data && rows.length) rows.push({ key: '_total', ...figures(list.data.totals), month: t('p11.columns.total') });
  return (
    <View>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <Table columns={columns} rows={rows} />}
    </View>
  );
}

export function RemittancesTable({ range }: { range: Range }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const figure = useFigure();
  const [page, setPage] = useState(1);
  const list = useWorkspace<Remittances>('remittances', { ...range, page });
  const columns: Column[] = [
    { key: 'church', label: t('p11.columns.church') },
    { key: 'district', label: t('p11.columns.district') },
    { key: 'month', label: t('p11.columns.month') },
    { key: 'weeks', label: t('p11.columns.weeks_final') },
    { key: 'due', label: t('p11.columns.due'), money: true },
    { key: 'received', label: t('p11.columns.received'), money: true },
    { key: 'outstanding', label: t('p11.columns.outstanding'), money: true },
    { key: 'receipts', label: t('p11.columns.receipts') },
  ];
  const rows: Cells[] = (list.data?.data ?? []).map((r) => ({
    key: `${r.church.id}-${r.month}`, church: r.church.name, district: r.district?.name, month: periodName(r.month, cd.month),
    weeks: `${r.received_weeks} / ${r.weeks_final}`, due: figure(r.due), received: figure(r.received), outstanding: figure(r.outstanding), receipts: r.receipts.join(', ') || '—',
  }));
  // The totals cover every page, as the server sums them.
  const totals = list.data?.totals;
  if (totals && rows.length) rows.push({ key: '_total', church: t('p11.columns.total'), district: '', month: '', weeks: '', due: figure(totals.due), received: figure(totals.received), outstanding: figure(totals.outstanding), receipts: '' });
  return (
    <View>
      <Line soft>{t('p11.workspace.remittances_hint')}</Line>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <Table columns={columns} rows={rows} />}
      {list.data ? <Pager page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} /> : null}
    </View>
  );
}

const RECONCILIATION_KEYS = ['cash_book', 'declaration', 'slips', 'cash_book_less_declaration', 'declaration_less_slips', 'cash_book_less_slips'] as const;

export function ReconciliationTable({ range }: { range: Range }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const figure = useFigure();
  const [page, setPage] = useState(1);
  const list = useWorkspace<Reconciliation>('reconciliation', { ...range, page });
  const columns: Column[] = [
    { key: 'sabbath', label: t('p11.columns.sabbath') },
    ...RECONCILIATION_KEYS.map((k) => ({ key: k, label: t(`p11.columns.${k}`), money: true })),
  ];
  const rows: Cells[] = (list.data?.data ?? []).map((r) => ({
    key: r.sabbath, open: r.submission_id, sabbath: cd.day(r.sabbath, true),
    ...Object.fromEntries(RECONCILIATION_KEYS.map((k) => [k, figure(r[k])])),
  }));
  return (
    <View>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <Table columns={columns} rows={rows} />}
      {list.data ? <Pager page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} /> : null}
    </View>
  );
}

export function TrendsTable({ range }: { range: Range }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const figure = useFigure();
  const [by, setBy] = useState<'month' | 'quarter'>('month');
  const list = useWorkspace<Trends>('trends', { ...range, by });
  const columns: Column[] = [
    { key: 'period', label: t('p11.columns.period') },
    { key: 'fund', label: t('p11.columns.fund') },
    { key: 'amount', label: t('p11.columns.current'), money: true },
    { key: 'previous', label: t('p11.columns.previous'), money: true },
    { key: 'change', label: t('p11.columns.difference'), money: true },
    { key: 'change_pct', label: t('p11.columns.change_pct'), money: true },
  ];
  const name = (r: TrendRow) => (r.period.length === 7 && by === 'month' ? periodName(r.period, cd.month) : `${cd.day(r.from)} – ${cd.day(r.to, true)}`);
  const rows: Cells[] = (list.data?.data ?? []).map((r) => ({
    key: `${r.period}-${r.fund}`, period: name(r), fund: r.label, amount: figure(r.amount), previous: figure(r.previous), change: figure(r.change),
    change_pct: r.change_pct === null ? '—' : `${r.change_pct}%`,
  }));
  return (
    <View>
      <SegmentedControl accessibilityLabel={t('p11.workspace.trends')} value={by} onChange={(v) => setBy(v as 'month' | 'quarter')} options={[{ value: 'month', label: t('p11.workspace.by_month') }, { value: 'quarter', label: t('p11.workspace.by_quarter') }]} />
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <Table columns={columns} rows={rows} />}
    </View>
  );
}
