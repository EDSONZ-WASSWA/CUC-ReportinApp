import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../../../constants/theme';
import { useOrgDirectory } from '../../../../features/admin/api';
import { useAskAccess, useDecide, useIntervention, useInterventions, useReportIndex, type ReportQuery, type ReportRow } from '../../../../features/interventions/api';
import { reasonReady, stateOf, type Intervention } from '../../../../features/interventions/model';
import { RequestItem } from '../../../../features/interventions/RequestItem';
import { useNow } from '../../../../features/interventions/useNow';
import { useInterventionText } from '../../../../features/interventions/useText';
import { useFormPeriods, usePublishedForms } from '../../../../features/reports/api';
import { useTheme } from '../../../../lib/theme';
import { Combobox } from '../../../../ui/Combobox';
import { GlassCard } from '../../../../ui/GlassCard';
import { InlineMessage } from '../../../../ui/InlineMessage';
import { Modal } from '../../../../ui/Modal';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { NeuSelect } from '../../../../ui/NeuSelect';
import { PageHeader } from '../../../../ui/PageHeader';
import { Screen } from '../../../../ui/Screen';
import { EmptyState, ErrorState, SkeletonList } from '../../../../ui/states';
import { withReference } from '../../../../lib/requestRef';

/** The most `GET /admin/report-index` answers with. */
const INDEX_LIMIT = 100;

/** The IT admin's side of technical access (L245.2): find a report by its metadata, ask, and follow the requests. */
export default function AdminInterventions() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const now = useNow();
  const { id } = useLocalSearchParams<{ id?: string }>();
  const openId = Number(id) || null;
  const linked = useIntervention(openId);
  const mine = useInterventions({ scope: 'mine' });
  const withdraw = useDecide();
  const { refusal } = useInterventionText();
  const [sent, setSent] = useState(false);

  const list = (mine.data?.pages ?? []).flatMap((p) => p.data).filter((i) => i.id !== openId);
  const item = (i: Intervention, highlight?: boolean) => (
    <RequestItem key={i.id} item={i} now={now} highlight={highlight}>
      {i.can?.open && stateOf(i, now) === 'live' ? <NeuButton title={t('access.open')} onPress={() => router.push(`/(app)/admin/interventions/${i.id}` as never)} /> : null}
      {i.can?.withdraw ? <NeuButton title={t('access.withdraw')} variant="secondary" loading={withdraw.isPending && withdraw.variables?.id === i.id} onPress={() => withdraw.mutate({ id: i.id, action: 'withdraw' })} /> : null}
    </RequestItem>
  );
  const heading = (key: string) => <Text accessibilityRole="header" style={[styles.heading, { color: theme.text }]}>{t(key)}</Text>;

  return (
    <Screen>
      <PageHeader title={t('access.title')} description={t('access.admin_hint')} />
      {linked.data ? item(linked.data, true) : null}
      {linked.isError ? <InlineMessage kind="error">{t('access.not_found')}</InlineMessage> : null}

      {heading('access.find_title')}
      <FindReport onSent={() => setSent(true)} />
      {sent ? <InlineMessage kind="ok">{t('access.sent')}</InlineMessage> : null}

      {heading('access.mine_title')}
      {withdraw.isError ? <InlineMessage kind="error">{refusal(withdraw.error)}</InlineMessage> : null}
      {mine.isPending ? <SkeletonList rows={3} /> : null}
      {mine.isError && !mine.data ? <ErrorState message={withReference(t('access.load_failed'), mine.error)} onRetry={() => void mine.refetch()} /> : null}
      {mine.data && list.length === 0 && !linked.data ? <EmptyState title={t('access.none_mine')} /> : null}
      {list.map((i) => item(i))}
      {mine.hasNextPage ? <NeuButton title={t('access.more')} variant="ghost" onPress={() => void mine.fetchNextPage()} /> : null}
    </Screen>
  );
}

