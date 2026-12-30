import { Redirect } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { mayOpen } from '../../../lib/adminAccess';
import { useAuth } from '../../../lib/auth';
import { Combobox } from '../../../ui/Combobox';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { EmptyState, LoadNotice, SkeletonBlock } from '../../../ui/states';
import { useFindings } from './api';
import { FindingsList } from './FindingsList';

/** Every finding the caller may see (L310.4). */
export function FindingsScreen() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const [status, setStatus] = useState<string | null>(null);
  const list = useFindings({ status: status ?? undefined });
  if (!mayOpen('/audit/findings', can)) return <Redirect href="/(app)/dashboard" />;
  return (
    <Screen>
      <PageHeader title={t('p11.findings.title')} />
      <View style={styles.filter}>
        <Combobox label={t('p11.columns.status')} clearable value={status} onChange={setStatus} options={['open', 'accepted', 'disputed', 'closed'].map((v) => ({ value: v, label: t(`p11.findings.status_${v}`) }))} />
      </View>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonBlock lines={4} /> : null}
      {list.data && list.data.length === 0 ? <EmptyState title={t('p11.findings.empty')} /> : null}
      <FindingsList findings={list.data ?? []} openReport />
    </Screen>
  );
}

const styles = StyleSheet.create({ filter: { maxWidth: 320, marginBottom: 10 } });
