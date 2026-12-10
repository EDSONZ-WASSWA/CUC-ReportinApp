import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { Colors, FontSize, Radius } from '../../constants/theme';
import { useOrgDirectory } from '../../features/admin/api';
import { useChurches, useSaveChurch, type Church } from '../../features/churches/api';
import { ApiError } from '../../lib/api';
import { useAuth } from '../../lib/auth';
import { GlassCard } from '../../ui/GlassCard';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { Screen } from '../../ui/Screen';
import { SegmentedControl } from '../../ui/SegmentedControl';
import { EmptyState, ErrorState, OfflineBanner, SkeletonBlock } from '../../ui/states';

/** Church register — list/add/edit for the user's district (officers pick a district). */
export default function ChurchesScreen() {
  const { can, user } = useAuth();
  const canPickDistrict = can('users.update');
  const [districtId, setDistrictId] = useState<number | undefined>(undefined);
  const { data, isLoading, error, refetch } = useChurches(districtId);
  const save = useSaveChurch();

  const [editing, setEditing] = useState<Church | 'new' | null>(null);
  const [name, setName] = useState('');
  const [type, setType] = useState('organised');
  const [active, setActive] = useState(true);
  const [formError, setFormError] = useState<string | null>(null);

  const openEditor = (church: Church | 'new') => {
    setEditing(church);
    setName(church === 'new' ? '' : church.name);
    setType(church === 'new' ? 'organised' : church.type);
    setActive(church === 'new' ? true : church.active);
    setFormError(null);
  };

  const submit = () => {
    setFormError(null);
    save.mutate(
      {
        id: editing === 'new' ? undefined : (editing as Church).id,
        district_id: canPickDistrict ? districtId : undefined,
        name,
        type,
        active,
      },
      {
        onSuccess: () => setEditing(null),
        onError: (e) => setFormError(e.message),
      },
    );
  };

  return (
    <Screen>
      <View style={styles.header}>
        <Text style={styles.title}>Church register</Text>
        <NeuButton title="Add church" onPress={() => openEditor('new')} />
      </View>
      {canPickDistrict ? (
        <DistrictPicker districtId={districtId} onChange={setDistrictId} />
      ) : (
        <Text style={styles.hint}>{user?.postings?.[0]?.district.name ?? ''}</Text>
      )}

      {error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : null}
      {isLoading ? <SkeletonBlock lines={4} /> : null}
      {error && !(error instanceof ApiError && error.status === 0) ? (
        <ErrorState message={error.message} onRetry={() => void refetch()} />
      ) : null}
      {!isLoading && !error && (data ?? []).length === 0 ? (
        <EmptyState title="No churches yet" hint="Add the congregations of your district so per-church report sections can fill in." />
      ) : null}

      {(data ?? []).map((c) => (
        <Pressable key={c.id} onPress={() => openEditor(c)} accessibilityRole="button">
          <GlassCard style={styles.row}>
            <View style={{ flex: 1 }}>
              <Text style={styles.name}>{c.name}</Text>
              <Text style={styles.meta}>{c.type}{c.district ? ` · ${c.district}` : ''}</Text>
            </View>
            <Text style={[styles.state, !c.active && styles.inactive]}>{c.active ? 'Active' : 'Inactive'}</Text>
          </GlassCard>
        </Pressable>
      ))}

      <Modal visible={editing !== null} title={editing === 'new' ? 'Add church' : 'Edit church'} onClose={() => setEditing(null)}>
        <TextInput
          value={name}
          onChangeText={setName}
          placeholder="Church name"
          placeholderTextColor={Colors.inkSoft}
          style={styles.input}
        />
        <SegmentedControl
          options={[
            { value: 'organised', label: 'Organised' },
            { value: 'company', label: 'Company' },
            { value: 'branch', label: 'Branch' },
          ]}
          value={type}
          onChange={setType}
        />
        <View style={{ height: 10 }} />
        <SegmentedControl
          options={[
            { value: 'yes', label: 'Active' },
            { value: 'no', label: 'Inactive' },
          ]}
          value={active ? 'yes' : 'no'}
          onChange={(v) => setActive(v === 'yes')}
        />
        {formError ? <Text style={styles.formError}>{formError}</Text> : null}
        <View style={{ height: 14 }} />
        <NeuButton title={save.isPending ? 'Saving…' : 'Save'} disabled={name.trim() === '' || save.isPending} onPress={submit} />
      </Modal>
    </Screen>
  );
}

/** Zone → district picker for officers correcting another district's register. */
function DistrictPicker({ districtId, onChange }: { districtId: number | undefined; onChange: (id: number | undefined) => void }) {
  const zones = useOrgDirectory().data ?? [];
  const [zoneId, setZoneId] = useState<number | undefined>(undefined);
  const districts = zones.find((z) => z.id === zoneId)?.districts ?? [];

  return (
    <View style={{ marginBottom: 10 }}>
      <View style={styles.pickRow}>
        {zones.map((z) => (
          <Pressable key={z.id} onPress={() => { setZoneId(z.id); onChange(undefined); }} style={[styles.chip, zoneId === z.id && styles.chipOn]} accessibilityRole="button">
            <Text style={[styles.chipText, zoneId === z.id && styles.chipTextOn]}>{z.name}</Text>
          </Pressable>
        ))}
      </View>
      {zoneId ? (
        <View style={[styles.pickRow, { marginTop: 6 }]}>
          {districts.map((d) => (
            <Pressable key={d.id} onPress={() => onChange(d.id)} style={[styles.chip, districtId === d.id && styles.chipOn]} accessibilityRole="button">
              <Text style={[styles.chipText, districtId === d.id && styles.chipTextOn]}>{d.name}</Text>
            </Pressable>
          ))}
        </View>
      ) : null}
      {!districtId ? <Text style={styles.hint}>Pick a zone then a district (blank = your district).</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  pickRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  chip: { borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 999, paddingHorizontal: 10, paddingVertical: 6, minHeight: 32 },
  chipOn: { backgroundColor: Colors.navy },
  chipText: { color: Colors.inkSoft, fontSize: FontSize.xs, fontWeight: '600' },
  chipTextOn: { color: Colors.white },
  header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 10 },
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy },
  hint: { fontSize: FontSize.sm, color: Colors.inkSoft, marginBottom: 12 },
  districtInput: {
    minHeight: 44, borderRadius: Radius.control, borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)',
    backgroundColor: Colors.neuBase, paddingHorizontal: 12, fontSize: FontSize.sm, color: Colors.ink, marginBottom: 12,
  },
  row: { flexDirection: 'row', alignItems: 'center', marginBottom: 10, padding: 14 },
  name: { fontWeight: '700', color: Colors.ink, fontSize: FontSize.base },
  meta: { fontSize: FontSize.xs, color: Colors.inkSoft, marginTop: 2 },
  state: { fontSize: FontSize.xs, fontWeight: '700', color: Colors.success },
  inactive: { color: Colors.inkSoft },
  input: {
    minHeight: 44, borderRadius: Radius.control, borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)',
    backgroundColor: Colors.neuBase, paddingHorizontal: 12, fontSize: FontSize.sm, color: Colors.ink, marginBottom: 10,
  },
  formError: { color: Colors.danger, fontSize: FontSize.sm, marginTop: 8 },
});
