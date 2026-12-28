/** Users (L246.1): filtered, paged list. A row opens the person. */
import { Redirect, router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../../../constants/theme';
import { useUserList, type UserRow } from '../../../../features/accounts/api';
import { ACCOUNT_TONE, pageOf, secondStepState, type UserFilters } from '../../../../features/accounts/model';
import { Line, Pager } from '../../../../features/accounts/parts';
import { useDepartments, useOrgDirectory } from '../../../../features/admin/api';
import { useChurches } from '../../../../features/churches/api';
import { useTerms } from '../../../../i18n/useTerms';
import { useAuth } from '../../../../lib/auth';
import { notStored } from '../../../../lib/loadState';
import { useConfDate } from '../../../../lib/useConfDate';
import { useTheme } from '../../../../lib/theme';
import { Combobox } from '../../../../ui/Combobox';
import { GlassCard } from '../../../../ui/GlassCard';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuCheckbox } from '../../../../ui/NeuCheckbox';
import { NeuInput } from '../../../../ui/NeuInput';
import { NeuSelect } from '../../../../ui/NeuSelect';
import { PageHeader } from '../../../../ui/PageHeader';
import { Screen } from '../../../../ui/Screen';
import { SegmentedControl } from '../../../../ui/SegmentedControl';
import { StatusPill } from '../../../../ui/StatusBadge';
import { EmptyState, LoadNotice, SkeletonList } from '../../../../ui/states';

// Every role can filter the list, whoever creates it.
const ROLES = [
  'president', 'executive_secretary', 'executive_treasurer', 'departmental_director', 'zone_leader', 'district_pastor',
  'associate_pastor', 'church_treasurer', 'officer_assistant', 'delegated_user', 'system_owner', 'it_admin',
];

export default function Users() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const terms = useTerms();
  // `?locked=1` is the console's locked-accounts queue.
  const params = useLocalSearchParams<{ new?: string; locked?: string }>();
  const [text, setText] = useState('');
  const [filters, setFilters] = useState<UserFilters>(params.locked === '1' ? { locked: true } : {});
  const [zoneId, setZoneId] = useState<number | null>(null);
  const [more, setMore] = useState(params.locked === '1');
  useEffect(() => {
    const timer = setTimeout(() => setFilters((f) => ((f.search ?? '') === text ? f : { ...f, search: text, page: 1 })), 300);
    return () => clearTimeout(timer);
  }, [text]);
  const list = useUserList(filters);
  const { rows, page, last, total } = pageOf(list.data);
  const zones = useOrgDirectory().data ?? [];
  const departments = useDepartments().data ?? [];
  const districts = zones.filter((z) => zoneId === null || z.id === zoneId).flatMap((z) => z.districts);
  const churches = useChurches(filters.district, { activeOnly: true, enabled: filters.district !== undefined }).data ?? [];
  const set = (patch: Partial<UserFilters>) => setFilters((f) => ({ ...f, ...patch, page: 1 }));

  // The console's "add user" shortcut.
  if (params.new === '1') return <Redirect href={'/(app)/admin/users/new' as never} />;

  return (
    <Screen>
      <PageHeader
        title={t('admin.users_title')}
        description={t('accounts.users_hint')}
        actions={can('users.manage') ? <NeuButton title={t('admin.new_account')} onPress={() => router.push('/(app)/admin/users/new' as never)} /> : undefined}
      />
      <NeuInput label={t('admin.search_users_placeholder')} value={text} onChangeText={setText} autoCapitalize="none" autoCorrect={false} />
      <SegmentedControl
        accessibilityLabel={t('accounts.status_filter')}
        options={[
          { value: '', label: t('common.all') },
          ...['approved', 'pending', 'suspended', 'deactivated'].map((s) => ({ value: s, label: t(`accounts.status.${s}`) })),
        ]}
        value={filters.status ?? ''}
        onChange={(status) => set({ status })}
      />
      <NeuButton title={t(more ? 'accounts.fewer_filters' : 'accounts.more_filters')} variant="ghost" flushStart onPress={() => setMore((m) => !m)} />
      {more ? (
        <GlassCard style={styles.filters}>
          <NeuSelect style={styles.filter} label={t('common.role')} value={filters.role ?? ''} options={[{ value: '', label: t('common.all') }, ...ROLES.map((r) => ({ value: r, label: terms.role(r) }))]} onChange={(role) => set({ role })} />
          <View style={styles.filter}>
            <Combobox label={terms.level('zone')} clearable value={zoneId === null ? null : String(zoneId)} options={zones.map((z) => ({ value: String(z.id), label: z.name }))} onChange={(v) => { setZoneId(v ? Number(v) : null); set({ district: undefined, church: undefined }); }} />
          </View>
          <View style={styles.filter}>
            <Combobox label={terms.level('district')} clearable value={filters.district ? String(filters.district) : null} options={districts.map((d) => ({ value: String(d.id), label: d.name }))} onChange={(v) => set({ district: v ? Number(v) : undefined, church: undefined })} />
          </View>
          <View style={styles.filter}>
            <Combobox label={terms.level('church')} clearable disabled={filters.district === undefined} value={filters.church ? String(filters.church) : null} options={churches.map((c) => ({ value: String(c.id), label: c.name }))} onChange={(v) => set({ church: v ? Number(v) : undefined })} />
          </View>
          <View style={styles.filter}>
            <Combobox label={t('common.department')} clearable value={filters.department ? String(filters.department) : null} options={departments.map((d) => ({ value: String(d.id), label: terms.department(d.key, d.name) }))} onChange={(v) => set({ department: v ? Number(v) : undefined })} />
          </View>
          <NeuSelect
            style={styles.filter}
            label={t('accounts.second_step')}
            value={filters.second_step ?? ''}
            options={[{ value: '', label: t('common.all') }, { value: 'enabled', label: t('accounts.second_step_on') }, { value: 'missing', label: t('accounts.second_step_missing') }]}
            onChange={(v) => set({ second_step: (v || undefined) as UserFilters['second_step'] })}
          />
          <NeuSelect
            style={styles.filter}
            label={t('accounts.sort')}
            value={filters.sort ?? 'name'}
            options={(['name', 'last_login', 'last_activity'] as const).map((v) => ({ value: v, label: t(`accounts.sort_by.${v}`) }))}
            onChange={(v) => set({ sort: v as UserFilters['sort'] })}
          />
          <NeuCheckbox label={t('accounts.locked_only')} value={!!filters.locked} onChange={(locked) => set({ locked })} />
        </GlassCard>
      ) : null}

      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={6} /> : null}
      {!list.isLoading && !list.error && !notStored(list) && rows.length === 0 ? <EmptyState title={t('admin.no_users_match')} /> : null}
      {rows.length > 0 ? <Line>{t('accounts.total', { count: total })}</Line> : null}
      {rows.map((u) => <Row key={u.id} user={u} />)}
      <Pager page={page} last={last} total={total} onPage={(p) => setFilters((f) => ({ ...f, page: p }))} />
    </Screen>
  );
}

