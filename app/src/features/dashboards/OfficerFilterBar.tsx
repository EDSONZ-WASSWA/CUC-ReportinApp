import { useMemo } from 'react';
import { StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useTerms } from '../../i18n/useTerms';
import { useConfig } from '../../lib/ConfigProvider';
import { useConfDate } from '../../lib/useConfDate';
import { todayIn } from '../../lib/calendar';
import { GlassCard } from '../../ui/GlassCard';
import { NeuSelect } from '../../ui/NeuSelect';
import { useOrgDirectory } from '../admin/api';
import { useChurches } from '../churches/api';
import type { QuarterChoice, YearChoice } from './api';
import { chooseChurch, chooseDistrict, chooseSpan, chooseYear, chooseZone, monthChoices, withYear, type OfficerFilters } from './officerFilters';

/** L222: one filter bar for the whole officer Home: zone › district › church, and one window of time. */
export function OfficerFilterBar({ filters, onChange, years, quarters, quartersYear }: {
  filters: OfficerFilters;
  onChange: (f: OfficerFilters) => void;
  years: YearChoice[];
  quarters: QuarterChoice[];
  /** The year `quarters` belongs to: another year's are not offered. */
  quartersYear?: number;
}) {
  const { t } = useTranslation();
  const terms = useTerms();
  const cd = useConfDate();
  const { config } = useConfig();
  const calendar = config.signed_in?.calendar;
  const fiscal = useMemo(() => ({ fiscalYearStartMonth: calendar?.fiscal_year_start_month ?? 1 }), [calendar?.fiscal_year_start_month]);
  const today = todayIn(calendar?.timezone ?? 'UTC');
  const zones = useOrgDirectory().data ?? [];
  const churches = useChurches(filters.districtId, { activeOnly: true, enabled: !!filters.districtId }).data ?? [];

  const districts = zones.filter((z) => !filters.zoneId || z.id === filters.zoneId).flatMap((z) => z.districts);
  const all = t('common.all');
  const num = (v: string) => (v ? Number(v) : undefined);

  // L232.2: until the reader picks one, the year is the one the server answered for; only its choices are offered.
  const chosen = withYear(filters, quartersYear);
  const yearOptions = years.map((y) => ({ value: String(y.year), label: y.label }));
  const spanOptions = [
    { value: '', label: t('reports.span_year') },
    ...(quartersYear === chosen.year ? quarters : []).map((q) => ({ value: `q${q.id}`, label: q.label })),
    ...(chosen.year === undefined ? [] : monthChoices(chosen.year, today, fiscal)).map((m) => ({ value: `m${m.number}`, label: cd.month(Number(m.start.slice(0, 4)), m.number, true) })),
  ];
  const span = filters.span;
  const spanValue = span.kind === 'quarter' ? `q${span.periodId}` : span.kind === 'month' ? `m${span.month}` : '';

  return (
    <GlassCard style={styles.bar}>
      <NeuSelect
        style={styles.select}
        label={terms.level('zone')}
        value={String(filters.zoneId ?? '')}
        options={[{ value: '', label: all }, ...zones.map((z) => ({ value: String(z.id), label: z.name }))]}
        onChange={(v) => onChange(chooseZone(filters, num(v)))}
      />
      <NeuSelect
        style={styles.select}
        label={terms.level('district')}
        value={String(filters.districtId ?? '')}
        options={[{ value: '', label: all }, ...districts.map((d) => ({ value: String(d.id), label: d.name }))]}
        onChange={(v) => onChange(chooseDistrict(filters, num(v), zones))}
      />
      <NeuSelect
        style={styles.select}
        label={terms.level('church')}
        disabled={!filters.districtId}
        value={String(filters.churchId ?? '')}
        options={[{ value: '', label: all }, ...churches.map((c) => ({ value: String(c.id), label: c.name }))]}
        onChange={(v) => onChange(chooseChurch(filters, churches.find((c) => String(c.id) === v), zones))}
      />
      <NeuSelect
        style={styles.select}
        label={t('reports.filter_year')}
        value={String(chosen.year ?? '')}
        options={yearOptions}
        onChange={(v) => onChange(chooseYear(chosen, Number(v), today, fiscal))}
      />
      <NeuSelect
        style={styles.select}
        label={t('reports.filter_span')}
        value={spanValue}
        options={spanOptions}
        onChange={(v) => onChange(chooseSpan(chosen, v.startsWith('q') ? { kind: 'quarter', periodId: Number(v.slice(1)) } : v.startsWith('m') ? { kind: 'month', month: Number(v.slice(1)) } : { kind: 'year' }))}
      />
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  bar: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, alignItems: 'flex-end', marginBottom: 16, paddingVertical: 16, paddingHorizontal: 20 },
  select: { flexGrow: 1, flexBasis: 160, marginBottom: 0 },
});
