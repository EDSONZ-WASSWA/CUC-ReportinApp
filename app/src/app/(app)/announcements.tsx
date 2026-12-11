import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Fonts } from '../../constants/theme';
import { useAnnouncements } from '../../features/admin/api';
import { api } from '../../lib/api';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { Screen } from '../../ui/Screen';
import { EmptyState, SkeletonBlock } from '../../ui/states';
import { useMutation, useQueryClient } from '@tanstack/react-query';

/** Everyone's announcement inbox — unread items are emphasised, tapping marks read. */
export default function AnnouncementsScreen() {
  const { data, isLoading } = useAnnouncements();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const qc = useQueryClient();
  const markRead = useMutation({
    mutationFn: (id: number) => api(`announcements/${id}/read`, { method: 'POST' }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ['announcements'] }),
  });

  return (
    <Screen>
      <Text style={[styles.title, { color: theme.text }]}>{t('announcements.title')}</Text>
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {!isLoading && (data ?? []).length === 0 ? <EmptyState title={t('announcements.empty')} /> : null}
      {(data ?? []).map((a) => (
        <Pressable key={a.id} onPress={() => !a.read && markRead.mutate(a.id)} accessibilityRole="button">
          <GlassCard style={[styles.card, !a.read && styles.unread]}>
            <View style={{ flex: 1 }}>
              <Text style={[styles.name, { color: theme.text }, !a.read && styles.unreadText]}>{a.title}</Text>
              <Text style={[styles.meta, { color: theme.textSoft }]}>{a.author ?? t('announcements.office')} · {a.published_at?.slice(0, 10)}</Text>
              <Text style={[styles.body, { color: theme.text }]}>{a.body}</Text>
            </View>
            {!a.read ? <Text style={styles.dot}>●</Text> : null}
          </GlassCard>
        </Pressable>
      ))}
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontFamily: Fonts.headingExtra, marginBottom: 12 },
  card: { marginBottom: 8, flexDirection: 'row', alignItems: 'flex-start' },
  unread: { borderLeftWidth: 3, borderLeftColor: Colors.teal },
  unreadText: { color: Colors.navy },
  name: { fontFamily: Fonts.bodySemi },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
  body: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 6 },
  dot: { color: Colors.teal, fontSize: 10, marginLeft: 8, marginTop: 4 },
});
