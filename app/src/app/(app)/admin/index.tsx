/** The console, the IT admin's Home (L250): work queues first, then the sections. No report content. */
import { Link } from 'expo-router';
import Constants from 'expo-constants';
import { Pressable, StyleSheet, Text, useWindowDimensions, View } from 'react-native';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius, Spacing } from '../../../constants/theme';
import { consoleSections, queueItems, type ConsoleLink, type QueueItem } from '../../../features/admin/console';
import { useAdminOverview, type AdminOverview } from '../../../features/admin/overview';
import en from '../../../i18n/en.json';
import lg from '../../../i18n/lg.json';
import { useAuth } from '../../../lib/auth';
import { useTerms } from '../../../i18n/useTerms';
import { useTheme } from '../../../lib/theme';
import { GlassCard } from '../../../ui/GlassCard';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { LoadNotice } from '../../../ui/states';

const WIDE = 900;

function ChipLink({ href, label, danger }: { href: string; label: string; danger?: boolean }) {
  const { theme } = useTheme();
  return (
    <Link href={href as never} asChild>
      <Pressable
        accessibilityRole="link"
        style={StyleSheet.flatten([styles.chip, { borderColor: danger ? theme.danger : theme.glassBorder }, !danger && { backgroundColor: theme.inputBg }])}
      >
        <Text style={[styles.chipText, { color: danger ? theme.danger : theme.accent }]}>{label}</Text>
      </Pressable>
    </Link>
  );
}

function Queue({ item, wide }: { item: QueueItem; wide: boolean }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const lines = item.lines.map((l) => t(`console.queue.${l.key}`, { count: l.count }));
  const card = (
    <GlassCard style={styles.queueCard}>
      {lines.map((line) => (
        <Text key={line} style={[styles.queueText, { color: item.urgent ? theme.warnText : theme.text }]}>{line}</Text>
      ))}
    </GlassCard>
  );
  const box = [styles.queueBox, { flexBasis: wide ? 240 : ('100%' as const) }];
  if (!item.href) return <View style={box}>{card}</View>;
  return (
    <Link href={item.href as never} asChild>
      <Pressable accessibilityRole="link" accessibilityLabel={lines.join('. ')} style={StyleSheet.flatten(box)}>{card}</Pressable>
    </Link>
  );
}

/** Count lg.json leaves still identical to en.json — strings awaiting translation review. */
function lgPendingCount(node: unknown, other: unknown): number {
  if (typeof node === 'string') return node === other ? 1 : 0;
  if (node && typeof node === 'object' && other && typeof other === 'object') {
    return Object.entries(node as Record<string, unknown>).reduce(
      (n, [k, v]) => n + lgPendingCount(v, (other as Record<string, unknown>)[k]), 0);
  }
  return 0;
}

