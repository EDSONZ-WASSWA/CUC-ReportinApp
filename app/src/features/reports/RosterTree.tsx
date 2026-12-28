import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useTerms } from '../../i18n/useTerms';
import { useConfDate } from '../../lib/useConfDate';
import { GlassCard } from '../../ui/GlassCard';
import { entryPill, sentOf, type RosterEntry, type RosterZone, zoneHeading } from './departmentModel';
import { useReportsPalette, type ReportsPalette } from './palette';
import { formName } from '../../lib/formName';
import { WaiveControl } from './WaiveControl';
import { waiveState } from './waive';

type Props = { zones: RosterZone[]; onOpen: (id: number) => void; selected?: number | null };

/** The department's roster (L199): zone or station, then district, then each of its forms with its state. */
export function RosterTree({ zones, onOpen, selected }: Props) {
  const { t } = useTranslation();
  const terms = useTerms();
  const p = useReportsPalette();
  // The first zone starts open; the reader's own taps win after that.
  const [toggled, setToggled] = useState<Record<number, boolean>>({});
  const progress = (c: RosterZone['counts']) => [
    t('reports.zone_progress', { submitted: sentOf(c), expected: c.expected }),
    c.waived ? t('dashboard.waived_count', { count: c.waived }) : null,
  ].filter(Boolean).join(' · ');
  return (
    <View>
      {zones.map((z, i) => {
        const open = toggled[z.id] ?? i === 0;
        return (
          <GlassCard key={z.id} style={styles.zone}>
            <Pressable
              accessibilityRole="button"
              accessibilityState={{ expanded: open }}
              onPress={() => setToggled((s) => ({ ...s, [z.id]: !open }))}
              style={styles.zoneHead}
            >
              <Text style={[styles.chevron, { color: p.theme.textSoft }]} aria-hidden>{open ? '▾' : '▸'}</Text>
              <View style={{ flex: 1 }}>
                <Text style={[styles.zoneName, { color: p.theme.text }]}>
                  {zoneHeading(z.name, z.type, terms.level('station'))}
                </Text>
                <Text style={[styles.meta, { color: p.theme.textSoft }]}>
                  {progress(z.counts)}
                </Text>
              </View>
            </Pressable>
            {open ? (
              <View style={styles.body}>
                {z.forms.map((e) => <Entry key={entryKey(e)} e={e} subject={{ type: 'zone', id: z.id, name: z.name }} p={p} onOpen={onOpen} selected={selected} />)}
                {z.districts.map((d) => (
                  <View key={d.id} style={styles.district}>
                    <View style={[styles.districtHead, { borderBottomColor: p.line }]}>
                      <Text style={[styles.districtName, { color: p.theme.text }]}>{d.name}</Text>
                      <Text style={[styles.meta, { color: p.theme.textSoft }]}>
                        {progress(d.counts)}
                      </Text>
                    </View>
                    {d.forms.map((e) => <Entry key={entryKey(e)} e={e} subject={{ type: 'district', id: d.id, name: d.name }} p={p} onOpen={onOpen} selected={selected} />)}
                  </View>
                ))}
              </View>
            ) : null}
          </GlassCard>
        );
      })}
    </View>
  );
}

const entryKey = (e: RosterEntry) => `${e.form.key}-${e.period.id}`;

function Entry({ e, subject, p, onOpen, selected }: {
  e: RosterEntry; subject: { type: 'district' | 'zone'; id: number; name: string }; p: ReportsPalette; onOpen: (id: number) => void; selected?: number | null;
}) {
  const { t } = useTranslation();
  const cd = useConfDate();
  const pill = entryPill(e);
  const tint = pill.tone === 'good' ? p.pillGood : pill.tone === 'warn' ? p.pillWarn : pill.tone === 'bad' ? p.pillBad : p.pillDraft;
  const id = e.submission_id;
  // L235.5: an entry not yet due has no report to open; its row opens the panel that holds the waive control.
  const state = waiveState(e);
  const panel = !id && state.kind === 'can_waive' && state.inPanel;
  const [shown, setShown] = useState(false);
  const content = (
    <>
      <View style={styles.entryMain}>
        <Text style={[styles.entryTitle, { color: p.theme.text }]} numberOfLines={2}>{formName(e.form)}</Text>
        <Text style={[styles.meta, { color: p.theme.textSoft }]}>
          {e.period.label}{e.status === 'not_due' ? ` · ${t('common.due', { date: cd.day(e.period.due_on) })}` : ''}
        </Text>
      </View>
      <View style={[styles.pill, { backgroundColor: tint.bg }]}>
        <Text style={[styles.pillText, { color: tint.fg }]}>{t(pill.key)}</Text>
      </View>
      {id ? <Text style={[styles.open, { color: p.theme.link }]} aria-hidden>›</Text>
        : panel ? <Text style={[styles.open, { color: p.theme.textSoft }]} aria-hidden>{shown ? '▾' : '▸'}</Text>
          : <View style={styles.openSpace} />}
    </>
  );
  // The waive control sits under the row, never inside its button.
  const waive = <WaiveControl entry={e} subject={subject} />;
  if (panel) {
    return (
      <View>
        <Pressable
          accessibilityRole="button"
          accessibilityState={{ expanded: shown }}
          accessibilityLabel={`${formName(e.form)} ${e.period.label}: ${t(pill.key)}`}
          onPress={() => setShown((v) => !v)}
          style={({ pressed }) => [styles.entry, pressed && { backgroundColor: p.theme.hover }]}
        >
          {content}
        </Pressable>
        {shown ? waive : null}
      </View>
    );
  }
  if (!id) return <View><View style={styles.entry}>{content}</View>{waive}</View>;
  return (
    <View><Pressable
      accessibilityRole="button"
      accessibilityState={{ selected: selected === id }}
      accessibilityLabel={`${formName(e.form)} ${e.period.label}: ${t(pill.key)}`}
      onPress={() => onOpen(id)}
      style={({ pressed }) => [styles.entry, (pressed || selected === id) && { backgroundColor: p.theme.hover }]}
    >
      {content}
    </Pressable>{waive}</View>
  );
}

const styles = StyleSheet.create({
  zone: { marginBottom: 12, padding: 12 },
  zoneHead: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 44 },
  chevron: { width: 16, fontSize: FontSize.base },
  zoneName: { fontSize: FontSize.lg, fontFamily: Fonts.headingSemi },
  body: { marginTop: 8, gap: 8 },
  district: { gap: 2 },
  districtHead: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'baseline', gap: 8, borderBottomWidth: 1, paddingBottom: 4, marginTop: 4 },
  districtName: { flex: 1, fontSize: FontSize.base, fontFamily: Fonts.bodyBold },
  entry: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 48, paddingVertical: 6, paddingHorizontal: 4, borderRadius: Radius.control },
  entryMain: { flex: 1, minWidth: 0 },
  entryTitle: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
  pill: { borderRadius: Radius.pill, paddingHorizontal: 10, paddingVertical: 3 },
  pillText: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
  open: { width: 12, fontSize: 20 },
  openSpace: { width: 12 },
});
