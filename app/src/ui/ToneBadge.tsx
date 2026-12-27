import { StyleSheet, Text, View } from 'react-native';

import { FontSize, Fonts, Radius } from '../constants/theme';
import { useTheme } from '../lib/theme';
import type { ReportTone } from '../lib/reportTone';
import { Icon } from './Icon';

/**
 * The report colour rule drawn (L173): green with a tick when sent, red when urgent or overdue, orange
 * otherwise. The tick and the words carry the meaning too, so colour is never the only signal.
 */
export function ToneBadge({ tone, label }: { tone: ReportTone; label: string }) {
  const { theme } = useTheme();
  const tint = tone === 'sent' ? theme.report.pillGood : tone === 'urgent' ? theme.report.pillBad : theme.report.pillWarn;
  return (
    <View style={[styles.pill, { backgroundColor: tint.bg }]}>
      {tone === 'sent' ? <Icon name="check" size={14} color={tint.fg} /> : null}
      <Text style={[styles.text, { color: tint.fg }]} numberOfLines={1}>{label}</Text>
    </View>
  );
}

/** The text colour of a tone, for a date or count shown next to the badge. */
export function toneColor(tone: ReportTone, theme: ReturnType<typeof useTheme>['theme']): string {
  return tone === 'sent' ? theme.report.pillGood.fg : tone === 'urgent' ? theme.report.pillBad.fg : theme.report.pillWarn.fg;
}

const styles = StyleSheet.create({
  pill: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 10, paddingVertical: 4, borderRadius: Radius.pill, alignSelf: 'flex-start' },
  text: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
});
