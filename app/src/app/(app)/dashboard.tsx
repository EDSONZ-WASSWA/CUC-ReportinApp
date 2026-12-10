import { router } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, LightTheme } from '../../constants/theme';
import { useDashboard } from '../../features/dashboards/api';
import { useChurches } from '../../features/churches/api';
import { api, ApiError } from '../../lib/api';
import { useAuth } from '../../lib/auth';
import { GlassCard } from '../../ui/GlassCard';
import { NeuButton } from '../../ui/NeuButton';
import { ProgressBar } from '../../ui/ProgressBar';
import { Screen } from '../../ui/Screen';
import { ErrorState, OfflineBanner, SkeletonBlock } from '../../ui/states';

/** Home dashboard — role-shaped from GET dashboard (spec 7.8). */
export default function Dashboard() {
  const { user, can } = useAuth();
  const { data, isLoading, error, refetch } = useDashboard();
  const canBackup = can('backups.manage');
  const { data: backup } = useQuery({
    queryKey: ['backups'],
    enabled: canBackup,
    queryFn: () => api<{ data: { id: number; created_at: string | null }[] }>('backups'),
    select: (d) => ({
      stale: d.data.length === 0 || Date.now() - new Date(d.data[0].created_at ?? 0).getTime() > 7 * 86_400_000,
      empty: d.data.length === 0,
    }),
    retry: false,
  });
  const isPastor = user?.postings?.some((p) => p.position === 'district_pastor' || p.position === 'associate_pastor');
  const { data: churches } = useChurches();
  const noChurches = isPastor && (churches ?? []).length === 0;

  const posting = user?.postings?.[0];

  return (
    <Screen>
      <Text style={styles.greeting}>Welcome, {user?.name}</Text>
      <Text style={styles.sub}>
        {posting ? `${posting.position === 'district_pastor' ? 'District Pastor' : 'Associate Pastor'} — ${posting.district.name}, ${posting.zone.name}` : user?.conference?.name}
      </Text>

      {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : null}
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {error && !(error instanceof ApiError && error.status === 0) ? (
        <ErrorState message={error.message} onRetry={() => void refetch()} />
      ) : null}

      {backup?.stale ? (
        <GlassCard style={styles.setup}>
          <Text style={styles.setupTitle}>Database backup is overdue</Text>
          <Text style={styles.setupBody}>
            {backup.empty ? 'No backup has ever been taken.' : 'The newest backup is older than 7 days.'}
          </Text>
          <NeuButton title="Open Backups" onPress={() => router.push('/(app)/backups' as never)} />
        </GlassCard>
      ) : null}

      {noChurches ? (
        <GlassCard style={styles.setup}>
          <Text style={styles.setupTitle}>Set up your district</Text>
          <Text style={styles.setupBody}>
            No churches are registered for your district yet. Per-church report sections need the church register — add them first.
          </Text>
          <NeuButton title="Add churches" onPress={() => router.push('/(app)/churches' as never)} />
        </GlassCard>
      ) : null}

      {(data?.kpis ?? []).length > 0 ? (
        <View style={styles.kpiRow}>
          {data!.kpis.map((k) => (
            <GlassCard key={k.key} style={styles.kpi}>
              <Text style={styles.kpiLabel}>{k.label}</Text>
              <Text style={styles.kpiValue}>
                {k.value == null ? '—' : Number(k.value).toLocaleString()}{k.unit ? ` ${k.unit}` : ''}
              </Text>
              {k.previous != null && k.value != null ? (
                <Text style={[styles.kpiTrend, Number(k.value) >= Number(k.previous) ? styles.trendUp : styles.trendDown]}>
                  {Number(k.value) >= Number(k.previous) ? '▲' : '▼'} was {Number(k.previous).toLocaleString()}
                </Text>
              ) : null}
            </GlassCard>
          ))}
        </View>
      ) : null}

      {(data?.period_summaries ?? []).length > 0 ? (
        <GlassCard style={{ marginTop: 4 }}>
          <Text style={styles.cardHeading}>This period</Text>
          {data!.period_summaries.map((p, i) => (
            <View key={i} style={styles.summary}>
              <View style={styles.summaryHead}>
                <Text style={styles.summaryTitle} numberOfLines={1}>{p.form_title} — {p.period_label}</Text>
                <Text style={styles.summaryCount}>{p.submitted}/{p.expected}</Text>
              </View>
              <ProgressBar pct={p.expected > 0 ? (p.submitted / p.expected) * 100 : 0} />
              <Text style={styles.summaryMeta}>
                Due {p.due_on} · {p.late} late · {p.overdue} overdue
              </Text>
            </View>
          ))}
        </GlassCard>
      ) : null}

      {(data?.districts ?? []).length > 0 ? (
        <GlassCard style={{ marginTop: 4 }}>
          <Text style={styles.cardHeading}>Districts</Text>
          {data!.districts!.map((d) => (
            <View key={d.id} style={styles.districtRow}>
              <Text style={styles.districtName} numberOfLines={1}>{d.name}</Text>
              <Text style={styles.districtMeta}>{d.submitted}/{d.expected} · {d.overdue} overdue</Text>
            </View>
          ))}
        </GlassCard>
      ) : null}

      {(data?.peers ?? []).length > 0 ? (
        <GlassCard style={{ marginTop: 4 }}>
          <Text style={styles.cardHeading}>Neighbouring districts</Text>
          {data!.peers!.map((p, i) => (
            <View key={i} style={styles.districtRow}>
              <Text style={styles.districtName}>{p.district}</Text>
              <Text style={styles.districtMeta}>{Number(p.membership).toLocaleString()} members</Text>
            </View>
          ))}
        </GlassCard>
      ) : null}
    </Screen>
  );
}

