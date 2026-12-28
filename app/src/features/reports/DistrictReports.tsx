import { router } from 'expo-router';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, TextInput, View, type ScrollViewInstance } from 'react-native';
import { useTranslation } from 'react-i18next';
import type { TFunction } from 'i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useRequestEdit } from '../forms/api';
import { editErrorText } from '../forms/editErrors';
import type { Submission } from '../forms/types';
import { useConfDate } from '../../lib/useConfDate';
import { useAuth } from '../../lib/auth';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { StatusBadge } from '../../ui/StatusBadge';
import { EmptyState, ErrorState, SkeletonBlock } from '../../ui/states';
import { RangeMenu } from '../dashboards/RangeMenu';
import { useSubmissions } from './api';
import {
  editState, groupByDepartment, monthParam, stripFromMonths, switchYear, timeLeft, yearChoices, type EditState,
} from './monthStrip';
import { formName } from '../../lib/formName';

/**
 * The district's reports (L176): one list under a month strip (January to December) and a year, grouped by
 * department. A report sits under the month its period ends. While the edit window is open a row offers Edit
 * with the time left; after it the report is read only, with "Ask to edit".
 */
export function DistrictReports() {
  const { user } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const posting = user?.postings?.[0];
  const cd = useConfDate();
  const now = useMemo(() => cd.currentMonth(), [cd.tz]); // eslint-disable-line react-hooks/exhaustive-deps
  const [sel, setSel] = useState(now);
  const month = monthParam(sel.year, sel.month);
  // The pastor's own district(s) only: a zone leader who is also a pastor sees just their district here (L185).
  const district = useMemo(() => {
    const ids = (user?.postings ?? []).map((p) => p.district.id);
    return ids.length > 0 ? [...new Set(ids)].join(',') : undefined;
  }, [user?.postings]);
  const status = 'submitted,returned'; // L183: sent and returned reports only, never drafts

  // The strip's counts are the server's `meta.months` for the year; the list is exactly the chosen month.
  const yearList = useSubmissions({ year: sel.year, district, status }, 1, true);
  const monthList = useSubmissions({ month, district, status }, 1, true);
  const strip = useMemo(() => stripFromMonths(sel.year, yearList.data?.meta.months), [sel.year, yearList.data]);
  const years = useMemo(() => yearChoices(now.year), [now.year]);
  const monthName = (m: number, y: number, long = false) => cd.month(y, m, long);

  // At 390 px the chosen month may sit off screen: scroll it into view.
  const stripRef = useRef<ScrollViewInstance>(null);
  // The items differ in width (a count badge), so each reports its own place and the chosen one is centred (never clipped at the end).
  const stripPlaces = useRef<Record<number, { x: number; w: number }>>({});
  const stripWidth = useRef(0);
  const centreChosen = (month: number) => {
    const at = stripPlaces.current[month];
    if (!at || stripWidth.current === 0) return;
    stripRef.current?.scrollTo({ x: Math.max(0, at.x - (stripWidth.current - at.w) / 2), animated: false });
  };
  useEffect(() => {
    centreChosen(sel.month);
  }, [sel.month, sel.year]);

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

      <ScrollView
        ref={stripRef}
        horizontal
        showsHorizontalScrollIndicator={false}
        contentContainerStyle={styles.strip}
        accessibilityRole="tablist"
        onLayout={(e) => { stripWidth.current = e.nativeEvent.layout.width; centreChosen(sel.month); }}
      >
        {strip.map((m) => {
          const active = m.month === sel.month;
          return (
            <Pressable
              key={m.param}
              accessibilityRole="tab"
              accessibilityState={{ selected: active }}
              accessibilityLabel={`${monthName(m.month, sel.year, true)} ${sel.year}${m.count > 0 ? `, ${t('reports.n_reports', { count: m.count })}` : ''}`}
              onLayout={(e) => {
                stripPlaces.current[m.month] = { x: e.nativeEvent.layout.x, w: e.nativeEvent.layout.width };
                if (m.month === sel.month) centreChosen(m.month);
              }}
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
  const { t } = useTranslation();
  const { theme } = useTheme();
  const cd = useConfDate();
  const state: EditState = editState(s);
  const [asking, setAsking] = useState(false);
  const [reason, setReason] = useState('');
  const ask = useRequestEdit();
  const sentBy = s.sent?.by?.name;
  const first = s.first_sent;
  const differs = !!first && (first.by?.name !== s.sent?.by?.name || first.at !== s.sent?.at);
  const returned = s.status === 'returned';
  const filled = (s.filled_by ?? s.contributors ?? []).map((c) => c.name);

  return (
    <GlassCard style={styles.row}>
      <Pressable accessibilityRole="button" onPress={() => router.push(`/(app)/reports/${s.id}` as never)} style={styles.rowTop}>
        <View style={{ flex: 1 }}>
          <Text style={[styles.rowTitle, { color: theme.text }]} numberOfLines={2}>{formName(s.form)} · {s.period?.label}</Text>
          <Text style={[styles.rowMeta, { color: theme.textSoft }]}>
            {s.reference_no ?? ''}
            {sentBy ? `${s.reference_no ? ' · ' : ''}${t('fill.sent_by', { name: sentBy, date: cd.dateTime(s.sent?.at) })}` : ''}
          </Text>
          {differs && first?.by ? (
            <Text style={[styles.rowMeta, { color: theme.textSoft }]}>{t('fill.first_sent_by', { name: first.by.name, date: cd.dateTime(first.at) })}</Text>
          ) : null}
          {filled.length > 0 ? <Text style={[styles.rowMeta, { color: theme.textSoft }]}>{t('fill.filled_by', { names: filled.join(', ') })}</Text> : null}
        </View>
        <StatusBadge status={s.display_status} />
      </Pressable>
      <View style={styles.rowActions}>
        {returned ? (
          <>
            <Text style={[styles.left, { color: theme.text }]}>{t('reports.returned_note')}</Text>
            <NeuButton title={t('reports.fix_and_resend')} size="sm" onPress={() => router.push(`/(app)/forms/${s.id}` as never)} />
          </>
        ) : state.kind === 'edit' ? (
          <>
            <Text style={[styles.left, { color: theme.text }]}>{t('reports.edit_time_left', { time: state.msLeft == null ? t('reports.edit_open') : leftText(t, state.msLeft) })}</Text>
            <NeuButton title={t('reports.edit')} size="sm" onPress={() => router.push(`/(app)/forms/${s.id}?edit=1` as never)} />
          </>
        ) : state.kind === 'requested' ? (
          <Text style={[styles.left, { color: theme.textSoft }]}>{t('reports.edit_asked_on', { date: cd.dateTime(state.at) })}</Text>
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
        {ask.error ? <Text accessibilityRole="alert" style={[styles.rowMeta, { color: theme.danger, marginBottom: 8 }]}>{editErrorText(ask.error, t)}</Text> : null}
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
