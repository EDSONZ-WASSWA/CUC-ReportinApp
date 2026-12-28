/** The security page (L251): sign-in events, two warnings, the sign-in settings, roles and investigations. */
import { router } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Buttons, Heading, Line, Pager } from '../../../features/accounts/parts';
import { UserPicker } from '../../../features/admin/UserPicker';
import { AuditList } from '../../../features/audit/AuditList';
import type { AuditPage } from '../../../features/audit/model';
import {
  COUNT_KEYS, EVENT_TYPES, eventQuery, NO_EVENT_FILTERS, PERIODS, permissionKey, warningLine,
  type EventFilters, type RoleInfo, type Summary,
} from '../../../features/security/model';
import { useSettingsRegistry } from '../../../features/settings/api';
import { SettingsSection } from '../../../features/settings/SettingsSection';
import { useIssues } from '../../../features/support/api';
import { IssueList } from '../../../features/support/IssueList';
import { api } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { notStored } from '../../../lib/loadState';
import { useConfDate } from '../../../lib/useConfDate';
import { useTerms } from '../../../i18n/useTerms';
import { DatePicker } from '../../../ui/DatePicker';
import { GlassCard } from '../../../ui/GlassCard';
import { InlineMessage } from '../../../ui/InlineMessage';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuInput } from '../../../ui/NeuInput';
import { NeuSelect } from '../../../ui/NeuSelect';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { EmptyState, LoadNotice, SkeletonList } from '../../../ui/states';

type Tab = 'events' | 'settings' | 'roles' | 'investigations';

export default function Security() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const tabs: Tab[] = ['events', ...(can('settings.manage') ? (['settings'] as const) : []), 'roles', ...(can('support.manage') ? (['investigations'] as const) : [])];
  const [tab, setTab] = useState<Tab>('events');

  return (
    <Screen>
      <PageHeader title={t('security.title')} description={t('security.hint')} />
      <Warnings />
      <SegmentedControl options={tabs.map((v) => ({ value: v, label: t(`security.tab.${v}`) }))} value={tab} onChange={(v) => setTab(v as Tab)} />
      <View style={styles.gap} />
      {tab === 'events' ? <Events /> : null}
      {tab === 'settings' ? <SignInSettings /> : null}
      {tab === 'roles' ? <Roles /> : null}
      {tab === 'investigations' ? <Investigations /> : null}
    </Screen>
  );
}

/** The counts of a period and the two kinds of unusual activity. */
function Warnings() {
  const { t } = useTranslation();
  const date = useConfDate();
  const [days, setDays] = useState<number>(PERIODS[0]);
  const summary = useQuery({ queryKey: ['admin-security-summary', days], queryFn: () => api<Summary>(`admin/security/summary?days=${days}`) });
  const format = { dateTime: date.dateTime, day: (v: string) => date.day(v, true), someone: t('admin.system_actor') };

  return (
    <GlassCard style={styles.card}>
      <NeuSelect label={t('security.period')} value={String(days)} options={PERIODS.map((d) => ({ value: String(d), label: t('security.last_days', { count: d }) }))} onChange={(v) => setDays(Number(v))} />
      <LoadNotice of={summary} />
      {summary.isLoading ? <SkeletonList rows={2} /> : null}
      {summary.data ? (
        <>
          <View style={styles.counts}>
            {COUNT_KEYS.map((k) => (
              <View key={k} style={styles.count}>
                <Heading>{String(summary.data.counts[k] ?? 0)}</Heading>
                <Line>{t(`security.count.${k}`)}</Line>
              </View>
            ))}
          </View>
          {summary.data.warnings.length === 0 ? <Line>{t('security.no_warnings')}</Line> : null}
          {summary.data.warnings.map((w, i) => {
            const line = warningLine(w, format);
            return (
              <View key={i}>
                <InlineMessage kind="error">{t(line.key, line.params)}</InlineMessage>
                {line.userId !== null ? (
                  <Buttons><NeuButton title={t('security.open_account')} variant="ghost" size="sm" flushStart onPress={() => router.push(`/(app)/admin/users/${line.userId}`)} /></Buttons>
                ) : null}
              </View>
            );
          })}
        </>
      ) : null}
    </GlassCard>
  );
}

