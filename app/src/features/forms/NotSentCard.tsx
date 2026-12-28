import { StyleSheet, Text } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { NotSentRow } from './NotSentRow';
import type { NotSentReport } from './notSent';

/** The "Not sent" group (L208.2, L209.5): nothing at all when there is nothing queued. */
export function NotSentCard({ reports, onOpen }: { reports: NotSentReport[]; onOpen: (submissionId: number) => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  if (reports.length === 0) return null;
  return (
    <GlassCard style={styles.card}>
      <Text accessibilityRole="header" style={[styles.title, { color: theme.text }]}>{t('forms.not_sent')}</Text>
      {reports.map((r) => <NotSentRow key={r.id} report={r} onOpen={onOpen} />)}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { padding: 16, marginBottom: 12 },
  title: { fontSize: FontSize.base, fontFamily: Fonts.headingSemi },
});
