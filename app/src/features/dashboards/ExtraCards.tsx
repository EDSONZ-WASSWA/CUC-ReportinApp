import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useConfig } from '../../lib/ConfigProvider';
import { useTheme } from '../../lib/theme';
import { ChartCard } from '../../ui/ChartCard';
import { GlassCard } from '../../ui/GlassCard';
import { MiniRing } from '../../ui/MiniRing';
import type { DashboardExtra } from './api';

/** Compact label for chart axes (church names can be long). */
const trunc = (s: string, n = 12) => (s.length > n ? `${s.slice(0, n - 1)}…` : s);

/**
 * The three extra statistic cards (L168): membership growth, tithe per member by church (church totals only,
 * never a member's giving, D2), and tithe sent on against the target.
 */
export function ExtraCards({ extra }: { extra: DashboardExtra | undefined }) {
  if (!extra) return null;
  return (
    <>
      {extra.membership_growth ? <GrowthCard g={extra.membership_growth} /> : null}
      {extra.tithe_per_member && extra.tithe_per_member.by.length > 0 ? <PerMemberCard m={extra.tithe_per_member} /> : null}
      {extra.tithe_ratios ? <TitheSentCard s={extra.tithe_ratios} /> : null}
    </>
  );
}

/** The named figures of a gains or losses object, without its total. */
const rows = (o: Record<string, number>): [string, number][] => Object.entries(o).filter(([k]) => k !== 'total');

function GrowthCard({ g }: { g: NonNullable<DashboardExtra['membership_growth']> }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const net = g.net;
  const up = net != null && net >= 0;
  return (
    <GlassCard style={styles.card}>
      <Text style={[styles.title, { color: theme.text }]} accessibilityRole="header">{t('dashboard.growth_title')}</Text>
      <Text style={[styles.big, { color: net == null ? theme.textSoft : up ? theme.report.pillGood.fg : theme.report.pillBad.fg }]}>
        {net == null ? '—' : `${up ? '▲' : '▼'} ${Math.abs(net).toLocaleString()}`}
      </Text>
      {g.opening != null && g.closing != null ? (
        <Text style={[styles.meta, { color: theme.textSoft }]}>
          {t('dashboard.growth_from_to', { from: g.opening.toLocaleString(), to: g.closing.toLocaleString() })}
        </Text>
      ) : null}
      <View style={styles.cols}>
        <View style={styles.col}>
          <Text style={[styles.colHead, { color: theme.report.pillGood.fg }]}>{t('dashboard.growth_gains')}</Text>
          {rows(g.gains).map(([k, v]) => <Line key={k} label={t(`dashboard.gain_${k}`, k)} value={v} />)}
        </View>
        <View style={styles.col}>
          <Text style={[styles.colHead, { color: theme.report.pillBad.fg }]}>{t('dashboard.growth_losses')}</Text>
          {rows(g.losses).map(([k, v]) => <Line key={k} label={t(`dashboard.loss_${k}`, k)} value={v} />)}
        </View>
      </View>
    </GlassCard>
  );
}

function Line({ label, value }: { label: string; value: number }) {
  const { theme } = useTheme();
  return (
    <View style={styles.line}>
      <Text style={[styles.lineLabel, { color: theme.textSoft }]} numberOfLines={2}>{label}</Text>
      <Text style={[styles.lineValue, { color: theme.text }]}>{value.toLocaleString()}</Text>
    </View>
  );
}

function PerMemberCard({ m }: { m: NonNullable<DashboardExtra['tithe_per_member']> }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { money } = useConfig();
  // A church with no membership figure has no per-member figure: it is named under the chart, not drawn as a zero bar (L188).
  const withFigure = m.by.filter((c) => c.per_member != null);
  const noFigure = m.by.filter((c) => c.per_member == null);
  return (
    <ChartCard
      title={t('dashboard.per_member_title')}
      subtitle={m.average != null ? t('dashboard.per_member_average', { value: money(m.average) }) : undefined}
      kind="bar"
      data={withFigure.map((c) => ({ label: trunc(c.name, 9), value: Math.round(c.per_member ?? 0) }))}
      reference={m.average != null ? { value: Math.round(m.average), label: t('dashboard.per_member_average_line', { value: money(m.average) }) } : undefined}
      footer={(
        <View>
          {m.average != null ? <Text style={[styles.meta, { color: theme.textSoft }]}>{t('dashboard.per_member_hint')}</Text> : null}
          {noFigure.length > 0 ? (
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {t('dashboard.per_member_no_figure', { names: noFigure.map((c) => c.name).join(', ') })}
            </Text>
          ) : null}
        </View>
      )}
    />
  );
}

function TitheSentCard({ s }: { s: NonNullable<DashboardExtra['tithe_ratios']> }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { money } = useConfig();
  return (
    <GlassCard style={styles.card}>
      <Text style={[styles.title, { color: theme.text }]} accessibilityRole="header">{t('dashboard.sent_title')}</Text>
      <View style={styles.rings}>
        <View style={styles.ringItem}>
          <MiniRing pct={s.remitted_pct ?? 0} size={72} color={theme.link} track={theme.skeleton} />
          <Text style={[styles.ringBig, { color: theme.text }]}>{s.remitted_pct == null ? '—' : `${Math.round(s.remitted_pct)}%`}</Text>
          <Text style={[styles.meta, { color: theme.textSoft }]}>{t('dashboard.sent_on_label')}</Text>
          <Text style={[styles.meta, { color: theme.textSoft }]}>{money(s.remitted)} / {money(s.received)}</Text>
        </View>
        {s.target != null ? (
          <View style={styles.ringItem}>
            <MiniRing pct={Math.min(100, s.target_pct ?? 0)} size={72} color={theme.good} track={theme.skeleton} />
            <Text style={[styles.ringBig, { color: theme.text }]}>{s.target_pct == null ? '—' : `${Math.round(s.target_pct)}%`}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>{t('dashboard.target_label')}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>{money(s.target_received ?? s.received)} / {money(s.target)}</Text>
          </View>
        ) : null}
      </View>
      {s.target == null ? <Text style={[styles.meta, { color: theme.textSoft }]}>{t('dashboard.no_target')}</Text> : null}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { flexGrow: 1, flexShrink: 1, flexBasis: 440, minWidth: 280 },
  title: { fontSize: FontSize.lg, lineHeight: 24, fontFamily: Fonts.heading, marginBottom: 8 },
  big: { fontSize: 36, lineHeight: 42, fontFamily: Fonts.heading },
  meta: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 2 },
  cols: { flexDirection: 'row', flexWrap: 'wrap', gap: 20, marginTop: 14 },
  col: { flex: 1, minWidth: 130 },
  colHead: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, marginBottom: 6 },
  line: { flexDirection: 'row', justifyContent: 'space-between', gap: 8, paddingVertical: 3 },
  lineLabel: { flex: 1, fontSize: FontSize.sm, fontFamily: Fonts.body },
  lineValue: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  rings: { flexDirection: 'row', flexWrap: 'wrap', gap: 28, marginTop: 6 },
  ringItem: { alignItems: 'center', minWidth: 120 },
  ringBig: { fontSize: FontSize.xl, fontFamily: Fonts.heading, marginTop: 6 },
});