function Events() {
  const { t } = useTranslation();
  const today = useConfDate().today();
  const [filters, setFilters] = useState<EventFilters>(NO_EVENT_FILTERS);
  const [page, setPage] = useState(1);
  const set = (patch: Partial<EventFilters>) => { setFilters((f) => ({ ...f, ...patch })); setPage(1); };
  const query = eventQuery(filters, page);
  const events = useQuery({
    queryKey: ['admin-security-events', query],
    queryFn: () => api<AuditPage>(`admin/security/events?${query}`),
    placeholderData: (previous) => previous,
  });
  const rows = events.data?.data ?? [];
  const meta = events.data?.meta;
  return (
    <>
      <GlassCard style={styles.card}>
        <NeuSelect
          label={t('security.event_type')}
          value={filters.type}
          options={[{ value: '', label: t('security.all_events') }, ...EVENT_TYPES.map((v) => ({ value: v, label: t(`security.event.${v}`) }))]}
          onChange={(type) => set({ type })}
        />
        <UserPicker label={t('audit.person')} value={filters.person} onChange={(person) => set({ person })} status={null} />
        <NeuInput label={t('audit.ip')} value={filters.ip} onChangeText={(ip) => set({ ip })} autoCapitalize="none" autoCorrect={false} />
        <DatePicker label={t('audit.from')} value={filters.from} onChange={(from) => set({ from })} max={today} clearable />
        <DatePicker label={t('audit.to')} value={filters.to} onChange={(to) => set({ to })} min={filters.from || undefined} max={today} clearable />
      </GlassCard>
      <LoadNotice of={events} />
      {events.isLoading ? <SkeletonList rows={4} /> : null}
      {!events.isLoading && !events.error && !notStored(events) && rows.length === 0 ? <EmptyState title={t('security.no_events')} /> : null}
      <AuditList rows={rows} />
      {meta ? <Pager page={meta.current_page} last={meta.last_page} total={meta.total} onPage={setPage} /> : null}
    </>
  );
}

/** The session and second-step settings, the same forms as on the settings page. */
function SignInSettings() {
  const registry = useSettingsRegistry();
  const groups = (registry.data?.groups ?? []).filter((g) => (g.key === 'session' || g.key === 'security') && g.items.length > 0);
  return (
    <>
      <LoadNotice of={registry} />
      {registry.isLoading ? <SkeletonList rows={4} /> : null}
      {groups.map((g) => <View key={g.key} style={styles.card}><SettingsSection group={g} /></View>)}
    </>
  );
}

function Roles() {
  const { t } = useTranslation();
  const terms = useTerms();
  const roles = useQuery({ queryKey: ['admin-roles'], queryFn: () => api<{ roles: RoleInfo[] }>('admin/roles') });
  return (
    <>
      <Line>{t('security.roles_hint')}</Line>
      <LoadNotice of={roles} />
      {roles.isLoading ? <SkeletonList rows={4} /> : null}
      {(roles.data?.roles ?? []).map((r) => (
        <GlassCard key={r.role} style={styles.card}>
          <Heading>{terms.role(r.role) || r.label}</Heading>
          {r.second_step_required ? <Line soft={false}>{t('security.second_step_required')}</Line> : null}
          <Line>{r.permissions.map((p) => t(permissionKey(p), { defaultValue: p })).join(', ') || t('security.no_permissions')}</Line>
        </GlassCard>
      ))}
    </>
  );
}

function Investigations() {
  const { t } = useTranslation();
  const [page, setPage] = useState(1);
  const list = useIssues({ status: '', category: 'security', search: '' }, page);
  const rows = list.data?.data ?? [];
  const meta = list.data?.meta;
  return (
    <>
      <Buttons><NeuButton title={t('security.new_investigation')} onPress={() => router.push('/(app)/admin/support/new?category=security')} /></Buttons>
      <View style={styles.gap} />
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={3} /> : null}
      {!list.isLoading && !list.error && !notStored(list) && rows.length === 0 ? <EmptyState title={t('security.no_investigations')} /> : null}
      <IssueList rows={rows} />
      {meta ? <Pager page={meta.current_page} last={meta.last_page} total={meta.total} onPage={setPage} /> : null}
    </>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  gap: { height: 12 },
  counts: { flexDirection: 'row', flexWrap: 'wrap', gap: 16, marginTop: 8, marginBottom: 8 },
  count: { flexGrow: 1, flexBasis: 140 },
});
