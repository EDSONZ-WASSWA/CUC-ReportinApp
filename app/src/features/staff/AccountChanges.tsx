/** L241.2, L283.3: what the IT admin and the system owners changed on content accounts in the last 30 days. */
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useTerms } from '../../i18n/useTerms';
import { useConfDate } from '../../lib/useConfDate';
import { GlassCard } from '../../ui/GlassCard';
import { NeuButton } from '../../ui/NeuButton';
import { EmptyState, LoadNotice, SkeletonList } from '../../ui/states';
import { useAccountChanges } from '../accounts/api';
import { Heading, Line } from '../accounts/parts';

export function AccountChanges() {
  const { t } = useTranslation();
  const terms = useTerms();
  const date = useConfDate();
  const list = useAccountChanges(true);
  const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
  return (
    <>
      <Line>{t('account_changes.hint')}</Line>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={4} /> : null}
      {list.data && rows.length === 0 ? <EmptyState title={t('account_changes.none')} /> : null}
      {rows.map((c) => {
        const target = c.posting?.target.name;
        const byKey = c.kind === 'account_changed_by_owner' ? (c.via === 'console' ? 'by_console' : 'by_owner') : 'by';
        return (
          <GlassCard key={c.id} style={styles.card}>
            <Heading>{c.account.name}</Heading>
            <Line>{c.account.roles.map((r) => terms.role(r)).join(', ')}</Line>
            <Line soft={false}>{t(`account_changes.change.${c.change}`, c.change.replace(/_/g, ' '))}</Line>
            {c.posting ? <Line soft={false}>{[t(`accounts.position.${c.posting.position}`, c.posting.position), target].filter(Boolean).join(' · ')}</Line> : null}
            <Line>{t(`account_changes.${byKey}`, { name: c.by?.name ?? '—', date: date.dateTime(c.at) })}</Line>
            {c.confirmed_by ? <Line>{t('account_changes.confirmed_by', { name: c.confirmed_by.name })}</Line> : null}
          </GlassCard>
        );
      })}
      {list.hasNextPage ? (
        <View style={styles.more}>
          <NeuButton title={t('staff.load_more')} variant="secondary" loading={list.isFetchingNextPage} onPress={() => void list.fetchNextPage()} />
        </View>
      ) : null}
    </>
  );
}

const styles = StyleSheet.create({
  card: { marginTop: 8 },
  more: { alignItems: 'center', marginTop: 12 },
});
