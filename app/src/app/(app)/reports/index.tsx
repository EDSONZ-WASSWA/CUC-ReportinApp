import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Radius } from '../../../constants/theme';
import { useFormsList, useSubmissions, type ReportFilters } from '../../../features/reports/api';
import { downloadExport } from '../../../features/reports/download';
import type { Submission } from '../../../features/forms/types';
import { ApiError } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { useTheme } from '../../../lib/theme';
import { DataTable, type DataColumn } from '../../../ui/DataTable';
import { Screen } from '../../../ui/Screen';
import { StatusBadge } from '../../../ui/StatusBadge';
import { EmptyState, ErrorState, OfflineBanner, SkeletonBlock } from '../../../ui/states';

/** Reports / My Data — scoped submission list with filters (spec 7.8). */
export default function ReportsScreen() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [exportError, setExportError] = useState<string | null>(null);
  const [filters, setFilters] = useState<ReportFilters>({});
  const [page, setPage] = useState(1);
  const { data: forms } = useFormsList();
  const { data, isLoading, error, refetch } = useSubmissions(filters, page);

  const set = (patch: ReportFilters) => { setFilters((f) => ({ ...f, ...patch })); setPage(1); };
  const items = data?.data ?? [];

  return (
    <Screen>
      <Text style={[styles.title, { color: theme.text }]}>{t('reports.title')}</Text>

      <View style={styles.filters}>
        <FilterInput placeholder={t('reports.year')} value={filters.year?.toString() ?? ''}
          onChange={(v) => set({ year: v ? Number(v) : undefined })} theme={theme} />
        <FilterInput placeholder={t('reports.filter_status')} value={filters.status ?? ''}
          onChange={(v) => set({ status: v || undefined })} theme={theme} />
        <FilterInput placeholder={t('reports.district_id')} value={filters.district?.toString() ?? ''}
          onChange={(v) => set({ district: v ? Number(v) : undefined })} theme={theme} />
        <FilterInput placeholder={t('reports.zone_id')} value={filters.zone?.toString() ?? ''}
          onChange={(v) => set({ zone: v ? Number(v) : undefined })} theme={theme} />
        <Pressable
          accessibilityRole="button"
          onPress={() => set({ late: filters.late ? undefined : true })}
          style={[styles.chip, filters.late && styles.chipOn]}
        >
          <Text style={[styles.chipText, filters.late && styles.chipTextOn]}>{t('reports.late_only')}</Text>
        </Pressable>
        {can('reports.export') ? (
          <Pressable
            accessibilityRole="button"
            onPress={() => {
              setExportError(null);
              const qs = Object.entries(filters)
                .filter(([, v]) => v !== undefined && v !== '')
                .map(([k, v]) => `${k}=${encodeURIComponent(String(v))}`)
                .join('&');
              void downloadExport(`submissions/export.xlsx${qs ? `?${qs}` : ''}`, 'reports.xlsx')
                .catch((e) => setExportError(e instanceof Error ? e.message : 'Export failed'));
            }}
            style={[styles.chip, styles.chipOn]}
          >
            <Text style={[styles.chipText, styles.chipTextOn]}>{t('reports.export_excel')}</Text>
          </Pressable>
        ) : null}
      </View>
      {exportError ? <ErrorState message={exportError} /> : null}
      {(forms ?? []).length > 0 ? (
        <View style={styles.filters}>
          {(forms ?? []).map((f) => (
            <Pressable
              key={f.key}
              accessibilityRole="button"
              onPress={() => set({ form: filters.form === f.key ? undefined : f.key })}
              style={[styles.chip, filters.form === f.key && styles.chipOn]}
            >
              <Text style={[styles.chipText, filters.form === f.key && styles.chipTextOn]} numberOfLines={1}>
                {f.key}
              </Text>
            </Pressable>
          ))}
        </View>
      ) : null}

      {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : null}
      {isLoading ? <SkeletonBlock lines={5} /> : null}
      {error && !(error instanceof ApiError && error.status === 0) ? (
        <ErrorState message={error.message} onRetry={() => void refetch()} />
      ) : null}
      {!isLoading && !error && items.length === 0 ? (
        <EmptyState title={t('reports.empty')} hint={t('reports.empty_hint')} />
      ) : null}

      {!isLoading && !error && items.length > 0 ? (
        <DataTable
          columns={reportColumns(t)}
          rows={items}
          rowKey={(s) => s.id}
          onRowPress={(s) => router.push(`/(app)/reports/${s.id}` as never)}
          defaultSortKey="period"
          defaultSortDesc
          defaultHidden={['pastors']}
          exportName={can('reports.export') ? 'reports' : undefined}
        />
      ) : null}

      {data && data.meta.last_page > 1 ? (
        <View style={styles.pager}>
          <Pressable disabled={page <= 1} onPress={() => setPage((p) => p - 1)} accessibilityRole="button">
            <Text style={[styles.pagerText, { color: theme.accent }, page <= 1 && styles.pagerOff]}>{t('reports.prev')}</Text>
          </Pressable>
          <Text style={[styles.pagerText, { color: theme.accent }]}>{data.meta.current_page} / {data.meta.last_page}</Text>
          <Pressable disabled={page >= data.meta.last_page} onPress={() => setPage((p) => p + 1)} accessibilityRole="button">
            <Text style={[styles.pagerText, { color: theme.accent }, page >= data.meta.last_page && styles.pagerOff]}>{t('reports.next')}</Text>
          </Pressable>
        </View>
      ) : null}
    </Screen>
  );
}

