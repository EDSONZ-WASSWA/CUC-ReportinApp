import { useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize } from '../../../constants/theme';
import { useAdminAnnouncements, useAdminMutation, useOrgDirectory } from '../../../features/admin/api';
import { api } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { useTheme } from '../../../lib/theme';
import { GlassCard } from '../../../ui/GlassCard';
import { NeuButton } from '../../../ui/NeuButton';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { SkeletonBlock } from '../../../ui/states';

export default function AdminComms() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const tabs = [
    { value: 'announcements', label: t('nav.announcements'), show: can('announcements.send') },
    { value: 'reminders', label: t('admin.reminders'), show: can('reminders.send') },
  ].filter((tb) => tb.show);
  const params = useLocalSearchParams<{ tab?: string }>();
  const [tab, setTab] = useState(() =>
    tabs.some((tb) => tb.value === params.tab) ? (params.tab as string) : (tabs[0]?.value ?? 'announcements'));

  return (
    <Screen>
      <Text style={[styles.title, { color: theme.text }]}>{t('admin.comms_title')}</Text>
      <SegmentedControl options={tabs} value={tab} onChange={setTab} />
      <View style={{ height: 12 }} />
      {tab === 'announcements' ? <AnnouncementsTab /> : null}
      {tab === 'reminders' ? <RemindersTab /> : null}
    </Screen>
  );
}

function AnnouncementsTab() {
  const { t } = useTranslation();
  const { theme } = useTheme();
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

  const inputStyle = [styles.input, { color: theme.text, backgroundColor: theme.inputBg, borderColor: theme.glassBorder }];

  return (
    <>
      <GlassCard style={styles.card}>
        <TextInput value={form.title} onChangeText={(v) => setForm((f) => ({ ...f, title: v }))} placeholder={t('admin.announcement_title')} placeholderTextColor={theme.textSoft} style={inputStyle} accessibilityLabel={t('admin.announcement_title')} />
        <TextInput value={form.body} onChangeText={(v) => setForm((f) => ({ ...f, body: v }))} placeholder={t('admin.announcement_body')} placeholderTextColor={theme.textSoft} style={[inputStyle, { minHeight: 80 }]} multiline accessibilityLabel={t('admin.announcement_body')} />
        <SegmentedControl
          options={[{ value: 'all', label: t('admin.audience_all') }, { value: 'pastors', label: t('admin.audience_pastors') }, { value: 'zones', label: t('admin.audience_zones') }]}
          value={form.audience}
          onChange={(v) => setForm((f) => ({ ...f, audience: v }))}
        />
        {form.audience === 'zones' ? (
          <View style={[styles.chips, { marginTop: 8 }]}>
            {zones.map((z) => (
              <Pressable key={z.id} onPress={() => setZoneIds((c) => (c.includes(z.id) ? c.filter((x) => x !== z.id) : [...c, z.id]))} style={[styles.chip, { borderColor: theme.glassBorder }, zoneIds.includes(z.id) && styles.chipOn]} accessibilityRole="button" accessibilityState={{ selected: zoneIds.includes(z.id) }}>
                <Text style={[styles.chipText, { color: theme.textSoft }, zoneIds.includes(z.id) && styles.chipTextOn]}>{z.name}</Text>
              </Pressable>
            ))}
          </View>
        ) : null}
        <View style={{ height: 10 }} />
        <NeuButton title={t('common.publish')} disabled={!form.title || !form.body} onPress={() => {
          setErr(null);
          create.mutateAsync({ title: form.title, body: form.body, audience, publish: true })
            .then(() => { setForm({ title: '', body: '', audience: 'all' }); setMsg(t('admin.published_done')); })
            .catch((e) => setErr(e.message));
        }} />
        {msg ? <Text style={styles.ok}>{msg}</Text> : null}
        {err ? <Text style={styles.error}>{err}</Text> : null}
      </GlassCard>

      {isLoading ? <SkeletonBlock lines={3} /> : null}
      {(data ?? []).map((a) => (
        <GlassCard key={a.id} style={styles.row}>
          <View style={{ flex: 1 }}>
            <Text style={[styles.name, { color: theme.text }]}>{a.title}</Text>
            <Text style={[styles.meta, { color: theme.textSoft }]}>
              {a.published_at ? t('admin.published_on', { date: a.published_at.slice(0, 10) }) : t('status.draft').toLowerCase()} · {t('admin.reads', { count: a.reads_count })}
            </Text>
          </View>
          {!a.published_at ? (
            <Pressable onPress={() => publish.mutateAsync(a.id).catch((e) => setErr(e.message))} accessibilityRole="button"><Text style={styles.ok}>{t('common.publish')}</Text></Pressable>
          ) : null}
        </GlassCard>
      ))}
    </>
  );
}

function RemindersTab() {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [formKey, setFormKey] = useState('district_monthly');
  const [periodId, setPeriodId] = useState('');
  const send = useAdminMutation((b: { form_key: string; period_id: number }) => api<{ recipients: number }>('admin/reminders', { method: 'POST', body: b }), []);
  const [result, setResult] = useState<string | null>(null);
  const [err, setErr] = useState<string | null>(null);

  const inputStyle = [styles.input, { color: theme.text, backgroundColor: theme.inputBg, borderColor: theme.glassBorder }];

  return (
    <GlassCard style={styles.card}>
      <Text style={[styles.section, { color: theme.text }]}>{t('admin.remind_unsubmitted')}</Text>
      <TextInput value={formKey} onChangeText={setFormKey} placeholder={t('admin.form_key')} placeholderTextColor={theme.textSoft} style={inputStyle} autoCapitalize="none" accessibilityLabel={t('admin.form_key')} />
      <TextInput value={periodId} onChangeText={setPeriodId} placeholder={t('admin.period_id')} placeholderTextColor={theme.textSoft} style={inputStyle} keyboardType="number-pad" accessibilityLabel={t('admin.period_id')} />
      <NeuButton title={t('admin.send_reminders')} disabled={!formKey || !periodId || send.isPending} onPress={() => {
        setErr(null);
        send.mutateAsync({ form_key: formKey, period_id: Number(periodId) })
          .then((r) => setResult(t('admin.reminders_sent', { count: r.recipients })))
          .catch((e) => setErr(e.message));
      }} />
      {result ? <Text style={styles.ok}>{result}</Text> : null}
      {err ? <Text style={styles.error}>{err}</Text> : null}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.xl, fontWeight: '800', marginBottom: 10 },
  section: { fontWeight: '800', marginBottom: 8 },
  card: { padding: 14, marginBottom: 12 },
  input: {
    borderWidth: 1, borderRadius: 12, paddingHorizontal: 12,
    paddingVertical: 10, marginBottom: 8,
  },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  chip: { borderWidth: 1, borderRadius: 999, paddingHorizontal: 10, paddingVertical: 6, minHeight: 32 },
  chipOn: { backgroundColor: Colors.navy },
  chipText: { fontSize: FontSize.xs, fontWeight: '600' },
  chipTextOn: { color: Colors.white },
  row: { marginBottom: 8, flexDirection: 'row', alignItems: 'center' },
  name: { fontWeight: '700' },
  meta: { fontSize: FontSize.sm, marginTop: 2 },
  ok: { color: Colors.teal, fontWeight: '700', marginTop: 8 },
  error: { color: Colors.danger, marginTop: 8 },
});
