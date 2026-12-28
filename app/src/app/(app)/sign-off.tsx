import { router } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { provenance } from '../../features/forms/provenance';
import { usePendingSignOffs } from '../../features/signoff/api';
import { useConfDate } from '../../lib/useConfDate';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { Icon } from '../../ui/Icon';
import { NeuButton } from '../../ui/NeuButton';
import { PageHeader } from '../../ui/PageHeader';
import { Screen } from '../../ui/Screen';
import { EmptyState, LoadNotice, SkeletonBlock } from '../../ui/states';
import { notStored } from '../../lib/loadState';
import { formName } from '../../lib/formName';

/**
 * "Waiting for your confirmation" (L175, D3): the district's church treasury reports that wait for the pastor or an
 * associate. Each opens on the paper view, where the pastor confirms it or returns it with a reason.
 */
export default function SignOffScreen() {
  const { t } = useTranslation();
  const cd = useConfDate();
  const { theme } = useTheme();
  const list = usePendingSignOffs(true);
  const { data, isLoading, error } = list;
  const rows = data ?? [];

  return (
    <Screen>
      <PageHeader title={t('signoff.title')} description={t('signoff.subtitle')} />
      <LoadNotice of={list} />
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {!isLoading && !error && !notStored(list) && rows.length === 0 ? <EmptyState title={t('signoff.empty_title')} hint={t('signoff.empty_hint')} /> : null}
      {rows.map((s) => {
        const p = provenance(s);
        const church = s.subject?.church?.name ?? s.church ?? s.district ?? '';
        const sentBy = s.sent?.by?.name ?? p.sentBy;
        const sentAt = s.sent?.at ?? p.sentAt;
        return (
          <GlassCard key={s.id} style={styles.card}>
            <Pressable accessibilityRole="button" onPress={() => router.push(`/(app)/reports/${s.id}` as never)} style={styles.top}>
              <View style={{ flex: 1 }}>
                <Text style={[styles.title, { color: theme.text }]} numberOfLines={2}>{church}</Text>
                <Text style={[styles.meta, { color: theme.textSoft }]}>{formName(s.form)} · {s.period?.label}</Text>
                {sentBy ? (
                  <Text style={[styles.meta, { color: theme.textSoft }]}>{t('fill.sent_by', { name: sentBy, date: cd.dateTime(sentAt) })}</Text>
                ) : null}
                {s.sign_off?.treasurer?.by ? (
                  <Text style={[styles.meta, { color: theme.textSoft }]}>{t('signoff.treasurer_confirmed', { name: s.sign_off.treasurer.by })}</Text>
                ) : null}
              </View>
              <Icon name="chevron-right" size={20} color={theme.textSoft} />
            </Pressable>
            <View style={styles.actions}>
              <NeuButton title={t('signoff.review')} onPress={() => router.push(`/(app)/reports/${s.id}` as never)} />
            </View>
          </GlassCard>
        );
      })}
    </Screen>
  );
}

const styles = StyleSheet.create({
  card: { padding: 16, marginBottom: 12 },
  top: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 44 },
  title: { fontSize: FontSize.base, fontFamily: Fonts.headingSemi },
  meta: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 2 },
  actions: { flexDirection: 'row', marginTop: 12 },
});
