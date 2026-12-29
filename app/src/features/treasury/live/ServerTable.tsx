import { useTranslation } from 'react-i18next';

import { useConfDate } from '../../../lib/useConfDate';
import { DataTable, type DataColumn } from '../../../ui/DataTable';
import { rowsOf } from './rows';
import { useAmount } from './parts';

/**
 * A workspace list whose columns the server names (trust and local, remittances, reconciliation, trends,
 * statements): money strings are shown as money, `{id, name}` as the name. A column the app knows has its own
 * heading; another shows its key.
 */
export function ServerTable({ data, emptyTitle, onRowPress }: { data: unknown; emptyTitle: string; onRowPress?: (row: Record<string, unknown>) => void }) {
  const { t, i18n } = useTranslation();
  const { amount } = useAmount();
  const cd = useConfDate();
  const { columns: keys, rows } = rowsOf(data);
  const show = (v: unknown): string => {
    if (v === null || v === undefined || v === '') return '—';
    if (typeof v === 'string' && /^-?\d+\.\d{4}$/.test(v)) return amount(v);
    if (typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v)) return cd.day(v, true);
    if (Array.isArray(v)) return v.map(show).join(', ') || '—';
    if (typeof v === 'object') return String((v as { name?: unknown; label?: unknown }).name ?? (v as { label?: unknown }).label ?? '—');
    if (typeof v === 'boolean') return t(v ? 'common.yes' : 'common.no');
    return String(v);
  };
  const columns: DataColumn<Record<string, unknown>>[] = keys.map((k) => ({
    key: k,
    label: i18n.exists(`p11.columns.${k}`) ? t(`p11.columns.${k}`) : k.replace(/_/g, ' '),
    value: (r) => (k === 'kind' && i18n.exists(`p11.kind.${r[k]}`) ? t(`p11.kind.${r[k]}`) : show(r[k])),
    numeric: rows.some((r) => typeof r[k] === 'number' || (typeof r[k] === 'string' && /^-?\d+\.\d{4}$/.test(r[k] as string))),
  }));
  return <DataTable columns={columns} rows={rows.map((r, i) => ({ ...r, _key: i }))} rowKey={(r) => r._key as number} onRowPress={onRowPress} sortable={false} emptyTitle={emptyTitle} />;
}