function FindReport({ onSent }: { onSent: () => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const forms = usePublishedForms({ includeRetired: true });
  const zones = useOrgDirectory({ includeRetired: true }).data ?? [];
  const [reference, setReference] = useState('');
  const [form, setForm] = useState<string | null>(null);
  const [period, setPeriod] = useState<string | null>(null);
  const [district, setDistrict] = useState<string | null>(null);
  const periods = useFormPeriods(form ?? undefined);
  const [query, setQuery] = useState<ReportQuery | null>(null);
  const results = useReportIndex(query);
  const [asking, setAsking] = useState<ReportRow | null>(null);

  const search = () => setQuery({ reference: reference.trim(), form: form ?? '', period: period ?? '', district: district ?? '' });

  return (
    <View>
      <GlassCard style={styles.card}>
        <View style={styles.filters}>
          <View style={styles.filter}>
            <NeuInput label={t('access.reference')} autoCapitalize="characters" autoCorrect={false} value={reference} onChangeText={setReference} onSubmitEditing={search} />
          </View>
          <View style={styles.filter}>
            <Combobox label={t('access.form')} clearable placeholder={t('access.any')} value={form} onChange={(v) => { setForm(v); setPeriod(null); }}
              options={(forms.data ?? []).map((f) => ({ value: f.key, label: f.name }))} />
          </View>
          <View style={styles.filter}>
            <NeuSelect label={t('access.period')} disabled={!form} value={period ?? ''} onChange={(v) => setPeriod(v || null)}
              options={[{ value: '', label: t('access.any') }, ...(periods.data ?? []).map((p) => ({ value: String(p.id), label: p.label }))]} />
          </View>
          <View style={styles.filter}>
            <Combobox label={t('access.district')} clearable placeholder={t('access.any')} value={district} onChange={setDistrict}
              options={zones.flatMap((z) => z.districts.map((d) => ({ value: String(d.id), label: d.name, hint: z.name })))} />
          </View>
        </View>
        <NeuButton title={t('access.search')} onPress={search} loading={results.isFetching} />
      </GlassCard>

      {results.isError ? <InlineMessage kind="error">{withReference(t('access.load_failed'), results.error)}</InlineMessage> : null}
      {results.data && results.data.length === 0 ? <EmptyState title={t('access.no_reports')} /> : null}
      {(results.data ?? []).map((r) => (
        <View key={r.id} style={[styles.result, { borderBottomColor: theme.border }]}>
          <View style={styles.resultText}>
            <Text style={[styles.resultTitle, { color: theme.text }]}>{r.form.display_name || r.form.name}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>{[r.reference_no, r.subject, r.period, t(`status.${r.status}`, r.status)].filter(Boolean).join(' · ')}</Text>
          </View>
          <NeuButton title={t('access.ask')} variant="secondary" size="sm" accessibilityLabel={t('access.ask_named', { reference: r.reference_no ?? r.id })} onPress={() => setAsking(r)} />
        </View>
      ))}
      {results.data && results.data.length >= INDEX_LIMIT ? <Text style={[styles.meta, { color: theme.textSoft }]}>{t('access.narrow', { count: INDEX_LIMIT })}</Text> : null}
      {asking ? <AskDialog report={asking} onClose={() => setAsking(null)} onSent={() => { setAsking(null); onSent(); }} /> : null}
    </View>
  );
}

function AskDialog({ report, onClose, onSent }: { report: ReportRow; onClose: () => void; onSent: () => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { refusal } = useInterventionText();
  const ask = useAskAccess();
  const [reason, setReason] = useState('');
  return (
    <Modal visible title={t('access.ask')} onClose={onClose}>
      <Text style={[styles.meta, { color: theme.textSoft }]}>{[report.form.display_name || report.form.name, report.reference_no, report.subject, report.period].filter(Boolean).join(' · ')}</Text>
      <Text style={[styles.body, { color: theme.text }]}>{t('access.ask_body')}</Text>
      <NeuInput label={t('access.reason')} variant="multiline" maxLength={2000} value={reason} onChangeText={setReason} hint={t('access.reason_hint')} />
      {ask.isError ? <InlineMessage kind="error">{refusal(ask.error)}</InlineMessage> : null}
      <View style={styles.row}>
        <NeuButton title={t('access.send')} disabled={!reasonReady(reason)} loading={ask.isPending} onPress={() => ask.mutate({ submission_id: report.id, reason: reason.trim() }, { onSuccess: onSent })} />
        <NeuButton title={t('common.cancel')} variant="secondary" onPress={onClose} />
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  heading: { fontFamily: Fonts.heading, fontSize: FontSize.base, marginTop: 8, marginBottom: 8 },
  card: { marginBottom: 12, padding: 16 },
  filters: { flexDirection: 'row', flexWrap: 'wrap', columnGap: 12 },
  filter: { flexGrow: 1, flexBasis: 220, minWidth: 0 },
  result: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 8, paddingVertical: 8, borderBottomWidth: 1 },
  resultText: { flexGrow: 1, flexShrink: 1, flexBasis: 200 },
  resultTitle: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm },
  meta: { fontFamily: Fonts.body, fontSize: FontSize.xs, lineHeight: 18, marginTop: 2 },
  body: { fontFamily: Fonts.body, fontSize: FontSize.sm, lineHeight: 20, marginVertical: 12 },
  row: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
});
