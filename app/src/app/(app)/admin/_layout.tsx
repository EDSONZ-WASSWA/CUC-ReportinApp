import { Link, Redirect, Slot, useGlobalSearchParams, usePathname } from 'expo-router';
import { Pressable, ScrollView, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../../constants/theme';
import { activeSection, consoleSections } from '../../../features/admin/console';
import { mayOpen } from '../../../lib/adminAccess';
import { useAuth } from '../../../lib/auth';
import { isConsoleUser } from '../../../lib/nav';
import { useTheme } from '../../../lib/theme';
import { Icon } from '../../../ui/Icon';

/** From this width the console's sections stand beside the page (L250.4); below it a back link leads to them. */
const SIDE_FROM = 1100;

/** G8, L228: every `/admin` page is guarded by the permission it needs; anyone else goes to Home. */
export default function AdminLayout() {
  const { can, user } = useAuth();
  const pathname = usePathname();
  const { width } = useWindowDimensions();
  // The pathname can already be the next page's while this layout is leaving: only admin paths are judged.
  if (!mayOpen(pathname, can)) return <Redirect href="/(app)/dashboard" />;
  // The console's own list is its index; the form builder's editor keeps the whole width.
  const framed = !!user && isConsoleUser(user.roles, can) && /^\/admin\/./.test(pathname) && !/^\/admin\/forms\/./.test(pathname);
  const side = framed && width >= SIDE_FROM;
  return (
    <View style={[styles.root, side && styles.row]}>
      {framed ? (side ? <SideList pathname={pathname} /> : <BackLink />) : null}
      <View style={styles.page}>
        <Slot />
      </View>
    </View>
  );
}

function SideList({ pathname }: { pathname: string }) {
  const { can } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { tab } = useGlobalSearchParams<{ tab?: string }>();
  const sections = consoleSections(can);
  const active = activeSection(sections, pathname, tab);
  return (
    <View style={[styles.side, { borderRightColor: theme.border }]} accessibilityLabel={t('console.sections')}>
      <ScrollView contentContainerStyle={styles.sideContent}>
        <SideItem href="/(app)/admin" label={t('console.overview')} active={false} />
        {sections.map((s) => (
          <SideItem key={s.key} href={s.links[0]!.href} label={t(`console.section.${s.key}`)} active={active === s.key} />
        ))}
      </ScrollView>
    </View>
  );
}

function SideItem({ href, label, active }: { href: string; label: string; active: boolean }) {
  const { theme } = useTheme();
  return (
    <Link href={href as never} asChild>
      <Pressable accessibilityRole="link" accessibilityState={{ selected: active }} style={StyleSheet.flatten([styles.item, active && { backgroundColor: theme.hover }])}>
        <Text style={[styles.itemText, { color: active ? theme.accent : theme.text }]}>{label}</Text>
      </Pressable>
    </Link>
  );
}

function BackLink() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  return (
    <Link href={'/(app)/admin' as never} asChild>
      <Pressable accessibilityRole="link" style={styles.back}>
        <Icon name="chevron-left" size={20} color={theme.accent} />
        <Text style={[styles.itemText, { color: theme.accent }]}>{t('console.back')}</Text>
      </Pressable>
    </Link>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1 },
  row: { flexDirection: 'row' },
  page: { flex: 1, minWidth: 0 },
  side: { width: 190, borderRightWidth: StyleSheet.hairlineWidth },
  sideContent: { padding: 10, gap: 2 },
  item: { minHeight: 44, justifyContent: 'center', paddingHorizontal: 12, borderRadius: Radius.control },
  itemText: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm },
  back: { minHeight: 44, flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 12, alignSelf: 'flex-start' },
});
