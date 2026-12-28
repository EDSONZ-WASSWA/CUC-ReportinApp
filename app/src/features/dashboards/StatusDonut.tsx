import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { ChartCard } from '../../ui/ChartCard';
import type { Dashboard } from './api';
import { RangeMenu } from './RangeMenu';
import type { KpiRange } from './kpiRange';
import { statusFormName } from './api';

type Status = NonNullable<Dashboard['submission_status']>;

/** Counts for the chosen department chip (or the whole district), by the L171 rule: missing counts only reports past their due date. */
export function statusCounts(status: Status, dept: string | null): { on_time: number; late: number; missing: number; not_due: number } {
  if (dept) {
    const d = status.by_department?.find((x) => x.key === dept);
    if (d) return { on_time: d.on_time, late: d.late, missing: d.missing, not_due: d.not_due };
  }
  return { on_time: status.on_time, late: status.late, missing: status.missing, not_due: status.not_due ?? 0 };
}

/** The submission donut with department chips (L171). No progress bars. */
export function StatusDonut({ status, footer, range, onRange, rangeOptions, windowLabel }: {
  status: Status; footer?: React.ReactNode;
  /** Absent on the officer view: the page has one window (L222). */
  range?: KpiRange; onRange?: (r: KpiRange) => void; rangeOptions?: { value: KpiRange; label: string }[]; windowLabel?: string;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [dept, setDept] = useState<string | null>(null);
  const departments = status.by_department ?? [];
  const active = dept && departments.some((d) => d.key === dept) ? dept : null;
  const c = statusCounts(status, active);
  const sent = c.on_time + c.late;
  const due = sent + c.missing;
  return (
    <ChartCard
      title={t('dashboard.submission_status_title')}
      subtitle={[statusFormName(status), windowLabel || status.period_label].filter(Boolean).join(' · ')}
      kind="donut"
      centerLabel={`${sent}/${due}`}
      centerSub={t('dashboard.submitted').toLowerCase()}
      data={[
        { label: t('dashboard.on_time'), value: c.on_time, color: theme.good },
        { label: t('dashboard.late'), value: c.late, color: theme.warn },
        { label: t('dashboard.missing'), value: c.missing, color: theme.bad },
      ]}
      controls={(
        <View>
          {range && onRange && rangeOptions ? (
            <View style={styles.chips}>
              <RangeMenu options={rangeOptions} value={range} onChange={onRange} title={t('dashboard.submission_status_title')} />
            </View>
          ) : null}
          {departments.length > 0 ? (
        <View style={styles.chips} accessibilityRole="radiogroup">
          <Chip label={t('dashboard.all_departments')} selected={active === null} onPress={() => setDept(null)} />
          {departments.map((d) => (
            <Chip
              key={d.key}
              label={`${d.name} · ${d.on_time + d.late}/${d.on_time + d.late + d.missing}`}
              selected={active === d.key}
              onPress={() => setDept(d.key)}
            />
          ))}
        </View>
          ) : null}
        </View>
      )}
      footer={(
        <View>
          {c.not_due > 0 ? <Text style={[styles.note, { color: theme.textSoft }]}>{t('dashboard.not_due_yet', { count: c.not_due })}</Text> : null}
          {status.waived ? <Text style={[styles.note, { color: theme.textSoft }]}>{t('dashboard.waived_count', { count: status.waived })}</Text> : null}
          {footer}
        </View>
      )}
    />
  );
}

function Chip({ label, selected, onPress }: { label: string; selected: boolean; onPress: () => void }) {
  const { theme } = useTheme();
  return (
    <Pressable
      accessibilityRole="radio"
      accessibilityState={{ selected }}
      onPress={onPress}
      style={[styles.chip, { borderColor: selected ? theme.accent : theme.borderStrong, backgroundColor: selected ? theme.accent : theme.card }]}
    >
      <Text style={[styles.chipText, { color: selected ? theme.onAccent : theme.text }]} numberOfLines={1}>{label}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 10 },
  chip: { minHeight: 44, justifyContent: 'center', paddingHorizontal: 14, borderRadius: Radius.pill, borderWidth: 1, maxWidth: '100%' },
  chipText: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  note: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 8 },
});
