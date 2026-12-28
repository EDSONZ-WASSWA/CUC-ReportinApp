/** System status (L252): versions, the database and disk, the queue and schedule, integrations and releases. */
import { useMutation, useQuery } from '@tanstack/react-query';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Buttons, Heading, Line } from '../../../features/accounts/parts';
import { byteSize, integrations, type Release, type SystemStatus } from '../../../features/status/model';
import { api, ApiError } from '../../../lib/api';
import { useConfDate } from '../../../lib/useConfDate';
import { GlassCard } from '../../../ui/GlassCard';
import { InlineMessage } from '../../../ui/InlineMessage';
import { NeuButton } from '../../../ui/NeuButton';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen, useBreakpoint } from '../../../ui/Screen';
import { StatusPill } from '../../../ui/StatusBadge';
import { LoadNotice, SkeletonList } from '../../../ui/states';

const TONE = { ok: 'received', missing: 'returned', future: 'not_started' } as const;

export default function Status() {
  const { t } = useTranslation();
  const date = useConfDate();
  const wide = !useBreakpoint().phone;
  const status = useQuery({ queryKey: ['admin-system-status'], queryFn: () => api<SystemStatus>('admin/system/status') });
  const releases = useQuery({ queryKey: ['admin-system-releases'], queryFn: () => api<{ data: Release[] }>('admin/system/releases') });
  const s = status.data;
  const when = (v: string | null | undefined) => (v ? date.dateTime(v) : t('system_status.never'));
  const cell = [styles.card, wide ? styles.half : styles.full];
  const release = (r: Release) => [r.version, r.commit, r.deployed_at ? t('system_status.deployed', { date: when(r.deployed_at) }) : null].filter(Boolean).join(' · ');

  return (
    <Screen>
      <PageHeader
        title={t('system_status.title')}
        description={s ? t('system_status.checked', { date: when(s.checked_at) }) : undefined}
        actions={<NeuButton title={t('system_status.refresh')} variant="secondary" loading={status.isFetching} onPress={() => { void status.refetch(); void releases.refetch(); }} />}
      />
      <LoadNotice of={status} />
      {status.isLoading ? <SkeletonList rows={5} /> : null}
      {s ? (
        <>
          {s.scheduler.ok ? null : <InlineMessage kind="error">{t('system_status.scheduler_stopped', { date: when(s.scheduler.last_tick_at) })}</InlineMessage>}
          {s.database.pending_migrations > 0 ? <InlineMessage kind="error">{t('system_status.pending_migrations', { count: s.database.pending_migrations })}</InlineMessage> : null}
          {s.environment.debug ? <InlineMessage kind="error">{t('system_status.debug_on')}</InlineMessage> : null}
          <View style={styles.grid}>
            <GlassCard style={cell}>
              <Heading>{t('system_status.versions')}</Heading>
              <Line>{t('system_status.version_app', { value: s.versions.app ?? '—' })}</Line>
              <Line>{t('system_status.version_php', { value: s.versions.php ?? '—' })}</Line>
              <Line>{t('system_status.version_laravel', { value: s.versions.laravel ?? '—' })}</Line>
              <Line>{t('system_status.version_database', { value: s.versions.database ?? '—' })}</Line>
              <Line>{t('system_status.environment', { value: s.environment.name })}</Line>
            </GlassCard>
            <GlassCard style={cell}>
              <Heading>{t('system_status.space')}</Heading>
              <Line>{t('system_status.database_size', { value: byteSize(s.database.size_bytes) })}</Line>
              <Line>{t('system_status.disk_free', { free: byteSize(s.storage.free_bytes), total: byteSize(s.storage.total_bytes) })}</Line>
              {s.storage.used_pct == null ? null : <Line>{t('system_status.disk_used', { percent: s.storage.used_pct })}</Line>}
              <Line>{t('system_status.migrations', { count: s.database.pending_migrations })}</Line>
            </GlassCard>
            <GlassCard style={cell}>
              <Heading>{t('system_status.queue')}</Heading>
              <Line>{t('system_status.queue_pending', { count: s.queue.pending })}</Line>
              {s.queue.oldest_pending_at ? <Line>{t('system_status.queue_oldest', { date: when(s.queue.oldest_pending_at) })}</Line> : null}
              <Line soft={s.queue.failed === 0}>{t('system_status.queue_failed', { count: s.queue.failed })}</Line>
              {s.queue.last_failed_at ? <Line>{t('system_status.queue_last_failed', { date: when(s.queue.last_failed_at) })}</Line> : null}
              <Line>{t('system_status.last_tick', { date: when(s.scheduler.last_tick_at) })}</Line>
            </GlassCard>
            <GlassCard style={cell}>
              <Heading>{t('system_status.backup')}</Heading>
              <Line>{s.backup.last_status ? t(`backups.status.${s.backup.last_status}`, s.backup.last_status) : t('backups.none_ever')}</Line>
              <Line>{t('system_status.last_success', { date: when(s.backup.last_success_at) })}</Line>
              {s.backup.overdue ? <InlineMessage kind="error">{t('backups.overdue')}</InlineMessage> : null}
            </GlassCard>
          </View>

          <GlassCard style={styles.card}>
            <Heading>{t('system_status.tasks')}</Heading>
            {s.tasks.map((task) => (
              <View key={task.command} style={styles.item}>
                <Line soft={false}>{task.command}</Line>
                <View style={styles.pills}>
                  <StatusPill
                    tone={task.last_result === 'success' ? 'received' : task.last_result === 'failure' ? 'returned' : 'not_started'}
                    label={t(`system_status.result.${task.last_result ?? 'never'}`)}
                  />
                </View>
                <Line>
                  {[task.schedule, task.last_started_at ? when(task.last_started_at) : null, task.last_duration_ms == null ? null : t('system_status.duration', { seconds: (task.last_duration_ms / 1000).toFixed(1) })].filter(Boolean).join(' · ')}
                </Line>
              </View>
            ))}
          </GlassCard>

          <GlassCard style={styles.card}>
            <Heading>{t('system_status.integrations')}</Heading>
            {integrations(s.integrations).map((i) => (
              <View key={i.key} style={styles.integration}>
                <Line soft={false}>{[t(`system_status.integration.${i.key}`), i.detail].filter(Boolean).join(' · ')}</Line>
                <StatusPill tone={TONE[i.state]} label={t(`system_status.state.${i.state}`)} />
              </View>
            ))}
            <MailTest />
          </GlassCard>
        </>
      ) : null}

      <GlassCard style={styles.card}>
        <Heading>{t('system_status.releases')}</Heading>
        <LoadNotice of={releases} />
        {s?.release ? <Line soft={false}>{t('system_status.running', { release: release(s.release) })}</Line> : null}
        {releases.data && releases.data.data.length === 0 ? <Line>{t('system_status.no_releases')}</Line> : null}
        {(releases.data?.data ?? []).map((r, i) => <Line key={`${r.commit}-${i}`}>{release(r)}</Line>)}
      </GlassCard>
    </Screen>
  );
}

