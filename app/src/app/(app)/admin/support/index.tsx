/** The support log (L253): issues reported to the IT administrator, not yet resolved first. */
import { router } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Pager } from '../../../../features/accounts/parts';
import { useIssues } from '../../../../features/support/api';
import { IssueList } from '../../../../features/support/IssueList';
import { CATEGORIES, STATUSES, UNRESOLVED, type ListFilters } from '../../../../features/support/model';
import { notStored } from '../../../../lib/loadState';
import { GlassCard } from '../../../../ui/GlassCard';
import { NeuButton } from '../../../../ui/NeuButton';
import { NeuInput } from '../../../../ui/NeuInput';
import { NeuSelect } from '../../../../ui/NeuSelect';
import { PageHeader } from '../../../../ui/PageHeader';
import { Screen } from '../../../../ui/Screen';
import { EmptyState, LoadNotice, SkeletonList } from '../../../../ui/states';

export default function SupportLog() {
  const { t } = useTranslation();
  const [filters, setFilters] = useState<ListFilters>({ status: UNRESOLVED, category: '', search: '' });
  const [page, setPage] = useState(1);
  const set = (patch: Partial<ListFilters>) => { setFilters((f) => ({ ...f, ...patch })); setPage(1); };
  const list = useIssues(filters, page);
  const rows = list.data?.data ?? [];
  const meta = list.data?.meta;

  return (
    <Screen>
      <PageHeader title={t('support.title')} description={t('support.hint')} actions={<NeuButton title={t('support.new')} onPress={() => router.push('/(app)/admin/support/new')} />} />
      <GlassCard style={styles.card}>
        <View style={styles.grid}>
          <View style={styles.cell}>
            <NeuSelect
              label={t('support.state')}
              value={filters.status}
              options={[{ value: UNRESOLVED, label: t('support.unresolved') }, ...STATUSES.map((s) => ({ value: s, label: t(`support.status.${s}`) })), { value: '', label: t('support.all_states') }]}
              onChange={(status) => set({ status })}
            />
          </View>
          <View style={styles.cell}>
            <NeuSelect
              label={t('support.category_label')}
              value={filters.category}
              options={[{ value: '', label: t('support.all_categories') }, ...CATEGORIES.map((c) => ({ value: c, label: t(`support.category.${c}`) }))]}
              onChange={(category) => set({ category })}
            />
          </View>
          <View style={styles.cell}><NeuInput label={t('support.search')} value={filters.search} onChangeText={(search) => set({ search })} autoCorrect={false} /></View>
        </View>
      </GlassCard>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={4} /> : null}
      {!list.isLoading && !list.error && !notStored(list) && rows.length === 0 ? <EmptyState title={t('support.empty')} /> : null}
      <IssueList rows={rows} />
      {meta ? <Pager page={meta.current_page} last={meta.last_page} total={meta.total} onPage={setPage} /> : null}
    </Screen>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  grid: { flexDirection: 'row', flexWrap: 'wrap', columnGap: 16 },
  cell: { flexGrow: 1, flexBasis: 220, minWidth: 0 },
});
