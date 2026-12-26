import { router } from 'expo-router';
import { useMemo, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import type { TFunction } from 'i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useRequestEdit } from '../forms/api';
import type { Submission } from '../forms/types';
import { formatDateTime } from '../../lib/format';
import { useAuth } from '../../lib/auth';
import { useConfig } from '../../lib/ConfigProvider';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { StatusBadge } from '../../ui/StatusBadge';
import { EmptyState, ErrorState, SkeletonBlock } from '../../ui/states';
import { RangeMenu } from '../dashboards/RangeMenu';
import { useSubmissions } from './api';
import {
  currentMonth, editState, groupByDepartment, monthParam, stripFor, switchYear, timeLeft, yearChoices, type EditState,
} from './monthStrip';

/**
 * The district's reports (L176): one list under a month strip (January to December) and a year, grouped by
 * department. A report sits under the month its period ends. While the edit window is open a row offers Edit
 * with the time left; after it the report is read only, with "Ask to edit".
 */
export function DistrictReports() {
  const { user } = useAuth();
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const posting = user?.postings?.[0];
  const now = useMemo(() => currentMonth(), []);
  const [sel, setSel] = useState(now);
  const month = monthParam(sel.year, sel.month);

  // The strip's counts come from the whole year; the list below is exactly the chosen month (server filter).
  const yearList = useSubmissions({ year: sel.year }, 1, true);
  const monthList = useSubmissions({ month }, 1, true);
  const strip = useMemo(() => stripFor(sel.year, yearList.data?.data ?? []), [sel.year, yearList.data]);
  const years = useMemo(() => yearChoices(now.year, yearList.data?.data ?? []), [now.year, yearList.data]);

  const monthName = (m: number, y: number, long = false) =>
    new Date(y, m - 1, 1).toLocaleDateString(i18n.language === 'lg' ? 'en-GB' : i18n.language, { month: long ? 'long' : 'short' });

  const monthRows = monthList.data?.data;
  const rows = useMemo(() => monthRows ?? [], [monthRows]);
  const groups = useMemo(() => groupByDepartment(rows), [rows]);

  return (
    <View style={styles.page}>
      <Text style={[styles.title, { color: theme.text }]} accessibilityRole="header">
        {posting ? `${posting.zone.name} · ${posting.district.name}` : t('reports.title')}
      </Text>
      <Text style={[styles.subtitle, { color: theme.textSoft }]}>{t('reports.district_subtitle')}</Text>

      <View style={styles.yearRow}>
        <RangeMenu
          title={t('reports.year')}
          options={years.map((y) => ({ value: String(y), label: String(y) }))}
          value={String(sel.year)}
          onChange={(v) => setSel((s) => switchYear(s, Number(v)))}
        />
      </View>

      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.strip} accessibilityRole="tablist">
        {strip.map((m) => {
          const active = m.month === sel.month;
          return (
            <Pressable
              key={m.param}
              accessibilityRole="tab"
              accessibilityState={{ selected: active }}
              accessibilityLabel={`${monthName(m.month, sel.year, true)} ${sel.year}${m.count > 0 ? `, ${t('reports.n_reports', { count: m.count })}` : ''}`}
              onPress={() => setSel((s) => ({ ...s, month: m.month }))}
              style={[styles.stripItem, { borderColor: active ? theme.accent : theme.borderStrong, backgroundColor: active ? theme.accent : theme.card }]}
            >
              <Text style={[styles.stripText, { color: active ? theme.onAccent : theme.text }]}>{monthName(m.month, sel.year)}</Text>
              {m.count > 0 ? (
                <View style={[styles.count, { backgroundColor: active ? theme.onAccent : theme.accent }]}>
                  <Text style={[styles.countText, { color: active ? theme.accent : theme.onAccent }]}>{m.count}</Text>
                </View>
              ) : null}
            </Pressable>
          );
        })}
      </ScrollView>

      {monthList.isPending ? <SkeletonBlock lines={4} /> : null}
      {monthList.error ? <ErrorState message={monthList.error.message} onRetry={() => void monthList.refetch()} /> : null}
      {!monthList.isPending && !monthList.error && rows.length === 0 ? (
        <EmptyState title={t('reports.month_empty', { month: `${monthName(sel.month, sel.year, true)} ${sel.year}` })} />
      ) : null}

      {groups.map((g) => (
        <View key={g.key} style={styles.group}>
          <Text style={[styles.groupTitle, { color: theme.text }]} accessibilityRole="header">
            {g.name ?? t('forms.officers_card')} · {t('reports.n_reports', { count: g.items.length })}
          </Text>
          {g.items.map((s) => <ReportRow key={s.id} s={s} />)}
        </View>
      ))}
    </View>
  );
}

/** "2 days 4 hours", "3 hours 10 minutes" or "12 minutes". */
function leftText(t: TFunction, ms: number): string {
  const { days, hours, minutes } = timeLeft(ms);
  if (days > 0) return t('reports.left_days_hours', { days, hours });
  if (hours > 0) return t('reports.left_hours_minutes', { hours, minutes });
  return t('reports.left_minutes', { minutes: Math.max(1, minutes) });
}

