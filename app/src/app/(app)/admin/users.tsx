import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { Colors, FontSize } from '../../../constants/theme';
import { useAdminUser, useAdminUsers, useDepartments, useOrgDirectory, useUserAction } from '../../../features/admin/api';
import { ApiError } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { GlassCard } from '../../../ui/GlassCard';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { EmptyState, ErrorState, OfflineBanner, SkeletonBlock } from '../../../ui/states';

const ROLES = [
  'conference_admin', 'president', 'executive_secretary', 'executive_treasurer',
  'officer_assistant', 'departmental_director', 'zone_leader', 'district_pastor', 'associate_pastor',
];

/** Users admin: list/search/filter, detail with postings history + account actions. */
export default function AdminUsers() {
  const { can } = useAuth();
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState('');
  const { data, isLoading, error, refetch } = useAdminUsers({ search, status: status || undefined });
  const [selected, setSelected] = useState<number | null>(null);
  const [creating, setCreating] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);

  return (
    <Screen>
      <View style={styles.header}>
        <Text style={styles.title}>Users</Text>
        {can('users.update') ? <NeuButton title="New account" onPress={() => setCreating(true)} /> : null}
      </View>
      <TextInput value={search} onChangeText={setSearch} placeholder="Search name / email / phone" placeholderTextColor={Colors.inkSoft} style={styles.input} />
      <SegmentedControl
        options={[{ value: '', label: 'All' }, { value: 'approved', label: 'Active' }, { value: 'pending', label: 'Pending' }, { value: 'deactivated', label: 'Retired' }]}
        value={status}
        onChange={setStatus}
      />
      <View style={{ height: 10 }} />

      {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : null}
      {isLoading ? <SkeletonBlock lines={5} /> : null}
      {error && !(error instanceof ApiError && error.status === 0) ? <ErrorState message={error.message} onRetry={() => void refetch()} /> : null}
      {!isLoading && !error && (data?.data ?? []).length === 0 ? <EmptyState title="No users match" /> : null}
      {notice ? <Text style={styles.notice}>{notice}</Text> : null}

      {(data?.data ?? []).map((u) => (
        <Pressable key={u.id} onPress={() => setSelected(u.id)} accessibilityRole="button">
          <GlassCard style={styles.row}>
            <View style={{ flex: 1 }}>
              <Text style={styles.name}>{u.name}</Text>
              <Text style={styles.meta}>{u.roles.join(', ') || '—'}{u.district ? ` · ${u.district}` : ''}</Text>
            </View>
            <Text style={[styles.state, u.status !== 'approved' && styles.inactive]}>{u.status}</Text>
          </GlassCard>
        </Pressable>
      ))}

      <UserDetail id={selected} onClose={() => setSelected(null)} onNotice={setNotice} />
      <CreateAccount visible={creating} onClose={() => setCreating(false)} onCreated={(pw) => { setCreating(false); setNotice(`Account created — temporary password: ${pw}`); }} />
    </Screen>
  );
}

