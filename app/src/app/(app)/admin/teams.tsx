import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Fonts, FontSize, Radius } from '../../../constants/theme';
import {
  useAdminMutation, useAllAdminUsers, useAssistants, useDelegations, useOrgDirectory, useZoneLeaders,
} from '../../../features/admin/api';
import { DepartmentsTab } from '../../../features/admin/DepartmentsTab';
import { UserPicker, type PickedUser } from '../../../features/admin/UserPicker';
import { delegationBody, EMPTY_DELEGATION, firstExpiry, scopeText, type DelegationInput } from '../../../features/admin/delegations';
import { zoneLabel, zoneOptions } from '../../../features/accounts/model';
import { rowState, type RowState } from '../../../features/confirmations/model';
import { useFormChoices } from '../../../features/settings/api';
import { useTerms } from '../../../i18n/useTerms';
import { useConfDate } from '../../../lib/useConfDate';
import { api, ApiError } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { useTheme } from '../../../lib/theme';
import { Combobox } from '../../../ui/Combobox';
import { DatePicker } from '../../../ui/DatePicker';
import { GlassCard } from '../../../ui/GlassCard';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { SkeletonBlock } from '../../../ui/states';
import { errorField, retiredErrorKey } from '../../../features/structure/model';
import { withReference } from '../../../lib/requestRef';

const DELEGATION_ERRORS = ['delegation_to_self', 'it_admin_role_conflict', 'user_not_approved', 'district_required', 'unknown_form', 'requested_by_not_officer'];
const STATE_TEXT: Record<RowState, string> = {
  waiting: 'admin.waiting_for_officer', declined: 'admin.officer_declined', lapsed: 'admin.confirmation_lapsed',
  revoked: 'admin.revoked', live: 'admin.live', expired: 'admin.expired',
};

/** Server error code -> translated message; anything else keeps the server text. */
export function delegationError(e: unknown, t: (k: string) => string): string {
  const code = e instanceof ApiError ? e.code : undefined;
  if (code && DELEGATION_ERRORS.includes(code)) return withReference(t(`admin.delegation_error.${code}`), e);
  return e instanceof Error ? e.message : String(e);
}

export default function AdminTeams() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const TABS = [
    { value: 'departments', label: t('admin.departments') },
    { value: 'zones', label: t('admin.zone_leaders') },
    { value: 'assistants', label: t('admin.assistants') },
    { value: 'delegations', label: t('admin.delegations') },
  ];
  const tabs = TABS.filter((tb) =>
    tb.value === 'departments' ? can('departments.manage')
      : tb.value === 'delegations' ? can('delegations.manage')
        : can('users.manage'));
  const params = useLocalSearchParams<{ tab?: string }>();
  // The tab is the address's, so the console's side list moves between them.
  const tab = tabs.some((tb) => tb.value === params.tab) ? (params.tab as string) : (tabs[0]?.value ?? 'departments');

  return (
    <Screen>
      <PageHeader title={t('admin.teams_title')} />
      <SegmentedControl options={tabs} value={tab} onChange={(next) => router.setParams({ tab: next })} />
      <View style={{ height: 12 }} />
      {tab === 'departments' ? <DepartmentsTab /> : null}
      {tab === 'zones' ? <ZoneLeadersTab /> : null}
      {tab === 'assistants' ? <AssistantsTab /> : null}
      {tab === 'delegations' ? <DelegationsTab /> : null}
    </Screen>
  );
}

