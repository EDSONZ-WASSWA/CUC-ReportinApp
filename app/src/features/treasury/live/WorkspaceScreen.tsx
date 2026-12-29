import { Redirect, router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { mayOpen } from '../../../lib/adminAccess';
import { useAuth } from '../../../lib/auth';
import { useConfDate } from '../../../lib/useConfDate';
import { Combobox } from '../../../ui/Combobox';
import { DatePicker } from '../../../ui/DatePicker';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { EmptyState, ErrorState, LoadNotice, SkeletonTable } from '../../../ui/states';
import { useDistrictPage } from '../../churches/api';
import { downloadExport } from '../../reports/download';
import { useLedger, useSetLiveFrom, useWorkspaceList } from './api';
import { AssignmentsList } from './AuditorsScreen';
import { Line, Panel, useErrorText } from './parts';
import { DateRange, dateParam, PeriodSelect, PlacePicker, type Dates, type Place } from './pickers';
import { ServerTable } from './ServerTable';
import { ExceptionsList, WeeklyList } from './WeeklyLists';

const TABS = ['weekly', 'ledger', 'trust_local', 'remittances', 'reconciliation', 'exceptions', 'trends', 'statements', 'start_dates', 'auditors'] as const;
type Tab = (typeof TABS)[number];

/** The Executive Treasurer's workspace (L309): read-only, plus the church start dates and the auditors she confirms. */
export function WorkspaceScreen() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const params = useLocalSearchParams<{ tab?: string }>();
  const tabs = TABS.filter((v) => (v === 'auditors' ? can('auditors.assign') : true));
  const tab: Tab = tabs.includes(params.tab as Tab) ? (params.tab as Tab) : 'weekly';
  const [place, setPlace] = useState<Place>({ district: null, church: null });
  const [dates, setDates] = useState<Dates>({ from: '', to: '' });
  const [period, setPeriod] = useState<string | null>(null);
  if (!mayOpen('/workspace', can)) return <Redirect href="/(app)/dashboard" />;

  const range = { district: place.district ? Number(place.district) : undefined, church: place.church ? Number(place.church) : undefined, from: dateParam(dates.from), to: dateParam(dates.to) };
  const filtered = tab !== 'auditors' && tab !== 'start_dates';
  return (
    <Screen>
      <PageHeader
        title={t('p11.workspace.title')}
        description={t('p11.workspace.subtitle')}
        actions={<NeuButton title={t('p11.analysis.title')} size="sm" variant="secondary" onPress={() => router.push('/(app)/treasury/analysis' as never)} />}
      />
      <View style={styles.tabs}>
        <SegmentedControl semantics="tabs" accessibilityLabel={t('p11.workspace.title')} value={tab} onChange={(v) => router.setParams({ tab: v })} options={tabs.map((v) => ({ value: v, label: t(`p11.workspace.${v}`) }))} />
      </View>
      {filtered ? <PlacePicker value={place} onChange={setPlace} /> : null}
      {filtered && tab !== 'statements' ? <DateRange value={dates} onChange={setDates} /> : null}

      {tab === 'weekly' ? <WeeklyList range={range} /> : null}
      {tab === 'exceptions' ? <ExceptionsList range={range} /> : null}
      {tab === 'ledger' ? <LedgerTab range={range} /> : null}
      {tab === 'trust_local' ? <ListTab path="trust-local" params={range} /> : null}
      {tab === 'remittances' ? <ListTab path="remittances" params={range} /> : null}
      {tab === 'reconciliation' ? (range.church ? <ListTab path="reconciliation" params={range} open /> : <EmptyState title={t('p11.common.pick_church')} />) : null}
      {tab === 'trends' ? <ListTab path="trends" params={{ ...range, by: 'month' }} /> : null}
      {tab === 'statements' ? <StatementsTab church={range.church} period={period} onPeriod={setPeriod} /> : null}
      {tab === 'start_dates' ? <StartDates /> : null}
      {tab === 'auditors' ? <AssignmentsList /> : null}
    </Screen>
  );
}

function LedgerTab({ range }: { range: { district?: number; church?: number; from?: string; to?: string } }) {
  const { t } = useTranslation();
  const [by, setBy] = useState<'fund' | 'church'>('fund');
  const list = useLedger({ ...range, by });
  return (
    <View>
      <SegmentedControl accessibilityLabel={t('p11.workspace.ledger')} value={by} onChange={(v) => setBy(v as 'fund' | 'church')} options={[{ value: 'fund', label: t('p11.workspace.by_fund') }, { value: 'church', label: t('p11.workspace.by_church') }]} />
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <ServerTable data={list.data?.rows} emptyTitle={t('p11.workspace.empty')} />}
    </View>
  );
}

