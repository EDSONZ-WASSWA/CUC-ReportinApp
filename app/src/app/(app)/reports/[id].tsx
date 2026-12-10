import { useLocalSearchParams } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, TextInput, View } from 'react-native';

import { Colors, FontSize, Radius } from '../../../constants/theme';
import { useRevisions, useSubmission, useWorkflowAction } from '../../../features/forms/api';
import { FormRenderer } from '../../../features/forms/renderer/FormRenderer';
import { label } from '../../../features/forms/types';
import { downloadExport } from '../../../features/reports/download';
import { ApiError } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { GlassCard } from '../../../ui/GlassCard';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { Screen } from '../../../ui/Screen';
import { StatusBadge } from '../../../ui/StatusBadge';
import { ErrorState, OfflineBanner, SkeletonBlock } from '../../../ui/states';

/** Report detail — paper-mode render, revisions timeline, workflow actions. */
export default function ReportDetailScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const numId = Number(id);
  const { can } = useAuth();
  const { data: submission, isLoading, error, refetch } = useSubmission(numId);
  const { data: revisions } = useRevisions(numId);
  const action = useWorkflowAction;

  const [returnOpen, setReturnOpen] = useState(false);
  const [reopenOpen, setReopenOpen] = useState(false);
  const [note, setNote] = useState('');
  const [actionError, setActionError] = useState<string | null>(null);

  const doReturn = action('return');
  const doReceived = action('received');
  const doReopen = action('reopen');

  if (isLoading || !submission) {
    return (
      <Screen>
        {error ? (
          error instanceof ApiError && error.status === 0 ? <OfflineBanner /> : <ErrorState message={error.message} onRetry={() => void refetch()} />
        ) : (
          <SkeletonBlock height={220} />
        )}
      </Screen>
    );
  }

  const canReturn = can('reports.return') && submission.status === 'submitted';
  const canReceived = can('reports.mark_received') && submission.status === 'submitted';
  const canReopen = can('reports.reopen') && submission.status === 'submitted';
  const canExport = can('reports.export');

  const exportFile = async (format: 'pdf' | 'xlsx') => {
    setActionError(null);
    try {
      await downloadExport(`submissions/${numId}/${format}`, `${submission.reference_no ?? `submission-${numId}`}.${format === 'pdf' ? 'pdf' : 'xlsx'}`);
    } catch (e) {
      setActionError(e instanceof Error ? e.message : 'Export failed');
    }
  };

  const run = (mut: typeof doReturn, body: { id: number; note?: string }, after?: () => void) => {
    setActionError(null);
    mut.mutate(body, {
      onSuccess: () => { setNote(''); after?.(); },
      onError: (e) => setActionError(e.message),
    });
  };

  return (
    <Screen>
      <View style={styles.header}>
        <View style={{ flex: 1 }}>
          <Text style={styles.title}>{label(submission.form.title)}</Text>
          <Text style={styles.sub}>
            {submission.period?.label} · {submission.district ?? submission.zone ?? ''} · {submission.reference_no ?? 'draft'}
          </Text>
          {submission.received_at ? <Text style={styles.sub}>Received {submission.received_at}</Text> : null}
        </View>
        <StatusBadge status={submission.display_status} />
      </View>

      {submission.pastors?.length ? (
        <GlassCard style={{ marginBottom: 12 }}>
          <Text style={styles.actionsTitle}>District pastors</Text>
          {submission.pastors.map((p, i) => (
            <Text key={i} style={styles.pastorLine}>
              {p.name}{p.phone ? ` · ${p.phone}` : ''}{p.email ? ` · ${p.email}` : ''}
            </Text>
          ))}
        </GlassCard>
      ) : null}

      {actionError ? <ErrorState message={actionError} /> : null}

      {(canReturn || canReceived || canReopen || canExport) ? (
        <View style={styles.actions}>
          {canReturn ? <NeuButton title="Send back" variant="secondary" onPress={() => setReturnOpen(true)} /> : null}
          {canReceived ? (
            <NeuButton
              title="Mark received"
              variant="secondary"
              onPress={() => run(doReceived, { id: numId })}
            />
          ) : null}
          {canReopen ? <NeuButton title="Reopen" variant="secondary" onPress={() => setReopenOpen(true)} /> : null}
          {canExport ? <NeuButton title="Export PDF" variant="secondary" onPress={() => void exportFile('pdf')} /> : null}
          {canExport ? <NeuButton title="Export Excel" variant="secondary" onPress={() => void exportFile('xlsx')} /> : null}
        </View>
      ) : null}

      <GlassCard>
        <FormRenderer definition={submission.definition!} answers={submission.answers ?? {}} readOnly />
      </GlassCard>

      {(revisions ?? []).length > 0 ? (
        <GlassCard style={{ marginTop: 14 }}>
          <Text style={styles.actionsTitle}>History</Text>
          {revisions!.map((r, i) => (
            <View key={i} style={styles.revRow}>
              <Text style={styles.revAction}>{r.action}</Text>
              <Text style={styles.revMeta}>
                {r.actor?.name ?? 'system'} · {r.created_at}{r.note ? ` — ${r.note}` : ''}
              </Text>
            </View>
          ))}
        </GlassCard>
      ) : null}

      <Modal visible={returnOpen} title="Send back for correction" onClose={() => setReturnOpen(false)}>
        <TextInput
          value={note}
          onChangeText={setNote}
          placeholder="Note to the author (required)"
          placeholderTextColor={Colors.inkSoft}
          multiline
          style={styles.noteInput}
        />
        <NeuButton
          title="Send back"
          disabled={note.trim() === '' || doReturn.isPending}
          onPress={() => run(doReturn, { id: numId, note }, () => setReturnOpen(false))}
        />
      </Modal>

      <Modal visible={reopenOpen} title="Reopen submission" onClose={() => setReopenOpen(false)}>
        <Text style={styles.confirmText}>This returns the report to draft status. Continue?</Text>
        <NeuButton
          title="Reopen"
          onPress={() => run(doReopen, { id: numId }, () => setReopenOpen(false))}
        />
      </Modal>
    </Screen>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, marginBottom: 12 },
  title: { fontSize: FontSize.lg, fontWeight: '800', color: Colors.navy },
  sub: { fontSize: FontSize.xs, color: Colors.inkSoft, marginTop: 2 },
  pastorLine: { fontSize: FontSize.sm, color: Colors.teal, marginTop: 4 },
  actions: { flexDirection: 'row', gap: 10, marginBottom: 12, flexWrap: 'wrap' },
  actionsTitle: { fontWeight: '800', color: Colors.navy, marginBottom: 8, fontSize: FontSize.base },
  revRow: { flexDirection: 'row', gap: 10, paddingVertical: 6, borderBottomWidth: 1, borderBottomColor: 'rgba(0,51,101,0.08)' },
  revAction: { width: 90, fontWeight: '700', color: Colors.teal, fontSize: FontSize.xs, textTransform: 'uppercase' },
  revMeta: { flex: 1, fontSize: FontSize.xs, color: Colors.inkSoft },
  noteInput: {
    minHeight: 88,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: 'rgba(0,51,101,0.18)',
    backgroundColor: Colors.neuBase,
    padding: 10,
    fontSize: FontSize.sm,
    color: Colors.ink,
    textAlignVertical: 'top',
    marginBottom: 12,
  },
  confirmText: { fontSize: FontSize.sm, color: Colors.ink, marginBottom: 12 },
});
