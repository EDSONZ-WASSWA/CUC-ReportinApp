import { Redirect, router } from 'expo-router';
import { Pressable, StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { mayOpen } from '../../../lib/adminAccess';
import { mayOpenRegister } from './model';
import { useAuth } from '../../../lib/auth';
import { useConfDate } from '../../../lib/useConfDate';
import { GlassCard } from '../../../ui/GlassCard';
import { NeuButton } from '../../../ui/NeuButton';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { StatusBadge } from '../../../ui/StatusBadge';
import { EmptyState, LoadNotice, SkeletonBlock } from '../../../ui/states';
import { useMyForms } from '../../forms/api';
import { Line } from './parts';

/** History (L311): the church's weeks, newest first; each opens as the paper (the report page). */
export function HistoryScreen() {
  const { can, user } = useAuth();
  const { t } = useTranslation();
  const cd = useConfDate();
  const list = useMyForms(true, true);
  if (!mayOpen('/treasury', can)) return <Redirect href="/(app)/dashboard" />;
  const weeks = (list.data ?? [])
    .filter((i) => i.form.cycle === 'weekly' && i.submission_id !== null)
    .sort((a, b) => b.period.due_on.localeCompare(a.period.due_on));
  return (
    <Screen>
      <PageHeader
        title={t('p11.history.title')}
        description={t('p11.history.subtitle')}
        actions={user && mayOpenRegister(user.roles, can) ? <NeuButton title={t('p11.register.title')} size="sm" variant="secondary" onPress={() => router.push('/(app)/treasury/register' as never)} /> : undefined}
      />
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonBlock lines={6} /> : null}
      {!list.isLoading && weeks.length === 0 ? <EmptyState title={t('p11.history.empty')} /> : null}
      {weeks.map((w) => {
        const draft = w.display_status === 'draft';
        return (
          <Pressable key={w.submission_id} accessibilityRole="button" onPress={() => router.push(`/(app)/${draft ? 'forms' : 'reports'}/${w.submission_id}` as never)}>
            <GlassCard style={styles.row}>
              <View style={styles.text}>
                <Line strong>{w.period.label}</Line>
                {w.submitted_at ? <Line soft>{t('p11.history.sent', { date: cd.dateTime(w.submitted_at) })}</Line> : null}
              </View>
              <StatusBadge status={w.display_status} />
            </GlassCard>
          </Pressable>
        );
      })}
    </Screen>
  );
}

const styles = StyleSheet.create({ row: { padding: 14, marginBottom: 10, flexDirection: 'row', alignItems: 'center', gap: 12 }, text: { flex: 1 } });