function ZoneLeadersTab() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { data, isLoading } = useZoneLeaders();
  const zones = useOrgDirectory().data ?? [];
  const [zoneId, setZoneId] = useState(0);
  const [person, setPerson] = useState<PickedUser | null>(null);
  const [districtId, setDistrictId] = useState(0);
  const assign = useAdminMutation((b: { zone_id: number; user_id: number; district_id?: number; acknowledge_warnings?: boolean }) => api('admin/zone-leaders', { method: 'POST', body: b }), ['admin-zone-leaders']);
  const end = useAdminMutation((id: number) => api(`admin/zone-leaders/${id}/end`, { method: 'POST' }), ['admin-zone-leaders']);
  const [err, setErr] = useState<string | null>(null);
  const [errAt, setErrAt] = useState<string | null>(null);
  const hot = (...fields: string[]) => (errAt !== null && fields.includes(errAt) ? { color: theme.danger } : null);
  // 409 posting_warnings: show the warnings, assign only after the admin confirms.
  const [warn, setWarn] = useState<{ codes: string[]; body: { zone_id: number; user_id: number; district_id?: number } } | null>(null);

  const doAssign = (body: { zone_id: number; user_id: number; district_id?: number }, acknowledge: boolean) => {
    setErr(null);
    setErrAt(null);
    assign.mutateAsync(acknowledge ? { ...body, acknowledge_warnings: true } : body)
      .then(() => { setPerson(null); setDistrictId(0); setWarn(null); })
      .catch((e) => {
        if (e instanceof ApiError && e.status === 409 && e.code === 'posting_warnings') {
          setWarn({ codes: (e.details as { warnings?: string[] } | undefined)?.warnings ?? [], body });
        } else {
          setWarn(null);
          const retired = retiredErrorKey(e);
          setErr(retired ? t(retired) : e.message);
          setErrAt(retired ? errorField(e) : null);
        }
      });
  };


  return (
    <>
      <Modal visible={warn !== null} title={t('admin.posting_warnings_title')} onClose={() => setWarn(null)}>
        {(warn?.codes ?? []).map((c) => (
          <Text key={c} style={[styles.meta, { color: theme.text, marginBottom: 6 }]}>• {t(`admin.posting_warning.${c}`, c.replace(/_/g, ' '))}</Text>
        ))}
        <NeuButton title={t('admin.posting_confirm_anyway')} onPress={() => warn && doAssign(warn.body, true)} />
      </Modal>
      <Text style={[styles.section, { color: theme.text }, hot('zone_id')]}>{t('admin.assign_zone_leader')}</Text>
      <View style={styles.chips}>
        {zones.map((z) => (
          <Pressable key={z.id} onPress={() => setZoneId(z.id)} style={[styles.chip, { borderColor: theme.glassBorder }, zoneId === z.id && { borderColor: theme.accent, backgroundColor: theme.hover }]} accessibilityRole="button" accessibilityState={{ selected: zoneId === z.id }}>
            <Text style={[styles.chipText, { color: theme.textSoft }, zoneId === z.id && { color: theme.accent }]}>{z.name}</Text>
          </Pressable>
        ))}
      </View>
      {zoneId ? (
        <>
          <Text style={[styles.meta, { color: theme.textSoft, marginTop: 8 }, hot('district_id')]}>{t('admin.zone_leader_district_optional')}</Text>
          <View style={styles.chips}>
            {(zones.find((z) => z.id === zoneId)?.districts ?? []).map((d) => (
              <Pressable key={d.id} onPress={() => setDistrictId(districtId === d.id ? 0 : d.id)} style={[styles.chip, { borderColor: theme.glassBorder }, districtId === d.id && { borderColor: theme.accent, backgroundColor: theme.hover }]} accessibilityRole="button" accessibilityState={{ selected: districtId === d.id }}>
                <Text style={[styles.chipText, { color: theme.textSoft }, districtId === d.id && { color: theme.accent }]}>{d.name}</Text>
              </Pressable>
            ))}
          </View>
        </>
      ) : null}
      <UserPicker label={t('admin.person')} value={person} onChange={setPerson} />
      <NeuButton title={t('common.assign')} disabled={!zoneId || !person} onPress={() => person && doAssign({ zone_id: zoneId, user_id: person.id, district_id: districtId || undefined }, false)} />
      {err ? <Text accessibilityRole="alert" style={[styles.meta, { color: theme.danger }]}>{err}</Text> : null}
      <Text style={[styles.section, { color: theme.text }]}>{t('admin.current_past_leaders')}</Text>
      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((l) => (
        <GlassCard key={l.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={[styles.name, { color: theme.text }]}>{l.user.name}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {l.zone.name} · {l.zone.type === 'station' ? t('admin.station_director') : t('admin.zone_leader_title')} · {l.starts_on ?? '—'}{l.ends_on ? ` → ${l.ends_on}` : ` ${t('admin.current_suffix')}`}
            </Text>
          </View>
          {!l.ends_on ? (
            <Pressable onPress={() => end.mutateAsync(l.id).catch((e) => setErr(e.message))} accessibilityRole="button" accessibilityLabel={t('common.end')} style={styles.tap}>
              <Text style={[styles.action, { color: theme.danger }]}>{t('common.end')}</Text>
            </Pressable>
          ) : null}
        </GlassCard>
      ))}
    </>
  );
}

