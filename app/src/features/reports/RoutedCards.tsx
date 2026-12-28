import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { formName } from '../../lib/formName';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { EmptyState, SkeletonBlock } from '../../ui/states';
import { notStored } from '../../lib/loadState';
import type { useRouted } from './api';
import { LatestReports } from './LatestReports';
import { COUNT_ORDER, routedItems, sectionList } from './routed';

/**
 * L224: one card per form the officer's office receives, with the latest period's counts and reports. The screen
 * holds the read and speaks for it (one notice per screen, L232.3); a failed one shows nothing here.
 */
export function RoutedCards({ routed, onOpen, selected }: { routed: ReturnType<typeof useRouted>; onOpen: (id: number) => void; selected?: number | null }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const cd = useConfDate();
  const items = routedItems(routed.data?.offices ?? []);
  return (
    <View>
      {!routed.data && !routed.error && !notStored(routed) ? <SkeletonBlock lines={4} /> : null}
      {routed.data && items.length === 0 ? <EmptyState title={t('reports.routed_none')} /> : null}
      <View style={styles.row}>
        {items.map((item) => (item.kind === 'not_ready' ? (
          <GlassCard key={item.key} style={styles.card}>
            <Text style={[styles.office, { color: theme.textSoft }]}>{item.office}</Text>
            <Text style={[styles.title, { color: theme.text }]}>{t('reports.own_not_ready')}</Text>
          </GlassCard>
        ) : (
          <GlassCard key={item.key} style={styles.card}>
            <Text style={[styles.office, { color: theme.textSoft }]}>{item.office}</Text>
            <Text style={[styles.title, { color: theme.text }]} accessibilityRole="header">{formName(item.card.form)}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {[
                item.card.period ? `${item.card.period.label} · ${t('common.due', { date: cd.day(item.card.period.due_on, true) })}` : t('reports.no_period_yet'),
                item.card.sections ? t('reports.sections_only', { list: sectionList(item.card.sections) }) : null,
              ].filter(Boolean).join(' · ')}
            </Text>
            <View style={styles.counts}>
              {COUNT_ORDER.map((k) => (
                <View key={k} style={styles.count} accessible accessibilityLabel={`${t(`reports.count_${k}`)}: ${item.card.counts[k]}`}>
                  <Text style={[styles.figure, { color: theme.text }]}>{item.card.counts[k]}</Text>
                  <Text style={[styles.meta, { color: theme.textSoft }]}>{t(`reports.count_${k}`)}</Text>
                </View>
              ))}
            </View>
            <LatestReports
              bare
              selected={selected}
              onOpen={onOpen}
              rows={item.card.latest.map((r) => ({
                id: r.id, title: r.subject.name, subject: r.zone?.name ?? null, period: r.period.label, submittedAt: r.submitted_at, status: r.display_status,
              }))}
            />
          </GlassCard>
        )))}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', flexWrap: 'wrap', gap: 16, marginBottom: 16, alignItems: 'stretch' },
  card: { flexGrow: 1, flexBasis: 320, minWidth: 0 },
  office: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
  title: { fontSize: FontSize.base, fontFamily: Fonts.heading, marginTop: 2 },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
  counts: { flexDirection: 'row', flexWrap: 'wrap', gap: 14, marginVertical: 12 },
  count: { minWidth: 64 },
  figure: { fontSize: FontSize.xl, fontFamily: Fonts.headingExtra },
});