/** A test message to the signed-in person's own address only. */
function MailTest() {
  const { t } = useTranslation();
  const send = useMutation({ mutationFn: () => api<{ sent_to: string }>('admin/system/mail-test', { method: 'POST', body: {} }) });
  const code = send.error instanceof ApiError ? send.error.code : null;
  return (
    <>
      <Buttons><NeuButton title={t('system_status.mail_test')} variant="secondary" loading={send.isPending} onPress={() => send.mutate()} /></Buttons>
      <Line>{t('system_status.mail_test_hint')}</Line>
      {send.data ? <InlineMessage kind="ok">{t('system_status.mail_sent', { address: send.data.sent_to })}</InlineMessage> : null}
      {send.error ? (
        <InlineMessage kind="error">{code && ['no_email', 'mail_failed', 'too_many_requests'].includes(code) ? t(`system_status.mail_error.${code}`) : send.error.message}</InlineMessage>
      ) : null}
    </>
  );
}

const styles = StyleSheet.create({
  grid: { flexDirection: 'row', flexWrap: 'wrap', columnGap: 12 },
  card: { marginBottom: 12 },
  half: { flexGrow: 1, flexBasis: '45%', minWidth: 0 },
  full: { width: '100%' },
  item: { marginTop: 10 },
  pills: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 4 },
  integration: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 8, marginTop: 8 },
});
