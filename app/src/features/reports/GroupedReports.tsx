import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Radius, Spacing } from '../../constants/theme';
import type { Submission } from '../forms/types';
import { useTheme } from '../../lib/theme';
import { StatusBadge } from '../../ui/StatusBadge';
import type { ReportGroup } from './api';

/**
 * Collapsible report tree: officers get department → zone → church, departmentals
 * get zone → church (the API decides the depth). Top-level groups start open.
 */
export function GroupedReports({ groups }: { groups: ReportGroup[] }) {
  return (
    <View style={styles.root}>
      {groups.map((g) => (
        <GroupNode key={g.key} node={g} depth={0} />
      ))}
    </View>
  );
}

function GroupNode({ node, depth }: { node: ReportGroup; depth: number }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [open, setOpen] = useState(depth === 0);
  const hasContent = node.children.length > 0 || node.submissions.length > 0;
  const label = node.label ?? (node.key.startsWith('dept:') ? t('reports.conference_office') : '—');

  return (
    <View>
      <Pressable
        accessibilityRole="button"
        accessibilityState={{ expanded: open }}
        onPress={() => hasContent && setOpen((o) => !o)}
        style={[styles.groupHeader, { borderColor: theme.glassBorder, paddingLeft: Spacing(3) + depth * 14 }]}
      >
        <Text style={[styles.chevron, { color: theme.textSoft }]}>{open ? '▾' : '▸'}</Text>
        <Text style={[styles.groupLabel, { color: theme.text }]} numberOfLines={1}>
          {label}
        </Text>
        <View style={[styles.countBadge, { backgroundColor: theme.inputBg }]}>
          <Text style={[styles.countText, { color: theme.textSoft }]}>{node.count}</Text>
        </View>
      </Pressable>
      {open ? (
        <View>
          {node.children.map((child) => (
            <GroupNode key={child.key} node={child} depth={depth + 1} />
          ))}
          {node.submissions.map((s) => (
            <SubmissionRow key={s.id} submission={s} depth={depth + 1} />
          ))}
        </View>
      ) : null}
    </View>
  );
}

function SubmissionRow({ submission, depth }: { submission: Submission; depth: number }) {
  const { theme } = useTheme();
  return (
    <Pressable
      accessibilityRole="button"
      onPress={() => router.push(`/(app)/reports/${submission.id}` as never)}
      style={[styles.row, { borderColor: theme.glassBorder, paddingLeft: Spacing(3) + depth * 14 + 18 }]}
    >
      <View style={styles.rowMain}>
        <Text style={[styles.rowTitle, { color: theme.text }]} numberOfLines={1}>
          {submission.form.title}
        </Text>
        <Text style={[styles.rowMeta, { color: theme.textSoft }]} numberOfLines={1}>
          {[submission.period?.label, submission.reference_no].filter(Boolean).join(' · ')}
        </Text>
      </View>
      <StatusBadge status={submission.display_status} />
    </Pressable>
  );
}

const styles = StyleSheet.create({
  root: { gap: 6 },
  groupHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    minHeight: 44,
    paddingRight: Spacing(3),
    borderBottomWidth: StyleSheet.hairlineWidth,
  },
  chevron: { fontSize: FontSize.sm, width: 14, textAlign: 'center' },
  groupLabel: { flex: 1, fontSize: FontSize.sm, fontWeight: '700' },
  countBadge: { borderRadius: Radius.pill, paddingHorizontal: 9, paddingVertical: 2, minWidth: 26, alignItems: 'center' },
  countText: { fontSize: FontSize.xs, fontWeight: '800' },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    minHeight: 48,
    paddingRight: Spacing(3),
    paddingVertical: 8,
    borderBottomWidth: StyleSheet.hairlineWidth,
  },
  rowMain: { flex: 1, gap: 2 },
  rowTitle: { fontSize: FontSize.sm, fontWeight: '600' },
  rowMeta: { fontSize: FontSize.xs },
});