export default function AdminIndex() {
  const { can, user } = useAuth();
  const { t } = useTranslation();
  const terms = useTerms();
  const { theme } = useTheme();
  const { width } = useWindowDimensions();
  const wide = width >= WIDE;
  const overview = useAdminOverview();
  const ov = overview.data;

  const role = user?.roles[0];
  const queues = queueItems(ov?.queues, ov?.attention);
  const sections = consoleSections(can);
  const lastBackup = ov?.system?.last_backup_days;
  const backupLine = lastBackup == null ? t('admin.stat_backup_none') : t('admin.stat_backup_days', { count: lastBackup });
  const storagePct = ov?.system?.storage_used_pct;
  const lgPending = lgPendingCount(lg, en);
  const version = Constants.expoConfig?.version ?? '1.0.0';

  return (
    <Screen>
      <View style={styles.page}>
        <PageHeader
          title={t('admin.title')}
          description={[user?.conference?.name, role ? terms.role(role) : ''].filter(Boolean).join(' · ')}
          actions={
            <View style={styles.chipRow}>
              {can('users.manage') ? <ChipLink href="/(app)/admin/users/new" label={t('admin.quick_add_user')} /> : null}
              {can('announcements.send') ? <ChipLink href="/(app)/announcements?tab=new" label={t('admin.quick_new_announcement')} /> : null}
              {can('forms.design') ? <ChipLink href="/(app)/admin/forms" label={t('admin.quick_create_form')} /> : null}
            </View>
          }
        />

        <Text accessibilityRole="header" style={[styles.sectionLabel, { color: theme.text }]}>{t('console.waiting')}</Text>
        <LoadNotice of={overview} />
        {queues.length > 0 ? (
          <View style={styles.queues}>
            {queues.map((q) => <Queue key={q.key} item={q} wide={wide} />)}
          </View>
        ) : ov?.queues ? (
          <Text style={[styles.cardHint, styles.nothing, { color: theme.textSoft }]}>{t('console.nothing_waiting')}</Text>
        ) : null}

        <Text accessibilityRole="header" style={[styles.sectionLabel, { color: theme.text }]}>{t('console.sections')}</Text>
        <View style={styles.grid}>
          {sections.map((s) => {
            const stat = sectionStat(s.key, ov, t);
            return (
              <GlassCard key={s.key} style={[styles.sectionCard, { flexBasis: wide ? '45%' : '100%' }]}>
                <Text style={[styles.cardTitle, { color: theme.text }]}>{t(`console.section.${s.key}`)}</Text>
                <Text style={[styles.cardHint, { color: theme.textSoft }]}>{t(`console.hint.${s.key}`)}</Text>
                {stat ? <Text style={[styles.cardStat, { color: theme.accent }]}>{stat}</Text> : null}
                <View style={[styles.chipRow, styles.cardChips]}>
                  {s.links.map((l: ConsoleLink) => <ChipLink key={l.href} href={l.href} label={t(l.labelKey)} danger={l.danger} />)}
                </View>
              </GlassCard>
            );
          })}
        </View>

        <GlassCard style={styles.footerStrip}>
          <View style={styles.footerRow}>
            {storagePct != null ? (
              <View style={styles.footerItem}>
                <Text style={[styles.footerText, { color: theme.text }]}>{t('admin.footer_storage', { pct: storagePct })}</Text>
                <View style={[styles.storageTrack, { backgroundColor: theme.inputBg }]}>
                  <View style={[styles.storageFill, { width: `${Math.min(100, storagePct)}%`, backgroundColor: theme.accent }]} />
                </View>
              </View>
            ) : null}
            <Text style={[styles.footerText, { color: theme.textSoft }]}>{backupLine}</Text>
            <Text style={[styles.footerText, { color: theme.textSoft }]}>
              {lgPending > 0 ? t('admin.footer_language_review', { count: lgPending }) : t('admin.footer_language')}
            </Text>
            <Text style={[styles.footerText, { color: theme.textSoft }]}>{t('admin.footer_version', { version })}</Text>
          </View>
        </GlassCard>
      </View>
    </Screen>
  );
}

/** The one figure a section's card shows, when the overview carries it. */
function sectionStat(key: string, ov: AdminOverview | undefined, t: TFunction): string | null {
  if (key === 'accounts' && ov?.users) return t('admin.stat_users', ov.users);
  if (key === 'forms' && ov?.forms) return t('admin.stat_forms', { count: ov.forms.published, drafts: ov.forms.draft_versions });
  if (key === 'structure' && ov?.teams) return t('admin.stat_teams', { departments: ov.teams.departments, delegations: ov.teams.active_delegations });
  if (key === 'configuration' && ov?.reference?.default_currency) return t('console.stat_currency', { code: ov.reference.default_currency });
  return null;
}

const styles = StyleSheet.create({
  page: { width: '100%', maxWidth: 1100, alignSelf: 'center' },
  sectionLabel: { fontSize: FontSize.base, fontFamily: Fonts.headingSemi, marginBottom: 8, marginTop: 4 },
  queues: { flexDirection: 'row', flexWrap: 'wrap', gap: 10, marginBottom: 14 },
  queueBox: { flexGrow: 1, minHeight: 44 },
  queueCard: { flex: 1, padding: 14, gap: 4 },
  queueText: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, lineHeight: 20 },
  nothing: { marginBottom: 14 },
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: 12 },
  sectionCard: { flexGrow: 1, padding: Spacing(4) },
  cardTitle: { fontSize: FontSize.base, fontFamily: Fonts.headingSemi },
  cardHint: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 6, lineHeight: 20 },
  cardStat: { fontSize: FontSize.sm, fontFamily: Fonts.bodyBold, marginTop: 6 },
  chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  cardChips: { marginTop: 10 },
  chip: { minHeight: 44, justifyContent: 'center', borderRadius: Radius.pill, paddingHorizontal: 12, paddingVertical: 6, borderWidth: 1 },
  chipText: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
  footerStrip: { marginTop: 16, paddingVertical: 12 },
  footerRow: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: 18 },
  footerItem: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  footerText: { fontSize: FontSize.xs, fontFamily: Fonts.body },
  storageTrack: { width: 70, height: 6, borderRadius: 3, overflow: 'hidden' },
  storageFill: { height: 6, borderRadius: 3 },
});
