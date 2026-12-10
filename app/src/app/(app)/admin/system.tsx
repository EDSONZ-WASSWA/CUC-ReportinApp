import { useState } from 'react';
import { Platform, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { Colors, FontSize } from '../../../constants/theme';
import { useAuditLogs, type CsvPreviewRow } from '../../../features/admin/api';
import { pickFileWeb, postFile } from '../../../features/admin/upload';
import { api } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { GlassCard } from '../../../ui/GlassCard';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { SkeletonBlock } from '../../../ui/states';
import { useQuery } from '@tanstack/react-query';

const TABS = [
  { value: 'audit', label: 'Audit log', perm: 'audit.view' },
  { value: 'import', label: 'Church import', perm: 'settings.manage' },
  { value: 'support', label: 'Support & purge', perm: 'data.purge' },
];

export default function AdminSystem() {
  const { can } = useAuth();
  const tabs = TABS.filter((t) => can(t.perm) || (t.value === 'support' && can('settings.manage')));
  const [tab, setTab] = useState(tabs[0]?.value ?? 'audit');

  return (
    <Screen>
      <Text style={styles.title}>System</Text>
      <SegmentedControl options={tabs} value={tab} onChange={setTab} />
      <View style={{ height: 12 }} />
      {tab === 'audit' ? <AuditTab /> : null}
      {tab === 'import' ? <ImportTab /> : null}
      {tab === 'support' ? <SupportTab /> : null}
    </Screen>
  );
}

function AuditTab() {
  const [action, setAction] = useState('');
  const [page, setPage] = useState(1);
  const { data, isLoading } = useAuditLogs({ action: action || undefined, page });

  return (
    <>
      <TextInput value={action} onChangeText={(v) => { setAction(v); setPage(1); }} placeholder="Filter action prefix (e.g. user.)" placeholderTextColor={Colors.inkSoft} style={styles.input} />
      {isLoading ? <SkeletonBlock lines={5} /> : null}
      {(data?.data ?? []).map((l) => (
        <GlassCard key={l.id} style={styles.row}>
          <Text style={styles.name}>{l.action}</Text>
          <Text style={styles.meta}>{l.user?.name ?? 'system'}{l.subject_type ? ` · ${l.subject_type}#${l.subject_id}` : ''} · {l.created_at}</Text>
        </GlassCard>
      ))}
      <View style={styles.btnRow}>
        <NeuButton title="Prev" disabled={page <= 1} onPress={() => setPage((p) => p - 1)} />
        <Text style={styles.meta}>Page {page} / {data?.meta?.last_page ?? 1}</Text>
        <NeuButton title="Next" disabled={page >= (data?.meta?.last_page ?? 1)} onPress={() => setPage((p) => p + 1)} />
      </View>
    </>
  );
}

function ImportTab() {
  const [rows, setRows] = useState<CsvPreviewRow[] | null>(null);
  const [stats, setStats] = useState<string | null>(null);
  const [err, setErr] = useState<string | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);

  const pick = async () => {
    const f = await pickFileWeb('.csv,text/csv');
    if (!f) return;
    setFile(f);
    setStats(null);
    setErr(null);
    setBusy(true);
    try {
      const res = await postFile<{ rows: CsvPreviewRow[] }>('admin/churches/import', 'file', f, { dry_run: '1' });
      setRows(res.rows);
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Preview failed');
    } finally {
      setBusy(false);
    }
  };

  const commit = async () => {
    if (!file) return;
    setBusy(true);
    try {
      const res = await postFile<{ stats: { created: number; updated: number; skipped: number } }>('admin/churches/import', 'file', file, { dry_run: '0' });
      setStats(`Created ${res.stats.created}, updated ${res.stats.updated}, skipped ${res.stats.skipped}.`);
      setRows(null);
      setFile(null);
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Import failed');
    } finally {
      setBusy(false);
    }
  };

  return (
    <GlassCard style={styles.card}>
      <Text style={styles.section}>Church CSV import</Text>
      <Text style={styles.meta}>Columns: zone_code, district, church_name, type[, active]. Existing church names in a district are updated, never duplicated.</Text>
      <View style={styles.btnRow}>
        <NeuButton title={busy ? 'Checking…' : 'Choose CSV & preview'} onPress={() => void pick()} disabled={busy || Platform.OS !== 'web'} />
        {rows ? <NeuButton title={`Commit ${rows.filter((r) => r.ok).length} valid rows`} onPress={() => void commit()} disabled={busy} /> : null}
      </View>
      {Platform.OS !== 'web' ? <Text style={styles.meta}>CSV upload is available on the web build.</Text> : null}
      {stats ? <Text style={styles.ok}>{stats}</Text> : null}
      {err ? <Text style={styles.error}>{err}</Text> : null}
      {(rows ?? []).map((r) => (
        <View key={r.line} style={styles.csvRow}>
          <Text style={[styles.meta, { flex: 3 }]}>{r.line}. {r.church_name} {r.district ? `(${r.district})` : ''}</Text>
          <Text style={[styles.meta, { flex: 2 }, r.ok ? styles.ok : styles.error]}>
            {r.ok ? r.action : r.errors.join('; ')}
          </Text>
        </View>
      ))}
    </GlassCard>
  );
}

