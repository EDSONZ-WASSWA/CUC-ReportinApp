import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Radius, Spacing } from '../../constants/theme';
import type { Submission } from '../forms/types';
import { useTheme } from '../../lib/theme';
import { StatusBadge } from '../../ui/StatusBadge';
import type { ReportGroup } from './api';

type Row =
  | { kind: 'group'; key: string; label: string | null; count: number; depth: number; hasContent: boolean }
  | { kind: 'submission'; submission: Submission; depth: number };

/**
 * Collapsible report tree: officers get department → zone → church, departmentals
 * get zone → church (the API decides the depth). Rendered as a flat row list —
 * never Pressable-inside-Pressable, which is invalid <button> nesting on web.
 * Top-level groups start open.
 */
export function GroupedReports({ groups }: { groups: ReportGroup[] }) {
  const { t } = useTranslation();
  const [open, setOpen] = useState<Set<string>>(() => new Set(groups.map((g) => g.key)));

  const rows: Row[] = [];
  const walk = (node: ReportGroup, depth: number) => {
    const isOpen = open.has(node.key);
    rows.push({
      kind: 'group',
      key: node.key,
      label: node.label ?? (node.key.startsWith('dept:') ? t('reports.conference_office') : '—'),
      count: node.count,
      depth,
      hasContent: node.children.length > 0 || node.submissions.length > 0,
    });
    if (!isOpen) return;
    for (const child of node.children) walk(child, depth + 1);
    for (const s of node.submissions) rows.push({ kind: 'submission', submission: s, depth: depth + 1 });
  };
  groups.forEach((g) => walk(g, 0));

  const toggle = (key: string) =>
    setOpen((prev) => {
      const next = new Set(prev);
      if (next.has(key)) next.delete(key); else next.add(key);
      return next;
    });

  return (
    <View style={styles.root}>
      {rows.map((row) =>
        row.kind === 'group' ? (
          <GroupHeaderRow key={row.key} row={row} isOpen={open.has(row.key)} onToggle={() => toggle(row.key)} />
        ) : (
          <SubmissionRow key={row.submission.id} submission={row.submission} depth={row.depth} />
        ),
      )}
    </View>
  );
}

function GroupHeaderRow({ row, isOpen, onToggle }: { row: Extract<Row, { kind: 'group' }>; isOpen: boolean; onToggle: () => void }) {
  const { theme } = useTheme();
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ expanded: isOpen }}
      onPress={row.hasContent ? onToggle : undefined}
      style={[styles.groupHeader, { borderColor: theme.glassBorder, paddingLeft: Spacing(3) + row.depth * 14 }]}
    >
      <Text style={[styles.chevron, { color: theme.textSoft }]}>{isOpen ? '▾' : '▸'}</Text>
      <Text style={[styles.groupLabel, { color: theme.text }]} numberOfLines={1}>
        {row.label}
      </Text>
      <View style={[styles.countBadge, { backgroundColor: theme.inputBg }]}>
        <Text style={[styles.countText, { color: theme.textSoft }]}>{row.count}</Text>
      </View>
    </Pressable>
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
