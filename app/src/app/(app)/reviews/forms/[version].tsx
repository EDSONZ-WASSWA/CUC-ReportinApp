import { useLocalSearchParams, useRouter } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../../../constants/theme';
import { ApiError } from '../../../../lib/api';
import { useAuth } from '../../../../lib/auth';
import { useTheme } from '../../../../lib/theme';
import { ImpactSummaryView } from '../../../../features/builder/ImpactSummary';
import { PreviewTab } from '../../../../features/builder/PreviewTab';
import { StateBadge } from '../../../../features/builder/StateBadge';
import { toV2 } from '../../../../features/forms/upgrade';
import { label } from '../../../../features/forms/types';
import { RequestCard } from '../../../../features/requests/RequestCard';
import { useReview, useReviewDecision, type Review } from '../../../../features/requests/api';
import { audienceNames, changeLines, givingMarkerChange, seenByNames, splitProperty, type ChangeLine } from '../../../../features/requests/model';
import type { AudienceRow, HomeStat } from '../../../../features/builder/api';
import { useDay } from '../../../../hooks/use-day';
import { GlassCard } from '../../../../ui/GlassCard';
import { HomeStatCard } from '../../../../ui/HomeStatCard';
import { InlineMessage } from '../../../../ui/InlineMessage';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { NeuToggle } from '../../../../ui/NeuToggle';
import { Screen } from '../../../../ui/Screen';
import { SegmentedControl } from '../../../../ui/SegmentedControl';
import { EmptyState, ErrorState, SkeletonBlock } from '../../../../ui/states';
import { withReference } from '../../../../lib/requestRef';

type Tab = 'summary' | 'preview' | 'home';

/**
 * The owner's review of a form version (D27, D45, L141, L148): what changes, how it looks, what it does
 * to open drafts, then Approve (bound to the version's checksum) or Request changes. Works on a phone.
 */
export default function ReviewScreen() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const { version } = useLocalSearchParams<{ version: string }>();
  const id = Number(version);
  const review = useReview(Number.isInteger(id) ? id : null);

  if (!can('forms.request')) return <Screen><EmptyState title={t('admin.no_access')} hint={t('builder.req.no_access_hint')} /></Screen>;
  if (review.isLoading) return <Screen><SkeletonBlock lines={6} /></Screen>;
  if (review.isError || !review.data) {
    const gone = review.error instanceof ApiError && (review.error.status === 404 || review.error.status === 403);
    return <Screen>{gone ? <EmptyState title={t('builder.review.unavailable')} hint={t('builder.review.unavailable_hint')} /> : <ErrorState message={withReference(t('builder.req.load_failed'), review.error)} onRetry={() => review.refetch()} />}</Screen>;
  }
  return <ReviewBody versionId={id} review={review.data} />;
}

