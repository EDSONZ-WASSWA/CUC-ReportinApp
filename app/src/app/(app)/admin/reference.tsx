import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { Colors, FontSize } from '../../../constants/theme';
import { useAdminMutation, useCurrencies, useSettings, useTargets } from '../../../features/admin/api';
import { pickFileWeb, postFile } from '../../../features/admin/upload';
import { api } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { GlassCard } from '../../../ui/GlassCard';
import { NeuButton } from '../../../ui/NeuButton';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { SkeletonBlock } from '../../../ui/states';

const TABS = [
  { value: 'settings', label: 'Settings' },
  { value: 'currencies', label: 'Currencies' },
  { value: 'targets', label: 'Targets' },
];

export default function AdminReference() {
  const { can } = useAuth();
  const tabs = TABS.filter((t) =>
    t.value === 'settings' ? can('settings.manage') : t.value === 'currencies' ? can('currencies.manage') : can('targets.manage'));
  const [tab, setTab] = useState(tabs[0]?.value ?? 'settings');

  return (
    <Screen>
      <Text style={styles.title}>Reference data</Text>
      <SegmentedControl options={tabs} value={tab} onChange={setTab} />
      <View style={{ height: 12 }} />
      {tab === 'settings' ? <SettingsTab /> : null}
      {tab === 'currencies' ? <CurrenciesTab /> : null}
      {tab === 'targets' ? <TargetsTab /> : null}
    </Screen>
  );
}

function SettingsTab() {
  const { data, refetch } = useSettings();
  const [name, setName] = useState<string | null>(null);
  const [offset, setOffset] = useState<string | null>(null);
  const save = useAdminMutation((b: Record<string, unknown>) => api('admin/settings', { method: 'PUT', body: b }), ['admin-settings']);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);

  if (!data) return <SkeletonBlock lines={4} />;
  return (
    <GlassCard style={styles.card}>
      <Text style={styles.section}>Conference</Text>
      <TextInput value={name ?? data.name} onChangeText={setName} placeholder="Conference name" placeholderTextColor={Colors.inkSoft} style={styles.input} />
      <TextInput value={offset ?? String(data.due_offset_days)} onChangeText={setOffset} placeholder="Due-date offset in days (applies to periods not yet generated)" placeholderTextColor={Colors.inkSoft} style={styles.input} keyboardType="number-pad" />
      <Text style={styles.meta}>Language: {data.default_language} · Currency: {data.default_currency}</Text>
      <View style={styles.btnRow}>
        <NeuButton title="Save" onPress={() => {
          setErr(null);
          save.mutateAsync({ name: name ?? data.name, due_offset_days: Number(offset ?? data.due_offset_days) })
            .then(() => setMsg('Saved.')).catch((e) => setErr(e.message));
        }} />
        <NeuButton title="Upload logo (png/svg ≤1MB)" onPress={async () => {
          const file = await pickFileWeb('.png,.svg');
          if (!file) return;
          postFile<{ logo_url: string }>('admin/settings/logo', 'logo', file)
            .then(() => { setMsg('Logo updated.'); void refetch(); })
            .catch((e) => setErr(e.message));
        }} />
      </View>
      {msg ? <Text style={styles.ok}>{msg}</Text> : null}
      {err ? <Text style={styles.error}>{err}</Text> : null}
    </GlassCard>
  );
}

function CurrenciesTab() {
  const { data, isLoading } = useCurrencies();
  const [form, setForm] = useState({ code: '', name: '', symbol: '', decimals: '0' });
  const create = useAdminMutation((b: Record<string, unknown>) => api('admin/currencies', { method: 'POST', body: b }), ['admin-currencies']);
  const update = useAdminMutation((b: { id: number } & Record<string, unknown>) => api(`admin/currencies/${b.id}`, { method: 'PUT', body: b }), ['admin-currencies']);
  const [err, setErr] = useState<string | null>(null);
  const set = (k: string, v: string) => setForm((f) => ({ ...f, [k]: v }));

  return (
    <>
      <View style={styles.inline}>
        <TextInput value={form.code} onChangeText={(v) => set('code', v)} placeholder="Code" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1 }]} autoCapitalize="characters" />
        <TextInput value={form.name} onChangeText={(v) => set('name', v)} placeholder="Name" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 2 }]} />
        <TextInput value={form.symbol} onChangeText={(v) => set('symbol', v)} placeholder="Symbol" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1 }]} />
        <NeuButton title="Add" onPress={() => {
          setErr(null);
          create.mutateAsync({ code: form.code.toUpperCase(), name: form.name, symbol: form.symbol, decimals: Number(form.decimals) })
            .then(() => setForm({ code: '', name: '', symbol: '', decimals: '0' })).catch((e) => setErr(e.message));
        }} />
      </View>
      {err ? <Text style={styles.error}>{err}</Text> : null}
      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((c) => (
        <GlassCard key={c.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={styles.name}>{c.code} — {c.name}</Text>
            <Text style={styles.meta}>{c.symbol}{c.is_default ? ' · default' : ''}{!c.active ? ' · inactive' : ''}</Text>
          </View>
          {!c.is_default ? (
            <View style={styles.btnRow}>
              <Pressable onPress={() => update.mutateAsync({ id: c.id, is_default: true }).catch((e) => setErr(e.message))} accessibilityRole="button"><Text style={styles.link}>Make default</Text></Pressable>
              <Pressable onPress={() => update.mutateAsync({ id: c.id, active: false }).catch((e) => setErr(e.message))} accessibilityRole="button"><Text style={styles.error}>Deactivate</Text></Pressable>
            </View>
          ) : null}
        </GlassCard>
      ))}
    </>
  );
}

