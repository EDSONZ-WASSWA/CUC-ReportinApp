import { router } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Fonts } from '../../constants/theme';
import { useDashboard } from '../../features/dashboards/api';
import { useChurches } from '../../features/churches/api';
import { api, ApiError } from '../../lib/api';
import { useAuth } from '../../lib/auth';
import { useTheme } from '../../lib/theme';
import { ChartCard } from '../../ui/ChartCard';
import { GlassCard } from '../../ui/GlassCard';
import { KpiCard } from '../../ui/KpiCard';
import { NeuButton } from '../../ui/NeuButton';
import { ProgressBar } from '../../ui/ProgressBar';
import { Screen } from '../../ui/Screen';
import { ErrorState, OfflineBanner, SkeletonBlock } from '../../ui/states';

/** Home dashboard — role-shaped from GET dashboard (spec 7.8). */
export default function Dashboard() {
  const { user, can } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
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
  const trend = data?.membership_trend ?? [];
  const trendValues = trend.map((p) => p.value);

  return (
    <Screen>
      <Text style={[styles.greeting, { color: theme.text }]}>{t('dashboard.welcome', { name: user?.name })}</Text>
      <Text style={[styles.sub, { color: theme.textSoft }]}>
        {posting
          ? `${posting.position === 'district_pastor' ? t('auth.position_district_pastor') : t('auth.position_associate')} — ${posting.district.name}, ${posting.zone.name}`
          : user?.conference?.name}
      </Text>

      {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : null}
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {error && !(error instanceof ApiError && error.status === 0) ? (
        <ErrorState message={error.message} onRetry={() => void refetch()} />
      ) : null}

      {backup?.stale ? (
        <GlassCard style={styles.setup}>
          <Text style={styles.setupTitle}>{t('dashboard.backup_overdue_title')}</Text>
          <Text style={[styles.setupBody, { color: theme.textSoft }]}>
            {backup.empty ? t('dashboard.backup_overdue_empty') : t('dashboard.backup_overdue_stale')}
          </Text>
          <NeuButton title={t('dashboard.open_backups')} onPress={() => router.push('/(app)/backups' as never)} />
        </GlassCard>
      ) : null}

      {noChurches ? (
        <GlassCard style={styles.setup}>
          <Text style={styles.setupTitle}>{t('dashboard.setup_district_title')}</Text>
          <Text style={[styles.setupBody, { color: theme.textSoft }]}>{t('dashboard.setup_district_body')}</Text>
          <NeuButton title={t('dashboard.add_churches')} onPress={() => router.push('/(app)/churches' as never)} />
        </GlassCard>
      ) : null}

      {(data?.kpis ?? []).length > 0 ? (
        <View style={styles.kpiRow}>
          {data!.kpis.map((k) => (
            <KpiCard
              key={k.key}
              label={k.label}
              value={k.value}
              unit={k.unit}
              previous={k.previous}
              spark={k.key === 'membership' ? trendValues : undefined}
            />
          ))}
        </View>
      ) : null}

      {trend.length > 1 ? (
        <ChartCard
          title={t('dashboard.trend_title')}
          kind="line"
          data={trend.map((p) => ({ label: p.label, value: p.value }))}
        />
      ) : null}

      {data?.role_view === 'department' && (data.period_summaries ?? []).length > 0 ? (
        <ChartCard
          title={t('dashboard.departmental_title')}
          kind="stacked"
          labels={data!.period_summaries.map((p) => p.form_title)}
          series={[
            { name: t('dashboard.submitted'), data: data!.period_summaries.map((p) => p.submitted) },
            { name: t('dashboard.expected'), data: data!.period_summaries.map((p) => Math.max(0, p.expected - p.submitted)) },
          ]}
        />
      ) : null}

      {(data?.period_summaries ?? []).length > 0 ? (
        <GlassCard style={{ marginTop: 4 }}>
          <Text style={[styles.cardHeading, { color: theme.text }]}>{t('dashboard.period_summary_title')}</Text>
          {data!.period_summaries.map((p, i) => (
            <View key={i} style={styles.summary}>
              <View style={styles.summaryHead}>
                <Text style={[styles.summaryTitle, { color: theme.text }]} numberOfLines={1}>{p.form_title} — {p.period_label}</Text>
                <Text style={[styles.summaryCount, { color: theme.text }]}>{p.submitted}/{p.expected}</Text>
              </View>
              <ProgressBar pct={p.expected > 0 ? (p.submitted / p.expected) * 100 : 0} />
              <Text style={[styles.summaryMeta, { color: theme.textSoft }]}>
                {t('dashboard.due_on', { date: p.due_on })} · {p.late} {t('dashboard.late').toLowerCase()} · {p.overdue} {t('dashboard.overdue').toLowerCase()}
              </Text>
            </View>
          ))}
        </GlassCard>
      ) : null}

      {(data?.districts ?? []).length > 0 ? (
        <ChartCard
          title={t('dashboard.compliance_title')}
          kind="bar"
          data={data!.districts!.map((d) => ({ label: d.name, value: d.submitted }))}
        />
      ) : null}

      {(data?.districts ?? []).length > 0 ? (
        <GlassCard style={{ marginTop: 4 }}>
          {data!.districts!.map((d) => (
            <View key={d.id} style={[styles.districtRow, { borderBottomColor: theme.glassBorder }]}>
              <Text style={[styles.districtName, { color: theme.text }]} numberOfLines={1}>{d.name}</Text>
              <Text style={[styles.districtMeta, { color: theme.textSoft }]}>
                {d.submitted}/{d.expected} · {d.overdue} {t('dashboard.overdue').toLowerCase()}
              </Text>
            </View>
          ))}
        </GlassCard>
      ) : null}

      {(data?.peers ?? []).length > 0 ? (
        <GlassCard style={{ marginTop: 4 }}>
          <Text style={[styles.cardHeading, { color: theme.text }]}>{t('dashboard.peers_title')}</Text>
          {data!.peers!.map((p, i) => (
            <View key={i} style={[styles.districtRow, { borderBottomColor: theme.glassBorder }]}>
              <Text style={[styles.districtName, { color: theme.text }]}>{p.district}</Text>
              <Text style={[styles.districtMeta, { color: theme.textSoft }]}>{Number(p.membership).toLocaleString()}</Text>
            </View>
          ))}
        </GlassCard>
      ) : null}
    </Screen>
  );
}

const styles = StyleSheet.create({
  greeting: { fontSize: FontSize.xl, fontFamily: Fonts.heading },
  sub: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 2, marginBottom: 16 },
  setup: { borderColor: 'rgba(0,148,148,0.5)', marginBottom: 14 },
  setupTitle: { fontFamily: Fonts.heading, color: Colors.teal, marginBottom: 4 },
  setupBody: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 10, lineHeight: 20 },
  kpiRow: { flexDirection: 'row', gap: 10, flexWrap: 'wrap', marginBottom: 14 },
  cardHeading: { fontSize: FontSize.base, fontFamily: Fonts.heading, marginBottom: 10 },
  summary: { marginBottom: 14 },
  summaryHead: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 },
  summaryTitle: { flex: 1, fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  summaryCount: { fontSize: FontSize.sm, fontFamily: Fonts.heading },
  summaryMeta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 4 },
  districtRow: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 8, borderBottomWidth: 1 },
  districtName: { flex: 1, fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  districtMeta: { fontSize: FontSize.sm, fontFamily: Fonts.body },
});
