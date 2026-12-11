import { router } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Fonts } from '../../../constants/theme';
import { useDraft, useMyForms } from '../../../features/forms/api';
import type { MyFormItem } from '../../../features/forms/types';
import { ApiError } from '../../../lib/api';
import { useTheme } from '../../../lib/theme';
import { GlassCard } from '../../../ui/GlassCard';
import { ProgressBar } from '../../../ui/ProgressBar';
import { Screen } from '../../../ui/Screen';
import { StatusBadge } from '../../../ui/StatusBadge';
import { EmptyState, ErrorState, OfflineBanner, SkeletonBlock } from '../../../ui/states';

/** My Forms — everything the user can fill now, grouped by form (spec 7.8). */
export default function MyFormsScreen() {
  const { data, isLoading, error, refetch } = useMyForms();
  const draft = useDraft();
  const { t } = useTranslation();
  const { theme } = useTheme();

  const open = (item: MyFormItem) => {
    if (item.submission_id) {
      router.push(`/(app)/forms/${item.submission_id}` as never);
      return;
    }
    draft.mutate(
      { formKey: item.form.key, periodId: item.period.id },
      { onSuccess: (d) => router.push(`/(app)/forms/${d.submission.id}` as never) },
    );
  };

  const byForm = new Map<string, MyFormItem[]>();
  for (const item of data ?? []) {
    const list = byForm.get(item.form.key) ?? [];
    list.push(item);
    byForm.set(item.form.key, list);
  }

  return (
    <Screen>
      <Text style={[styles.title, { color: theme.text }]}>{t('forms.title')}</Text>
      {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : null}
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {error && !(error instanceof ApiError && error.status === 0) ? (
        <ErrorState message={error.message} onRetry={() => void refetch()} />
      ) : null}
      {!isLoading && !error && (data ?? []).length === 0 ? (
        <EmptyState title={t('forms.empty_title')} hint={t('forms.empty_hint')} />
      ) : null}

      {[...byForm.entries()].map(([formKey, items]) => (
        <View key={formKey} style={styles.group}>
          <Text style={styles.groupTitle}>{items[0].form.title}</Text>
          {items.map((item) => (
            <Pressable key={`${formKey}-${item.period.id}`} onPress={() => open(item)} accessibilityRole="button">
              <GlassCard style={styles.card}>
                <View style={styles.cardRow}>
                  <View style={{ flex: 1 }}>
                    <Text style={[styles.period, { color: theme.text }]}>{item.period.label}</Text>
                    <Text style={[styles.due, { color: theme.textSoft }]}>{t('forms.due', { date: item.period.due_on })}</Text>
                  </View>
                  <StatusBadge status={item.display_status} />
                </View>
                <View style={styles.progressRow}>
                  <ProgressBar pct={item.completeness_pct} />
                  <Text style={[styles.pct, { color: theme.textSoft }]}>{Math.round(item.completeness_pct)}%</Text>
                </View>
                {draft.isPending ? <Text style={styles.opening}>{t('forms.opening')}</Text> : null}
              </GlassCard>
            </Pressable>
          ))}
        </View>
      ))}
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontFamily: Fonts.headingExtra, marginBottom: 16 },
  group: { marginBottom: 20 },
  groupTitle: { fontSize: FontSize.base, fontFamily: Fonts.heading, color: Colors.teal, marginBottom: 8, textTransform: 'uppercase' },
  card: { marginBottom: 10, padding: 14 },
  cardRow: { flexDirection: 'row', alignItems: 'center', marginBottom: 10 },
  period: { fontSize: FontSize.base, fontFamily: Fonts.bodySemi },
  due: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
  progressRow: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  pct: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi, width: 36, textAlign: 'right' },
  opening: { fontSize: FontSize.xs, color: Colors.teal, marginTop: 6, fontStyle: 'italic', fontFamily: Fonts.body },
});
