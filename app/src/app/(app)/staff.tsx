import { Redirect } from 'expo-router';
import { useEffect, useState } from 'react';
import { Linking, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useOrgDirectory } from '../../features/admin/api';
import { ConfirmationsCard } from '../../features/confirmations/ConfirmationsCard';
import { AccountChanges } from '../../features/staff/AccountChanges';
import { telHref, useStaff, type StaffMember } from '../../features/staff/api';
import { postingPlace, STAFF_ROLES, staffZone, type StaffFilters } from '../../features/staff/model';
import { useTerms } from '../../i18n/useTerms';
import { useAuth } from '../../lib/auth';
import { useTheme } from '../../lib/theme';
import { FIELD_INPUT_PROPS, FIELD_PROPS } from '../../ui/field';
import { DataTable, type DataColumn } from '../../ui/DataTable';
import { LoadNotice } from '../../ui/states';
import { loadState } from '../../lib/loadState';
import { PageHeader } from '../../ui/PageHeader';
import { GlassCard } from '../../ui/GlassCard';
import { NeuButton } from '../../ui/NeuButton';
import { NeuSelect } from '../../ui/NeuSelect';
import { Screen } from '../../ui/Screen';
import { SegmentedControl } from '../../ui/SegmentedControl';

/** Staff directory (D19): read-only, for roles holding staff.view (officers, IT admin). */
export default function StaffScreen() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const terms = useTerms();
  const [tab, setTab] = useState('directory');
  const [text, setText] = useState('');
  const [search, setSearch] = useState('');
  useEffect(() => {
    const id = setTimeout(() => setSearch(text), 300);
    return () => clearTimeout(id);
  }, [text]);
  const [picked, setPicked] = useState<StaffFilters>({ search: '' });
  const zones = useOrgDirectory().data ?? [];
  const list = useStaff({ ...picked, search }, can('staff.view'));
  const { isLoading } = list;
  const members = list.data?.pages.flatMap((p) => p.data);
  const total = list.data?.pages[list.data.pages.length - 1]?.meta.total ?? 0;
  const state = loadState(list);
  const filtered = !!(search.trim() || picked.zoneId || picked.districtId || picked.role);
  const districts = zones.filter((z) => !picked.zoneId || z.id === picked.zoneId).flatMap((z) => z.districts);

  if (!can('staff.view')) return <Redirect href="/(app)/dashboard" />;

  const roles = (m: StaffMember) => m.roles.map((r) => terms.role(r)).join(', ');
  const postings = (m: StaffMember) => m.postings.map((p) => postingPlace(p) ?? terms.term(`position.${p.position}`)).join('; ');

  const link = (label: string, href: string, kind: 'phone' | 'email') => (
    <Pressable
      accessibilityRole="link"
      accessibilityLabel={`${t(kind === 'phone' ? 'staff.call' : 'staff.write')} ${label}`}
      onPress={() => void Linking.openURL(href)}
      style={styles.link}
    >
      <Text style={[styles.linkText, { color: theme.link }]} numberOfLines={1}>{label}</Text>
    </Pressable>
  );

  const columns: DataColumn<StaffMember>[] = [
    { key: 'name', label: t('common.name'), value: (m) => m.name, flex: 1.4 },
    { key: 'roles', label: t('staff.roles'), value: roles, flex: 1.2 },
    { key: 'postings', label: t('staff.postings'), value: postings, flex: 1.4 },
    { key: 'phone', label: t('common.phone'), value: (m) => m.phone, render: (m) => (m.phone ? link(m.phone, telHref(m.phone), 'phone') : <Text style={{ color: theme.textSoft }}>—</Text>) },
    { key: 'email', label: t('common.email'), value: (m) => m.email, render: (m) => (m.email ? link(m.email, `mailto:${m.email}`, 'email') : <Text style={{ color: theme.textSoft }}>—</Text>), flex: 1.4 },
  ];

  return (
    <Screen>
      <PageHeader title={t('staff.title')} description={t('staff.description')} />
      <ConfirmationsCard />
      {can('account_changes.view') ? (
        <View style={styles.tabs}>
          <SegmentedControl semantics="tabs" options={[{ value: 'directory', label: t('account_changes.directory') }, { value: 'changes', label: t('account_changes.title') }]} value={tab} onChange={setTab} />
        </View>
      ) : null}
      {tab === 'changes' && can('account_changes.view') ? <AccountChanges /> : (
      <>
      <View {...FIELD_PROPS} style={[styles.search, { backgroundColor: theme.field, borderBottomColor: theme.border }]}>
        <TextInput
          {...FIELD_INPUT_PROPS}
          value={text}
          onChangeText={setText}
          accessibilityLabel={t('staff.search_label')}
          placeholder={t('staff.search_placeholder')}
          placeholderTextColor={theme.textSoft}
          autoCapitalize="none"
          autoCorrect={false}
          returnKeyType="search"
          style={[styles.input, { color: theme.text }]}
        />
      </View>
      <GlassCard style={styles.filters}>
        <NeuSelect
          style={styles.select}
          label={terms.level('zone')}
          value={String(picked.zoneId ?? '')}
          options={[{ value: '', label: t('common.all') }, ...zones.map((z) => ({ value: String(z.id), label: z.name }))]}
          onChange={(v) => setPicked((f) => staffZone(f, v ? Number(v) : undefined))}
        />
        <NeuSelect
          style={styles.select}
          label={terms.level('district')}
          value={String(picked.districtId ?? '')}
          options={[{ value: '', label: t('common.all') }, ...districts.map((d) => ({ value: String(d.id), label: d.name }))]}
          onChange={(v) => setPicked((f) => ({ ...f, districtId: v ? Number(v) : undefined }))}
        />
        <NeuSelect
          style={styles.select}
          label={t('common.role')}
          value={picked.role ?? ''}
          options={[{ value: '', label: t('staff.all_roles') }, ...STAFF_ROLES.map((r) => ({ value: r, label: terms.role(r) }))]}
          onChange={(v) => setPicked((f) => ({ ...f, role: v || undefined }))}
        />
      </GlassCard>
      {/* G10, L220: with no stored copy offline the page says so, never "no staff". */}
      <LoadNotice of={list} message={t('staff.load_failed')} />
      {state === 'not_stored' || (state === 'error' && !members) ? null : (
        <>
          {members && total > 0 ? <Text style={[styles.count, { color: theme.textSoft }]}>{t('staff.shown', { shown: members.length, total })}</Text> : null}
          <DataTable
            columns={columns}
            rows={members ?? []}
            rowKey={(m) => m.id}
            loading={isLoading}
            // L232.9: the server orders by name; sorting the loaded rows alone would mislead.
            sortable={false}
            emptyTitle={t(search ? 'staff.empty_search' : filtered ? 'staff.empty_filtered' : 'staff.empty')}
            emptyHint={search ? t('staff.empty_search_hint') : undefined}
          />
          {list.hasNextPage ? (
            <View style={styles.more}>
              <NeuButton title={t('staff.load_more')} variant="secondary" loading={list.isFetchingNextPage} onPress={() => void list.fetchNextPage()} />
            </View>
          ) : null}
        </>
      )}
      </>
      )}
    </Screen>
  );
}

const styles = StyleSheet.create({
  tabs: { marginBottom: 12 },
  search: { minHeight: 48, borderTopLeftRadius: Radius.control, borderTopRightRadius: Radius.control, borderBottomWidth: 1, paddingHorizontal: 12, marginBottom: 16, justifyContent: 'center', maxWidth: 480 },
  input: { fontFamily: Fonts.body, fontSize: FontSize.base, minHeight: 44 },
  filters: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, alignItems: 'flex-end', marginBottom: 16, paddingVertical: 16, paddingHorizontal: 20 },
  select: { flexGrow: 1, flexBasis: 180, marginBottom: 0 },
  count: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 8 },
  more: { alignItems: 'center', marginTop: 12 },
  link: { minHeight: 44, justifyContent: 'center' },
  linkText: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm, textDecorationLine: 'underline' },
});
