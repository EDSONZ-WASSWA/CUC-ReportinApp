import { router } from 'expo-router';
import { useEffect, useMemo, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import type { TFunction } from 'i18next';

import { Fonts, FontSize, Radius } from '../../constants/theme';
import type { Submission } from '../forms/types';
import { GlassCard } from '../../ui/GlassCard';
import { ProgressBar } from '../../ui/ProgressBar';
import { StatusBadge } from '../../ui/StatusBadge';
import { useChurchFigures, type ChurchFigureRow, type ReportGroup, type RosterStatus } from './api';
import { downloadExport } from './download';
import { useReportsPalette, type ReportsPalette } from './palette';
import { ReportChip } from './ReportChip';

type Props = {
  groups: ReportGroup[];
  /** Period of the roster (church figures are fetched for it); undefined outside roster mode. */
  periodId?: number;
  /** Labels of the most recently expanded zone (and district), for the breadcrumb. */
  onPathChange?: (labels: string[]) => void;
};

type Path = { zone?: string; district?: string };

const isDept = (node: ReportGroup) => node.key.startsWith('dept:');
const zonesOf = (groups: ReportGroup[]) => groups.flatMap((g) => (isDept(g) ? g.children : [g]));

export function formatDay(iso: string | null | undefined): string {
  if (!iso) return '';
  const d = new Date(iso.length === 10 ? `${iso}T00:00:00` : iso);
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
}

const formatNumber = (n: number) => n.toLocaleString();

/**
 * Reports inbox as an accordion (mockup Reports.dc.html): zone rows with a
 * submission progress bar, district rows with the pastor's contact and a
 * status pill, and — for a filed district — its reference, Open/Print and the
 * per-church figures (loaded only when the district is opened).
 *
 * Every summary row is its own Pressable and expanded content is a sibling
 * below it, never a child: Pressable-in-Pressable is invalid <button> nesting
 * on web. The first zone starts open.
 */
export function GroupedReports({ groups, periodId, onPathChange }: Props) {
  const { t } = useTranslation();
  const p = useReportsPalette();
  const firstZone = zonesOf(groups)[0]?.key;
  const [open, setOpen] = useState<Set<string>>(() => new Set(firstZone ? [firstZone] : []));
  // Department sections start (and stay) open until collapsed.
  const [closedDepts, setClosedDepts] = useState<Set<string>>(() => new Set());
  const [path, setPath] = useState<Path>(() => ({ zone: firstZone }));

  const labels = useMemo(() => {
    const visibleZones = groups.flatMap((g) => (isDept(g) ? (closedDepts.has(g.key) ? [] : g.children) : [g]));
    const zone = visibleZones.find((z) => z.key === path.zone);
    if (!zone || !open.has(zone.key)) return [];
    const district = zone.children.find((d) => d.key === path.district);
    return [zone.label ?? '—', ...(district && open.has(district.key) ? [district.label ?? '—'] : [])];
  }, [groups, path, open, closedDepts]);
  const labelsKey = labels.join('\u0000');
  useEffect(() => {
    onPathChange?.(labelsKey ? labelsKey.split('\u0000') : []);
  }, [labelsKey, onPathChange]);

  const toggle = (key: string, crumb?: Path) => {
    const opening = !open.has(key);
    setOpen((prev) => {
      const next = new Set(prev);
      if (next.has(key)) next.delete(key); else next.add(key);
      return next;
    });
    if (crumb && opening) setPath(crumb);
    else if (crumb && path.district === key) setPath({ zone: path.zone });
    else if (crumb && path.zone === key) setPath({});
  };

  const renderZone = (zone: ReportGroup, index: number) => {
    const isOpen = open.has(zone.key);
    return (
      <View key={`${zone.key}-${index}`} style={index > 0 ? { borderTopWidth: 1, borderTopColor: p.line } : null}>
        <ZoneRow zone={zone} isOpen={isOpen} p={p} onPress={() => toggle(zone.key, { zone: zone.key })} />
        {isOpen ? (
          <View>
            {zone.children.map((district, di) => {
              const districtOpen = open.has(district.key);
              return (
                <View key={`${district.key}-${di}`}>
                  <DistrictRow
                    district={district}
                    isOpen={districtOpen}
                    p={p}
                    onPress={() => toggle(district.key, { zone: zone.key, district: district.key })}
                  />
                  {districtOpen ? <DistrictDetail district={district} periodId={periodId} p={p} /> : null}
                </View>
              );
            })}
            {zone.submissions.map((s) => <SubmissionRow key={`zs-${s.id}`} submission={s} p={p} />)}
          </View>
        ) : null}
      </View>
    );
  };

  return (
    <GlassCard style={styles.card}>
      {groups.map((node, index) => {
        if (!isDept(node)) return renderZone(node, index);
        const isOpen = !closedDepts.has(node.key);
        return (
          <View key={`${node.key}-${index}`} style={index > 0 ? { borderTopWidth: 1, borderTopColor: p.line } : null}>
            <Pressable
              accessibilityRole="button"
              accessibilityState={{ expanded: isOpen }}
              onPress={() =>
                setClosedDepts((prev) => {
                  const next = new Set(prev);
                  if (next.has(node.key)) next.delete(node.key); else next.add(node.key);
                  return next;
                })
              }
              style={[styles.deptRow, { backgroundColor: p.raised }]}
            >
              <Chevron open={isOpen} color={p.submitted} />
              <Text style={[styles.name, { color: p.theme.text }]} numberOfLines={1}>
                {node.label ?? t('reports.conference_office')}
              </Text>
              <Text style={[styles.small, { color: p.theme.textSoft }]}>{t('reports.report_count', { count: node.count })}</Text>
            </Pressable>
            {isOpen ? node.children.map((zone, zi) => renderZone(zone, zi + 1)) : null}
          </View>
        );
      })}
    </GlassCard>
  );
}

function Chevron({ open, color, hidden }: { open: boolean; color: string; hidden?: boolean }) {
  return (
    <Text style={[styles.chevron, { color }, open && styles.chevronOpen, hidden && styles.hidden]} aria-hidden>
      ▸
    </Text>
  );
}

function Pill({ label, color }: { label: string; color: string }) {
  return (
    <View style={[styles.pill, { borderColor: color }]}>
      <Text style={[styles.pillText, { color }]} numberOfLines={1}>{label}</Text>
    </View>
  );
}

function ZoneRow({ zone, isOpen, p, onPress }: { zone: ReportGroup; isOpen: boolean; p: ReportsPalette; onPress: () => void }) {
  const { t } = useTranslation();
  const roster = zone.expected !== undefined;
  const districtCount = roster ? zone.expected ?? 0 : zone.children.length;
  const submitted = zone.submitted ?? 0;
  const late = zone.late ?? 0;
  const meta = [zone.code, t('reports.district_count', { count: districtCount })].filter(Boolean).join(' · ');
  const label = zone.label ?? '—';
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ expanded: isOpen }}
      accessibilityLabel={t(isOpen ? 'reports.collapse' : 'reports.expand', { name: label })}
      onPress={onPress}
      style={styles.zoneRow}
    >
      <Chevron open={isOpen} color={p.submitted} />
      <Text style={[styles.name, { color: p.theme.text }]}>
        {label} <Text style={[styles.small, styles.regular, { color: p.theme.textSoft }]}>{meta}</Text>
      </Text>
      {roster ? (
        <>
          <View style={styles.bar}>
            <ProgressBar pct={districtCount ? (submitted / districtCount) * 100 : 0} color={p.submitted} trackColor={p.track} />
          </View>
          <Text style={[styles.small, { color: p.theme.textSoft }]}>
            {t('reports.zone_progress', { submitted, expected: districtCount })}
          </Text>
          {late > 0 ? <Pill label={t('reports.late_count', { count: late })} color={p.late} /> : null}
        </>
      ) : (
        <Text style={[styles.small, { color: p.theme.textSoft }]}>{t('reports.report_count', { count: zone.count })}</Text>
      )}
    </Pressable>
  );
}

