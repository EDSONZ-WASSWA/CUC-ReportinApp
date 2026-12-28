/**
 * Postings (L247.1): "To fix" lists every post with no holder or more than one; "All" filters every posting.
 * A posting is ended or transferred from either, and a vacant post is filled.
 */
import { useEffect, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { usePostings, useToFix, useWrite, type PostingCan, type PostingRow, type ToFixRow } from '../../../features/accounts/api';
import { pageOf, warningsOf } from '../../../features/accounts/model';
import { Buttons, Heading, Line, Pager, useFailText, Warnings } from '../../../features/accounts/parts';
import { useDepartments, useOrgDirectory } from '../../../features/admin/api';
import { UserPicker, type PickedUser } from '../../../features/admin/UserPicker';
import { useChurches } from '../../../features/churches/api';
import { useTerms } from '../../../i18n/useTerms';
import { useConfDate } from '../../../lib/useConfDate';
import { Combobox } from '../../../ui/Combobox';
import { DatePicker } from '../../../ui/DatePicker';
import { GlassCard } from '../../../ui/GlassCard';
import { InlineMessage } from '../../../ui/InlineMessage';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { NeuInput } from '../../../ui/NeuInput';
import { NeuSelect } from '../../../ui/NeuSelect';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { EmptyState, LoadNotice, SkeletonList } from '../../../ui/states';

const POSITIONS = ['district_pastor', 'associate_pastor', 'zone_leader', 'church_treasurer', 'assistant_treasurer', 'director', 'member', 'holder'];
/** The positions a successor may take in the same kind of post. */
const SWAP: Record<string, string[]> = {
  district: ['district_pastor', 'associate_pastor'],
  church: ['church_treasurer', 'assistant_treasurer'],
};

/** What a dialog works on: a posting to end or hand over, or an empty post to fill. */
type Target =
  | { kind: 'end' | 'transfer'; id: number; name: string; post_type: string; position: string; districtId: number | null }
  | { kind: 'fill'; row: ToFixRow };

export default function Postings() {
  const { t } = useTranslation();
  const [tab, setTab] = useState('to_fix');
  const [target, setTarget] = useState<Target | null>(null);
  const [done, setDone] = useState<{ text: string; warnings: string[] } | null>(null);
  const open = (next: Target) => { setDone(null); setTarget(next); };
  return (
    <Screen>
      <PageHeader title={t('postings.title')} description={t('postings.hint')} />
      <SegmentedControl semantics="tabs" options={[{ value: 'to_fix', label: t('postings.to_fix') }, { value: 'all', label: t('postings.all') }]} value={tab} onChange={setTab} />
      <View style={{ height: 8 }} />
      {done ? <InlineMessage kind="ok">{done.text}</InlineMessage> : null}
      <Warnings codes={done?.warnings ?? []} />
      {tab === 'to_fix' ? <ToFix open={open} /> : <AllPostings open={open} />}
      <PostingDialog target={target} onClose={() => setTarget(null)} onDone={(text, warnings) => { setTarget(null); setDone({ text, warnings }); }} />
    </Screen>
  );
}

function ToFix({ open }: { open: (t: Target) => void }) {
  const { t } = useTranslation();
  const terms = useTerms();
  const list = useToFix(true);
  const rows = list.data ?? [];
  return (
    <>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={4} /> : null}
      {list.data && rows.length === 0 ? <EmptyState title={t('postings.nothing_to_fix')} /> : null}
      {rows.map((row, i) => (
        <GlassCard key={`${row.code}-${row.post_type}-${row.target.id}-${row.position}-${i}`} style={styles.card}>
          <Heading>{`${t(`accounts.position.${row.position}`, row.position)} · ${row.post_type === 'unit' ? terms.department('', row.target.name) : row.target.name}`}</Heading>
          <Line soft={false}>{t(`postings.code.${row.code}`, row.code.replace(/_/g, ' '))}</Line>
          <Line>{t('postings.holders', { count: row.holders, expected: row.expected })}</Line>
          {row.postings.map((p) => (
            <View key={p.id} style={styles.item}>
              <Line soft={false}>
                {[p.user?.name, p.user && p.user.status !== 'approved' ? t(`accounts.status.${p.user.status}`, p.user.status) : null].filter(Boolean).join(' · ')}
              </Line>
              <RowButtons
                open={open}
                name={p.user?.name ?? ''}
                posting={{ id: p.id, post_type: row.post_type, position: row.position, districtId: row.post_type === 'district' && row.code !== 'church_outside_district' ? row.target.id : null, can: p.can }}
              />
            </View>
          ))}
          {row.code === 'post_vacant' ? <Buttons><NeuButton title={t('postings.assign')} onPress={() => open({ kind: 'fill', row })} /></Buttons> : null}
        </GlassCard>
      ))}
    </>
  );
}

