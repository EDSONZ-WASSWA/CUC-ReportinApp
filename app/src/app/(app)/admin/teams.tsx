import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { Colors, FontSize } from '../../../constants/theme';
import {
  useAdminMutation, useAssistants, useDelegations, useDepartmentMembers, useDepartments,
  useOrgDirectory, useZoneLeaders,
} from '../../../features/admin/api';
import { api } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { GlassCard } from '../../../ui/GlassCard';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { SkeletonBlock } from '../../../ui/states';

const TABS = [
  { value: 'departments', label: 'Departments' },
  { value: 'zones', label: 'Zone leaders' },
  { value: 'assistants', label: 'Assistants' },
  { value: 'delegations', label: 'Delegations' },
];

export default function AdminTeams() {
  const { can } = useAuth();
  const tabs = TABS.filter((t) =>
    t.value === 'departments' ? can('departments.create')
      : t.value === 'delegations' ? can('delegations.manage')
        : can('users.update'));
  const [tab, setTab] = useState(tabs[0]?.value ?? 'departments');

  return (
    <Screen>
      <Text style={styles.title}>Teams</Text>
      <SegmentedControl options={tabs} value={tab} onChange={setTab} />
      <View style={{ height: 12 }} />
      {tab === 'departments' ? <DepartmentsTab /> : null}
      {tab === 'zones' ? <ZoneLeadersTab /> : null}
      {tab === 'assistants' ? <AssistantsTab /> : null}
      {tab === 'delegations' ? <DelegationsTab /> : null}
    </Screen>
  );
}

function DepartmentsTab() {
  const { data, isLoading } = useDepartments();
  const [membersOf, setMembersOf] = useState<number | null>(null);
  const { data: members } = useDepartmentMembers(membersOf);
  const [key, setKey] = useState('');
  const [name, setName] = useState('');
  const [userId, setUserId] = useState('');
  const create = useAdminMutation((b: { key: string; name: string }) => api('admin/departments', { method: 'POST', body: b }), ['admin-departments']);
  const addMember = useAdminMutation((b: { id: number; user_id: number }) => api(`admin/departments/${b.id}/members`, { method: 'POST', body: { user_id: b.user_id } }), ['admin-dept-members']);
  const removeMember = useAdminMutation((b: { id: number; user_id: number }) => api(`admin/departments/${b.id}/members/${b.user_id}`, { method: 'DELETE' }), ['admin-dept-members']);
  const [err, setErr] = useState<string | null>(null);

  return (
    <>
      <View style={styles.inline}>
        <TextInput value={key} onChangeText={setKey} placeholder="key" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1 }]} autoCapitalize="none" />
        <TextInput value={name} onChangeText={setName} placeholder="Name" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 2 }]} />
        <NeuButton title="Add" onPress={() => { setErr(null); create.mutateAsync({ key, name }).then(() => { setKey(''); setName(''); }).catch((e) => setErr(e.message)); }} />
      </View>
      {err ? <Text style={styles.error}>{err}</Text> : null}
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {(data ?? []).map((d) => (
        <Pressable key={d.id} onPress={() => setMembersOf(d.id)} accessibilityRole="button">
          <GlassCard style={styles.row}>
            <Text style={styles.name}>{d.name}</Text>
            <Text style={styles.meta}>{d.key} · {d.members} member{d.members === 1 ? '' : 's'}</Text>
          </GlassCard>
        </Pressable>
      ))}
      <Modal visible={membersOf !== null} title="Members" onClose={() => setMembersOf(null)}>
        <View style={styles.inline}>
          <TextInput value={userId} onChangeText={setUserId} placeholder="User id" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1 }]} keyboardType="number-pad" />
          <NeuButton title="Add member" onPress={() => membersOf && userId && addMember.mutateAsync({ id: membersOf, user_id: Number(userId) }).then(() => setUserId('')).catch((e) => setErr(e.message))} />
        </View>
        {(members ?? []).map((m) => (
          <View key={m.id} style={styles.memberRow}>
            <Text style={styles.name}>{m.name}</Text>
            <Pressable onPress={() => membersOf && removeMember.mutateAsync({ id: membersOf, user_id: m.user_id })} accessibilityRole="button">
              <Text style={styles.error}>Remove</Text>
            </Pressable>
          </View>
        ))}
      </Modal>
    </>
  );
}

