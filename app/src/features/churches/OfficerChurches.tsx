import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { Linking, Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useTerms } from '../../i18n/useTerms';
import { useConfig } from '../../lib/ConfigProvider';
import { notStored } from '../../lib/loadState';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { NeuInput } from '../../ui/NeuInput';
import { NeuSelect } from '../../ui/NeuSelect';
import { PageHeader } from '../../ui/PageHeader';
import { Screen, useBreakpoint } from '../../ui/Screen';
import { EmptyState, LoadNotice, SkeletonBlock } from '../../ui/states';
import { useOrgDirectory } from '../admin/api';
import { zoneHeading } from '../reports/departmentModel';
import { telHref } from '../staff/api';
import { todayIn, typeChoices } from '../structure/model';
import { useDistrictPage, useRename } from './api';
import { districtBody, otherPastors, type DistrictPage, type Pastor } from './district';
import { churchEditBody } from './rights';

/** L226: zones › districts › the district page; side by side on a wide screen, one after the other on a phone. */
export function OfficerChurches() {
  const { t } = useTranslation();
  const { desktop } = useBreakpoint();
  const params = useLocalSearchParams<{ district?: string }>();
  const selected = Number(params.district) || undefined;
  const open = (id: number) => (desktop ? router.setParams({ district: String(id) }) : router.push(`/(app)/churches?district=${id}` as never));
  const zones = useOrgDirectory();
  const district = useDistrictPage(selected);
  const listShown = desktop || !selected;

  return (
    <Screen>
      <PageHeader title={t('nav.churches')} description={t('churches_page.officer_description')} />
      {/* L213.4: one notice for what is on the screen; a failed part hides itself. */}
      <LoadNotice of={[...(listShown ? [zones] : []), ...(selected ? [district] : [])]} />
      <View style={desktop ? styles.split : undefined}>
        {listShown ? (
          <View style={desktop ? styles.list : undefined}>
            <ZoneList zones={zones} selected={selected} onOpen={open} />
          </View>
        ) : null}
        {selected ? (
          <View style={desktop ? styles.page : undefined}>
            {desktop ? null : (
              <View style={styles.back}>
                <NeuButton title={t('churches_page.all_districts')} variant="secondary" size="sm" onPress={() => router.replace('/(app)/churches' as never)} />
              </View>
            )}
            <District key={selected} query={district} />
          </View>
        ) : desktop && zones.data ? (
          <View style={styles.page}><EmptyState title={t('churches_page.choose_district')} /></View>
        ) : null}
      </View>
    </Screen>
  );
}