function RowButtons({ open, name, posting }: { open: (t: Target) => void; name: string; posting: { id: number; post_type: string; position: string; districtId: number | null; can?: PostingCan } }) {
  const { t } = useTranslation();
  return (
    <Buttons>
      {posting.can?.transfer === false ? null : <NeuButton title={t('postings.transfer')} variant="secondary" accessibilityLabel={t('postings.transfer_named', { name })} onPress={() => open({ kind: 'transfer', name, ...posting })} />}
      {posting.can?.end === false ? null : <NeuButton title={t('common.end')} variant="ghost" accessibilityLabel={t('postings.end_named', { name })} onPress={() => open({ kind: 'end', name, ...posting })} />}
    </Buttons>
  );
}

const place = (p: PostingRow) => [p.church?.name, p.district?.name, p.zone?.name, p.unit?.name].filter(Boolean).join(' · ');

function AllPostings({ open }: { open: (t: Target) => void }) {
  const { t } = useTranslation();
  const terms = useTerms();
  const date = useConfDate();
  const [holder, setHolder] = useState('');
  const [filters, setFilters] = useState<Record<string, string | number | undefined>>({ status: 'active', page: 1 });
  const zones = useOrgDirectory({ includeRetired: true }).data ?? [];
  const departments = useDepartments().data ?? [];
  const districtId = filters.district as number | undefined;
  const churches = useChurches(districtId, { enabled: districtId !== undefined }).data ?? [];
  const districts = zones.filter((z) => !filters.zone || z.id === filters.zone).flatMap((z) => z.districts);
  const list = usePostings(filters);
  const { rows, page, last, total } = pageOf(list.data);
  const set = (patch: Record<string, string | number | undefined>) => setFilters((f) => ({ ...f, ...patch, page: 1 }));
  // The list is asked once the typing pauses.
  useEffect(() => {
    const timer = setTimeout(() => setFilters((f) => (String(f.search ?? '') === holder ? f : { ...f, search: holder, page: 1 })), 300);
    return () => clearTimeout(timer);
  }, [holder]);
  const num = (v: string | null) => (v ? Number(v) : undefined);
  return (
    <>
      <GlassCard style={styles.filters}>
        <View style={styles.filter}><NeuInput label={t('postings.holder_search')} value={holder} onChangeText={setHolder} autoCorrect={false} /></View>
        <NeuSelect style={styles.filter} label={t('postings.status')} value={String(filters.status ?? '')} options={[{ value: '', label: t('common.all') }, ...['active', 'pending', 'ended'].map((s) => ({ value: s, label: t(`postings.status_${s}`) }))]} onChange={(status) => set({ status })} />
        <NeuSelect style={styles.filter} label={t('accounts.position_label')} value={String(filters.position ?? '')} options={[{ value: '', label: t('common.all') }, ...POSITIONS.map((p) => ({ value: p, label: t(`accounts.position.${p}`, p) }))]} onChange={(position) => set({ position })} />
        <View style={styles.filter}><Combobox label={terms.level('zone')} clearable value={filters.zone ? String(filters.zone) : null} options={zones.map((z) => ({ value: String(z.id), label: z.name }))} onChange={(v) => set({ zone: num(v), district: undefined, church: undefined })} /></View>
        <View style={styles.filter}><Combobox label={terms.level('district')} clearable value={districtId ? String(districtId) : null} options={districts.map((d) => ({ value: String(d.id), label: d.name }))} onChange={(v) => set({ district: num(v), church: undefined })} /></View>
        <View style={styles.filter}><Combobox label={terms.level('church')} clearable disabled={districtId === undefined} value={filters.church ? String(filters.church) : null} options={churches.map((c) => ({ value: String(c.id), label: c.name }))} onChange={(v) => set({ church: num(v) })} /></View>
        <View style={styles.filter}><Combobox label={t('common.department')} clearable value={filters.department ? String(filters.department) : null} options={departments.map((d) => ({ value: String(d.id), label: terms.department(d.key, d.name) }))} onChange={(v) => set({ department: num(v) })} /></View>
      </GlassCard>
      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={6} /> : null}
      {list.data && rows.length === 0 ? <EmptyState title={t('postings.none_match')} /> : null}
      {rows.length > 0 ? <Line>{t('postings.total', { count: total })}</Line> : null}
      {rows.map((p) => (
        <GlassCard key={p.id} style={styles.card}>
          <Heading>{p.user?.name ?? '—'}</Heading>
          <Line soft={false}>{[t(`accounts.position.${p.position}`, p.position), place(p)].filter(Boolean).join(' · ')}</Line>
          <Line>{[t(`postings.status_${p.status}`, p.status), p.starts_on ? date.day(p.starts_on, true) : null, p.ends_on ? `→ ${date.day(p.ends_on, true)}` : null].filter(Boolean).join(' · ')}</Line>
          {p.status !== 'ended' && !p.ends_on ? (
            <RowButtons open={open} name={p.user?.name ?? ''} posting={{ id: p.id, post_type: p.post_type, position: p.position, districtId: p.post_type === 'district' ? p.district?.id ?? null : null, can: p.can }} />
          ) : null}
        </GlassCard>
      ))}
      <Pager page={page} last={last} total={total} onPage={(next) => setFilters((f) => ({ ...f, page: next }))} />
    </>
  );
}

