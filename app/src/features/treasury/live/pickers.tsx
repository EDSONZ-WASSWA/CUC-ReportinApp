import { useMemo } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useConfig } from '../../../lib/ConfigProvider';
import { todayIn } from '../../../lib/calendar';
import { useTerms } from '../../../i18n/useTerms';
import { Combobox } from '../../../ui/Combobox';
import { DatePicker } from '../../../ui/DatePicker';
import { useOrgDirectory } from '../../admin/api';
import { useChurches } from '../../churches/api';
import { useFormPeriods, usePublishedForms } from '../../reports/api';

export type Place = { district: string | null; church: string | null };

/** District then church, from the lists the caller may see. */
export function PlacePicker({ value, onChange, church = true }: { value: Place; onChange: (p: Place) => void; church?: boolean }) {
  const { t } = useTranslation();
  const terms = useTerms();
  const zones = useOrgDirectory().data;
  const districts = useMemo(() => (zones ?? []).flatMap((z) => z.districts).map((d) => ({ value: String(d.id), label: d.name })), [zones]);
  const churches = useChurches(value.district ? Number(value.district) : undefined, { enabled: church && value.district !== null });
  return (
    <View style={styles.row}>
      <View style={styles.cell}>
        <Combobox label={terms.level('district')} options={districts} value={value.district} clearable onChange={(v) => onChange({ district: v, church: null })} />
      </View>
      {church ? (
        <View style={styles.cell}>
          <Combobox label={terms.level('church')} disabled={!value.district} placeholder={value.district ? undefined : t('p11.common.pick_district')} options={(churches.data ?? []).map((c) => ({ value: String(c.id), label: c.name }))} value={value.church} clearable onChange={(v) => onChange({ ...value, church: v })} />
        </View>
      ) : null}
    </View>
  );
}

export type Dates = { from: string; to: string };

export function DateRange({ value, onChange }: { value: Dates; onChange: (d: Dates) => void }) {
  const { t } = useTranslation();
  const { calendar } = useConfig();
  return (
    <View style={styles.row}>
      <View style={styles.cell}><DatePicker label={t('p11.common.from')} value={value.from} onChange={(from) => onChange({ ...value, from })} clearable /></View>
      <View style={styles.cell}><DatePicker label={t('p11.common.to')} value={value.to} onChange={(to) => onChange({ ...value, to })} max={todayIn(calendar.timezone)} clearable /></View>
    </View>
  );
}

/** A complete YYYY-MM-DD, or nothing (a half-typed date filters nothing). */
export const dateParam = (v: string): string | undefined => (/^\d{4}-\d{2}-\d{2}$/.test(v) ? v : undefined);

/** The periods of the published monthly and quarterly cycles that have begun, newest first. */
export function usePeriodOptions(cycles: readonly ('monthly' | 'quarterly' | 'annual')[] = ['monthly', 'quarterly']) {
  const forms = usePublishedForms().data;
  const keyOf = (cycle: string) => (cycles.includes(cycle as never) ? forms?.find((f) => f.cycle === cycle)?.key : undefined);
  const monthly = useFormPeriods(keyOf('monthly'));
  const quarterly = useFormPeriods(keyOf('quarterly'));
  const annual = useFormPeriods(keyOf('annual'));
  return [...(quarterly.data ?? []), ...(monthly.data ?? []), ...(annual.data ?? [])].map((p) => ({ value: String(p.id), label: p.label }));
}

export function PeriodSelect({ value, onChange, cycles }: { value: string | null; onChange: (v: string | null) => void; cycles?: readonly ('monthly' | 'quarterly' | 'annual')[] }) {
  const { t } = useTranslation();
  const options = usePeriodOptions(cycles);
  return <Combobox label={t('p11.common.period')} options={options} value={value} onChange={onChange} />;
}

const styles = StyleSheet.create({ row: { flexDirection: 'row', flexWrap: 'wrap', gap: 12 }, cell: { flexGrow: 1, flexBasis: 220, minWidth: 0 } });
