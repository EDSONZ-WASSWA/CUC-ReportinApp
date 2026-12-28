import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { useOrgDirectory } from '../../features/admin/api';
import { usePaperLanguages } from '../../features/reports/languages';
import { useCompiled, useFormPeriods, usePublishedForms } from '../../features/reports/api';
import { compilableForms, compiledFileName, compiledPath, districtStatusKey, type CompiledDistrict } from '../../features/reports/departmentModel';
import { downloadExport } from '../../features/reports/download';
import { periodLabelKey } from '../../features/reports/periods';
import { useReportsPalette } from '../../features/reports/palette';
import { PaperViewer } from '../../features/forms/paper/PaperViewer';
import { useTerms } from '../../i18n/useTerms';
import { ApiError } from '../../lib/api';
import { useAuth } from '../../lib/auth';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { InlineMessage } from '../../ui/InlineMessage';
import { NeuButton } from '../../ui/NeuButton';
import { NeuSelect } from '../../ui/NeuSelect';
import { PageHeader } from '../../ui/PageHeader';
import { Screen } from '../../ui/Screen';
import { SegmentedControl } from '../../ui/SegmentedControl';
import { EmptyState, ErrorState, OfflineBanner, SkeletonBlock } from '../../ui/states';

/**
 * The compiled report (L197): a form's own paper layout with the sent reports' figures summed. Without a zone it
 * is the Union report of the whole conference; with one it is that zone's or station's summary (My Reports).
 */
export default function UnionReportsScreen() {
  const params = useLocalSearchParams<{ form?: string; period?: string; zone?: string }>();
  const { t } = useTranslation();
  const terms = useTerms();
  const { theme } = useTheme();
  const { can, user } = useAuth();
  const [form, setForm] = useState<string | null>(params.form ?? null);
  const [period, setPeriod] = useState<number | null>(params.period ? Number(params.period) : null);
  const [zone, setZone] = useState<number | undefined>(params.zone ? Number(params.zone) : undefined);
  const [downloadError, setDownloadError] = useState<string | null>(null);
  const languages = usePaperLanguages();

  const forms = usePublishedForms({ includeRetired: true });
  const zones = useOrgDirectory({ includeRetired: true });
  // A department offers its own forms; officers (and anyone without one) every form they can read.
  const own = (user?.all_postings ?? []).some((p) => p.unit?.kind === 'department') && !can('reports.view.all');
  const offered = compilableForms(forms.data ?? [], !own);
  // A form reached from My Reports' zone summary stays offered even when the department only receives it.
  const linked = (forms.data ?? []).find((f) => f.key === params.form && !offered.includes(f));
  const choices = linked ? [...offered, linked] : offered;
  const formKey = form ?? choices[0]?.key ?? undefined;
  const selected = choices.find((f) => f.key === formKey);
  const periods = useFormPeriods(formKey);
  const periodId = period ?? periods.data?.[0]?.id ?? null;
  const periodRow = periods.data?.find((p) => p.id === periodId);

  const target = formKey && periodId ? { formKey, periodId, zone, locale: languages.value } : null;
  const compiled = useCompiled(target ? compiledPath(target) : null);
  const data = compiled.data;
  const error = compiled.error instanceof ApiError ? compiled.error : null;
  const offline = error?.status === 0;
  // These answers are final: no retry.
  const final = error?.code === 'not_compilable' ? t('reports.not_compilable') : error?.status === 403 ? t('reports.compiled_forbidden') : null;
  const zoneRow = zones.data?.find((z) => z.id === zone);

  const download = (format: 'pdf' | 'xlsx') => {
    if (!target) return;
    setDownloadError(null);
    void downloadExport(compiledPath(target, format), compiledFileName(target.formKey, periodRow?.label ?? String(target.periodId), format, zoneRow?.code))
      .catch((e: unknown) => setDownloadError(e instanceof Error ? e.message : String(e)));
  };

  const periodOptions = (periods.data ?? []).map((p) => ({ value: String(p.id), label: p.label }));

  return (
    <Screen>
      <PageHeader
        title={zone ? t('reports.zone_summary') : t('nav.union_reports')}
        description={zone ? t('reports.zone_summary_description') : t('reports.union_description')}
        actions={<NeuButton title={t('common.back')} variant="secondary" onPress={() => (router.canGoBack() ? router.back() : router.replace('/(app)/reports' as never))} />}
      />

      <GlassCard style={styles.filters}>
        <NeuSelect
          style={styles.select}
          label={t('reports.filter_form')}
          value={formKey ?? null}
          options={choices.map((f) => ({ value: f.key, label: f.name }))}
          onChange={(v) => { setForm(v); setPeriod(null); }}
        />
        <NeuSelect
          style={styles.select}
          label={t(periodLabelKey(selected?.cycle))}
          value={periodId ? String(periodId) : null}
          options={periodOptions}
          onChange={(v) => setPeriod(Number(v))}
        />
        <NeuSelect
          style={styles.select}
          label={terms.level('zone')}
          value={zone ? String(zone) : ''}
          options={[{ value: '', label: t('reports.whole_conference') }, ...(zones.data ?? []).map((z) => ({ value: String(z.id), label: z.name }))]}
          onChange={(v) => setZone(v ? Number(v) : undefined)}
        />
        {languages.options.length > 1 ? (
          <View accessibilityLabel={t('reports.download_language')}>
            <SegmentedControl options={languages.options} value={languages.value} onChange={languages.set} />
          </View>
        ) : null}
      </GlassCard>

      {!forms.isPending && choices.length === 0 ? <EmptyState title={t('reports.no_forms_department')} /> : null}
      {offline ? <OfflineBanner /> : null}
      {compiled.isLoading ? <SkeletonBlock height={320} /> : null}
      {final ? <EmptyState title={final} /> : null}
      {error && !offline && !final ? <ErrorState message={error.message} onRetry={() => void compiled.refetch()} /> : null}
      {downloadError ? <InlineMessage kind="error">{downloadError}</InlineMessage> : null}

      {data ? (
        <>
          <Text style={[styles.from, { color: theme.text }]} accessibilityRole="header">
            {t('reports.compiled_from', { sent: data.sent, count: data.expected, level: terms.level(data.subject_level, data.expected).toLowerCase() })}
          </Text>
          <Text style={[styles.scope, { color: theme.textSoft }]}>{[data.scope.name, periodRow?.label].filter(Boolean).join(' · ')}</Text>
          <PaperViewer
            paper={data.paper}
            actions={can('reports.export') ? (
              <>
                <NeuButton title={t('reports.download_pdf_full')} variant="secondary" onPress={() => download('pdf')} />
                <NeuButton title={t('reports.download_xlsx_full')} variant="secondary" onPress={() => download('xlsx')} />
              </>
            ) : undefined}
          />
          <Districts rows={data.districts} level={data.subject_level} />
        </>
      ) : null}
    </Screen>
  );
}