function statusPill(status: RosterStatus, dueOn: string | undefined, p: ReportsPalette, t: TFunction) {
  switch (status) {
    case 'on_time':
      return { label: t('reports.pill_on_time'), color: p.submitted };
    case 'late':
      return { label: t('reports.pill_late'), color: p.late };
    case 'missing':
      return { label: t('reports.pill_missing', { date: formatDay(dueOn) }), color: p.missing };
    case 'returned':
      return { label: t('reports.pill_returned'), color: p.late };
    default:
      return { label: t('reports.pill_draft'), color: p.missing };
  }
}

function pastorLine(district: ReportGroup, t: TFunction): string | null {
  const pastors = district.pastors ?? district.submissions[0]?.pastors ?? [];
  if (!pastors.length) return null;
  return pastors
    .map((pastor) => [t('reports.district_pastor', { name: pastor.name }), pastor.phone].filter(Boolean).join(' · '))
    .join('  |  ');
}

function DistrictRow({ district, isOpen, p, onPress }: { district: ReportGroup; isOpen: boolean; p: ReportsPalette; onPress: () => void }) {
  const { t } = useTranslation();
  const missing = district.status === 'missing';
  const pill = district.status ? statusPill(district.status, district.due_on, p, t) : null;
  const contact = pastorLine(district, t);
  const label = district.label ?? '—';
  const content = (
    <>
      <Chevron open={isOpen} color={p.submitted} hidden={missing} />
      <Text style={[styles.name, { color: p.theme.text }]}>{label}</Text>
      {contact ? <Text style={[styles.small, { color: p.theme.textSoft }]}>{contact}</Text> : null}
      {pill ? <Pill label={pill.label} color={pill.color} /> : null}
      {!district.status ? (
        <Text style={[styles.small, { color: p.theme.textSoft }]}>{t('reports.report_count', { count: district.count })}</Text>
      ) : null}
    </>
  );
  const rowStyle = [styles.districtRow, { borderTopColor: p.line }];
  // A missing district has nothing to expand.
  if (missing) return <View style={rowStyle}>{content}</View>;
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ expanded: isOpen }}
      accessibilityLabel={t(isOpen ? 'reports.collapse' : 'reports.expand', { name: label })}
      onPress={onPress}
      style={rowStyle}
    >
      {content}
    </Pressable>
  );
}

