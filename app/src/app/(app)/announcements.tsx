import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize } from '../../constants/theme';
import { useAnnouncements } from '../../features/admin/api';
import { api } from '../../lib/api';
import { GlassCard } from '../../ui/GlassCard';
import { Screen } from '../../ui/Screen';
import { EmptyState, SkeletonBlock } from '../../ui/states';
import { useMutation, useQueryClient } from '@tanstack/react-query';

/** Everyone's announcement inbox — unread items are emphasised, tapping marks read. */
export default function AnnouncementsScreen() {
  const { data, isLoading } = useAnnouncements();
  const qc = useQueryClient();
  const markRead = useMutation({
    mutationFn: (id: number) => api(`announcements/${id}/read`, { method: 'POST' }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ['announcements'] }),
  });

  return (
    <Screen>
      <Text style={styles.title}>Announcements</Text>
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {!isLoading && (data ?? []).length === 0 ? <EmptyState title="No announcements yet" /> : null}
      {(data ?? []).map((a) => (
        <Pressable key={a.id} onPress={() => !a.read && markRead.mutate(a.id)} accessibilityRole="button">
          <GlassCard style={[styles.card, !a.read && styles.unread]}>
            <View style={{ flex: 1 }}>
              <Text style={[styles.name, !a.read && styles.unreadText]}>{a.title}</Text>
              <Text style={styles.meta}>{a.author ?? 'Office'} · {a.published_at?.slice(0, 10)}</Text>
              <Text style={styles.body}>{a.body}</Text>
            </View>
            {!a.read ? <Text style={styles.dot}>●</Text> : null}
          </GlassCard>
        </Pressable>
      ))}
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginBottom: 12 },
  card: { marginBottom: 8, flexDirection: 'row', alignItems: 'flex-start' },
  unread: { borderLeftWidth: 3, borderLeftColor: Colors.teal },
  unreadText: { color: Colors.navy },
  name: { fontWeight: '700', color: Colors.ink },
  meta: { color: Colors.inkSoft, fontSize: FontSize.xs, marginTop: 2 },
  body: { color: Colors.ink, fontSize: FontSize.sm, marginTop: 6 },
  dot: { color: Colors.teal, fontSize: 10, marginLeft: 8, marginTop: 4 },
});
