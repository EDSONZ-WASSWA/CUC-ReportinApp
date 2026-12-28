/** Backups (L242): what ran, whether a restore was tested, run now, and the encrypted file. */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Pager, Line, Heading, Buttons } from '../../../features/accounts/parts';
import { canDownload, megabytes, runErrorKey, type Backup, type BackupList } from '../../../features/backups/model';
import { RestoreTestDialog } from '../../../features/backups/RestoreTestDialog';
import { downloadExport } from '../../../features/reports/download';
import { api, ApiError } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { notStored } from '../../../lib/loadState';
import { useConfDate } from '../../../lib/useConfDate';
import { GlassCard } from '../../../ui/GlassCard';
import { InlineMessage } from '../../../ui/InlineMessage';
import { NeuButton } from '../../../ui/NeuButton';
import { PageHeader } from '../../../ui/PageHeader';
import { Screen } from '../../../ui/Screen';
import { StatusPill } from '../../../ui/StatusBadge';
import { EmptyState, LoadNotice, SkeletonList } from '../../../ui/states';

const TONE = { succeeded: 'received', failed: 'returned', running: 'not_started' } as const;

export default function Backups() {
  const { t } = useTranslation();
  const date = useConfDate();
  const qc = useQueryClient();
  const [page, setPage] = useState(1);
  // L261.3: restore tests are recorded by system owners; the IT admin only reads them.
  const { can } = useAuth();
  const [testing, setTesting] = useState<Backup | null>(null);
  const [recorded, setRecorded] = useState(false);
  const list = useQuery({
    queryKey: ['backups', page],
    queryFn: () => api<BackupList>(`backups?page=${page}`),
    placeholderData: (previous) => previous,
  });
  const run = useMutation({
    mutationFn: () => api<{ backup: Backup }>('backups', { method: 'POST', body: {} }),
    // A failed run is recorded too, so the list is read again either way.
    onSettled: () => {
      void qc.invalidateQueries({ queryKey: ['backups'] });
      void qc.invalidateQueries({ queryKey: ['admin-overview'] });
    },
  });
  const summary = list.data?.summary;
  const rows = list.data?.data ?? [];
  const meta = list.data?.meta;
  const code = run.error instanceof ApiError ? run.error.code : undefined;
  const errorKey = runErrorKey(code);

  return (
    <Screen>
      <PageHeader
        title={t('backups.title')}
        description={t('backups.hint')}
        // L262.1: a system owner without the permission reads, and records restore tests.
        actions={can('backups.manage') ? <NeuButton title={t('backups.take_backup')} loading={run.isPending} onPress={() => run.mutate()} /> : undefined}
      />
      {run.error ? <InlineMessage kind="error">{errorKey ? t(errorKey) : run.error.message}</InlineMessage> : null}
      {run.isSuccess ? <InlineMessage kind="ok">{t('backups.done')}</InlineMessage> : null}
      {recorded ? <InlineMessage kind="ok">{t('backups.restore_recorded')}</InlineMessage> : null}

      {summary ? (
        <GlassCard style={styles.card}>
          <Line soft={false}>{summary.last_success_at ? t('backups.last_success', { date: date.dateTime(summary.last_success_at) }) : t('backups.none_ever')}</Line>
          {summary.overdue && summary.last_success_at ? <InlineMessage kind="error">{t('backups.overdue')}</InlineMessage> : null}
          {summary.restore_test_due ? <InlineMessage kind="error">{t('backups.restore_test_due')}</InlineMessage> : null}
          <Line>
            {summary.last_restore_test
              ? t(`backups.restore_${summary.last_restore_test.result}`, { date: date.day(summary.last_restore_test.tested_on, true) })
              : t('backups.restore_never')}
          </Line>
        </GlassCard>
      ) : null}

      <LoadNotice of={list} />
      {list.isLoading ? <SkeletonList rows={4} /> : null}
      {!list.isLoading && !list.error && !notStored(list) && rows.length === 0 ? (
        <EmptyState title={t('backups.empty')} hint={t('backups.empty_hint')} />
      ) : null}

      {rows.map((b) => (
        <GlassCard key={b.id} style={styles.card}>
          <Heading>{b.file_name ?? t('backups.no_file')}</Heading>
          <View style={styles.pills}>
            <StatusPill tone={TONE[b.status]} label={t(`backups.status.${b.status}`)} />
          </View>
          <Line>
            {[b.started_at ? date.dateTime(b.started_at) : null, megabytes(b.size), b.created_by?.name ?? t(`backups.trigger.${b.trigger}`)].filter(Boolean).join(' · ')}
          </Line>
          {b.status === 'failed' && b.error_code ? <Line soft={false}>{t(`backups.failure.${b.error_code}`, b.error_code)}</Line> : null}
          {b.status === 'succeeded' && !b.encrypted ? <Line>{t('backups.not_encrypted')}</Line> : null}
          {b.downloaded_at ? <Line>{t('backups.downloaded', { date: date.day(b.downloaded_at, true) })}</Line> : null}
          {b.last_restore_test ? <Line>{t(`backups.restore_${b.last_restore_test.result}`, { date: date.day(b.last_restore_test.tested_on, true) })}</Line> : null}
          {canDownload(b) || (b.status === 'succeeded' && can('system.portal')) ? (
            <Buttons>
              {canDownload(b) ? (
                <NeuButton
                  title={t('backups.download')}
                  variant="secondary"
                  accessibilityLabel={`${t('backups.download')} ${b.file_name ?? ''}`}
                  onPress={() => void downloadExport(`backups/${b.id}/download`, b.file_name ?? 'backup.sql.gz.enc')}
                />
              ) : null}
              {b.status === 'succeeded' && can('system.portal') ? (
                <NeuButton
                  title={t('backups.record_restore')}
                  variant="secondary"
                  accessibilityLabel={`${t('backups.record_restore')} ${b.file_name ?? ''}`}
                  onPress={() => { setRecorded(false); setTesting(b); }}
                />
              ) : null}
            </Buttons>
          ) : null}
        </GlassCard>
      ))}
      {meta && meta.last_page > 1 ? <Pager page={meta.current_page} last={meta.last_page} total={meta.total} onPage={setPage} /> : null}
      <RestoreTestDialog backup={testing} onClose={() => setTesting(null)} onSaved={() => { setTesting(null); setRecorded(true); }} />
    </Screen>
  );
}

const styles = StyleSheet.create({
  card: { marginBottom: 12 },
  pills: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 4 },
});
