import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { SkeletonBlock } from '../../ui/states';
import { StatusBadge } from '../../ui/StatusBadge';
import type { DisplayStatus } from '../forms/types';

export type LatestRow = {
  id: number;
  title: string;
  subject: string | null;
  period: string | null;
  submittedAt: string | null;
  /** `submitted` or `late`: shown in the app only (D53). */
  status: DisplayStatus;
};

/** The five latest sent reports of the own unit (L198, L199), on Home and on My Reports. */
export function LatestReports({ rows, onOpen, selected, bare }: { /** Undefined while loading (L213.3). */ rows: LatestRow[] | undefined; onOpen: (id: number) => void; selected?: number | null; /** Inside another card. */ bare?: boolean }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const cd = useConfDate();
  const Box = bare ? View : GlassCard;
  return (
    <Box style={bare ? undefined : styles.card}>
      <Text style={[styles.title, { color: theme.text }]} accessibilityRole="header">{t('reports.latest_title')}</Text>
      {rows === undefined ? <SkeletonBlock lines={3} /> : null}
      {rows?.length === 0 ? <Text style={[styles.meta, { color: theme.textSoft }]}>{t('reports.latest_empty')}</Text> : null}
      {rows?.map((r) => (
        <Pressable
          key={r.id}
          accessibilityRole="button"
          accessibilityState={{ selected: selected === r.id }}
          onPress={() => onOpen(r.id)}
          style={({ pressed }) => [styles.row, { borderTopColor: theme.border }, (pressed || selected === r.id) && { backgroundColor: theme.hover }]}
        >
          <View style={styles.main}>
            <Text style={[styles.name, { color: theme.text }]} numberOfLines={2}>{r.title}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]} numberOfLines={2}>
              {[r.subject, r.period, r.submittedAt ? cd.day(r.submittedAt, true) : null].filter(Boolean).join(' · ')}
            </Text>
          </View>
          <StatusBadge status={r.status} />
        </Pressable>
      ))}
    </Box>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 16 },
  title: { fontSize: FontSize.lg, fontFamily: Fonts.heading, marginBottom: 6 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 56, paddingVertical: 8, borderTopWidth: StyleSheet.hairlineWidth },
  main: { flex: 1, minWidth: 0 },
  name: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
});