function DistrictDetail({ district, periodId, p }: { district: ReportGroup; periodId?: number; p: ReportsPalette }) {
  const { t } = useTranslation();
  const [printError, setPrintError] = useState<string | null>(null);
  // Outside roster mode a district simply lists its reports.
  if (!district.status) {
    return <View>{district.submissions.map((s) => <SubmissionRow key={`ds-${s.id}`} submission={s} p={p} indent />)}</View>;
  }
  const submissionId = district.submission_id;
  const districtId = Number(district.key.replace('district:', ''));
  const reference = submissionId
    ? t('reports.reference_line', { ref: district.reference ?? '—', date: formatDay(district.submitted_at) || '—' })
    : null;
  return (
    <View style={styles.detail}>
      {submissionId ? (
        <View style={styles.detailActions}>
          <Text style={[styles.small, styles.reference, { color: p.theme.textSoft }]}>{reference}</Text>
          <ReportChip label={t('reports.open_full_report')} onPress={() => router.push(`/(app)/reports/${submissionId}` as never)} />
          <ReportChip
            label={t('reports.print')}
            onPress={() => {
              setPrintError(null);
              void downloadExport(`submissions/${submissionId}/pdf`, `${district.reference ?? `report-${submissionId}`}.pdf`)
                .catch((e: unknown) => setPrintError(e instanceof Error ? e.message : String(e)));
            }}
          />
        </View>
      ) : null}
      {printError ? <Text style={[styles.small, { color: p.late }]}>{printError}</Text> : null}
      <ChurchTable districtId={districtId} periodId={periodId} p={p} />
    </View>
  );
}

const COLUMNS: { key: keyof ChurchFigureRow; label: string; flex: number; numeric: boolean }[] = [
  { key: 'name', label: 'reports.col_church', flex: 26, numeric: false },
  { key: 'type', label: 'reports.col_type', flex: 12, numeric: false },
  { key: 'members', label: 'reports.col_members', flex: 12, numeric: true },
  { key: 'baptisms', label: 'reports.col_baptisms', flex: 12, numeric: true },
  { key: 'tithe_received', label: 'reports.col_tithe_received', flex: 14, numeric: true },
  { key: 'tithe_remitted', label: 'reports.col_tithe_remitted', flex: 14, numeric: true },
  { key: 'seventh_sabbath', label: 'reports.col_seventh_sabbath', flex: 10, numeric: true },
];