function UserDetail({ id, onClose, onNotice }: { id: number | null; onClose: () => void; onNotice: (m: string) => void }) {
  const { can } = useAuth();
  const { data: user } = useAdminUser(id);
  const zones = useOrgDirectory().data ?? [];
  const actions = useUserAction();
  const [districtId, setDistrictId] = useState<number | undefined>();
  const [position, setPosition] = useState('district_pastor');
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [err, setErr] = useState<string | null>(null);
  const [editing, setEditing] = useState(false);

  const districts = zones.flatMap((z) => z.districts);
  const run = (p: Promise<unknown>, msg: string) => {
    setErr(null);
    p.then(() => onNotice(msg)).catch((e) => setErr(e instanceof Error ? e.message : 'Failed'));
  };

  return (
    <Modal visible={id !== null} title={user?.name ?? 'User'} onClose={onClose}>
      {user ? (
        <>
          <Text style={styles.meta}>{user.email}{user.phone ? ` · ${user.phone}` : ''}</Text>
          <Text style={styles.meta}>Roles: {user.roles.join(', ') || '—'}</Text>
          {user.departments?.length ? <Text style={styles.meta}>Departments: {user.departments.map((d) => d.name).join(', ')}</Text> : null}
          <Text style={styles.section}>Postings</Text>
          {(user.postings ?? []).map((p) => (
            <Text key={p.id} style={styles.meta}>
              {p.district ?? '—'} · {p.position} · {p.status} {p.starts_on ? `(${p.starts_on}${p.ends_on ? ` → ${p.ends_on}` : ''})` : ''}
            </Text>
          ))}
          {editing ? (
            <>
              <TextInput value={name} onChangeText={setName} placeholder="Name" placeholderTextColor={Colors.inkSoft} style={styles.input} />
              <TextInput value={email} onChangeText={setEmail} placeholder="Email" placeholderTextColor={Colors.inkSoft} style={styles.input} autoCapitalize="none" />
              <NeuButton title="Save details" onPress={() => run(actions.update.mutateAsync({ id: user.id, name, email }), 'Saved.')} />
            </>
          ) : null}
          {can('users.update') ? (
            <>
              <Text style={styles.section}>Change posting</Text>
              <SegmentedControl
                options={[{ value: 'district_pastor', label: 'District pastor' }, { value: 'associate_pastor', label: 'Associate' }]}
                value={position}
                onChange={setPosition}
              />
              <View style={{ height: 8 }} />
              <View style={styles.pickRow}>
                {districts.slice(0, 40).map((d) => (
                  <Pressable key={d.id} onPress={() => setDistrictId(d.id)} style={[styles.chip, districtId === d.id && styles.chipOn]} accessibilityRole="button">
                    <Text style={[styles.chipText, districtId === d.id && styles.chipTextOn]}>{d.name}</Text>
                  </Pressable>
                ))}
              </View>
              <View style={styles.btnRow}>
                <NeuButton title="Move posting" disabled={!districtId} onPress={() => run(actions.posting.mutateAsync({ id: user.id, district_id: districtId!, position }), 'Posting moved.')} />
                <NeuButton title="Edit details" onPress={() => { setEditing(true); setName(user.name); setEmail(user.email); }} />
              </View>
              <View style={styles.btnRow}>
                {user.status === 'approved'
                  ? <NeuButton title="Deactivate (retire)" onPress={() => run(actions.act.mutateAsync({ id: user.id, action: 'deactivate' }), 'Deactivated; tokens revoked.')} />
                  : <NeuButton title="Reactivate" onPress={() => run(actions.act.mutateAsync({ id: user.id, action: 'reactivate' }), 'Reactivated.')} />}
              </View>
            </>
          ) : null}
          {can('users.reset_password') ? (
            <View style={styles.btnRow}>
              <NeuButton title="Reset password" onPress={() =>
                run(actions.resetPassword.mutateAsync(user.id).then((r) => onNotice(`Temporary password for ${user.name}: ${r.temporary_password}`) as unknown as void), '')} />
            </View>
          ) : null}
          {err ? <Text style={styles.error}>{err}</Text> : null}
        </>
      ) : (
        <SkeletonBlock lines={4} />
      )}
    </Modal>
  );
}

