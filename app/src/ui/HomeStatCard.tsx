import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../constants/theme';
import { homeCardView } from '../features/dashboards/homeCard';
import { groupDigits } from '../features/forms/numberFormat';
import type { HomeCard } from '../features/builder/api';
import { useTheme } from '../lib/theme';
import { ChartCard } from './ChartCard';
import { KpiCard } from './KpiCard';

/**
 * One Home statistic of a department (D41): a KPI tile or a chart, chosen by the card's kind. The
 * department dashboard and the builder's Home tab both draw it, so the preview is the real Home.
 * A card built from sample figures says so, and is never drawn as real.
 */
export function HomeStatCard({ card }: { card: HomeCard }) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const v = homeCardView(card);
  const mark = v.sample ? <Text style={[styles.sample, { color: theme.warnText }]}>{t('builder.home.sample')}</Text> : undefined;
  const subtitle = card.period?.label;

  if (v.shape === 'kpi') {
    const delta = v.deltaPct === null ? null : `${v.deltaPct >= 0 ? '▲' : '▼'} ${Math.abs(v.deltaPct).toFixed(1)}%`;
    return (
      <KpiCard
        label={v.title}
        value={v.value}
        unit={v.unit}
        previous={v.previous}
        delta={delta}
        tone={v.deltaPct !== null && v.deltaPct < 0 ? 'red' : 'blue'}
        footer={mark}
      />
    );
  }
  if (v.shape === 'ratio') {
    const delta = v.points === null ? null : `${v.points >= 0 ? '▲' : '▼'} ${t('dashboard.ratio_points', { count: Math.abs(v.points) })}`;
    return (
      <KpiCard
        label={v.title}
        value={v.value}
        unit="%"
        decimals={1}
        previous={v.previous}
        delta={delta}
        tone={v.points !== null && v.points < 0 ? 'red' : 'blue'}
        footer={(
          <View>
            {v.numerator !== null && v.denominator !== null ? (
              <Text style={[styles.empty, { color: theme.textSoft }]}>{t('dashboard.ratio_of', { part: groupDigits(v.numerator, i18n.language), whole: groupDigits(v.denominator, i18n.language) })}</Text>
            ) : null}
            {mark}
          </View>
        )}
      />
    );
  }
  if (v.empty) {
    return (
      <ChartCard title={v.title} kind="bar" subtitle={subtitle} data={[]} footer={<Text style={[styles.empty, { color: theme.textSoft }]}>{t('builder.home.no_data')}</Text>} />
    );
  }
  if (v.shape === 'line') {
    return <ChartCard title={v.title} kind="line" subtitle={subtitle} labels={v.labels} series={[{ name: v.title, data: v.data }]} footer={mark} />;
  }
  if (v.shape === 'bar') {
    return <ChartCard title={v.title} kind="bar" subtitle={subtitle} data={v.data} footer={mark} />;
  }
  return (
    <ChartCard
      title={v.title}
      kind="donut"
      subtitle={subtitle}
      data={v.data}
      centerLabel={groupDigits(v.total, i18n.language)}
      footer={<View>{mark}</View>}
    />
  );
}

const styles = StyleSheet.create({
  sample: { fontSize: FontSize.xs, fontWeight: '800', marginTop: 6 },
  empty: { fontSize: FontSize.sm },
});