function ChurchTable({ districtId, periodId, p }: { districtId: number; periodId?: number; p: ReportsPalette }) {
  const { t } = useTranslation();
  const figures = useChurchFigures(districtId, periodId);
  if (figures.isLoading) return <ActivityIndicator color={p.submitted} style={styles.loading} />;
  if (figures.error) return <Text style={[styles.small, { color: p.late }]}>{t('reports.figures_failed')}</Text>;
  const rows = figures.data?.data ?? [];
  if (!rows.length) return <Text style={[styles.small, { color: p.theme.textSoft }]}>{t('reports.no_churches')}</Text>;
  const totals = figures.data?.totals;

  const cellText = (row: ChurchFigureRow, key: keyof ChurchFigureRow) => {
    const value = row[key];
    if (key === 'type') return t(`churches_page.${String(value)}`, { defaultValue: String(value) });
    return typeof value === 'number' ? formatNumber(value) : String(value);
  };

  return (
    <ScrollView horizontal contentContainerStyle={styles.tableScroll} showsHorizontalScrollIndicator={false}>
      <View style={[styles.table, { borderColor: p.tableBorder }]} role="table">
        <View style={[styles.tr, { backgroundColor: p.raised, borderBottomColor: p.tableBorder, borderBottomWidth: 1 }]} role="row">
          {COLUMNS.map((c) => (
            <Text
              key={c.key}
              role="columnheader"
              style={[styles.th, { flex: c.flex, color: p.theme.textSoft }, c.numeric && styles.num]}
            >
              {t(c.label)}
            </Text>
          ))}
        </View>
        {rows.map((row, ri) => (
          <View key={`${row.church_id}-${ri}`} style={[styles.tr, { borderBottomColor: p.tableRow, borderBottomWidth: 1 }]} role="row">
            {COLUMNS.map((c) => (
              <Text
                key={c.key}
                role={c.key === 'name' ? 'rowheader' : 'cell'}
                style={[styles.td, { flex: c.flex, color: p.theme.text }, c.key === 'name' && styles.semi, c.numeric && styles.num]}
                numberOfLines={2}
              >
                {cellText(row, c.key)}
              </Text>
            ))}
          </View>
        ))}
        {totals ? (
          <View style={[styles.tr, { backgroundColor: p.raised }]} role="row">
            {COLUMNS.map((c) => (
              <Text key={c.key} role="cell" style={[styles.td, styles.bold, { flex: c.flex, color: p.theme.text }, c.numeric && styles.num]}>
                {c.key === 'name' ? t('reports.district_total') : c.numeric ? formatNumber(totals[c.key as keyof typeof totals]) : ''}
              </Text>
            ))}
          </View>
        ) : null}
      </View>
    </ScrollView>
  );
}

function SubmissionRow({ submission, p, indent }: { submission: Submission; p: ReportsPalette; indent?: boolean }) {
  return (
    <Pressable
      accessibilityRole="button"
      onPress={() => router.push(`/(app)/reports/${submission.id}` as never)}
      style={[styles.submissionRow, { borderTopColor: p.line }, indent && styles.indent]}
    >
      <View style={styles.submissionMain}>
        <Text style={[styles.submissionTitle, { color: p.theme.text }]} numberOfLines={1}>{submission.form.title}</Text>
        <Text style={[styles.small, { color: p.theme.textSoft }]} numberOfLines={1}>
          {[submission.period?.label, submission.reference_no].filter(Boolean).join(' · ')}
        </Text>
      </View>
      <StatusBadge status={submission.display_status} />
    </Pressable>
  );
}

const styles = StyleSheet.create({
  card: { padding: 0 },
  deptRow: { flexDirection: 'row', alignItems: 'center', gap: 14, minHeight: 44, paddingVertical: 12, paddingHorizontal: 20 },
  zoneRow: { flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', gap: 16, minHeight: 44, paddingVertical: 14, paddingHorizontal: 20 },
  districtRow: {
    flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', gap: 14,
    minHeight: 44, paddingVertical: 10, paddingHorizontal: 16, borderTopWidth: 1,
  },
  chevron: { width: 16, fontSize: FontSize.base, textAlign: 'center' },
  chevronOpen: { transform: [{ rotate: '90deg' }] },
  hidden: { opacity: 0 },
  name: { flex: 1, minWidth: 200, fontSize: FontSize.base, fontFamily: Fonts.bodyBold },
  small: { fontSize: 13, fontFamily: Fonts.body },
  regular: { fontFamily: Fonts.body },
  bar: { width: 160 },
  pill: { borderWidth: 1, borderRadius: Radius.pill, paddingVertical: 4, paddingHorizontal: 10, backgroundColor: 'transparent' },
  pillText: { fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
  detail: { paddingTop: 8, paddingRight: 20, paddingBottom: 20, paddingLeft: 46, gap: 12 },
  detailActions: { flexDirection: 'row', alignItems: 'center', flexWrap: 'wrap', gap: 10 },
  reference: { marginRight: 'auto', flexShrink: 1 },
  tableScroll: { flexGrow: 1 },
  table: { flex: 1, minWidth: 720, borderWidth: 1, borderRadius: 16, overflow: 'hidden' },
  tr: { flexDirection: 'row', alignItems: 'center' },
  th: { paddingVertical: 10, paddingHorizontal: 12, fontSize: FontSize.xs, fontFamily: Fonts.bodySemi },
  td: { paddingVertical: 10, paddingHorizontal: 12, fontSize: FontSize.sm, fontFamily: Fonts.body },
  semi: { fontFamily: Fonts.bodySemi },
  bold: { fontFamily: Fonts.bodyBold },
  num: { textAlign: 'right', fontVariant: ['tabular-nums'] },
  loading: { alignSelf: 'flex-start', marginVertical: 8 },
  submissionRow: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 48, paddingVertical: 8, paddingHorizontal: 20, borderTopWidth: 1 },
  indent: { paddingLeft: 46 },
  submissionMain: { flex: 1, gap: 2 },
  submissionTitle: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
});
