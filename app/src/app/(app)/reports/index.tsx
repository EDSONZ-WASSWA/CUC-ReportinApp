import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, useWindowDimensions, View } from 'react-native';

import { Colors, FontSize, Radius } from '../../../constants/theme';
import { useFormsList, useSubmissions, type ReportFilters } from '../../../features/reports/api';
import { downloadExport } from '../../../features/reports/download';
import type { Submission } from '../../../features/forms/types';
import { ApiError } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { GlassCard } from '../../../ui/GlassCard';
import { Screen } from '../../../ui/Screen';
import { StatusBadge } from '../../../ui/StatusBadge';
import { EmptyState, ErrorState, OfflineBanner, SkeletonBlock } from '../../../ui/states';

/** Reports / My Data — scoped submission list with filters (spec 7.8). */
export default function ReportsScreen() {
  const { width } = useWindowDimensions();
  const wide = width >= 900;
  const { can } = useAuth();
  const [exportError, setExportError] = useState<string | null>(null);
  const [filters, setFilters] = useState<ReportFilters>({});
  const [page, setPage] = useState(1);
  const { data: forms } = useFormsList();
  const { data, isLoading, error, refetch } = useSubmissions(filters, page);

  const set = (patch: ReportFilters) => { setFilters((f) => ({ ...f, ...patch })); setPage(1); };
  const items = data?.data ?? [];

  return (
    <Screen>
      <Text style={styles.title}>Reports</Text>

      <View style={styles.filters}>
        <FilterInput placeholder="Year" value={filters.year?.toString() ?? ''}
          onChange={(t) => set({ year: t ? Number(t) : undefined })} />
        <FilterInput placeholder="Status" value={filters.status ?? ''}
          onChange={(t) => set({ status: t || undefined })} />
        <FilterInput placeholder="District id" value={filters.district?.toString() ?? ''}
          onChange={(t) => set({ district: t ? Number(t) : undefined })} />
        <FilterInput placeholder="Zone id" value={filters.zone?.toString() ?? ''}
          onChange={(t) => set({ zone: t ? Number(t) : undefined })} />
        <Pressable
          accessibilityRole="button"
          onPress={() => set({ late: filters.late ? undefined : true })}
          style={[styles.chip, filters.late && styles.chipOn]}
        >
          <Text style={[styles.chipText, filters.late && styles.chipTextOn]}>Late only</Text>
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
            <Text style={[styles.chipText, styles.chipTextOn]}>Export Excel</Text>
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
        <EmptyState title="No reports found" hint="Adjust the filters or check your data scope." />
      ) : null}

      {wide ? <ReportTable items={items} /> : items.map((s) => <ReportCard key={s.id} item={s} />)}

      {data && data.meta.last_page > 1 ? (
        <View style={styles.pager}>
          <Pressable disabled={page <= 1} onPress={() => setPage((p) => p - 1)} accessibilityRole="button">
            <Text style={[styles.pagerText, page <= 1 && styles.pagerOff]}>‹ Prev</Text>
          </Pressable>
          <Text style={styles.pagerText}>{data.meta.current_page} / {data.meta.last_page}</Text>
          <Pressable disabled={page >= data.meta.last_page} onPress={() => setPage((p) => p + 1)} accessibilityRole="button">
            <Text style={[styles.pagerText, page >= data.meta.last_page && styles.pagerOff]}>Next ›</Text>
          </Pressable>
        </View>
      ) : null}
    </Screen>
  );
}

function FilterInput({ placeholder, value, onChange }: { placeholder: string; value: string; onChange: (t: string) => void }) {
  return (
    <TextInput
      value={value}
      onChangeText={onChange}
      placeholder={placeholder}
      placeholderTextColor={Colors.inkSoft}
      style={styles.filterInput}
    />
  );
}

function pastorsLine(item: Submission): string | null {
  if (!item.pastors?.length) return null;
  return item.pastors.map((p) => [p.name, p.phone ?? p.email].filter(Boolean).join(' · ')).join('  |  ');
}

function ReportCard({ item }: { item: Submission }) {
  return (
    <Pressable onPress={() => router.push(`/(app)/reports/${item.id}` as never)} accessibilityRole="button">
      <GlassCard style={styles.card}>
        <View style={styles.cardRow}>
          <View style={{ flex: 1 }}>
            <Text style={styles.cardTitle}>{item.form.title}</Text>
            <Text style={styles.cardSub}>
              {item.period?.label} · {item.district ?? item.zone ?? ''} · {item.reference_no ?? 'draft'}
            </Text>
          </View>
          <StatusBadge status={item.display_status} />
        </View>
        {pastorsLine(item) ? <Text style={styles.pastors}>{pastorsLine(item)}</Text> : null}
      </GlassCard>
    </Pressable>
  );
}

function ReportTable({ items }: { items: Submission[] }) {
  const [sortKey, setSortKey] = useState<'period' | 'district' | 'status'>('period');
  const sorted = [...items].sort((a, b) => {
    if (sortKey === 'district') return (a.district ?? '').localeCompare(b.district ?? '');
    if (sortKey === 'status') return a.display_status.localeCompare(b.display_status);
    return (b.period?.id ?? 0) - (a.period?.id ?? 0);
  });
  const head = (key: typeof sortKey, text: string) => (
    <Pressable onPress={() => setSortKey(key)} accessibilityRole="button">
      <Text style={styles.th}>{text}{sortKey === key ? ' ↓' : ''}</Text>
    </Pressable>
  );
  return (
    <GlassCard>
      <View style={styles.tr}>
        <Text style={[styles.th, { flex: 2 }]}>Form</Text>
        {head('period', 'Period')}
        {head('district', 'District/Zone')}
        <Text style={styles.th}>Ref</Text>
        {head('status', 'Status')}
      </View>
      {sorted.map((s) => (
        <Pressable key={s.id} onPress={() => router.push(`/(app)/reports/${s.id}` as never)} accessibilityRole="button">
          <View style={styles.tr}>
            <Text style={[styles.td, { flex: 2 }]} numberOfLines={1}>{s.form.title}</Text>
            <Text style={styles.td}>{s.period?.label}</Text>
            <Text style={styles.td}>{s.district ?? s.zone ?? '—'}</Text>
            <Text style={styles.td}>{s.reference_no ?? '—'}</Text>
            <View style={styles.td}><StatusBadge status={s.display_status} /></View>
          </View>
        </Pressable>
      ))}
    </GlassCard>
  );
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
  card: { marginBottom: 10, padding: 14 },
  cardRow: { flexDirection: 'row', alignItems: 'flex-start', gap: 10 },
  cardTitle: { fontWeight: '700', color: Colors.ink, fontSize: FontSize.base },
  cardSub: { fontSize: FontSize.xs, color: Colors.inkSoft, marginTop: 2 },
  pastors: { fontSize: FontSize.xs, color: Colors.teal, marginTop: 8 },
  tr: { flexDirection: 'row', alignItems: 'center', paddingVertical: 8, borderBottomWidth: 1, borderBottomColor: 'rgba(0,51,101,0.08)' },
  th: { flex: 1, fontSize: FontSize.xs, fontWeight: '800', color: Colors.navy },
  td: { flex: 1, fontSize: FontSize.sm, color: Colors.ink },
  pager: { flexDirection: 'row', justifyContent: 'center', gap: 24, marginVertical: 14 },
  pagerText: { fontWeight: '700', color: Colors.navy },
  pagerOff: { opacity: 0.35 },
});
