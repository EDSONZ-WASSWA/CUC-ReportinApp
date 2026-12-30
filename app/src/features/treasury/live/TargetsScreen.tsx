import { Redirect } from 'expo-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { mayOpen } from '../../../lib/adminAccess';
import { api } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { useConfig } from '../../../lib/ConfigProvider';
import { todayIn } from '../../../lib/calendar';
import { useTerms } from '../../../i18n/useTerms';
import { Combobox } from '../../../ui/Combobox';
import { DataTable, type DataColumn } from '../../../ui/DataTable';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuInput } from '../../../ui/NeuInput';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { LoadNotice, SkeletonTable } from '../../../ui/states';
import { usePublishedForms } from '../../reports/api';
import { label, type FormDefinition } from '../../forms/types';
import { Line, useAmount, useErrorText } from './parts';
import { PlacePicker, type Place } from './pickers';
import { Pager } from './WeeklyLists';
import { targetColumns, validAmount, type Target } from './targets';

type TargetPage = { data: Target[]; current_page: number; per_page: number; total: number };

/** Targets (L249): a yearly or quarterly figure for one church, on the columns a form marks as prefilled from it. */
export function TargetsScreen() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const terms = useTerms();
  const { calendar } = useConfig();
  const { amount } = useAmount();
  const [year, setYear] = useState(todayIn(calendar.timezone).slice(0, 4));
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Target | 'new' | null>(null);
  const list = useQuery({ queryKey: ['targets', year, page], queryFn: () => api<TargetPage>(`admin/targets?year=${year}&page=${page}`) });
  if (!mayOpen('/targets', can)) return <Redirect href="/(app)/dashboard" />;

  const columns: DataColumn<Target>[] = [
    { key: 'place', label: terms.level('church'), value: (r) => r.scope_name ?? '', flex: 1.5 },
    { key: 'form', label: t('p11.targets.form'), value: (r) => r.form?.name ?? '' },
    { key: 'field', label: t('p11.targets.column'), value: (r) => r.field_key },
    { key: 'quarter', label: t('p11.targets.quarter'), value: (r) => (r.quarter ? `Q${r.quarter}` : t('p11.targets.whole_year')) },
    { key: 'value', label: t('p11.targets.value'), value: (r) => `${r.currency ?? ''} ${amount(r.value)}`.trim(), numeric: true },
  ];
  const now = Number(todayIn(calendar.timezone).slice(0, 4));
  return (
    <Screen>
      <PageHeader title={t('p11.targets.title')} description={t('p11.targets.subtitle')} actions={<NeuButton title={t('p11.targets.add')} size="sm" onPress={() => setEditing('new')} />} />
      <View style={styles.filter}>
        <Combobox label={t('p11.analysis.year')} value={year} options={[1, 0, -1, -2].map((d) => ({ value: String(now + d), label: String(now + d) }))} onChange={(v) => { setYear(v ?? String(now)); setPage(1); }} />
      </View>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonTable /> : <DataTable columns={columns} rows={list.data?.data ?? []} rowKey={(r) => String(r.id)} onRowPress={setEditing} emptyTitle={t('p11.targets.empty')} />}
      {list.data ? <Pager page={page} total={list.data.total} perPage={list.data.per_page} onPage={setPage} /> : null}
      <Modal visible={editing !== null} title={editing === 'new' ? t('p11.targets.add') : (editing?.scope_name ?? '')} onClose={() => setEditing(null)}>
        {editing === 'new' ? <AddTarget year={Number(year)} onDone={() => setEditing(null)} /> : editing ? <EditTarget target={editing} onDone={() => setEditing(null)} /> : null}
      </Modal>
    </Screen>
  );
}

function useSaveTarget(onDone: () => void) {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ path, method, body }: { path: string; method: 'POST' | 'PUT' | 'DELETE'; body?: unknown }) => api(path, { method, body }),
    onSuccess: async () => {
      await qc.invalidateQueries({ queryKey: ['targets'] });
      onDone();
    },
  });
}

function AddTarget({ year, onDone }: { year: number; onDone: () => void }) {
  const { t } = useTranslation();
  const errorText = useErrorText();
  const save = useSaveTarget(onDone);
  const forms = usePublishedForms().data ?? [];
  const [formKey, setFormKey] = useState<string | null>(null);
  const [field, setField] = useState<string | null>(null);
  const [quarter, setQuarter] = useState<string | null>(null);
  const [place, setPlace] = useState<Place>({ district: null, church: null });
  const [value, setValue] = useState('');
  const form = useQuery({ queryKey: ['form-definition', formKey], enabled: !!formKey, queryFn: () => api<{ definition: FormDefinition }>(`forms/${formKey}`) });
  const fields = targetColumns(form.data?.definition).map((c) => ({ value: c.key, label: label(c.label) || c.key }));
  return (
    <View>
      <Combobox label={t('p11.targets.form')} value={formKey} options={forms.map((f) => ({ value: f.key, label: f.display_name ?? f.name }))} onChange={(v) => { setFormKey(v); setField(null); }} />
      {form.data && fields.length === 0 ? <Line soft>{t('p11.targets.no_columns')}</Line> : null}
      <Combobox label={t('p11.targets.column')} value={field} options={fields} onChange={setField} disabled={fields.length === 0} />
      <PlacePicker value={place} onChange={setPlace} />
      <Combobox label={t('p11.targets.quarter')} clearable placeholder={t('p11.targets.whole_year')} value={quarter} options={['1', '2', '3', '4'].map((q) => ({ value: q, label: `Q${q}` }))} onChange={setQuarter} />
      <NeuInput label={t('p11.targets.value')} value={value} onChangeText={setValue} keyboardType="decimal-pad" />
      {save.error ? <Line>{errorText(save.error)}</Line> : null}
      <NeuButton
        title={t('common.save')}
        loading={save.isPending}
        disabled={!formKey || !field || !place.church || !validAmount(value)}
        onPress={() => save.mutate({ path: 'admin/targets', method: 'POST', body: { form_key: formKey, field_key: field, scope_type: 'church', scope_id: Number(place.church), year, ...(quarter ? { quarter: Number(quarter) } : {}), value } })}
      />
    </View>
  );
}

function EditTarget({ target, onDone }: { target: Target; onDone: () => void }) {
  const { t } = useTranslation();
  const errorText = useErrorText();
  const save = useSaveTarget(onDone);
  const [value, setValue] = useState(String(Number(target.value)));
  const [removing, setRemoving] = useState(false);
  return (
    <View>
      <Line soft>{`${target.form?.name ?? ''} · ${target.field_key} · ${target.year}${target.quarter ? ` Q${target.quarter}` : ''}`}</Line>
      <NeuInput label={t('p11.targets.value')} value={value} onChangeText={setValue} keyboardType="decimal-pad" />
      {save.error ? <Line>{errorText(save.error)}</Line> : null}
      <View style={styles.actions}>
        <NeuButton title={t('common.save')} loading={save.isPending} disabled={!validAmount(value)} onPress={() => save.mutate({ path: `admin/targets/${target.id}`, method: 'PUT', body: { value } })} />
        <NeuButton title={removing ? t('p11.targets.remove_confirm') : t('p11.targets.remove')} variant="danger" disabled={save.isPending} onPress={() => (removing ? save.mutate({ path: `admin/targets/${target.id}`, method: 'DELETE' }) : setRemoving(true))} />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({ filter: { maxWidth: 220, marginBottom: 10 }, actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 } });