/** Only approved (active) officers, every page of each role. */
function OfficerChips({ label, value, onChange }: { label: string; value: number | null; onChange: (id: number) => void }) {
  const { theme } = useTheme();
  const presidents = useAllAdminUsers({ role: 'president', status: 'approved' }).data ?? [];
  const secretaries = useAllAdminUsers({ role: 'executive_secretary', status: 'approved' }).data ?? [];
  const treasurers = useAllAdminUsers({ role: 'executive_treasurer', status: 'approved' }).data ?? [];
  const officers = [...presidents, ...secretaries, ...treasurers].filter((u, i, all) => u.status === 'approved' && all.findIndex((x) => x.id === u.id) === i);
  return (
    <>
      <Text style={[styles.meta, { color: theme.textSoft, marginTop: 8 }]}>{label}</Text>
      <View style={styles.chips}>
        {officers.map((o) => (
          <Pressable key={o.id} onPress={() => onChange(o.id)} style={[styles.chip, { borderColor: theme.glassBorder }, value === o.id && { borderColor: theme.accent, backgroundColor: theme.hover }]} accessibilityRole="button" accessibilityState={{ selected: value === o.id }}>
            <Text style={[styles.chipText, { color: theme.textSoft }, value === o.id && { color: theme.accent }]}>{o.name}</Text>
          </Pressable>
        ))}
      </View>
    </>
  );
}

function AssistantsTab() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { data, isLoading } = useAssistants();
  const [person, setPerson] = useState<PickedUser | null>(null);
  const [perms, setPerms] = useState<string[]>(['reports.view.all', 'reports.export']);
  const grantable = ['reports.view.all', 'reports.export'];
  const [officerId, setOfficerId] = useState<number | null>(null);
  const add = useAdminMutation((b: { user_id: number; officer_user_id: number; permissions: string[] }) => api('admin/assistants', { method: 'POST', body: b }), ['admin-assistants']);
  const revoke = useAdminMutation((id: number) => api(`admin/assistants/${id}`, { method: 'DELETE' }), ['admin-assistants']);
  const [err, setErr] = useState<string | null>(null);


  return (
    <>
      <Text style={[styles.section, { color: theme.text }]}>{t('admin.add_assistant')}</Text>
      <UserPicker label={t('admin.person')} value={person} onChange={setPerson} />
      <OfficerChips label={t('admin.assistant_officer')} value={officerId} onChange={setOfficerId} />
      <View style={styles.chips}>
        {grantable.map((p) => (
          <Pressable key={p} onPress={() => setPerms((cur) => (cur.includes(p) ? cur.filter((x) => x !== p) : [...cur, p]))} style={[styles.chip, { borderColor: theme.glassBorder }, perms.includes(p) && { borderColor: theme.accent, backgroundColor: theme.hover }]} accessibilityRole="button" accessibilityState={{ selected: perms.includes(p) }}>
            <Text style={[styles.chipText, { color: theme.textSoft }, perms.includes(p) && { color: theme.accent }]}>{p}</Text>
          </Pressable>
        ))}
      </View>
      <Text style={[styles.meta, { color: theme.textSoft, marginBottom: 8 }]}>{t('admin.confirmation_hint')}</Text>
      <NeuButton title={t('common.add')} disabled={!person || officerId === null} loading={add.isPending} onPress={() => {
        if (!person || officerId === null) return;
        setErr(null);
        add.mutateAsync({ user_id: person.id, officer_user_id: officerId, permissions: perms })
          .then(() => { setPerson(null); setOfficerId(null); }).catch((e) => setErr(e.message));
      }} />
      {err ? <Text accessibilityRole="alert" style={[styles.meta, { color: theme.danger }]}>{err}</Text> : null}
      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((a) => (
        <GlassCard key={a.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={[styles.name, { color: theme.text }]}>{a.assistant.name}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>{t('admin.via_officer', { name: a.officer.name })} · {a.permissions.join(', ')}</Text>
            {rowState(a) !== 'live' ? <Text style={[styles.meta, { color: theme.warnText }]}>{t(STATE_TEXT[rowState(a)])}</Text> : null}
          </View>
          <Pressable onPress={() => revoke.mutateAsync(a.id).catch((e) => setErr(e.message))} accessibilityRole="button" accessibilityLabel={rowState(a) === 'waiting' ? t('admin.withdraw') : t('common.revoke')} style={styles.tap}>
            <Text style={[styles.action, { color: theme.danger }]}>{rowState(a) === 'waiting' ? t('admin.withdraw') : t('common.revoke')}</Text>
          </Pressable>
        </GlassCard>
      ))}
    </>
  );
}