function Row({ user: u }: { user: UserRow }) {
  const { t } = useTranslation();
  const terms = useTerms();
  const { theme } = useTheme();
  const date = useConfDate();
  const second = secondStepState(u.second_step);
  return (
    <Pressable accessibilityRole="link" accessibilityLabel={u.name} onPress={() => router.push(`/(app)/admin/users/${u.id}` as never)}>
      <GlassCard style={styles.row}>
        <Text style={[styles.name, { color: theme.text }]}>{u.name}</Text>
        <Line>{[u.roles.map((r) => terms.role(r)).join(', ') || '—', u.district].filter(Boolean).join(' · ')}</Line>
        <View style={styles.pills}>
          <StatusPill tone={ACCOUNT_TONE[u.status] ?? 'not_started'} label={t(`accounts.status.${u.status}`, u.status)} />
          {u.locked ? <StatusPill tone="returned" label={t('accounts.locked')} /> : null}
          {second === 'missing' ? <StatusPill tone="due_soon" label={t('accounts.second_step_missing')} /> : null}
          {second === 'on' ? <StatusPill tone="submitted" label={t('accounts.second_step_on')} /> : null}
          {u.privileged ? <StatusPill tone="received" label={t('accounts.privileged')} /> : null}
        </View>
        {u.status === 'suspended' && u.suspended_until ? <Line>{t('accounts.suspended_until', { date: date.day(u.suspended_until, true) })}</Line> : null}
        <Line>{u.last_activity_at ? t('accounts.last_activity', { date: date.dateTime(u.last_activity_at) }) : t('accounts.never_active')}</Line>
      </GlassCard>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  filters: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, alignItems: 'flex-start', marginBottom: 12 },
  filter: { flexGrow: 1, flexBasis: 200 },
  row: { marginTop: 8 },
  name: { fontSize: FontSize.base, fontFamily: Fonts.bodySemi },
  pills: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 6 },
});
