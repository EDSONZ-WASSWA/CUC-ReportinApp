import { router, useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { useAdminMutation } from '../../features/admin/api';
import { ComposeForm } from '../../features/announcements/Compose';
import { AnnouncementInbox } from '../../features/announcements/Inbox';
import { SentList } from '../../features/announcements/Sent';
import { api } from '../../lib/api';
import { useAuth } from '../../lib/auth';
import { useTheme } from '../../lib/theme';
import { GlassCard } from '../../ui/GlassCard';
import { InlineMessage } from '../../ui/InlineMessage';
import { NeuButton } from '../../ui/NeuButton';
import { PageHeader } from '../../ui/PageHeader';
import { Screen } from '../../ui/Screen';
import { SegmentedControl } from '../../ui/SegmentedControl';

/** Announcements hub: everyone's inbox; senders also get compose, sent and reminder tabs. */
export default function AnnouncementsScreen() {
  const { can } = useAuth();
  const { t } = useTranslation();
  const tabs = [
    { value: 'inbox', label: t('announcements.inbox'), show: true },
    { value: 'new', label: t('announcements.new'), show: can('announcements.send') },
    { value: 'sent', label: t('announcements.sent'), show: can('announcements.send') },
    { value: 'reminders', label: t('admin.reminders'), show: can('reminders.send') },
  ].filter((tb) => tb.show);
  const params = useLocalSearchParams<{ tab?: string; id?: string }>();
  const [chosen, setTab] = useState(() =>
    tabs.some((tb) => tb.value === params.tab) ? (params.tab as string) : 'inbox');
  // A notification opens its announcement (L200): the id wins over the tab until it is closed.
  const openId = Number(params.id) > 0 ? Number(params.id) : undefined;
  const tab = openId ? 'inbox' : chosen;

  return (
    <Screen>
      <PageHeader title={t('announcements.title')} description={t(can('announcements.send') ? 'announcements.description_sender' : 'announcements.description_reader')} />
      {tabs.length > 1 ? (
        <>
          <SegmentedControl options={tabs} value={tab} onChange={setTab} />
          <View style={{ height: 12 }} />
        </>
      ) : null}
      {tab === 'inbox' ? <AnnouncementInbox openId={openId} onClose={() => router.setParams({ id: undefined })} /> : null}
      {tab === 'new' ? <GlassCard style={styles.card}><ComposeForm /></GlassCard> : null}
      {tab === 'sent' ? <SentList /> : null}
      {tab === 'reminders' ? <RemindersTab /> : null}
    </Screen>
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

  const inputStyle = [styles.input, { color: theme.text, backgroundColor: theme.inputBg, borderColor: theme.borderStrong }];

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
      {result ? <InlineMessage kind="ok">{result}</InlineMessage> : null}
      {err ? <InlineMessage kind="error">{err}</InlineMessage> : null}
    </GlassCard>
  );
}

const styles = StyleSheet.create({
  section: { fontWeight: '800', marginBottom: 8 },
  card: { padding: 14, marginBottom: 12 },
  input: {
    borderWidth: 1, borderRadius: 8, paddingHorizontal: 12,
    paddingVertical: 10, marginBottom: 10, minHeight: 48,
  },
});