function ZoneLeadersTab() {
  const { data, isLoading } = useZoneLeaders();
  const zones = useOrgDirectory().data ?? [];
  const [zoneId, setZoneId] = useState(0);
  const [userId, setUserId] = useState('');
  const assign = useAdminMutation((b: { zone_id: number; user_id: number }) => api('admin/zone-leaders', { method: 'POST', body: b }), ['admin-zone-leaders']);
  const end = useAdminMutation((id: number) => api(`admin/zone-leaders/${id}/end`, { method: 'POST' }), ['admin-zone-leaders']);
  const [err, setErr] = useState<string | null>(null);

  return (
    <>
      <Text style={styles.section}>Assign a zone leader</Text>
      <View style={styles.chips}>
        {zones.map((z) => (
          <Pressable key={z.id} onPress={() => setZoneId(z.id)} style={[styles.chip, zoneId === z.id && styles.chipOn]} accessibilityRole="button">
            <Text style={[styles.chipText, zoneId === z.id && styles.chipTextOn]}>{z.name}</Text>
          </Pressable>
        ))}
      </View>
      <View style={styles.inline}>
        <TextInput value={userId} onChangeText={setUserId} placeholder="User id" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1 }]} keyboardType="number-pad" />
        <NeuButton title="Assign" disabled={!zoneId || !userId} onPress={() => { setErr(null); assign.mutateAsync({ zone_id: zoneId, user_id: Number(userId) }).then(() => setUserId('')).catch((e) => setErr(e.message)); }} />
      </View>
      {err ? <Text style={styles.error}>{err}</Text> : null}
      <Text style={styles.section}>Current & past leaders</Text>
      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((l) => (
        <GlassCard key={l.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={styles.name}>{l.user.name}</Text>
            <Text style={styles.meta}>{l.zone.name} · {l.starts_on ?? '—'}{l.ends_on ? ` → ${l.ends_on}` : ' (current)'}</Text>
          </View>
          {!l.ends_on ? (
            <Pressable onPress={() => end.mutateAsync(l.id).catch((e) => setErr(e.message))} accessibilityRole="button">
              <Text style={styles.error}>End</Text>
            </Pressable>
          ) : null}
        </GlassCard>
      ))}
    </>
  );
}

function AssistantsTab() {
  const { data, isLoading } = useAssistants();
  const [userId, setUserId] = useState('');
  const [perms, setPerms] = useState<string[]>(['reports.view.all', 'reports.export']);
  const grantable = ['reports.view.all', 'reports.export'];
  const add = useAdminMutation((b: { user_id: number; permissions: string[] }) => api('admin/assistants', { method: 'POST', body: b }), ['admin-assistants']);
  const revoke = useAdminMutation((id: number) => api(`admin/assistants/${id}`, { method: 'DELETE' }), ['admin-assistants']);
  const [err, setErr] = useState<string | null>(null);

  return (
    <>
      <Text style={styles.section}>Add an officer assistant</Text>
      <View style={styles.inline}>
        <TextInput value={userId} onChangeText={setUserId} placeholder="User id" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1 }]} keyboardType="number-pad" />
        <NeuButton title="Add" disabled={!userId} onPress={() => { setErr(null); add.mutateAsync({ user_id: Number(userId), permissions: perms }).then(() => setUserId('')).catch((e) => setErr(e.message)); }} />
      </View>
      <View style={styles.chips}>
        {grantable.map((p) => (
          <Pressable key={p} onPress={() => setPerms((cur) => (cur.includes(p) ? cur.filter((x) => x !== p) : [...cur, p]))} style={[styles.chip, perms.includes(p) && styles.chipOn]} accessibilityRole="button">
            <Text style={[styles.chipText, perms.includes(p) && styles.chipTextOn]}>{p}</Text>
          </Pressable>
        ))}
      </View>
      {err ? <Text style={styles.error}>{err}</Text> : null}
      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((a) => (
        <GlassCard key={a.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={styles.name}>{a.assistant.name}</Text>
            <Text style={styles.meta}>via {a.officer.name} · {a.permissions.join(', ')}</Text>
          </View>
          <Pressable onPress={() => revoke.mutateAsync(a.id).catch((e) => setErr(e.message))} accessibilityRole="button">
            <Text style={styles.error}>Revoke</Text>
          </Pressable>
        </GlassCard>
      ))}
    </>
  );
}

