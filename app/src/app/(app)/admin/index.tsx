import { Link } from 'expo-router';
import { Pressable, StyleSheet, Text } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize } from '../../../constants/theme';
import { useAuth } from '../../../lib/auth';
import { useTheme } from '../../../lib/theme';
import { GlassCard } from '../../../ui/GlassCard';
import { Screen } from '../../../ui/Screen';

type Item = { href: string; labelKey: string; hintKey: string; show: boolean };

/** Admin area menu — each destination is gated by its own permission. */
export default function AdminIndex() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const items: Item[] = [
    { href: '/(app)/admin/users', labelKey: 'admin.users_title', hintKey: 'admin.users_hint', show: can('users.update') || can('users.reset_password') },
    { href: '/(app)/admin/teams', labelKey: 'admin.teams_title', hintKey: 'admin.teams_hint', show: can('departments.create') || can('users.update') || can('delegations.manage') },
    { href: '/(app)/admin/reference', labelKey: 'admin.reference_title', hintKey: 'admin.reference_hint', show: can('currencies.manage') || can('settings.manage') || can('targets.manage') },
    { href: '/(app)/admin/comms', labelKey: 'admin.comms_title', hintKey: 'admin.comms_hint', show: can('announcements.send') || can('reminders.send') },
    { href: '/(app)/admin/forms', labelKey: 'admin.builder_title', hintKey: 'admin.builder_hint', show: can('forms.design.any') || can('forms.design.own') },
    { href: '/(app)/admin/system', labelKey: 'admin.system_title', hintKey: 'admin.system_hint', show: can('audit.view') || can('settings.manage') || can('data.purge') },
  ].filter((i) => i.show);

  return (
    <Screen>
      <Text style={[styles.title, { color: theme.text }]}>{t('admin.title')}</Text>
      {items.map((i) => (
        <Link key={i.href} href={i.href as never} asChild>
          <Pressable accessibilityRole="button">
            <GlassCard style={styles.card}>
              <Text style={[styles.label, { color: theme.text }]}>{t(i.labelKey)}</Text>
              <Text style={[styles.hint, { color: theme.textSoft }]}>{t(i.hintKey)}</Text>
            </GlassCard>
          </Pressable>
        </Link>
      ))}
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', marginBottom: 12 },
  card: { marginBottom: 10, paddingVertical: 16 },
  label: { fontWeight: '800', fontSize: FontSize.base },
  hint: { fontSize: FontSize.sm, marginTop: 2 },
});
