/** The audit log (L243): filtered, in the person's language, and exported to Excel. */
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Buttons, Line, Pager, useFailText } from '../../../features/accounts/parts';
import { UserPicker } from '../../../features/admin/UserPicker';
import { useAuditActions, useAuditLog } from '../../../features/audit/api';
import { AuditList } from '../../../features/audit/AuditList';
import { actionName, auditQuery, CATEGORIES, EXPORT_MAX, NO_FILTERS, rangeOk, SUBJECT_TYPES, type AuditFilters } from '../../../features/audit/model';
import { downloadExport } from '../../../features/reports/download';
import { ApiError } from '../../../lib/api';
import { notStored } from '../../../lib/loadState';
import { useConfDate } from '../../../lib/useConfDate';
import { Combobox } from '../../../ui/Combobox';
import { DatePicker } from '../../../ui/DatePicker';
import { GlassCard } from '../../../ui/GlassCard';
import { InlineMessage } from '../../../ui/InlineMessage';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuInput } from '../../../ui/NeuInput';
import { NeuSelect } from '../../../ui/NeuSelect';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen, useBreakpoint } from '../../../ui/Screen';
import { EmptyState, LoadNotice, SkeletonList } from '../../../ui/states';

export default function AuditLog() {
  const { t } = useTranslation();
  const today = useConfDate().today();
  const failText = useFailText();
  const wide = !useBreakpoint().phone;
  const [filters, setFilters] = useState<AuditFilters>(NO_FILTERS);
  const [page, setPage] = useState(1);
  const [exporting, setExporting] = useState(false);
  const [exportError, setExportError] = useState<string | null>(null);
  const set = (patch: Partial<AuditFilters>) => { setFilters((f) => ({ ...f, ...patch })); setPage(1); setExportError(null); };
  const log = useAuditLog(filters, page);
  const known = useAuditActions();
  const meta = log.data?.meta;
  const rows = log.data?.data ?? [];
  const tooMany = (meta?.total ?? 0) > EXPORT_MAX;
  const actions = (known.data?.actions ?? []).filter((a) => !filters.category || a.category === filters.category);
  const cell = wide ? styles.half : styles.full;

  const download = async () => {
    setExporting(true);
    setExportError(null);
    try {
      const query = auditQuery(filters);
      await downloadExport(`admin/audit-logs/export.xlsx${query ? `?${query}` : ''}`, 'audit-log.xlsx');
    } catch (e) {
      const status = e instanceof ApiError ? e.status : null;
      setExportError(status === 422 ? t('audit.export_too_large', { max: EXPORT_MAX }) : status === 429 ? t('audit.export_wait') : failText(e));
    } finally {
      setExporting(false);
    }
  };

  return (
    <Screen>
      <PageHeader
        title={t('audit.title')}
        description={t('audit.hint')}
        actions={<NeuButton title={t('audit.export')} loading={exporting} disabled={tooMany || rows.length === 0} onPress={() => void download()} />}
      />
      {tooMany ? <InlineMessage kind="error">{t('audit.export_too_large', { max: EXPORT_MAX })}</InlineMessage> : null}
      {exportError ? <InlineMessage kind="error">{exportError}</InlineMessage> : null}
      <GlassCard style={styles.card}>
        <View style={styles.grid}>
          <View style={cell}>
            <NeuSelect
              label={t('audit.category')}
              value={filters.category}
              options={[{ value: '', label: t('audit.all_categories') }, ...CATEGORIES.map((c) => ({ value: c, label: t(`audit.categories.${c}`) }))]}
              onChange={(category) => set({ category, action: null })}
            />
          </View>
          <View style={cell}>
            <Combobox
              label={t('audit.action')}
              value={filters.action}
              options={actions.map((a) => ({ value: a.action, label: actionName(t, a.action) }))}
              onChange={(action) => set({ action })}
              clearable
            />
          </View>
          <View style={cell}><UserPicker label={t('audit.person')} value={filters.person} onChange={(person) => set({ person })} status={null} /></View>
          <View style={cell}>
            <NeuSelect
              label={t('audit.subject_type')}
              value={filters.subjectType}
              options={[{ value: '', label: t('audit.any_subject') }, ...SUBJECT_TYPES.map((s) => ({ value: s, label: t(`audit.subjects.${s}`) }))]}
              onChange={(subjectType) => set({ subjectType })}
            />
          </View>
          <View style={cell}><NeuInput label={t('audit.subject_id')} value={filters.subjectId} onChangeText={(subjectId) => set({ subjectId })} autoCapitalize="none" autoCorrect={false} /></View>
          <View style={cell}><NeuInput label={t('audit.ip')} value={filters.ip} onChangeText={(ip) => set({ ip })} autoCapitalize="none" autoCorrect={false} /></View>
          <View style={cell}><DatePicker label={t('audit.from')} value={filters.from} onChange={(from) => set({ from })} max={today} clearable /></View>
          <View style={cell}>
            <DatePicker label={t('audit.to')} value={filters.to} onChange={(to) => set({ to })} min={filters.from || undefined} max={today} clearable error={rangeOk(filters.from, filters.to) ? undefined : t('audit.range')} />
          </View>
        </View>
        <Line>{t('audit.dates_hint')}</Line>
        <Buttons><NeuButton title={t('audit.clear')} variant="secondary" onPress={() => set(NO_FILTERS)} /></Buttons>
      </GlassCard>

      <LoadNotice of={log} />
      {log.isLoading ? <SkeletonList rows={5} /> : null}
      {!log.isLoading && !log.error && !notStored(log) && rows.length === 0 ? <EmptyState title={t('audit.empty')} /> : null}
      <AuditList rows={rows} />
      {meta ? <Pager page={meta.current_page} last={meta.last_page} total={meta.total} onPage={setPage} /> : null}
    </Screen>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  grid: { flexDirection: 'row', flexWrap: 'wrap', columnGap: 16 },
  half: { flexGrow: 1, flexBasis: '45%', minWidth: 0 },
  full: { width: '100%' },
});
