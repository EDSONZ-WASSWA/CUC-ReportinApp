/**
 * The problems list above the builder tabs. An issue with a section path is a button: it selects that
 * section (and marks the giving toggle for `giving_marker_removed`, L164) so the owner of the draft lands on it.
 */
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import type { FormDefinition } from '../forms/types';
import type { Issue } from './api';
import { issueTarget, type IssueTarget } from './issueErrors';
import { describeIssuePath } from './keys';

/** The sentence shown for an issue: the translated one when the code has one, else the server's message. */
export function useIssueText() {
  const { t } = useTranslation();
  return (i: Issue) => (i.code === 'giving_marker_removed' ? t('builder.issue.giving_marker_removed')
    : i.code === 'display_name_taken' ? t('builder.err.display_name_taken')
    : i.message);
}

export function IssueList({ issues, definition, max = 8, onJump }: { issues: Issue[]; definition: FormDefinition; max?: number; onJump: (target: IssueTarget) => void }) {
  const { theme } = useTheme();
  const text = useIssueText();
  return (
    <View>
      {issues.slice(0, max).map((i, n) => {
        const color = i.severity === 'warning' ? theme.warnText : theme.danger;
        const target = issueTarget(i.path);
        // A taken name is about the form itself: its sentence needs no path before it.
        const body = `${i.path && i.code !== 'display_name_taken' ? `${describeIssuePath(i.path, definition)}: ` : ''}${text(i)}`;
        return target ? (
          <Pressable key={n} accessibilityRole="button" onPress={() => onJump(target)} style={styles.row}>
            <Text style={[styles.issue, { color, textDecorationLine: 'underline' }]}>{body}</Text>
          </Pressable>
        ) : (
          <Text key={n} style={[styles.issue, { color }]}>{body}</Text>
        );
      })}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { minHeight: 28, justifyContent: 'center' },
  issue: { fontSize: FontSize.sm, marginBottom: 2 },
});