function ZoneList({ zones, selected, onOpen }: { zones: ReturnType<typeof useOrgDirectory>; selected?: number; onOpen: (id: number) => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const terms = useTerms();
  const [toggled, setToggled] = useState<Record<number, boolean>>({});
  const holding = zones.data?.find((z) => z.districts.some((d) => d.id === selected))?.id ?? zones.data?.[0]?.id;
  return (
    <View>
      {!zones.data && !zones.error && !notStored(zones) ? <SkeletonBlock lines={6} /> : null}
      {(zones.data ?? []).map((z) => {
        const shown = toggled[z.id] ?? z.id === holding;
        return (
          <GlassCard key={z.id} style={styles.zone}>
            <Pressable accessibilityRole="button" accessibilityState={{ expanded: shown }} onPress={() => setToggled((s) => ({ ...s, [z.id]: !shown }))} style={styles.zoneHead}>
              <Text style={[styles.chevron, { color: theme.textSoft }]} aria-hidden>{shown ? '▾' : '▸'}</Text>
              <Text style={[styles.zoneName, { color: theme.text }]}>{zoneHeading(z.name, z.type, terms.level('station'))}</Text>
              <Text style={[styles.meta, { color: theme.textSoft }]}>{t('reports.district_count', { count: z.districts.length })}</Text>
            </Pressable>
            {shown ? z.districts.map((d) => (
              <Pressable
                key={d.id}
                accessibilityRole="button"
                accessibilityState={{ selected: selected === d.id }}
                onPress={() => onOpen(d.id)}
                style={({ pressed }) => [styles.districtRow, { borderTopColor: theme.border }, (pressed || selected === d.id) && { backgroundColor: theme.hover }]}
              >
                <Text style={[styles.rowName, { color: theme.text }]}>{d.name}</Text>
                <Text style={[styles.meta, { color: theme.textSoft }]} aria-hidden>›</Text>
              </Pressable>
            )) : null}
          </GlassCard>
        );
      })}
    </View>
  );
}

type Editing = { kind: 'districts' | 'churches'; id: number; name: string; type: string };

function District({ query }: { query: ReturnType<typeof useDistrictPage> }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const terms = useTerms();
  const [editing, setEditing] = useState<Editing | null>(null);
  const page = query.data;
  if (!page) {
    return !query.error && !notStored(query) ? <SkeletonBlock height={260} /> : null;
  }
  const { district, zone, heading_pastor: head, churches, can } = page;
  const typeName = (level: 'district' | 'church', key: string | null, name?: string | null) => (key ? terms.typeName(level, key, name ?? undefined) : t('churches_page.no_type'));
  const others = otherPastors(page);
  return (
    <View>
      <GlassCard style={styles.card}>
        <View style={styles.cardHead}>
          <View style={styles.grow}>
            <Text style={[styles.title, { color: theme.text }]} accessibilityRole="header">{district.name}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {[zoneHeading(zone.name, zone.type, terms.level('station')), typeName('district', district.type, district.type_name), t('churches_page.count', { count: district.church_count })].join(' · ')}
            </Text>
          </View>
          {can.rename ? (
            <NeuButton title={t('common.edit')} variant="secondary" size="sm" accessibilityLabel={`${t('common.edit')}: ${district.name}`} onPress={() => setEditing({ kind: 'districts', id: district.id, name: district.name, type: district.type ?? '' })} />
          ) : null}
        </View>
      </GlassCard>

      <GlassCard style={styles.card}>
        <Text style={[styles.section, { color: theme.text }]} accessibilityRole="header">{t('churches_page.heading_pastor')}</Text>
        {head ? <Person person={head} /> : <Text style={[styles.meta, { color: theme.textSoft }]}>{t('churches_page.no_district_pastor')}</Text>}
        {others.length > 0 ? (
          <>
            <Text style={[styles.section, styles.gap, { color: theme.text }]} accessibilityRole="header">{t('churches_page.other_pastors')}</Text>
            {others.map((p) => <Person key={p.user_id} person={p} role={[terms.role(p.position), p.church?.name].filter(Boolean).join(' · ')} />)}
          </>
        ) : null}
      </GlassCard>

      <GlassCard style={styles.card}>
        <Text style={[styles.section, { color: theme.text }]} accessibilityRole="header">{t('common.churches')}</Text>
        {churches.length === 0 ? <Text style={[styles.meta, { color: theme.textSoft }]}>{t('churches_page.empty')}</Text> : null}
        {churches.map((c) => (
          <View key={c.id} style={[styles.churchRow, { borderTopColor: theme.border }]}>
            <View style={styles.grow}>
              <Text style={[styles.rowName, { color: theme.text }]}>{c.name}</Text>
              <Text style={[styles.meta, { color: theme.textSoft }]}>{typeName('church', c.type, c.type_name)}</Text>
            </View>
            {can.rename_churches ? (
              <NeuButton title={t('common.edit')} variant="ghost" size="sm" accessibilityLabel={`${t('common.edit')}: ${c.name}`} onPress={() => setEditing({ kind: 'churches', id: c.id, name: c.name, type: c.type })} />
            ) : null}
          </View>
        ))}
      </GlassCard>

      {editing ? <RenameDialog key={`${editing.kind}-${editing.id}`} editing={editing} types={page.meta.types} onClose={() => setEditing(null)} /> : null}
    </View>
  );
}

function Person({ person, role }: { person: Pick<Pastor, 'name' | 'phone' | 'email'>; role?: string }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const link = (label: string, href: string, verb: string) => (
    <Pressable accessibilityRole="link" accessibilityLabel={`${verb} ${label}`} onPress={() => void Linking.openURL(href)} style={styles.link}>
      <Text style={[styles.linkText, { color: theme.link }]}>{label}</Text>
    </Pressable>
  );
  return (
    <View style={styles.person}>
      <Text style={[styles.rowName, { color: theme.text }]}>{person.name}</Text>
      {role ? <Text style={[styles.meta, { color: theme.textSoft }]}>{role}</Text> : null}
      <View style={styles.links}>
        {person.phone ? link(person.phone, telHref(person.phone), t('staff.call')) : null}
        {person.email ? link(person.email, `mailto:${person.email}`, t('staff.write')) : null}
      </View>
    </View>
  );
}

/** The name and type only (L226.3): no add, retire or active switch. */
function RenameDialog({ editing, types, onClose }: { editing: Editing; types: DistrictPage['meta']['types']; onClose: () => void }) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const terms = useTerms();
  const { config } = useConfig();
  const [name, setName] = useState(editing.name);
  const [type, setType] = useState(editing.type);
  const rename = useRename();
  const level = editing.kind === 'districts' ? 'district' : 'church';
  const options = typeChoices(types[level], editing.type || null, todayIn(config.signed_in?.calendar.timezone ?? 'UTC'), (key, fallback) => terms.typeName(level, key, fallback));
  const body = level === 'district' ? districtBody(name, type) : churchEditBody('name_type', { name: name.trim(), type, active: true });
  const label = t(level === 'district' ? 'churches_page.district_name' : 'churches_page.church_name');
  return (
    <Modal visible title={t(level === 'district' ? 'churches_page.edit_district' : 'churches_page.edit')} onClose={onClose}>
      <NeuInput label={label} value={name} onChangeText={setName} maxLength={200} />
      <NeuSelect label={t('churches_page.type_label')} value={type || null} options={options} onChange={setType} />
      {rename.error ? <Text accessibilityRole="alert" style={[styles.meta, { color: theme.danger }]}>{rename.error.message}</Text> : null}
      <NeuButton
        title={rename.isPending ? t('churches_page.saving') : t('common.save')}
        disabled={name.trim() === '' || rename.isPending}
        onPress={() => rename.mutate({ kind: editing.kind, id: editing.id, body }, { onSuccess: onClose })}
      />
    </Modal>
  );
}