function ReviewBody({ versionId, review }: { versionId: number; review: Review }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const router = useRouter();
  const day = useDay();
  const { approve, requestChanges } = useReviewDecision(versionId);
  const [tab, setTab] = useState<Tab>('summary');
  const [current, setCurrent] = useState(false);
  const [note, setNote] = useState('');
  const [asking, setAsking] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<'approved' | 'changes' | null>(null);

  const definition = toV2(review.definition);
  const latest = review.approvals[0] ?? null;
  const approved = latest?.decision === 'approved' && latest.checksum === review.version.checksum;
  const name = label(definition.title) || review.form.name;
  const lines = changeLines(review.diff);
  const stagedStats = Array.isArray(review.staged_settings?.home_stats) ? (review.staged_settings!.home_stats as HomeStat[]) : [];
  const hasHome = review.home_cards.length > 0 || review.home_stats.length > 0 || stagedStats.length > 0;
  const zoneWord = t('builder.zone_leaders');
  const owner = { key: review.form.department_key ?? review.audiences.owner?.key, name: review.audiences.owner?.name ?? review.form.department };
  const staged = review.audiences.staged ?? null;
  const now = { recipients: review.audiences.recipients, viewers: review.audiences.viewers };
  const nobody = t('builder.review.nobody');

  const fail = (e: unknown) => setError(e instanceof ApiError ? withReference(t(`builder.err.${e.code}`, { defaultValue: e.message }), e) : t('builder.actions.failed'));
  const doApprove = () => {
    setError(null);
    approve.mutate(
      { checksum: review.version.checksum ?? '', applies_to_current_period: current, ...(note.trim() ? { note: note.trim() } : {}) },
      { onSuccess: () => setDone('approved'), onError: fail },
    );
  };
  const doChanges = () => {
    setError(null);
    requestChanges.mutate({ note: note.trim() }, { onSuccess: () => setDone('changes'), onError: fail });
  };

  const tabs = [
    { value: 'summary', label: t('builder.review.tab_summary') },
    { value: 'preview', label: t('common.preview') },
    ...(hasHome ? [{ value: 'home', label: t('builder.tab_home') }] : []),
  ];

  return (
    <Screen style={{ maxWidth: 1600 }}>
      <View style={styles.head}>
        <View style={{ flex: 1, minWidth: 200 }}>
          <Text accessibilityRole="header" style={[styles.title, { color: theme.text }]}>{name}</Text>
          <Text style={[styles.hint, { color: theme.textSoft }]}>
            {t('builder.hist.version', { v: review.version.version })}
            {review.version.submitted_at ? ` · ${t('builder.hist.submitted_on', { date: day(review.version.submitted_at), name: review.version.submitted_by?.name ?? '' })}` : ''}
          </Text>
        </View>
        <StateBadge state="in_review" />
      </View>

      <SegmentedControl options={tabs} value={tab} onChange={(v) => setTab(v as Tab)} accessibilityLabel={t('builder.review.tabs')} />
      <View style={{ height: 12 }} />

      {tab === 'summary' ? (
        <View>
          {review.request ? <RequestCard request={review.request} /> : null}

          <GlassCard style={styles.card}>
            <Text style={[styles.sub, { color: theme.text }]}>{t('builder.review.changes')}</Text>
            {review.previous_definition === null ? <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.review.new_form')}</Text> : null}
            {review.previous_definition !== null && lines.length === 0 ? <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.review.no_changes')}</Text> : null}
            {lines.slice(0, 60).map((l, i) => <ChangeRow key={i} line={l} />)}
            {lines.length > 60 ? <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.issues_more', { count: lines.length - 60 })}</Text> : null}
          </GlassCard>

          <GlassCard style={styles.card}>
            <Text style={[styles.sub, { color: theme.text }]}>{t('builder.review.who')}</Text>
            <Audience title={staged ? t('builder.review.now') : null} lists={now} owner={owner} zoneWord={zoneWord} nobody={nobody} />
            {staged ? (
              <View style={[styles.staged, { borderColor: theme.warnBorder }]}>
                <Audience title={t('builder.review.after_approval')} lists={staged} owner={owner} zoneWord={zoneWord} nobody={nobody} />
              </View>
            ) : null}
            {review.staged_settings?.audiences ? <Text style={[styles.hint, { color: theme.warnText }]}>{t('builder.review.staged_ticks')}</Text> : null}
          </GlassCard>

          {stagedStats.length > 0 ? (
            <GlassCard style={styles.card}>
              <Text style={[styles.sub, { color: theme.text }]}>{t('builder.review.staged_home')}</Text>
              <Text style={[styles.hint, { color: theme.warnText }]}>{t('builder.review.staged_home_hint')}</Text>
              {stagedStats.map((s, i) => (
                <Text key={i} style={[styles.hint, { color: theme.text }]}>
                  {s.label.en} · {t(`builder.home.kinds.${s.kind}`)} · {t(`builder.home.totals.${s.total}`)}{s.active ? '' : ` · ${t('builder.home.hidden')}`}
                </Text>
              ))}
            </GlassCard>
          ) : null}

          <GlassCard style={styles.card}>
            <Text style={[styles.sub, { color: theme.text }]}>{t('builder.impact.title')}</Text>
            {review.impact.first_version ? null : (
              <NeuToggle label={t('builder.review.apply_current')} hint={t('builder.review.apply_current_hint')} value={current} onChange={setCurrent} disabled={approved || done !== null} />
            )}
            <ImpactSummaryView impact={review.impact} appliesToCurrentPeriod={current} />
            <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.publish.never_deleted')}</Text>
          </GlassCard>
        </View>
      ) : null}

      {tab === 'preview' ? <PreviewTab formKey={review.form.key} definition={definition} reviewVersionId={versionId} /> : null}

      {tab === 'home' ? (
        <View style={styles.grid}>
          {review.home_cards.map((c, i) => <HomeStatCard key={`${c.field_key}-${i}`} card={c} />)}
          {review.home_cards.length === 0 ? review.home_stats.map((s, i) => (
            <Text key={i} style={[styles.hint, { color: theme.text }]}>{s.label.en} · {t(`builder.home.kinds.${s.kind}`)} · {t(`builder.home.totals.${s.total}`)}</Text>
          )) : null}
        </View>
      ) : null}

      <GlassCard style={styles.card}>
        <Text style={[styles.sub, { color: theme.text }]}>{t('builder.review.decision')}</Text>
        {done === 'approved' ? <InlineMessage kind="ok">{t('builder.review.done_approved')}</InlineMessage> : null}
        {done === 'changes' ? <InlineMessage kind="ok">{t('builder.review.done_changes')}</InlineMessage> : null}
        {done === null && approved ? <InlineMessage kind="ok">{t('builder.review.already_approved', { name: latest!.decided_by.name })}</InlineMessage> : null}
        {done === null && !approved ? (
          <View>
            <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.review.decision_hint')}</Text>
            <NeuInput label={asking ? t('builder.review.changes_note') : t('builder.review.note')} variant="multiline" value={note} onChangeText={setNote} />
            {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
            <View style={styles.buttons}>
              <NeuButton title={t('builder.review.approve')} onPress={doApprove} loading={approve.isPending} disabled={asking} fullWidth />
              {asking ? (
                <NeuButton title={t('builder.review.send_changes')} variant="danger" onPress={doChanges} loading={requestChanges.isPending} disabled={note.trim() === ''} fullWidth />
              ) : (
                <NeuButton title={t('builder.review.request_changes')} variant="secondary" onPress={() => setAsking(true)} fullWidth />
              )}
            </View>
          </View>
        ) : null}
        {done !== null ? <NeuButton title={t('builder.review.back')} variant="secondary" onPress={() => router.replace('/(app)/requests/forms' as never)} /> : null}
      </GlassCard>
      <View style={{ height: 24 }} />
    </Screen>
  );
}

/** "Sent to" and "Seen by" for one set of lists. Seen by always holds the owner and the recipients (B8). */
function Audience({ title, lists, owner, zoneWord, nobody }: {
  title: string | null;
  lists: { recipients: AudienceRow[]; viewers: AudienceRow[] };
  owner: { key: string | null | undefined; name?: string | null };
  zoneWord: string;
  nobody: string;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <View>
      {title ? <Text style={[styles.sub, { color: theme.text }]}>{title}</Text> : null}
      <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.review.sent_to')}: {audienceNames(lists.recipients, zoneWord).join(', ') || nobody}</Text>
      <Text style={[styles.hint, { color: theme.textSoft }]}>{t('builder.review.seen_by')}: {seenByNames(lists, owner, zoneWord).join(', ') || nobody}</Text>
    </View>
  );
}

function ChangeRow({ line }: { line: ChangeLine }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const where = line.where.map((w) => `${t(`builder.review.list.${w.list}`, { defaultValue: w.list })} ${w.id}`).join(' › ');
  const prop = splitProperty(line.property);
  const propText = prop.key === ''
    ? ''
    : `${t(`builder.prop.${prop.key}`, { defaultValue: prop.key.replace(/_/g, ' ') })}${prop.rest ? ` ${prop.rest}` : ''}${prop.locale ? ` (${t(prop.locale === 'en' ? 'builder.english' : 'builder.luganda')})` : ''}`;
  const giving = givingMarkerChange(line);
  return (
    <View style={[styles.change, { borderColor: giving ? theme.dangerBorder : theme.border }]}>
      <Text style={[styles.changeWhere, { color: theme.textSoft }]}>{[where, propText].filter(Boolean).join(' · ')}</Text>
      {giving ? <Text style={[styles.changeWarn, { color: theme.danger }]} accessibilityRole="alert">{t(giving === 'removed' ? 'builder.review.giving_removed' : 'builder.review.giving_changed')}</Text> : null}
      <Text style={[styles.changeText, { color: theme.text }]}>
        {line.kind === 'added' ? t('builder.review.added', { value: line.after }) : null}
        {line.kind === 'removed' ? t('builder.review.removed', { value: line.before }) : null}
        {line.kind === 'changed' ? t('builder.review.changed', { before: line.before, after: line.after }) : null}
        {line.kind === 'moved' ? t('builder.review.moved') : null}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  head: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, marginBottom: 12, flexWrap: 'wrap' },
  title: { fontSize: FontSize.lg, fontWeight: '800' },
  hint: { fontSize: FontSize.sm, marginVertical: 3 },
  card: { marginBottom: 12 },
  sub: { fontSize: FontSize.base, fontWeight: '800', marginBottom: 6 },
  change: { borderTopWidth: 1, paddingVertical: 6 },
  changeWhere: { fontSize: FontSize.xs, fontWeight: '700' },
  changeText: { fontSize: FontSize.sm },
  changeWarn: { fontSize: FontSize.sm, fontWeight: '800', marginVertical: 2 },
  staged: { borderLeftWidth: 3, paddingLeft: 10, marginTop: 6 },
  buttons: { gap: 8, marginTop: 8 },
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: 16, alignItems: 'stretch' },
});