function ListTab({ path, params, open }: { path: 'trust-local' | 'remittances' | 'reconciliation' | 'trends'; params: Record<string, string | number | undefined>; open?: boolean }) {
  const { t } = useTranslation();
  const list = useWorkspaceList(path, params);
  return (
    <View>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <ServerTable data={list.data} emptyTitle={t('p11.workspace.empty')} onRowPress={open ? (r) => { if (r.submission_id) router.push(`/(app)/reports/${r.submission_id}` as never); } : undefined} />}
    </View>
  );
}

/** A church's statement for a month, quarter or year (L309), with its PDF and Excel. */
function StatementsTab({ church, period, onPeriod }: { church?: number; period: string | null; onPeriod: (v: string | null) => void }) {
  const { t } = useTranslation();
  const errorText = useErrorText();
  const [error, setError] = useState<string | null>(null);
  const list = useWorkspaceList('statements', { church, period: period ? Number(period) : undefined }, !!church && !!period);
  const file = async (format: 'pdf' | 'xlsx') => {
    setError(null);
    try {
      await downloadExport(`treasury/statements.${format}?church=${church}&period=${period}`, `statement-${church}-${period}.${format}`);
    } catch (e) {
      setError(errorText(e));
    }
  };
  return (
    <View>
      <PeriodSelect value={period} onChange={onPeriod} cycles={['monthly', 'quarterly', 'annual']} />
      {!church || !period ? <EmptyState title={t('p11.workspace.pick_statement')} /> : (
        <View>
          <View style={styles.actions}>
            <NeuButton title={t('reports.download_pdf')} size="sm" variant="secondary" onPress={() => void file('pdf')} />
            <NeuButton title={t('reports.download_xlsx')} size="sm" variant="secondary" onPress={() => void file('xlsx')} />
            <NeuButton title={t('p11.register.title')} size="sm" variant="secondary" onPress={() => router.push(`/(app)/treasury/register?church=${church}&period=${period}` as never)} />
          </View>
          {error ? <ErrorState message={error} /> : null}
          <LoadNotice of={list} />
          {list.isLoading ? <SkeletonTable /> : <ServerTable data={list.data} emptyTitle={t('p11.workspace.empty')} />}
        </View>
      )}
    </View>
  );
}

/** When each church's weekly reports start to feed the other reports (L307.4). */
function StartDates() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const [place, setPlace] = useState<Place>({ district: null, church: null });
  const district = useDistrictPage(place.district ? Number(place.district) : undefined);
  const churches = district.data?.churches ?? [];
  const [editing, setEditing] = useState<{ id: number; name: string; date: string } | null>(null);
  return (
    <View>
      <Line soft>{t('p11.workspace.start_hint')}</Line>
      <PlacePicker value={place} onChange={setPlace} church={false} />
      {!place.district ? <EmptyState title={t('p11.common.pick_district')} /> : null}
      <LoadNotice of={district} />
      {churches.map((c) => (
        <Panel key={c.id} title={c.name} actions={can('treasury.manage') ? <NeuButton title={t('p11.workspace.set_date')} size="sm" variant="secondary" accessibilityLabel={`${t('p11.workspace.set_date')}: ${c.name}`} onPress={() => setEditing({ id: c.id, name: c.name, date: c.treasury_live_from ?? '' })} /> : undefined}>
          <StartDate value={c.treasury_live_from ?? null} />
        </Panel>
      ))}
      <Modal visible={editing !== null} title={editing?.name ?? ''} onClose={() => setEditing(null)}>
        {editing ? <StartDateForm church={editing.id} initial={editing.date} onDone={() => setEditing(null)} /> : null}
      </Modal>
    </View>
  );
}

function StartDate({ value }: { value: string | null }) {
  const { t } = useTranslation();
  const cd = useConfDate();
  return <Line>{value ? t('p11.workspace.live_from', { date: cd.day(value, true) }) : t('p11.workspace.not_live')}</Line>;
}

function StartDateForm({ church, initial, onDone }: { church: number; initial: string; onDone: () => void }) {
  const { t } = useTranslation();
  const errorText = useErrorText();
  const save = useSetLiveFrom();
  const [date, setDate] = useState(initial);
  return (
    <View>
      <DatePicker label={t('p11.workspace.start_date')} value={date} onChange={setDate} clearable />
      {save.error ? <Line>{errorText(save.error)}</Line> : null}
      <NeuButton title={t('common.save')} loading={save.isPending} disabled={date !== '' && !dateParam(date)} onPress={() => save.mutate({ church, date: date || null }, { onSuccess: onDone })} />
    </View>
  );
}

const styles = StyleSheet.create({ tabs: { marginBottom: 12 }, actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 10 } });