const styles = StyleSheet.create({
  split: { flexDirection: 'row', gap: 16, alignItems: 'flex-start' },
  list: { flex: 1, minWidth: 0 },
  page: { flex: 1.6, minWidth: 0 },
  back: { alignItems: 'flex-start', marginBottom: 12 },
  zone: { marginBottom: 12, padding: 12 },
  zoneHead: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 44 },
  chevron: { width: 16, fontSize: FontSize.base },
  zoneName: { flex: 1, fontSize: FontSize.base, fontFamily: Fonts.headingSemi },
  districtRow: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 48, paddingHorizontal: 8, borderTopWidth: StyleSheet.hairlineWidth, borderRadius: Radius.control },
  card: { marginBottom: 16 },
  cardHead: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  grow: { flex: 1, minWidth: 0 },
  title: { fontSize: FontSize.lg, fontFamily: Fonts.heading },
  section: { fontSize: FontSize.base, fontFamily: Fonts.heading, marginBottom: 6 },
  gap: { marginTop: 16 },
  rowName: { flex: 1, fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  meta: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
  person: { marginBottom: 8 },
  links: { flexDirection: 'row', flexWrap: 'wrap', columnGap: 16 },
  link: { minHeight: 44, justifyContent: 'center' },
  linkText: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, textDecorationLine: 'underline' },
  churchRow: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 52, paddingVertical: 6, borderTopWidth: StyleSheet.hairlineWidth },
});
