/** Support issues as cards; the support log and the security page's investigations share it. */
import { router } from 'expo-router';
import { Pressable, StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useConfDate } from '../../lib/useConfDate';
import { GlassCard } from '../../ui/GlassCard';
import { StatusPill } from '../../ui/StatusBadge';
import { Heading, Line } from '../accounts/parts';
import type { Issue, Status } from './model';

export const ISSUE_TONE = { open: 'not_started', in_progress: 'due_soon', escalated: 'returned', resolved: 'received' } as const satisfies Record<Status, string>;

export function IssueList({ rows }: { rows: Issue[] }) {
  const { t } = useTranslation();
  const date = useConfDate();
  return (
    <>
      {rows.map((issue) => (
        <Pressable key={issue.id} accessibilityRole="button" accessibilityLabel={issue.title} onPress={() => router.push(`/(app)/admin/support/${issue.id}`)}>
          <GlassCard style={styles.row}>
            <Heading>{issue.title}</Heading>
            <View style={styles.pills}><StatusPill tone={ISSUE_TONE[issue.status]} label={t(`support.status.${issue.status}`)} /></View>
            <Line>
              {[t(`support.category.${issue.category}`), issue.account?.name, issue.reporter.user?.name ?? issue.reporter.name, date.day(issue.created_at, true)].filter(Boolean).join(' · ')}
            </Line>
          </GlassCard>
        </Pressable>
      ))}
    </>
  );
}

const styles = StyleSheet.create({ row: { marginBottom: 8 }, pills: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 4 } });