function DelegationsTab() {
  const { data, isLoading } = useDelegations();
  const zones = useOrgDirectory().data ?? [];
  const districts = zones.flatMap((z) => z.districts);
  const [userId, setUserId] = useState('');
  const [scopeType, setScopeType] = useState('district');
  const [scopeId, setScopeId] = useState(0);
  const [expires, setExpires] = useState('');
  const [formKey, setFormKey] = useState('');
  const create = useAdminMutation((b: Record<string, unknown>) => api('admin/delegations', { method: 'POST', body: b }), ['admin-delegations']);
  const revoke = useAdminMutation((id: number) => api(`admin/delegations/${id}/revoke`, { method: 'POST' }), ['admin-delegations']);
  const [err, setErr] = useState<string | null>(null);

  const scopeOptions = scopeType === 'zone' ? zones.map((z) => ({ id: z.id, name: z.name })) : districts;
  return (
    <>
      <Text style={styles.section}>New delegation</Text>
      <TextInput value={userId} onChangeText={setUserId} placeholder="User id" placeholderTextColor={Colors.inkSoft} style={styles.input} keyboardType="number-pad" />
      <SegmentedControl options={[{ value: 'district', label: 'District' }, { value: 'zone', label: 'Zone' }, { value: 'conference', label: 'Conference' }]} value={scopeType} onChange={(v) => { setScopeType(v); setScopeId(0); }} />
      {scopeType !== 'conference' ? (
        <View style={[styles.chips, { marginTop: 8 }]}>
          {scopeOptions.map((o) => (
            <Pressable key={o.id} onPress={() => setScopeId(o.id)} style={[styles.chip, scopeId === o.id && styles.chipOn]} accessibilityRole="button">
              <Text style={[styles.chipText, scopeId === o.id && styles.chipTextOn]}>{o.name}</Text>
            </Pressable>
          ))}
        </View>
      ) : null}
      <TextInput value={formKey} onChangeText={setFormKey} placeholder="Form key (blank = all forms)" placeholderTextColor={Colors.inkSoft} style={[styles.input, { marginTop: 8 }]} autoCapitalize="none" />
      <TextInput value={expires} onChangeText={setExpires} placeholder="Expires on (YYYY-MM-DD, optional)" placeholderTextColor={Colors.inkSoft} style={styles.input} />
      <NeuButton title="Grant" disabled={!userId || (scopeType !== 'conference' && !scopeId)} onPress={() => {
        setErr(null);
        create.mutateAsync({ user_id: Number(userId), scope_type: scopeType, scope_id: scopeId || undefined, form_key: formKey || undefined, expires_on: expires || undefined })
          .then(() => { setUserId(''); setFormKey(''); setExpires(''); }).catch((e) => setErr(e.message));
      }} />
      {err ? <Text style={styles.error}>{err}</Text> : null}
      <Text style={styles.section}>Delegations</Text>
      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((d) => (
        <GlassCard key={d.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={styles.name}>{d.user.name}</Text>
            <Text style={styles.meta}>
              {d.form?.key ?? 'all forms'} · {d.scope_type}{d.scope_id ? ` #${d.scope_id}` : ''}
              {d.expires_on ? ` · expires ${d.expires_on}` : ''}{d.revoked ? ' · revoked' : d.live ? ' · live' : ' · expired'}
            </Text>
          </View>
          {d.live ? (
            <Pressable onPress={() => revoke.mutateAsync(d.id).catch((e) => setErr(e.message))} accessibilityRole="button">
              <Text style={styles.error}>Revoke</Text>
            </Pressable>
          ) : null}
        </GlassCard>
      ))}
    </>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginBottom: 10 },
  section: { fontWeight: '800', color: Colors.navy, marginTop: 12, marginBottom: 6 },
  inline: { flexDirection: 'row', gap: 8, alignItems: 'center', marginBottom: 8 },
  input: {
    borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 12, paddingHorizontal: 12,
    paddingVertical: 10, color: Colors.ink, backgroundColor: 'rgba(255,255,255,0.7)',
  },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 8 },
  chip: { borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 999, paddingHorizontal: 10, paddingVertical: 6, minHeight: 32 },
  chipOn: { backgroundColor: Colors.navy },
  chipText: { color: Colors.inkSoft, fontSize: FontSize.xs, fontWeight: '600' },
  chipTextOn: { color: Colors.white },
  row: { marginBottom: 8, flexDirection: 'row', alignItems: 'center' },
  memberRow: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 8 },
  name: { fontWeight: '700', color: Colors.navy },
  meta: { color: Colors.inkSoft, fontSize: FontSize.sm, marginTop: 2 },
  error: { color: Colors.danger },
});