const styles = StyleSheet.create({
  greeting: { fontSize: FontSize.xl, fontWeight: '700', color: Colors.navy },
  sub: { fontSize: FontSize.sm, color: LightTheme.textSoft, marginTop: 2, marginBottom: 16 },
  setup: { borderColor: 'rgba(0,148,148,0.5)', marginBottom: 14 },
  setupTitle: { fontWeight: '800', color: Colors.teal, marginBottom: 4 },
  setupBody: { fontSize: FontSize.sm, color: LightTheme.textSoft, marginBottom: 10, lineHeight: 20 },
  kpiRow: { flexDirection: 'row', gap: 10, flexWrap: 'wrap', marginBottom: 14 },
  kpi: { flex: 1, minWidth: 160, padding: 14 },
  kpiLabel: { fontSize: FontSize.xs, color: LightTheme.textSoft, fontWeight: '600', textTransform: 'uppercase' },
  kpiValue: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginTop: 4 },
  kpiTrend: { fontSize: FontSize.xs, marginTop: 4, fontWeight: '700' },
  trendUp: { color: Colors.success },
  trendDown: { color: Colors.danger },
  cardHeading: { fontSize: FontSize.base, fontWeight: '700', color: LightTheme.text, marginBottom: 10 },
  summary: { marginBottom: 14 },
  summaryHead: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 },
  summaryTitle: { flex: 1, fontSize: FontSize.sm, fontWeight: '700', color: Colors.ink },
  summaryCount: { fontSize: FontSize.sm, fontWeight: '800', color: Colors.navy },
  summaryMeta: { fontSize: FontSize.xs, color: Colors.inkSoft, marginTop: 4 },
  districtRow: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 8, borderBottomWidth: 1, borderBottomColor: 'rgba(0,51,101,0.08)' },
  districtName: { flex: 1, fontSize: FontSize.sm, fontWeight: '600', color: Colors.ink },
  districtMeta: { fontSize: FontSize.sm, color: Colors.inkSoft },
});