function CreateAccount({ visible, onClose, onCreated }: { visible: boolean; onClose: () => void; onCreated: (pw: string) => void }) {
  const actions = useUserAction();
  const zones = useOrgDirectory().data ?? [];
  const { data: departments } = useDepartments();
  const [form, setForm] = useState({ name: '', email: '', phone: '', role: 'departmental_director', department_id: 0, district_id: 0, zone_id: 0, position: 'district_pastor' });
  const [err, setErr] = useState<string | null>(null);
  const set = (k: string, v: string | number) => setForm((f) => ({ ...f, [k]: v }));
  const districts = zones.flatMap((z) => z.districts);

  const submit = () => {
    setErr(null);
    actions.create.mutateAsync({
      name: form.name, email: form.email, phone: form.phone || null, role: form.role,
      department_id: form.department_id || undefined,
      district_id: form.district_id || undefined,
      zone_id: form.zone_id || undefined,
      position: form.position,
    }).then((r) => onCreated(r.temporary_password)).catch((e) => setErr(e.message));
  };

  return (
    <Modal visible={visible} title="Create account" onClose={onClose}>
      <TextInput value={form.name} onChangeText={(v) => set('name', v)} placeholder="Full name" placeholderTextColor={Colors.inkSoft} style={styles.input} />
      <TextInput value={form.email} onChangeText={(v) => set('email', v)} placeholder="Email" placeholderTextColor={Colors.inkSoft} style={styles.input} autoCapitalize="none" />
      <TextInput value={form.phone} onChangeText={(v) => set('phone', v)} placeholder="Phone" placeholderTextColor={Colors.inkSoft} style={styles.input} />
      <Text style={styles.section}>Role</Text>
      <View style={styles.pickRow}>
        {ROLES.map((r) => (
          <Pressable key={r} onPress={() => set('role', r)} style={[styles.chip, form.role === r && styles.chipOn]} accessibilityRole="button">
            <Text style={[styles.chipText, form.role === r && styles.chipTextOn]}>{r.replace(/_/g, ' ')}</Text>
          </Pressable>
        ))}
      </View>
      {form.role === 'departmental_director' ? (
        <>
          <Text style={styles.section}>Department</Text>
          <View style={styles.pickRow}>
            {(departments ?? []).map((d) => (
              <Pressable key={d.id} onPress={() => set('department_id', d.id)} style={[styles.chip, form.department_id === d.id && styles.chipOn]} accessibilityRole="button">
                <Text style={[styles.chipText, form.department_id === d.id && styles.chipTextOn]}>{d.name}</Text>
              </Pressable>
            ))}
          </View>
        </>
      ) : null}
      {['district_pastor', 'associate_pastor'].includes(form.role) ? (
        <>
          <Text style={styles.section}>District</Text>
          <View style={styles.pickRow}>
            {districts.map((d) => (
              <Pressable key={d.id} onPress={() => set('district_id', d.id)} style={[styles.chip, form.district_id === d.id && styles.chipOn]} accessibilityRole="button">
                <Text style={[styles.chipText, form.district_id === d.id && styles.chipTextOn]}>{d.name}</Text>
              </Pressable>
            ))}
          </View>
        </>
      ) : null}
      {form.role === 'zone_leader' ? (
        <>
          <Text style={styles.section}>Zone</Text>
          <View style={styles.pickRow}>
            {zones.map((z) => (
              <Pressable key={z.id} onPress={() => set('zone_id', z.id)} style={[styles.chip, form.zone_id === z.id && styles.chipOn]} accessibilityRole="button">
                <Text style={[styles.chipText, form.zone_id === z.id && styles.chipTextOn]}>{z.name}</Text>
              </Pressable>
            ))}
          </View>
        </>
      ) : null}
      {err ? <Text style={styles.error}>{err}</Text> : null}
      <View style={{ height: 12 }} />
      <NeuButton title={actions.create.isPending ? 'Creating…' : 'Create'} disabled={!form.name || !form.email || actions.create.isPending} onPress={submit} />
    </Modal>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 10 },
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy },
  input: {
    borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 12, paddingHorizontal: 12,
    paddingVertical: 10, color: Colors.ink, marginBottom: 8, backgroundColor: 'rgba(255,255,255,0.7)',
  },
  row: { flexDirection: 'row', alignItems: 'center', marginBottom: 8 },
  name: { fontWeight: '700', color: Colors.navy },
  meta: { color: Colors.inkSoft, fontSize: FontSize.sm, marginTop: 2 },
  state: { color: Colors.teal, fontWeight: '700', fontSize: FontSize.sm },
  inactive: { color: Colors.danger },
  section: { fontWeight: '800', color: Colors.navy, marginTop: 14, marginBottom: 6 },
  pickRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  chip: { borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 999, paddingHorizontal: 10, paddingVertical: 6, minHeight: 32 },
  chipOn: { backgroundColor: Colors.navy },
  chipText: { color: Colors.inkSoft, fontSize: FontSize.xs, fontWeight: '600' },
  chipTextOn: { color: Colors.white },
  btnRow: { flexDirection: 'row', gap: 10, marginTop: 12 },
  error: { color: Colors.danger, marginTop: 8 },
  notice: { color: Colors.teal, fontWeight: '700', marginBottom: 8 },
});
