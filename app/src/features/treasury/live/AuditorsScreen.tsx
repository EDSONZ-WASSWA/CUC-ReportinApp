import { useMemo, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { mayOpen } from '../../../lib/adminAccess';
import { useAuth } from '../../../lib/auth';
import { useConfig } from '../../../lib/ConfigProvider';
import { useConfDate } from '../../../lib/useConfDate';
import { todayIn } from '../../../lib/calendar';
import { useTerms } from '../../../i18n/useTerms';
import { Combobox } from '../../../ui/Combobox';
import { DatePicker } from '../../../ui/DatePicker';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { EmptyState, LoadNotice, SkeletonBlock } from '../../../ui/states';
import { useAllAdminUsers } from '../../admin/api';
import { useStaff } from '../../staff/api';
import { useAssign, useAssignmentAction, useAssignments, type Assignment } from './api';
import { assignmentClose, assignmentEndDate, AUDITOR_ROLE } from './model';
import { Line, Panel, Pill, useErrorText, NoAccess } from './parts';
import { dateParam, PlacePicker, type Place } from './pickers';

/** Auditor assignments (L310.2): for the IT admin and the Executive Treasurer. Names of people and places only. */
export function AuditorsScreen() {
  const { can } = useAuth();
  const { t } = useTranslation();
  if (!mayOpen('/auditors', can)) return <NoAccess />;
  return (
    <Screen>
      <PageHeader title={t('p11.auditors.title')} description={t('p11.auditors.subtitle')} />
      <AssignmentsList />
    </Screen>
  );
}

export function AssignmentsList() {
  const { t } = useTranslation();
  const list = useAssignments();
  const [adding, setAdding] = useState(false);
  return (
    <View>
      <View style={styles.add}><NeuButton title={t('p11.auditors.assign')} size="sm" onPress={() => setAdding(true)} /></View>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonBlock lines={4} /> : null}
      {!list.isLoading && (list.data ?? []).length === 0 ? <EmptyState title={t('p11.auditors.empty')} /> : null}
      {(list.data ?? []).map((a) => <AssignmentCard key={a.id} a={a} />)}
      <Modal visible={adding} title={t('p11.auditors.assign')} onClose={() => setAdding(false)}>
        {adding ? <AssignForm onDone={() => setAdding(false)} /> : null}
      </Modal>
    </View>
  );
}

const TONE = { pending: 'due_soon', confirmed: 'received', declined: 'returned', lapsed: 'not_started', cancelled: 'not_started' } as const;

function AssignmentCard({ a }: { a: Assignment }) {
  const { user } = useAuth();
  const { t } = useTranslation();
  const terms = useTerms();
  const cd = useConfDate();
  const { calendar } = useConfig();
  const errorText = useErrorText();
  const action = useAssignmentAction();
  // Only the Executive Treasurer confirms an IT admin's assignment (L310.2).
  const decides = a.status === 'pending' && !!user?.roles.includes('executive_treasurer');
  const today = todayIn(calendar.timezone);
  const close = assignmentClose(a, today, a.assigned_by?.id === user?.id);
  return (
    <Panel title={a.auditor.name} testID={`assignment-${a.id}`}>
      <Pill tone={TONE[a.status]} label={t(`p11.auditors.status_${a.status}`)} />
      <Line strong>{a.church ? `${terms.level('church')}: ${a.church.name}` : `${terms.level('district')}: ${a.district?.name ?? ''}`}</Line>
      <Line soft>{a.status === 'cancelled'
        ? t('p11.auditors.dates_cancelled', { from: cd.day(a.starts_on, true) })
        : t('p11.auditors.dates', { from: cd.day(a.starts_on, true), to: a.ends_on ? cd.day(a.ends_on, true) : t('p11.auditors.open_ended') })}</Line>
      <Line soft>{t('p11.auditors.assigned_by', { name: a.assigned_by?.name ?? '' })}{a.confirmed_by ? ` · ${t('p11.auditors.confirmed_by', { name: a.confirmed_by.name })}` : ''}</Line>
      {a.status === 'pending' && a.lapses_at ? <Line soft>{t('p11.auditors.lapses', { date: cd.dateTime(a.lapses_at) })}</Line> : null}
      {action.error ? <Line>{errorText(action.error)}</Line> : null}
      <View style={styles.actions}>
        {decides ? <NeuButton title={t('p11.auditors.confirm')} size="sm" disabled={action.isPending} onPress={() => action.mutate({ id: a.id, action: 'confirm' })} /> : null}
        {decides ? <NeuButton title={t('p11.auditors.decline')} size="sm" variant="secondary" disabled={action.isPending} onPress={() => action.mutate({ id: a.id, action: 'decline' })} /> : null}
        {close ? <NeuButton title={t(close === 'cancel' ? 'p11.auditors.cancel' : 'p11.auditors.end')} size="sm" variant="ghost" disabled={action.isPending} onPress={() => action.mutate({ id: a.id, action: 'end', ends_on: assignmentEndDate(a.starts_on, today, close) })} /> : null}
      </View>
    </Panel>
  );
}

/** The approved auditors: the IT admin reads the users list, the Executive Treasurer the staff directory. */
function useAuditors(): { value: string; label: string }[] {
  const { can } = useAuth();
  const admin = can('users.manage');
  const users = useAllAdminUsers({ role: AUDITOR_ROLE, status: 'approved' });
  const staff = useStaff({ search: '', role: AUDITOR_ROLE }, !admin && can('staff.view'));
  return useMemo(() => {
    const rows: { id: number; name: string }[] = admin ? users.data ?? [] : staff.data?.pages.flatMap((p) => p.data) ?? [];
    return rows.map((u) => ({ value: String(u.id), label: u.name }));
  }, [admin, users.data, staff.data]);
}

function AssignForm({ onDone }: { onDone: () => void }) {
  const { t } = useTranslation();
  const { calendar } = useConfig();
  const errorText = useErrorText();
  const assign = useAssign();
  const auditors = useAuditors();
  const [userId, setUserId] = useState<string | null>(null);
  const [place, setPlace] = useState<Place>({ district: null, church: null });
  const [from, setFrom] = useState(todayIn(calendar.timezone));
  const [to, setTo] = useState('');
  const send = () => assign.mutate(
    { user_id: Number(userId), ...(place.church ? { church_id: Number(place.church) } : { district_id: Number(place.district) }), starts_on: from, ends_on: dateParam(to) },
    { onSuccess: onDone },
  );
  return (
    <View>
      <Combobox label={t('p11.auditors.auditor')} options={auditors} value={userId} onChange={setUserId} />
      <PlacePicker value={place} onChange={setPlace} />
      <Line soft>{t('p11.auditors.place_hint')}</Line>
      <DatePicker label={t('p11.common.from')} value={from} onChange={setFrom} />
      <DatePicker label={t('p11.common.to')} value={to} onChange={setTo} clearable />
      {assign.error ? <Line>{errorText(assign.error)}</Line> : null}
      <NeuButton title={t('p11.auditors.assign')} loading={assign.isPending} disabled={!userId || !place.district || !dateParam(from)} onPress={send} />
    </View>
  );
}

const styles = StyleSheet.create({ add: { alignSelf: 'flex-start', marginBottom: 10 }, actions: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 8 } });