function TargetsTab() {
  const { data, isLoading } = useTargets();
  const [form, setForm] = useState({ form_key: 'church_tithe_q', field_key: '', scope_type: 'conference', year: String(new Date().getFullYear()), quarter: '', value: '' });
  const create = useAdminMutation((b: Record<string, unknown>) => api('admin/targets', { method: 'POST', body: b }), ['admin-targets']);
  const remove = useAdminMutation((id: number) => api(`admin/targets/${id}`, { method: 'DELETE' }), ['admin-targets']);
  const [err, setErr] = useState<string | null>(null);
  const set = (k: string, v: string) => setForm((f) => ({ ...f, [k]: v }));

  return (
    <>
      <View style={styles.inline}>
        <TextInput value={form.form_key} onChangeText={(v) => set('form_key', v)} placeholder="form_key" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1.4 }]} autoCapitalize="none" />
        <TextInput value={form.field_key} onChangeText={(v) => set('field_key', v)} placeholder="field_key" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1.4 }]} autoCapitalize="none" />
      </View>
      <View style={styles.inline}>
        <SegmentedControl options={[{ value: 'conference', label: 'Conference' }, { value: 'zone', label: 'Zone' }, { value: 'district', label: 'District' }]} value={form.scope_type} onChange={(v) => set('scope_type', v)} />
      </View>
      <View style={styles.inline}>
        <TextInput value={form.year} onChangeText={(v) => set('year', v)} placeholder="Year" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1 }]} keyboardType="number-pad" />
        <TextInput value={form.quarter} onChangeText={(v) => set('quarter', v)} placeholder="Qtr" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1 }]} keyboardType="number-pad" />
        <TextInput value={form.value} onChangeText={(v) => set('value', v)} placeholder="Value" placeholderTextColor={Colors.inkSoft} style={[styles.input, { flex: 1.4 }]} keyboardType="number-pad" />
        <NeuButton title="Add" onPress={() => {
          setErr(null);
          create.mutateAsync({ form_key: form.form_key, field_key: form.field_key, scope_type: form.scope_type, year: Number(form.year), quarter: form.quarter ? Number(form.quarter) : undefined, value: Number(form.value) })
            .then(() => setForm((f) => ({ ...f, field_key: '', value: '' }))).catch((e) => setErr(e.message));
        }} />
      </View>
      {err ? <Text style={styles.error}>{err}</Text> : null}
      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((t) => (
        <GlassCard key={t.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={styles.name}>{t.field_key} = {t.value}</Text>
            <Text style={styles.meta}>{t.scope_type}{t.scope_id ? ` #${t.scope_id}` : ''} · {t.year}{t.quarter ? ` Q${t.quarter}` : ''}</Text>
          </View>
          <Pressable onPress={() => remove.mutateAsync(t.id).catch((e) => setErr(e.message))} accessibilityRole="button"><Text style={styles.error}>Delete</Text></Pressable>
        </GlassCard>
      ))}
    </>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginBottom: 10 },
  section: { fontWeight: '800', color: Colors.navy, marginBottom: 8 },
  card: { padding: 14 },
  inline: { flexDirection: 'row', gap: 8, alignItems: 'center', marginBottom: 8 },
  input: {
    borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 12, paddingHorizontal: 12,
    paddingVertical: 10, color: Colors.ink, backgroundColor: 'rgba(255,255,255,0.7)',
  },
  row: { marginBottom: 8, flexDirection: 'row', alignItems: 'center' },
  name: { fontWeight: '700', color: Colors.navy },
  meta: { color: Colors.inkSoft, fontSize: FontSize.sm, marginTop: 2 },
  btnRow: { flexDirection: 'row', gap: 14, marginTop: 10, alignItems: 'center' },
  link: { color: Colors.teal, fontWeight: '700' },
  ok: { color: Colors.teal, fontWeight: '700', marginTop: 8 },
  error: { color: Colors.danger },
});
