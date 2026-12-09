import { Link, Redirect, Slot, usePathname } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Colors, FontSize, LightTheme } from '../../constants/theme';
import { useAuth } from '../../lib/auth';

/** Signed-in shell: guards the group and renders the glass top bar with role-based links. */
export default function AppLayout() {
  const { user, loading, can } = useAuth();
  const pathname = usePathname();

  if (loading) return null;
  if (!user) return <Redirect href="/login" />;
  if (user.status === 'pending') return <Redirect href="/pending" />;
  if (user.status !== 'approved') return <Redirect href="/login" />;

  const links: { href: string; label: string; show: boolean }[] = [
    { href: '/(app)/dashboard', label: 'Home', show: true },
    { href: '/(app)/approvals', label: 'Approvals', show: can('users.approve') },
    { href: '/(app)/profile', label: 'Profile', show: true },
  ];

  return (
    <View style={styles.root}>
      <View style={styles.topBar}>
        <View style={styles.logoMark}>
          <Text style={styles.logoText}>SDA</Text>
        </View>
        <Text style={styles.brand}>CUC Reporting</Text>
        <View style={styles.nav}>
          {links
            .filter((l) => l.show)
            .map((l) => {
              const active = pathname.endsWith(l.href.replace('/(app)/', ''));
              return (
                <Link key={l.href} href={l.href as never} asChild>
                  <Pressable style={[styles.navItem, active && styles.navItemActive]} accessibilityRole="button">
                    <Text style={[styles.navText, active && styles.navTextActive]}>{l.label}</Text>
                  </Pressable>
                </Link>
              );
            })}
        </View>
      </View>
      <View style={styles.body}>
        <Slot />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1, backgroundColor: '#eef0fa' },
  topBar: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingHorizontal: 16,
    paddingVertical: 10,
    backgroundColor: 'rgba(255,255,255,0.75)',
    borderBottomWidth: 1,
    borderBottomColor: 'rgba(255,255,255,0.6)',
    gap: 10,
  },
  logoMark: {
    width: 34,
    height: 34,
    borderRadius: 17,
    backgroundColor: Colors.navy,
    alignItems: 'center',
    justifyContent: 'center',
  },
  logoText: { color: Colors.white, fontWeight: '800', fontSize: 11 },
  brand: { fontWeight: '700', color: Colors.navy, fontSize: FontSize.base, flex: 1 },
  nav: { flexDirection: 'row', gap: 4 },
  navItem: { paddingHorizontal: 12, paddingVertical: 8, borderRadius: 999 },
  navItemActive: { backgroundColor: Colors.navy },
  navText: { color: LightTheme.textSoft, fontWeight: '600', fontSize: FontSize.sm },
  navTextActive: { color: Colors.white },
  body: { flex: 1 },
});