/** Every subject of the scope, the ones without a sent report included. */
function Districts({ rows, level }: { rows: CompiledDistrict[]; level: 'district' | 'zone' }) {
  const { t } = useTranslation();
  const terms = useTerms();
  const { theme } = useTheme();
  const p = useReportsPalette();
  return (
    <GlassCard style={styles.table}>
      <Text style={[styles.tableTitle, { color: theme.text }]} accessibilityRole="header">{terms.level(level, 2)}</Text>
      {rows.map((r) => {
        const tint = r.status === 'sent' ? p.pillGood : r.status === 'not_due' ? p.pillDraft : p.pillBad;
        const name = r.district?.name ?? r.zone.name;
        const content = (
          <>
            <View style={styles.rowMain}>
              <Text style={[styles.name, { color: theme.text }]}>{name}</Text>
              {r.district ? <Text style={[styles.meta, { color: theme.textSoft }]}>{r.zone.name}</Text> : null}
            </View>
            <View style={[styles.pill, { backgroundColor: tint.bg }]}>
              <Text style={[styles.pillText, { color: tint.fg }]}>{t(districtStatusKey(r.status))}</Text>
            </View>
            <Text style={[styles.open, { color: theme.link }]} aria-hidden>{r.submission_id ? '›' : ''}</Text>
          </>
        );
        const key = `${r.zone.id}-${r.district?.id ?? 'zone'}`;
        return r.submission_id ? (
          <Pressable
            key={key}
            accessibilityRole="button"
            accessibilityLabel={`${name}: ${t('common.open')}`}
            onPress={() => router.push(`/(app)/reports/${r.submission_id}` as never)}
            style={[styles.row, { borderTopColor: theme.border }]}
          >
            {content}
          </Pressable>
        ) : (
          <View key={key} style={[styles.row, { borderTopColor: theme.border }]}>{content}</View>
        );
      })}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  filters: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, alignItems: 'flex-end', marginBottom: 16, paddingVertical: 16, paddingHorizontal: 20 },
  select: { flex: 1, minWidth: 180, marginBottom: 0 },
  from: { fontSize: FontSize.lg, fontFamily: Fonts.heading },
  scope: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 10 },
  table: { marginTop: 16 },
  tableTitle: { fontSize: FontSize.lg, fontFamily: Fonts.heading, marginBottom: 6 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 48, paddingVertical: 8, borderTopWidth: StyleSheet.hairlineWidth },
  rowMain: { flex: 1, minWidth: 0 },
  name: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body },
  pill: { borderRadius: 999, paddingHorizontal: 10, paddingVertical: 3 },
  pillText: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
  open: { width: 12, fontSize: 20 },
});
