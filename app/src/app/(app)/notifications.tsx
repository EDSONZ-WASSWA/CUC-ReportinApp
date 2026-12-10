import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize } from '../../constants/theme';
import { useMarkAllRead, useMarkRead, useNotifications } from '../../features/notifications/api';
import { ApiError } from '../../lib/api';
import { GlassCard } from '../../ui/GlassCard';
import { NeuButton } from '../../ui/NeuButton';
import { Screen } from '../../ui/Screen';
import { EmptyState, ErrorState, OfflineBanner, SkeletonBlock } from '../../ui/states';

export default function NotificationsScreen() {
  const [unreadOnly, setUnreadOnly] = useState(false);
  const { data, isLoading, error, refetch } = useNotifications(unreadOnly);
  const markRead = useMarkRead();
  const markAll = useMarkAllRead();

  const open = (n: { id: number; read_at: string | null; data: { submission_id?: number } | null }) => {
    if (!n.read_at) markRead.mutate(n.id);
    const sid = n.data?.submission_id;
    if (sid) router.push(`/(app)/reports/${sid}` as never);
  };

  return (
    <Screen>
      <View style={styles.header}>
        <Text style={styles.title}>Notifications</Text>
        <NeuButton title="Mark all read" variant="secondary" onPress={() => markAll.mutate()} />
      </View>
      <Pressable
        accessibilityRole="button"
        onPress={() => setUnreadOnly((v) => !v)}
        style={styles.filterRow}
      >
        <Text style={styles.filterText}>{unreadOnly ? 'Showing unread only — tap for all' : 'Showing all — tap for unread only'}</Text>
      </Pressable>

      {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : null}
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {error && !(error instanceof ApiError && error.status === 0) ? (
        <ErrorState message={error.message} onRetry={() => void refetch()} />
      ) : null}
      {!isLoading && !error && (data ?? []).length === 0 ? (
        <EmptyState title="No notifications" hint="Returns, submissions and overdue alerts land here." />
      ) : null}

      {(data ?? []).map((n) => (
        <Pressable key={n.id} onPress={() => open(n)} accessibilityRole="button">
          <GlassCard style={[styles.item, !n.read_at && styles.unread]}>
            <View style={styles.itemRow}>
              {!n.read_at ? <View style={styles.dot} /> : <View style={styles.dotSpace} />}
              <View style={{ flex: 1 }}>
                <Text style={[styles.itemTitle, !n.read_at && styles.itemTitleUnread]}>{n.title}</Text>
                {n.body ? <Text style={styles.itemBody}>{n.body}</Text> : null}
                <Text style={styles.itemTime}>{n.created_at}</Text>
              </View>
            </View>
          </GlassCard>
        </Pressable>
      ))}
    </Screen>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 8 },
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy },
  filterRow: { marginBottom: 12 },
  filterText: { fontSize: FontSize.xs, color: Colors.teal, fontWeight: '600' },
  item: { marginBottom: 10, padding: 14 },
  unread: { borderLeftWidth: 3, borderLeftColor: Colors.teal },
  itemRow: { flexDirection: 'row', gap: 10, alignItems: 'flex-start' },
  dot: { width: 8, height: 8, borderRadius: 4, backgroundColor: Colors.teal, marginTop: 5 },
  dotSpace: { width: 8 },
  itemTitle: { fontSize: FontSize.base, fontWeight: '600', color: Colors.ink },
  itemTitleUnread: { fontWeight: '800', color: Colors.navy },
  itemBody: { fontSize: FontSize.sm, color: Colors.inkSoft, marginTop: 4 },
  itemTime: { fontSize: FontSize.xs, color: Colors.inkSoft, marginTop: 6 },
});
