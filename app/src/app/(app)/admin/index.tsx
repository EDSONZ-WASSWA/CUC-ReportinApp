import { Link } from 'expo-router';
import { Pressable, StyleSheet, Text } from 'react-native';

import { Colors, FontSize } from '../../../constants/theme';
import { useAuth } from '../../../lib/auth';
import { GlassCard } from '../../../ui/GlassCard';
import { Screen } from '../../../ui/Screen';

type Item = { href: string; label: string; hint: string; show: boolean };

/** Admin area menu — each destination is gated by its own permission. */
export default function AdminIndex() {
  const { can } = useAuth();
  const items: Item[] = [
    { href: '/(app)/admin/users', label: 'Users', hint: 'Accounts, postings, deactivation, password resets', show: can('users.update') || can('users.reset_password') },
    { href: '/(app)/admin/teams', label: 'Teams', hint: 'Departments, zone leaders, officer assistants, delegations', show: can('departments.create') || can('users.update') || can('delegations.manage') },
    { href: '/(app)/admin/reference', label: 'Reference data', hint: 'Currencies, settings, logo, targets', show: can('currencies.manage') || can('settings.manage') || can('targets.manage') },
    { href: '/(app)/admin/comms', label: 'Communications', hint: 'Announcements and report reminders', show: can('announcements.send') || can('reminders.send') },
    { href: '/(app)/admin/forms', label: 'Form builder', hint: 'Design and publish form versions', show: can('forms.design.any') || can('forms.design.own') },
    { href: '/(app)/admin/system', label: 'System', hint: 'Audit log, church CSV import, support access, purge', show: can('audit.view') || can('settings.manage') || can('data.purge') },
  ].filter((i) => i.show);

  return (
    <Screen>
      <Text style={styles.title}>Administration</Text>
      {items.map((i) => (
        <Link key={i.href} href={i.href as never} asChild>
          <Pressable accessibilityRole="button">
            <GlassCard style={styles.card}>
              <Text style={styles.label}>{i.label}</Text>
              <Text style={styles.hint}>{i.hint}</Text>
            </GlassCard>
          </Pressable>
        </Link>
      ))}
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginBottom: 12 },
  card: { marginBottom: 10, paddingVertical: 16 },
  label: { fontWeight: '800', color: Colors.navy, fontSize: FontSize.base },
  hint: { color: Colors.inkSoft, fontSize: FontSize.sm, marginTop: 2 },
});