function ReportRow({ s }: { s: Submission }) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const { config } = useConfig();
  const tz = config.signed_in?.calendar.timezone;
  const state: EditState = editState(s);
  const [asking, setAsking] = useState(false);
  const [reason, setReason] = useState('');
  const ask = useRequestEdit();
  const sentBy = s.sent?.by?.name;
  const filled = (s.filled_by ?? s.contributors ?? []).map((c) => c.name);

  return (
    <GlassCard style={styles.row}>
      <Pressable accessibilityRole="button" onPress={() => router.push(`/(app)/reports/${s.id}` as never)} style={styles.rowTop}>
        <View style={{ flex: 1 }}>
          <Text style={[styles.rowTitle, { color: theme.text }]} numberOfLines={2}>{s.form.title} · {s.period?.label}</Text>
          <Text style={[styles.rowMeta, { color: theme.textSoft }]}>
            {s.reference_no ?? ''}
            {sentBy ? `${s.reference_no ? ' · ' : ''}${t('fill.sent_by', { name: sentBy, date: formatDateTime(s.sent?.at, i18n.language, tz) })}` : ''}
          </Text>
          {filled.length > 0 ? <Text style={[styles.rowMeta, { color: theme.textSoft }]}>{t('fill.filled_by', { names: filled.join(', ') })}</Text> : null}
        </View>
        <StatusBadge status={s.display_status} />
      </Pressable>
      <View style={styles.rowActions}>
        {state.kind === 'edit' ? (
          <>
            <Text style={[styles.left, { color: theme.text }]}>{t('reports.edit_time_left', { time: leftText(t, state.msLeft) })}</Text>
            <NeuButton title={t('reports.edit')} size="sm" onPress={() => router.push(`/(app)/forms/${s.id}?edit=1` as never)} />
          </>
        ) : state.kind === 'requested' ? (
          <Text style={[styles.left, { color: theme.textSoft }]}>{t('reports.edit_asked_on', { date: formatDateTime(state.at, i18n.language, tz) })}</Text>
        ) : state.kind === 'ask' ? (
          <>
            <Text style={[styles.left, { color: theme.textSoft }]}>{t('reports.read_only')}</Text>
            <NeuButton title={t('reports.ask_to_edit')} variant="secondary" size="sm" onPress={() => setAsking(true)} />
          </>
        ) : (
          <Text style={[styles.left, { color: theme.textSoft }]}>{t('reports.read_only')}</Text>
        )}
      </View>
      <Modal visible={asking} title={t('reports.ask_to_edit_title')} onClose={() => setAsking(false)}>
        <Text style={[styles.rowMeta, { color: theme.textSoft, marginBottom: 8 }]}>{t('reports.ask_to_edit_hint')}</Text>
        <TextInput
          value={reason}
          onChangeText={setReason}
          placeholder={t('reports.ask_reason_placeholder')}
          placeholderTextColor={theme.textSoft}
          multiline
          style={[styles.input, { backgroundColor: theme.inputBg, color: theme.text, borderColor: theme.borderStrong }]}
        />
        {ask.error ? <Text accessibilityRole="alert" style={[styles.rowMeta, { color: theme.danger, marginBottom: 8 }]}>{ask.error.message}</Text> : null}
        <NeuButton
          title={t('reports.send_request')}
          disabled={reason.trim() === '' || ask.isPending}
          onPress={() => ask.mutate({ id: s.id, reason: reason.trim() }, { onSuccess: () => { setAsking(false); setReason(''); } })}
        />
      </Modal>
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  page: { width: '100%', maxWidth: 1100, alignSelf: 'center' },
  title: { fontSize: FontSize.xxl, fontFamily: Fonts.headingExtra },
  subtitle: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 4, marginBottom: 12 },
  yearRow: { marginBottom: 10 },
  strip: { gap: 8, paddingBottom: 6, marginBottom: 12 },
  stripItem: { minHeight: 44, minWidth: 60, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, borderWidth: 1, borderRadius: Radius.control, paddingHorizontal: 14 },
  stripText: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  count: { minWidth: 20, height: 20, borderRadius: 10, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 5 },
  countText: { fontSize: 11, fontFamily: Fonts.bodyBold },
  group: { marginTop: 8, gap: 10 },
  groupTitle: { fontSize: FontSize.base, fontFamily: Fonts.headingSemi, marginTop: 4 },
  row: { padding: 14, gap: 10 },
  rowTop: { flexDirection: 'row', alignItems: 'flex-start', gap: 10, minHeight: 44 },
  rowTitle: { fontSize: FontSize.base, fontFamily: Fonts.bodySemi },
  rowMeta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
  rowActions: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' },
  left: { flexShrink: 1, fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  input: { minHeight: 88, borderRadius: Radius.control, borderWidth: 1, padding: 10, fontSize: FontSize.sm, fontFamily: Fonts.body, textAlignVertical: 'top', marginBottom: 12 },
});
