import { Link, Redirect, router, Slot, usePathname } from 'expo-router';
import { Pressable, StyleSheet, Text, useWindowDimensions, View } from 'react-native';

import { Colors, FontSize, LightTheme, Radius } from '../../constants/theme';
import { useAuth } from '../../lib/auth';
import { listenForPushTaps } from '../../lib/push';
import { useEffect } from 'react';
import { NotificationBell } from '../../features/notifications/NotificationBell';
import { useMyForms } from '../../features/forms/api';

const WIDE = 900;

type NavItem = { href: string; label: string; show: boolean };

/** Signed-in shell: glass sidebar on wide screens, bottom tab bar + FAB on phones (spec 7.8). */
export default function AppLayout() {
  const { user, loading, can } = useAuth();
  const pathname = usePathname();
  const { width } = useWindowDimensions();
  const wide = width >= WIDE;
  const { data: myForms } = useMyForms();

  // Tapping a native push notification deep-links to the report (spec 3 push behaviour).
  useEffect(() => {
    let unsub: (() => void) | undefined;
    void listenForPushTaps((id) => router.push(`/(app)/reports/${id}` as never)).then((u) => { unsub = u; });
    return () => unsub?.();
  }, []);

  if (loading) return null;
  if (!user) return <Redirect href="/login" />;
  if (user.must_change_password) return <Redirect href={"/change-password" as never} />;
  if (user.status === 'pending') return <Redirect href="/pending" />;
  if (user.status !== 'approved') return <Redirect href="/login" />;

  const canFill = can('reports.fill.district') || can('reports.fill.zone') || user.roles.includes('delegated_user');
  const adminPerms = ['users.update', 'users.reset_password', 'departments.create', 'delegations.manage', 'currencies.manage', 'settings.manage', 'targets.manage', 'announcements.send', 'reminders.send', 'audit.view', 'data.purge'];
  const items: NavItem[] = [
    { href: '/(app)/dashboard', label: 'Home', show: true },
    { href: '/(app)/forms', label: 'My Forms', show: canFill },
    { href: '/(app)/reports', label: 'Reports', show: true },
    { href: '/(app)/churches', label: 'Churches', show: can('reports.fill.district') || can('users.update') },
    { href: '/(app)/approvals', label: 'Approvals', show: can('users.approve') },
    { href: '/(app)/announcements', label: 'Announcements', show: true },
    { href: '/(app)/admin', label: 'Admin', show: adminPerms.some((p) => can(p)) },
    { href: '/(app)/backups', label: 'Backups', show: can('backups.manage') },
    { href: '/(app)/notifications', label: 'Notifications', show: true },
    { href: '/(app)/profile', label: 'Profile', show: true },
  ];

  // Phone tabs: Home, My Forms or Reports, Notifications, Profile.
  const tabs = canFill
    ? items.filter((i) => ['/(app)/dashboard', '/(app)/forms', '/(app)/notifications', '/(app)/profile'].includes(i.href))
    : items.filter((i) => ['/(app)/dashboard', '/(app)/reports', '/(app)/notifications', '/(app)/profile'].includes(i.href));

  const urgent = (myForms ?? []).find((i) => ['returned', 'overdue', 'due_soon', 'draft'].includes(i.display_status));

  const isActive = (href: string) => {
    const clean = href.replace('/(app)', '');
    return pathname === clean || pathname.startsWith(`${clean}/`);
  };

  return (
    <View style={styles.root}>
      {wide ? (
        <View style={styles.sidebar}>
          <View style={styles.brandRow}>
            <View style={styles.logoMark}><Text style={styles.logoText}>SDA</Text></View>
            <Text style={styles.brand}>CUC Reporting</Text>
          </View>
          <View style={styles.sideNav}>
            {items.filter((i) => i.show).map((i) => (
              <Link key={i.href} href={i.href as never} asChild>
                <Pressable style={StyleSheet.flatten([styles.sideItem, isActive(i.href) && styles.sideItemActive])} accessibilityRole="button">
                  <Text style={[styles.sideText, isActive(i.href) && styles.sideTextActive]}>{i.label}</Text>
                </Pressable>
              </Link>
            ))}
          </View>
        </View>
      ) : null}

      <View style={styles.main}>
        <View style={styles.topBar}>
          {!wide ? <Text style={styles.brandSmall}>CUC Reporting</Text> : null}
          <View style={{ flex: 1 }} />
          <NotificationBell />
        </View>
        <View style={styles.body}>
          <Slot />
        </View>
      </View>

      {!wide && urgent ? (
        <Pressable
          accessibilityRole="button"
          style={styles.fab}
          onPress={() => router.push(
            (urgent.submission_id
              ? `/(app)/forms/${urgent.submission_id}`
              : `/(app)/forms/new?form=${urgent.form.key}&period=${urgent.period.id}`) as never,
          )}
        >
          <Text style={styles.fabText}>▶</Text>
        </Pressable>
      ) : null}

      {!wide ? (
        <View style={styles.tabBar}>
          {tabs.map((i) => (
            <Link key={i.href} href={i.href as never} asChild>
              <Pressable style={styles.tabItem} accessibilityRole="button">
                <Text style={[styles.tabText, isActive(i.href) && styles.tabTextActive]}>{i.label}</Text>
              </Pressable>
            </Link>
          ))}
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1, flexDirection: 'row', backgroundColor: '#eef0fa' },
  sidebar: {
    width: 240,
    paddingTop: 20,
    paddingHorizontal: 12,
    backgroundColor: LightTheme.glassFill,
    borderRightWidth: 1,
    borderRightColor: LightTheme.glassBorder,
  },
  brandRow: { flexDirection: 'row', alignItems: 'center', gap: 10, marginBottom: 24, paddingHorizontal: 8 },
  logoMark: { width: 36, height: 36, borderRadius: 18, backgroundColor: Colors.navy, alignItems: 'center', justifyContent: 'center' },
  logoText: { color: Colors.white, fontWeight: '800', fontSize: 12 },
  brand: { fontWeight: '800', color: Colors.navy, fontSize: FontSize.base },
  sideNav: { gap: 4 },
  sideItem: { minHeight: 44, justifyContent: 'center', paddingHorizontal: 14, borderRadius: Radius.control },
  sideItemActive: { backgroundColor: Colors.navy },
  sideText: { color: LightTheme.textSoft, fontWeight: '600', fontSize: FontSize.sm },
  sideTextActive: { color: Colors.white },
  main: { flex: 1 },
  topBar: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingHorizontal: 16,
    paddingVertical: 10,
    backgroundColor: 'rgba(255,255,255,0.75)',
    borderBottomWidth: 1,
    borderBottomColor: 'rgba(255,255,255,0.6)',
  },
  brandSmall: { fontWeight: '700', color: Colors.navy, fontSize: FontSize.base },
  body: { flex: 1 },
  tabBar: {
    flexDirection: 'row',
    borderTopWidth: 1,
    borderTopColor: 'rgba(0,51,101,0.1)',
    backgroundColor: 'rgba(255,255,255,0.9)',
  },
  tabItem: { flex: 1, minHeight: 52, alignItems: 'center', justifyContent: 'center' },
  tabText: { fontSize: FontSize.xs, fontWeight: '600', color: Colors.inkSoft },
  tabTextActive: { color: Colors.navy, fontWeight: '800' },
  fab: {
    position: 'absolute',
    right: 20,
    bottom: 68,
    width: 56,
    height: 56,
    borderRadius: 28,
    backgroundColor: Colors.teal,
    alignItems: 'center',
    justifyContent: 'center',
    shadowColor: '#003365',
    shadowOpacity: 0.3,
    shadowRadius: 12,
    shadowOffset: { width: 0, height: 4 },
    elevation: 6,
  },
  fabText: { color: Colors.white, fontSize: 20, fontWeight: '800' },
});