function PostingDialog({ target, onClose, onDone }: { target: Target | null; onClose: () => void; onDone: (text: string, warnings: string[]) => void }) {
  const { t } = useTranslation();
  const title = target ? t(target.kind === 'end' ? 'postings.end_title' : target.kind === 'transfer' ? 'postings.transfer_title' : 'postings.assign') : '';
  return (
    <Modal visible={target !== null} title={title} onClose={onClose}>
      {target ? <DialogBody key={target.kind === 'fill' ? `fill-${target.row.target.id}-${target.row.position}` : `${target.kind}-${target.id}`} target={target} onDone={onDone} /> : null}
    </Modal>
  );
}

const TARGET_FIELD: Record<string, string> = { district: 'district_id', church: 'church_id', zone: 'zone_id', unit: 'department_id' };

function DialogBody({ target, onDone }: { target: Target; onDone: (text: string, warnings: string[]) => void }) {
  const { t } = useTranslation();
  const today = useConfDate().today();
  const write = useWrite<{ warnings?: string[] }>();
  const failText = useFailText();
  const [person, setPerson] = useState<PickedUser | null>(null);
  const [endsOn, setEndsOn] = useState(today);
  const [startsOn, setStartsOn] = useState(today);
  const [reason, setReason] = useState('');
  const [position, setPosition] = useState(target.kind === 'fill' ? target.row.position : target.position);
  const [churchId, setChurchId] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  // 409 posting_warnings: D31's warning, and the save goes through once confirmed.
  const [warnings, setWarnings] = useState<string[] | null>(null);
  const districtId = target.kind === 'transfer' ? target.districtId : null;
  const churches = useChurches(districtId ?? undefined, { activeOnly: true, enabled: districtId !== null && position === 'associate_pastor' }).data ?? [];
  const positions = target.kind === 'transfer' ? SWAP[target.post_type] : undefined;

  const send = (acknowledge: boolean) => {
    setError(null);
    const ack = acknowledge ? { acknowledge_warnings: true } : {};
    const call =
      target.kind === 'fill'
        ? { path: 'admin/postings', body: { user_id: person!.id, post_type: target.row.post_type, position, [TARGET_FIELD[target.row.post_type]!]: target.row.target.id, starts_on: startsOn, ...ack } }
        : target.kind === 'end'
          ? { path: `admin/postings/${target.id}/end`, body: { ends_on: endsOn, reason: reason.trim() || undefined } }
          : { path: 'admin/postings/transfer', body: { posting_id: target.id, to_user_id: person!.id, ends_on: endsOn, starts_on: startsOn, position, ...(churchId && position === 'associate_pastor' ? { church_id: Number(churchId) } : {}), ...ack } };
    write
      .mutateAsync(call)
      .then((r) => onDone(t(`postings.done_${target.kind}`), r.warnings ?? []))
      .catch((e) => {
        const codes = warningsOf(e);
        setWarnings(codes);
        if (!codes) setError(failText(e));
      });
  };

  const needsPerson = target.kind !== 'end';
  return (
    <>
      <Line soft={false}>
        {target.kind === 'fill'
          ? `${t(`accounts.position.${target.row.position}`, target.row.position)} · ${target.row.target.name}`
          : `${target.name} · ${t(`accounts.position.${target.position}`, target.position)}`}
      </Line>
      {needsPerson ? <UserPicker label={t(target.kind === 'fill' ? 'admin.person' : 'postings.to_person')} value={person} onChange={(p) => { setPerson(p); setWarnings(null); }} /> : null}
      {positions ? (
        <NeuSelect label={t('accounts.position_label')} value={position} options={positions.map((p) => ({ value: p, label: t(`accounts.position.${p}`) }))} onChange={(p) => { setPosition(p); setWarnings(null); }} />
      ) : null}
      {districtId !== null && position === 'associate_pastor' ? (
        <Combobox label={t('postings.church_optional')} clearable value={churchId} options={churches.map((c) => ({ value: String(c.id), label: c.name }))} onChange={(v) => { setChurchId(v); setWarnings(null); }} />
      ) : null}
      {target.kind !== 'fill' ? <DatePicker label={t('postings.ends_on')} value={endsOn} onChange={setEndsOn} /> : null}
      {needsPerson ? <DatePicker label={t('postings.starts_on')} value={startsOn} onChange={setStartsOn} /> : null}
      {target.kind === 'end' ? <NeuInput label={t('postings.end_reason')} value={reason} onChangeText={setReason} maxLength={200} /> : null}
      {target.kind === 'transfer' ? <Line>{t('postings.transfer_note')}</Line> : null}
      {warnings ? <Warnings codes={warnings} /> : null}
      {error ? <InlineMessage kind="error">{error}</InlineMessage> : null}
      <Buttons>
        <NeuButton
          title={warnings ? t('admin.posting_confirm_anyway') : t(`postings.submit_${target.kind}`)}
          variant={target.kind === 'end' ? 'danger' : 'primary'}
          loading={write.isPending}
          disabled={needsPerson && !person}
          onPress={() => send(warnings !== null)}
        />
      </Buttons>
    </>
  );
}

const styles = StyleSheet.create({
  card: { marginTop: 8 },
  item: { marginTop: 10 },
  filters: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, alignItems: 'flex-start', marginBottom: 8 },
  filter: { flexGrow: 1, flexBasis: 200 },
});