function FilterInput({ placeholder, value, onChange, theme }: { placeholder: string; value: string; onChange: (t: string) => void; theme: import('../../../constants/theme').Theme }) {
  return (
    <TextInput
      value={value}
      onChangeText={onChange}
      placeholder={placeholder}
      placeholderTextColor={theme.textSoft}
      style={[styles.filterInput, { backgroundColor: theme.inputBg, color: theme.text }]}
    />
  );
}

function pastorsLine(item: Submission): string | null {
  if (!item.pastors?.length) return null;
  return item.pastors.map((p) => [p.name, p.phone ?? p.email].filter(Boolean).join(' · ')).join('  |  ');
}

/** Column set for the reports DataTable — used on both the wide table and the stacked cards. */
function reportColumns(t: (key: string) => string): DataColumn<Submission>[] {
  return [
    {
      key: 'form',
      label: t('common.form'),
      value: (s) => s.form.title,
      flex: 2,
      hideable: false,
    },
    {
      key: 'period',
      label: t('reports.filter_period'),
      value: (s) => s.period?.label,
      sortValue: (s) => s.period?.id,
    },
    {
      key: 'district',
      label: t('reports.district_zone'),
      value: (s) => s.district ?? s.zone,
    },
    {
      key: 'ref',
      label: t('reports.ref'),
      value: (s) => s.reference_no,
    },
    {
      key: 'status',
      label: t('reports.filter_status'),
      value: (s) => s.display_status,
      render: (s) => <StatusBadge status={s.display_status} />,
    },
    {
      key: 'pastors',
      label: t('reports.pastors'),
      value: (s) => pastorsLine(s) ?? '',
    },
  ];
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginBottom: 12 },
  filters: { flexDirection: 'row', gap: 8, flexWrap: 'wrap', marginBottom: 10 },
  filterInput: {
    minHeight: 40, minWidth: 110, flexGrow: 1,
    borderRadius: Radius.control, borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)',
    backgroundColor: Colors.neuBase, paddingHorizontal: 10, fontSize: FontSize.sm, color: Colors.ink,
  },
  chip: {
    minHeight: 36, paddingHorizontal: 12, borderRadius: Radius.pill,
    borderWidth: 1, borderColor: 'rgba(0,51,101,0.2)', justifyContent: 'center', backgroundColor: Colors.white,
  },
  chipOn: { backgroundColor: Colors.navy, borderColor: Colors.navy },
  chipText: { fontSize: FontSize.xs, fontWeight: '700', color: Colors.inkSoft },
  chipTextOn: { color: Colors.white },
  pager: { flexDirection: 'row', justifyContent: 'center', gap: 24, marginVertical: 14 },
  pagerText: { fontWeight: '700' },
  pagerOff: { opacity: 0.35 },
});