function SupportTab() {
  const { can } = useAuth();
  const { data } = useQuery({
    queryKey: ['support-access'],
    queryFn: () => api<{ support_access: { active: boolean; until: string | null } }>('admin/support-access'),
    select: (d) => d.support_access,
  });
  const [until, setUntil] = useState('');
  const [purge, setPurge] = useState<{ type: string; id: string } | null>(null);
  const [confirm, setConfirm] = useState('');
  const [msg, setMsg] = useState<string | null>(null);
  const [err, setErr] = useState<string | null>(null);

  return (
    <>
      {can('settings.manage') ? (
        <GlassCard style={styles.card}>
          <Text style={styles.section}>Platform-owner support access</Text>
          <Text style={styles.meta}>{data?.active ? `Open until ${data.until}` : 'Closed — the platform owner sees no report data.'}</Text>
          <TextInput value={until} onChangeText={setUntil} placeholder="Open until (YYYY-MM-DD), blank closes" placeholderTextColor={Colors.inkSoft} style={styles.input} />
          <NeuButton title="Update" onPress={() => {
            setErr(null);
            api('admin/support-access', { method: 'PUT', body: { until: until || null } })
              .then(() => setMsg('Support access updated.')).catch((e) => setErr(e.message));
          }} />
        </GlassCard>
      ) : null}
      {can('data.purge') ? (
        <GlassCard style={styles.card}>
          <Text style={styles.section}>Permanent purge</Text>
          <Text style={styles.meta}>Permanently deletes a soft-deleted record. Type PERMANENTLY DELETE to confirm — the action is audited.</Text>
          <View style={styles.btnRow}>
            {(['users', 'submissions', 'churches'] as const).map((t) => (
              <Pressable key={t} onPress={() => setPurge({ type: t, id: '' })} style={styles.chip} accessibilityRole="button">
                <Text style={styles.chipText}>{t}</Text>
              </Pressable>
            ))}
          </View>
        </GlassCard>
      ) : null}
      {msg ? <Text style={styles.ok}>{msg}</Text> : null}
      {err ? <Text style={styles.error}>{err}</Text> : null}
      <Modal visible={purge !== null} title={`Purge ${purge?.type}`} onClose={() => { setPurge(null); setConfirm(''); }}>
        <TextInput value={purge?.id ?? ''} onChangeText={(v) => setPurge((p) => p && { ...p, id: v })} placeholder="Record id (soft-deleted)" placeholderTextColor={Colors.inkSoft} style={styles.input} keyboardType="number-pad" />
        <TextInput value={confirm} onChangeText={setConfirm} placeholder='Type "PERMANENTLY DELETE"' placeholderTextColor={Colors.inkSoft} style={styles.input} autoCapitalize="characters" />
        <NeuButton title="Purge forever" disabled={confirm !== 'PERMANENTLY DELETE' || !purge?.id} onPress={() => {
          setErr(null);
          api('admin/purge', { method: 'POST', body: { type: purge!.type, id: Number(purge!.id), confirm } })
            .then(() => { setMsg('Purged.'); setPurge(null); setConfirm(''); })
            .catch((e) => setErr(e.message));
        }} />
      </Modal>
    </>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginBottom: 10 },
  section: { fontWeight: '800', color: Colors.navy, marginBottom: 6 },
  card: { padding: 14, marginBottom: 12 },
  input: {
    borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 12, paddingHorizontal: 12,
    paddingVertical: 10, color: Colors.ink, backgroundColor: 'rgba(255,255,255,0.7)', marginBottom: 8,
  },
  row: { marginBottom: 8 },
  csvRow: { flexDirection: 'row', gap: 8, paddingVertical: 4 },
  name: { fontWeight: '700', color: Colors.navy },
  meta: { color: Colors.inkSoft, fontSize: FontSize.sm },
  btnRow: { flexDirection: 'row', gap: 12, marginTop: 10, alignItems: 'center' },
  chip: { borderWidth: 1, borderColor: 'rgba(0,51,101,0.18)', borderRadius: 999, paddingHorizontal: 10, paddingVertical: 6 },
  chipText: { color: Colors.inkSoft, fontSize: FontSize.xs, fontWeight: '600' },
  ok: { color: Colors.teal, fontWeight: '700', marginTop: 8 },
  error: { color: Colors.danger, marginTop: 8 },
});
