import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { StatusPill } from '../../ui/StatusBadge';
import { placeLine, STATE_TONE, stateOf, type Intervention } from './model';
import { useInterventionText } from './useText';

/** One request, as both sides read it; `children` are the caller's actions. */
export function RequestItem({ item, now, showRequester, highlight, children }: {
  item: Intervention;
  now: number;
  showRequester?: boolean;
  highlight?: boolean;
  children?: ReactNode;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { dateTime } = useConfDate();
  const { left } = useInterventionText();
  const state = stateOf(item, now);
  const s = item.submission;
  const title = s ? s.form_display_name || s.form : t('access.report_gone');
  const line = (text: string, soft = true) => <Text style={[styles.line, { color: soft ? theme.textSoft : theme.text }]}>{text}</Text>;

  return (
    <GlassCard style={[styles.card, highlight && { borderColor: theme.accent, borderWidth: 2 }]}>
      <View testID={`request-${item.id}`} style={styles.head}>
        <Text style={[styles.title, { color: theme.text }]}>{title}</Text>
        <StatusPill tone={STATE_TONE[state]} label={t(`access.state.${state}`)} />
      </View>
      {s ? line([s.reference_no, placeLine(s), s.period].filter(Boolean).join(' · ')) : null}
      {showRequester && item.requester ? line(t('access.asked_by', { name: item.requester.name, date: dateTime(item.requested_at) })) : line(t('access.asked_on', { date: dateTime(item.requested_at) }))}
      <View style={[styles.reason, { backgroundColor: theme.inputBg }]}>{line(t('access.reason_line', { reason: item.reason }), false)}</View>
      {state === 'live' ? line(t('access.time_left', { left: left(item.expires_at, now), date: dateTime(item.expires_at) }), false) : null}
      {item.decided_by && state !== 'waiting' ? line(t('access.decided_by', { name: item.decided_by.name, date: dateTime(item.decided_at) })) : null}
      {state === 'refused' && item.decision_note ? line(t('access.note_line', { note: item.decision_note }), false) : null}
      {item.views && item.views.count > 0 ? line(t('access.views_count', { count: item.views.count, date: dateTime(item.views.last_at) })) : null}
      {children ? <View style={styles.actions}>{children}</View> : null}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12, padding: 16 },
  head: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 8, marginBottom: 4 },
  title: { fontFamily: Fonts.bodySemi, fontSize: FontSize.base, flexShrink: 1 },
  line: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginTop: 2 },
  reason: { borderRadius: Radius.control, padding: 10, marginTop: 6, marginBottom: 2 },
  actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 8 },
});
