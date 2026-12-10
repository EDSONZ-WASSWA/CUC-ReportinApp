import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { Colors, FontSize } from '../../../constants/theme';
import { useAdminAnnouncements, useAdminMutation, useOrgDirectory } from '../../../features/admin/api';
import { api } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { GlassCard } from '../../../ui/GlassCard';
import { NeuButton } from '../../../ui/NeuButton';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { SkeletonBlock } from '../../../ui/states';

export default function AdminComms() {
  const { can } = useAuth();
  const tabs = [
    { value: 'announcements', label: 'Announcements', show: can('announcements.send') },
    { value: 'reminders', label: 'Reminders', show: can('reminders.send') },
  ].filter((t) => t.show);
  const [tab, setTab] = useState(tabs[0]?.value ?? 'announcements');

  return (
    <Screen>
      <Text style={styles.title}>Communications</Text>
      <SegmentedControl options={tabs} value={tab} onChange={setTab} />
      <View style={{ height: 12 }} />
      {tab === 'announcements' ? <AnnouncementsTab /> : null}
      {tab === 'reminders' ? <RemindersTab /> : null}
    </Screen>
  );
}

function AnnouncementsTab() {
  const { data, isLoading } = useAdminAnnouncements();
  const zones = useOrgDirectory().data ?? [];
  const [form, setForm] = useState({ title: '', body: '', audience: 'all' });
  const [zoneIds, setZoneIds] = useState<number[]>([]);
  const create = useAdminMutation((b: Record<string, unknown>) => api('admin/announcements', { method: 'POST', body: b }), ['admin-announcements']);
  const publish = useAdminMutation((id: number) => api(`admin/announcements/${id}/publish`, { method: 'POST' }), ['admin-announcements']);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);

  const audience = form.audience === 'all' ? {} : form.audience === 'pastors'
    ? { roles: ['district_pastor', 'associate_pastor'] } : { zone_ids: zoneIds };

  return (
    <>
      <GlassCard style={styles.card}>
        <TextInput value={form.title} onChangeText={(v) => setForm((f) => ({ ...f, title: v }))} placeholder="Title" placeholderTextColor={Colors.inkSoft} style={styles.input} />
        <TextInput value={form.body} onChangeText={(v) => setForm((f) => ({ ...f, body: v }))} placeholder="Body" placeholderTextColor={Colors.inkSoft} style={[styles.input, { minHeight: 80 }]} multiline />
        <SegmentedControl
          options={[{ value: 'all', label: 'Everyone' }, { value: 'pastors', label: 'Pastors' }, { value: 'zones', label: 'Zones' }]}
          value={form.audience}
          onChange={(v) => setForm((f) => ({ ...f, audience: v }))}
        />
        {form.audience === 'zones' ? (
          <View style={[styles.chips, { marginTop: 8 }]}>
            {zones.map((z) => (
              <Pressable key={z.id} onPress={() => setZoneIds((c) => (c.includes(z.id) ? c.filter((x) => x !== z.id) : [...c, z.id]))} style={[styles.chip, zoneIds.includes(z.id) && styles.chipOn]} accessibilityRole="button">
                <Text style={[styles.chipText, zoneIds.includes(z.id) && styles.chipTextOn]}>{z.name}</Text>
              </Pressable>
            ))}
          </View>
        ) : null}
        <View style={{ height: 10 }} />
        <NeuButton title="Publish" disabled={!form.title || !form.body} onPress={() => {
          setErr(null);
          create.mutateAsync({ title: form.title, body: form.body, audience, publish: true })
            .then(() => { setForm({ title: '', body: '', audience: 'all' }); setMsg('Published.'); })
            .catch((e) => setErr(e.message));
        }} />
        {msg ? <Text style={styles.ok}>{msg}</Text> : null}
        {err ? <Text style={styles.error}>{err}</Text> : null}
      </GlassCard>

      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((a) => (
        <GlassCard key={a.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={styles.name}>{a.title}</Text>
            <Text style={styles.meta}>{a.published_at ? `published ${a.published_at.slice(0, 10)}` : 'draft'} · {a.reads_count} read</Text>
          </View>
          {!a.published_at ? (
            <Pressable onPress={() => publish.mutateAsync(a.id).catch((e) => setErr(e.message))} accessibilityRole="button"><Text style={styles.ok}>Publish</Text></Pressable>
          ) : null}
        </GlassCard>
      ))}
    </>
  );
}

function RemindersTab() {
  const [formKey, setFormKey] = useState('district_monthly');
  const [periodId, setPeriodId] = useState('');
  const send = useAdminMutation((b: { form_key: string; period_id: number }) => api<{ recipients: number }>('admin/reminders', { method: 'POST', body: b }), []);
  const [result, setResult] = useState<string | null>(null);
  const [err, setErr] = useState<string | null>(null);

  return (
    <GlassCard style={styles.card}>
      <Text style={styles.section}>Remind unsubmitted districts</Text>
      <TextInput value={formKey} onChangeText={setFormKey} placeholder="Form key" placeholderTextColor={Colors.inkSoft} style={styles.input} autoCapitalize="none" />
      <TextInput value={periodId} onChangeText={setPeriodId} placeholder="Period id" placeholderTextColor={Colors.inkSoft} style={styles.input} keyboardType="number-pad" />
      <NeuButton title="Send reminders" disabled={!formKey || !periodId || send.isPending} onPress={() => {
        setErr(null);
        send.mutateAsync({ form_key: formKey, period_id: Number(periodId) })
          .then((r) => setResult(`${r.recipients} reminder${r.recipients === 1 ? '' : 's'} sent (already-reminded districts are skipped today).`))
          .catch((e) => setErr(e.message));
      }} />
      {result ? <Text style={styles.ok}>{result}</Text> : null}
      {err ? <Text style={styles.error}>{err}</Text> : null}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginBottom: 10 },
  section: { fontWeight: '800', color: Colors.navy, marginBottom: 8 },
  card: { padding: 14, marginBottom: 12 },
  input: {
    borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 12, paddingHorizontal: 12,
    paddingVertical: 10, color: Colors.ink, backgroundColor: 'rgba(255,255,255,0.7)', marginBottom: 8,
  },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  chip: { borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 999, paddingHorizontal: 10, paddingVertical: 6, minHeight: 32 },
  chipOn: { backgroundColor: Colors.navy },
  chipText: { color: Colors.inkSoft, fontSize: FontSize.xs, fontWeight: '600' },
  chipTextOn: { color: Colors.white },
  row: { marginBottom: 8, flexDirection: 'row', alignItems: 'center' },
  name: { fontWeight: '700', color: Colors.navy },
  meta: { color: Colors.inkSoft, fontSize: FontSize.sm, marginTop: 2 },
  ok: { color: Colors.teal, fontWeight: '700', marginTop: 8 },
  error: { color: Colors.danger, marginTop: 8 },
});
