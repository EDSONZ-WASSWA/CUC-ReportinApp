import { router } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts } from '../../constants/theme';
import { provenance } from '../../features/forms/provenance';
import { usePendingSignOffs } from '../../features/signoff/api';
import { ApiError } from '../../lib/api';
import { formatDateTime } from '../../lib/format';
import { useConfig } from '../../lib/ConfigProvider';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { Icon } from '../../ui/Icon';
import { NeuButton } from '../../ui/NeuButton';
import { PageHeader } from '../../ui/PageHeader';
import { Screen } from '../../ui/Screen';
import { EmptyState, ErrorState, OfflineBanner, SkeletonBlock } from '../../ui/states';

/**
 * "Waiting for your confirmation" (L175, D3): the district's church treasury reports that wait for the pastor or an
 * associate. Each opens on the paper view, where the pastor confirms it or returns it with a reason.
 */
export default function SignOffScreen() {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const { config } = useConfig();
  const tz = config.signed_in?.calendar.timezone;
  const { data, isLoading, error, refetch } = usePendingSignOffs(true);
  const rows = data ?? [];

  return (
    <Screen>
      <PageHeader title={t('signoff.title')} description={t('signoff.subtitle')} />
      {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : null}
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {error && !(error instanceof ApiError && error.status === 0) ? <ErrorState message={error.message} onRetry={() => void refetch()} /> : null}
      {!isLoading && !error && rows.length === 0 ? <EmptyState title={t('signoff.empty_title')} hint={t('signoff.empty_hint')} /> : null}
      {rows.map((s) => {
        const p = provenance(s);
        const church = s.church?.name ?? s.district ?? '';
        const sentBy = s.sent?.by?.name ?? p.sentBy;
        const sentAt = s.sent?.at ?? p.sentAt;
        return (
          <GlassCard key={s.id} style={styles.card}>
            <Pressable accessibilityRole="button" onPress={() => router.push(`/(app)/reports/${s.id}` as never)} style={styles.top}>
              <View style={{ flex: 1 }}>
                <Text style={[styles.title, { color: theme.text }]} numberOfLines={2}>{church}</Text>
                <Text style={[styles.meta, { color: theme.textSoft }]}>{s.form.title} · {s.period?.label}</Text>
                {sentBy ? (
                  <Text style={[styles.meta, { color: theme.textSoft }]}>{t('fill.sent_by', { name: sentBy, date: formatDateTime(sentAt, i18n.language, tz) })}</Text>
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
