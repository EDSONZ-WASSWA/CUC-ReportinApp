import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { useConfDate } from '../../lib/useConfDate';
import { ToneBadge } from '../../ui/ToneBadge';
import type { NotSentReport } from './notSent';
import { queueRow } from './queueRow';

/** One report under "Not sent" (L208.2), in My Forms and in the Home reminders card. */
export function NotSentRow({ report, onOpen }: { report: NotSentReport; onOpen: (submissionId: number) => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const cd = useConfDate();
  const queued = queueRow({ submission_id: report.id }, { [report.id]: report.state })!;
  const title = report.title ?? t('forms.report_n', { id: report.id });
  const meta = [report.period, report.due_on ? t('common.due', { date: cd.day(report.due_on) }) : null].filter(Boolean).join(' · ');
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${title} ${report.period ?? ''}: ${t(queued.labelKey)}`}
      onPress={() => onOpen(report.id)}
      style={({ pressed }) => [styles.row, { borderBottomColor: theme.border }, pressed && { backgroundColor: theme.hover }]}
    >
      <View style={styles.text}>
        <Text style={[styles.title, { color: theme.text }]} numberOfLines={2}>{title}</Text>
        {meta ? <Text style={[styles.meta, { color: theme.textSoft }]} numberOfLines={1}>{meta}</Text> : null}
      </View>
      <ToneBadge tone={queued.tone} label={t(queued.labelKey)} />
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: { minHeight: 56, flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 8, borderBottomWidth: StyleSheet.hairlineWidth },
  text: { flex: 1, minWidth: 0 },
  title: { fontSize: FontSize.base, fontFamily: Fonts.bodySemi },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
});
