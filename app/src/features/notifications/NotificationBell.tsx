import { Link } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, Radius } from '../../constants/theme';
import { useUnreadCount } from './api';

/** Top-bar bell: unread badge, polls unread-count every 60s and on window focus. */
export function NotificationBell() {
  const { t } = useTranslation();
  const { data: unread } = useUnreadCount();
  const label = (unread ?? 0) > 0 ? `${t('nav.notifications')} (${unread})` : t('nav.notifications');
  return (
    <Link href={'/(app)/notifications' as never} asChild>
      <Pressable accessibilityRole="button" accessibilityLabel={label} style={styles.bell}>
        <Text style={styles.icon}>🔔</Text>
        {(unread ?? 0) > 0 ? (
          <View style={styles.badge}>
            <Text style={styles.badgeText}>{unread! > 99 ? '99+' : unread}</Text>
          </View>
        ) : null}
      </Pressable>
    </Link>
  );
}

const styles = StyleSheet.create({
  bell: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  icon: { fontSize: 20 },
  badge: {
    position: 'absolute',
    top: 2,
    right: 0,
    minWidth: 18,
    height: 18,
    borderRadius: Radius.pill,
    backgroundColor: Colors.danger,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 4,
  },
  badgeText: { color: Colors.white, fontSize: 10, fontWeight: '800' },
});