function DelegationsTab() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const { data, isLoading } = useDelegations();
  const zones = useOrgDirectory().data ?? [];
  const terms = useTerms();
  const today = useConfDate().today();
  const forms = useFormChoices().data ?? [];
  const [delegate, setDelegate] = useState<PickedUser | null>(null);
  const [zoneId, setZoneId] = useState<number | null>(null);
  const [draft, setDraft] = useState(EMPTY_DELEGATION);
  const set = (patch: Partial<typeof EMPTY_DELEGATION>) => setDraft((d) => ({ ...d, ...patch }));
  const create = useAdminMutation((b: DelegationInput) => api('admin/delegations', { method: 'POST', body: b }), ['admin-delegations']);
  const revoke = useAdminMutation((id: number) => api(`admin/delegations/${id}/revoke`, { method: 'POST' }), ['admin-delegations']);
  const [err, setErr] = useState<string | null>(null);

  const body = delegationBody({ ...draft, user_id: delegate?.id ?? null }, today);

  return (
    <>
      <Text style={[styles.section, { color: theme.text }]}>{t('admin.new_delegation')}</Text>
      <UserPicker label={t('admin.delegation_delegate')} value={delegate} onChange={setDelegate} />
      <OfficerChips label={t('admin.delegation_requested_by')} value={draft.requested_by} onChange={(requested_by) => set({ requested_by })} />
      <Combobox
        label={zoneLabel(zones, terms.level('zone'), terms.level('station'))}
        value={zoneId === null ? null : String(zoneId)}
        options={zoneOptions(zones, terms.level('station'))}
        onChange={(v) => { setZoneId(v ? Number(v) : null); set({ district_id: null }); }}
      />
      <Combobox
        label={terms.level('district')}
        disabled={zoneId === null}
        value={draft.district_id === null ? null : String(draft.district_id)}
        options={(zones.find((z) => z.id === zoneId)?.districts ?? []).map((d) => ({ value: String(d.id), label: d.name }))}
        onChange={(v) => set({ district_id: v ? Number(v) : null })}
      />
      <Combobox
        label={t('admin.delegation_form')}
        clearable
        value={draft.form_key}
        options={forms.filter((f) => f.published_version !== null).map((f) => ({ value: f.key, label: `${f.name} (${f.key})` }))}
        onChange={(form_key) => set({ form_key })}
      />
      <DatePicker label={t('admin.delegation_until')} value={draft.expires_on} onChange={(expires_on) => set({ expires_on })} min={firstExpiry(today)} />
      <Text style={[styles.meta, { color: theme.textSoft, marginBottom: 8 }]}>{t('admin.confirmation_hint')}</Text>
      <NeuButton title={t('common.grant')} disabled={!body} loading={create.isPending} onPress={() => {
        if (!body) return;
        setErr(null);
        create.mutateAsync(body)
          .then(() => { setDelegate(null); setZoneId(null); setDraft(EMPTY_DELEGATION); }).catch((e) => setErr(delegationError(e, t)));
      }} />
      {err ? <Text accessibilityRole="alert" style={[styles.meta, { color: theme.danger }]}>{err}</Text> : null}
      <Text style={[styles.section, { color: theme.text }]}>{t('admin.delegations')}</Text>
      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((d) => (
        <GlassCard key={d.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={[styles.name, { color: theme.text }]}>{d.user.name}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {d.form?.key ?? t('admin.all_forms')} · {scopeText(d, zones, t(`common.${d.scope_type}`, d.scope_type))}
              {d.expires_on ? ` · ${t('admin.expires_on', { date: d.expires_on })}` : ''}
              {` · ${t(STATE_TEXT[rowState(d)])}`}
            </Text>
          </View>
          {d.live || rowState(d) === 'waiting' ? (
            <Pressable onPress={() => revoke.mutateAsync(d.id).catch((e) => setErr(e.message))} accessibilityRole="button" accessibilityLabel={d.live ? t('common.revoke') : t('admin.withdraw')} style={styles.tap}>
              <Text style={[styles.action, { color: theme.danger }]}>{d.live ? t('common.revoke') : t('admin.withdraw')}</Text>
            </Pressable>
          ) : null}
        </GlassCard>
      ))}
    </>
  );
}

const styles = StyleSheet.create({
  section: { fontFamily: Fonts.headingSemi, fontSize: FontSize.base, marginTop: 12, marginBottom: 6 },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 8 },
  chip: { minHeight: 44, justifyContent: 'center', borderWidth: 1, borderRadius: Radius.pill, paddingHorizontal: 12, paddingVertical: 6 },
  chipText: { fontFamily: Fonts.bodySemi, fontSize: FontSize.xs },
  row: { marginBottom: 8, flexDirection: 'row', alignItems: 'center', gap: 8 },
  name: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm },
  meta: { fontFamily: Fonts.body, fontSize: FontSize.sm, marginTop: 2 },
  tap: { minHeight: 44, minWidth: 44, justifyContent: 'center', alignItems: 'center' },
  action: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm },
});
