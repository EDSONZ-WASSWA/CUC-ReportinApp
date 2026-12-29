import { router, useLocalSearchParams } from 'expo-router';
import { useMemo, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../../constants/theme';
import { useScreenTitles } from '../../../features/treasury/live/useScreenTitles';
import { changesByRevision } from '../../../features/forms/historyChanges';
import { changeLine, churchNames } from '../../../features/forms/editChangeLabel';
import { answerChurchNames } from '../../../features/forms/naFlags';
import { useChanges, useRevisions, useSubmission, useWorkflowAction } from '../../../features/forms/api';
import { PaperPanel } from '../../../features/forms/paper/PaperPanel';
import { FormRenderer } from '../../../features/forms/renderer/FormRenderer';
import { ProvenanceLine } from '../../../features/forms/ProvenanceLine';
import { useConfirmSignOff } from '../../../features/signoff/api';
import { refusalText } from '../../../features/treasury/refusals';
import { awaitsSignOff, signOffConfirmations } from '../../../features/forms/signOff';
import { deviceOnline } from '../../../lib/deviceOnline';
import { formatDateTime } from '../../../lib/format';
import { label, type Submission } from '../../../features/forms/types';
import type { FieldChange } from '../../../features/forms/historyChanges';
import { downloadExport } from '../../../features/reports/download';
import { ApiError } from '../../../lib/api';
import { useAuth } from '../../../lib/auth';
import { useConfig } from '../../../lib/ConfigProvider';
import { useTheme } from '../../../lib/theme';
import { TreasuryProvider } from '../../../features/treasury/live/context';
import { declarationPaper, definitionPart, giverText, isTreasuryDefinition } from '../../../features/treasury/live/model';
import { ReportExtras } from '../../../features/treasury/live/ReportExtras';
import { GlassCard } from '../../../ui/GlassCard';
import { Modal } from '../../../ui/Modal';
import { NeuButton } from '../../../ui/NeuButton';
import { Screen } from '../../../ui/Screen';
import { SegmentedControl } from '../../../ui/SegmentedControl';
import { printDateTime } from '../../../features/forms/paper/layout';
import { StatusBadge } from '../../../ui/StatusBadge';
import { ErrorState, SkeletonBlock } from '../../../ui/states';

/** Report detail — paper-mode render, revisions timeline, workflow actions. */
export default function ReportDetailScreen() {
  const { id, part } = useLocalSearchParams<{ id: string; part?: string }>();
  const numId = Number(id);
  const { can } = useAuth();
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const { data: submission, isLoading, error, refetch } = useSubmission(numId);
  const { data: revisions } = useRevisions(numId);
  const action = useWorkflowAction;

  const [returnOpen, setReturnOpen] = useState(false);
  const [note, setNote] = useState('');
  const [actionError, setActionError] = useState<string | null>(null);
  const [confirmOpen, setConfirmOpen] = useState(false);
  const [confirmed, setConfirmed] = useState(false);
  // Prints default to English (the paper originals); the choice shows only when more than one language is enabled.
  const { config } = useConfig();
  const enabledLanguages = config.languages.enabled;
  const [exportLocale, setExportLocale] = useState<string>('en');

  const confirmSignOff = useConfirmSignOff();
  const [openRev, setOpenRev] = useState<Record<number, boolean>>({});
  // L196.10: the changes are read only when an edit row is opened, so a viewer is audited for what they open.
  const { data: changes } = useChanges(numId, !!submission && Object.values(openRev).some(Boolean));
  const grouped = useMemo(() => changesByRevision(revisions ?? [], changes ?? []), [revisions, changes]);
  const doReturn = action('return');
  const doReceived = action('received');
  const screenDefinition = useScreenTitles(submission?.definition);

  if (isLoading || !submission) {
    return (
      <Screen>
        {error ? (
          <ErrorState message={error instanceof ApiError && error.status === 0 ? t(deviceOnline() ? 'auth.server_unavailable' : 'fill.not_on_device') : error.message} onRetry={() => void refetch()} />
        ) : (
          <SkeletonBlock height={220} />
        )}
      </Screen>
    );
  }

  // Phase 1: recipients act per unit; the server says what this caller may do (submission.can).
  const canReturn = (submission.can?.return ?? can('reports.return')) && submission.status === 'submitted';
  const canReceived = (submission.can?.receive ?? can('reports.mark_received')) && submission.status === 'submitted';
  const canExport = can('reports.export');
  // D3: the pastor or an associate confirms a church treasury report (the server says whether this caller may).
  const canSignOff = awaitsSignOff(submission);

  const exportFile = async (format: 'pdf' | 'xlsx') => {
    setActionError(null);
    try {
      await downloadExport(`submissions/${numId}/${format}${exportLocale ? `?locale=${exportLocale}` : ''}`, `${submission.reference_no ?? `submission-${numId}`}.${format === 'pdf' ? 'pdf' : 'xlsx'}`);
    } catch (e) {
      setActionError(e instanceof Error ? e.message : 'Export failed');
    }
  };

  // B5: the cash declaration alone, as a portrait PDF from the same paper model.
  const exportDeclaration = async () => {
    setActionError(null);
    try {
      await downloadExport(`submissions/${numId}/pdf?part=declaration${exportLocale ? `&locale=${exportLocale}` : ''}`, `${submission.reference_no ?? `submission-${numId}`}-declaration.pdf`);
    } catch (e) {
      setActionError(e instanceof Error ? e.message : 'Export failed');
    }
  };

  const run = (mut: typeof doReturn, body: { id: number; note?: string }, after?: () => void) => {
    setActionError(null);
    mut.mutate(body, {
      onSuccess: () => { setNote(''); after?.(); },
      onError: (e) => setActionError(refusalText(e, (k, v) => t(k, v ?? {})) ?? e.message),
    });
  };

  const treasury = isTreasuryDefinition(submission.definition);

  // L316.2.3: the declaration alone, as its PDF, with the way to the whole report above it.
  if (treasury && part === 'declaration') {
    return (
      <TreasuryProvider submission={submission} editable={false}>
        <Screen>
          <View style={styles.actions}>
            <NeuButton title={t('p11.common.whole_report')} variant="secondary" onPress={() => router.setParams({ part: undefined })} />
            {canExport ? <NeuButton title={t('p11.register.declaration_pdf')} variant="secondary" onPress={() => void exportDeclaration()} /> : null}
          </View>
          {actionError ? <ErrorState message={actionError} /> : null}
          <PaperPanel
            submissionId={numId}
            locale={exportLocale}
            cut={declarationPaper}
            details={(
              <GlassCard>
                <FormRenderer definition={definitionPart(screenDefinition!, 2)} answers={submission.answers ?? {}} readOnly confirmations={signOffConfirmations(submission)} autoValues={submission.auto_values} />
              </GlassCard>
            )}
          />
        </Screen>
      </TreasuryProvider>
    );
  }

  return (
    <TreasuryProvider submission={submission} editable={false}>
    <Screen>
      <View style={styles.header}>
        <View style={{ flex: 1 }}>
          <Text style={[styles.title, { color: theme.text }]}>{label(submission.form.title)}</Text>
          <Text style={[styles.sub, { color: theme.textSoft }]}>
            {submission.period?.label} · {submission.district ?? submission.zone ?? ''} · {submission.reference_no ?? 'draft'}
          </Text>
          {submission.received_at ? <Text style={[styles.sub, { color: theme.textSoft }]}>{submission.received_by ? t('reports.received_by', { date: printDateTime(submission.received_at) ?? '', name: submission.received_by.name }) : t('reports.received', { date: printDateTime(submission.received_at) ?? '' })}</Text> : null}
        </View>
        <StatusBadge status={submission.display_status} />
      </View>

      <ProvenanceLine submission={submission} />

      {submission.pastors?.length ? (
        <GlassCard style={{ marginBottom: 12 }}>
          <Text style={[styles.actionsTitle, { color: theme.accent }]}>{t('reports.pastors')}</Text>
          {submission.pastors.map((p, i) => (
            <Text key={i} style={[styles.pastorLine, { color: theme.accent }]}>
              {p.name}{p.phone ? ` · ${p.phone}` : ''}{p.email ? ` · ${p.email}` : ''}
            </Text>
          ))}
        </GlassCard>
      ) : null}

      {submission.receipts?.length ? (
        <GlassCard style={{ marginBottom: 12 }}>
          <Text style={[styles.actionsTitle, { color: theme.accent }]}>{t('reports.receipts')}</Text>
          {submission.receipts.map((r, i) => (
            <Text key={i} style={[styles.sub, { color: theme.text }]}>
              {typeof r.unit === 'string' ? r.unit : r.unit.name ?? r.unit.key} · {t(r.source === 'auto' ? 'reports.receipt_auto' : 'reports.receipt_manual')} · {formatDateTime(r.at, i18n.language)}
            </Text>
          ))}
        </GlassCard>
      ) : null}

      {actionError ? <ErrorState message={actionError} /> : null}

      {confirmed ? (
        <GlassCard style={{ marginBottom: 12 }}>
          <Text accessibilityRole="alert" style={[styles.actionsTitle, { color: theme.good }]}>{t('signoff.confirmed_done')}</Text>
        </GlassCard>
      ) : null}

      {canSignOff ? (
        <GlassCard style={{ marginBottom: 12 }}>
          <Text style={[styles.actionsTitle, { color: theme.accent }]}>{t('signoff.confirm_title')}</Text>
          <Text style={[styles.sub, { color: theme.textSoft, marginBottom: 10 }]}>{t('signoff.confirm_hint')}</Text>
          <NeuButton title={t('signoff.confirm')} disabled={confirmSignOff.isPending} onPress={() => setConfirmOpen(true)} />
        </GlassCard>
      ) : null}

      <Modal visible={confirmOpen} title={t('signoff.confirm_ask_title')} onClose={() => setConfirmOpen(false)}>
        <Text style={[styles.sub, { color: theme.textSoft, marginBottom: 12 }]}>{t('signoff.confirm_ask_body')}</Text>
        <NeuButton
          title={confirmSignOff.isPending ? t('common.submitting') : t('signoff.confirm_ask_yes')}
          disabled={confirmSignOff.isPending}
          onPress={() => confirmSignOff.mutate(numId, {
            onSuccess: () => { setConfirmOpen(false); setConfirmed(true); setActionError(null); },
            // L305.2, L310.5: say what is missing, in words.
            onError: (e) => {
              setConfirmOpen(false);
              setActionError(e instanceof ApiError && e.code === 'deposit_slip_required' ? t('p11.slip.required_to_confirm') : refusalText(e, (k, v) => t(k, v ?? {})) ?? e.message);
            },
          })}
        />
      </Modal>

      {(canReturn || canReceived || canExport) ? (
        <View style={styles.actions}>
          {canReturn ? <NeuButton title={t('reports.send_back')} variant="secondary" onPress={() => setReturnOpen(true)} /> : null}
          {canReceived ? (
            <NeuButton
              title={t('reports.mark_received')}
              variant="secondary"
              onPress={() => run(doReceived, { id: numId })}
            />
          ) : null}
          {canExport ? <NeuButton title={t('reports.download_pdf')} variant="secondary" onPress={() => void exportFile('pdf')} /> : null}
          {canExport ? <NeuButton title={t('reports.download_xlsx')} variant="secondary" onPress={() => void exportFile('xlsx')} /> : null}
          {canExport && treasury ? <NeuButton title={t('p11.register.declaration_pdf')} variant="secondary" onPress={() => void exportDeclaration()} /> : null}
          {canExport && enabledLanguages.length > 1 ? (
            <View accessibilityLabel={t('reports.download_language')}>
              <SegmentedControl
                options={enabledLanguages.map((l) => ({ value: l, label: l.toUpperCase() }))}
                value={exportLocale}
                onChange={setExportLocale}
              />
            </View>
          ) : null}
        </View>
      ) : null}

      {treasury ? <ReportExtras submission={submission} /> : null}

      <PaperPanel
        submissionId={numId}
        locale={exportLocale}
        details={(
          <GlassCard>
            <FormRenderer definition={screenDefinition!} answers={submission.answers ?? {}} readOnly rollups={submission.rollups} confirmations={signOffConfirmations(submission)} autoValues={submission.auto_values} />
          </GlassCard>
        )}
      />

      {(revisions ?? []).length > 0 ? (
        <GlassCard style={{ marginTop: 14 }}>
          <Text style={[styles.actionsTitle, { color: theme.accent }]}>{t('reports.history')}</Text>
          {revisions!.map((r, i) => {
            const own = grouped.byRevision[i] ?? [];
            const open = openRev[i] === true;
            const canOpen = own.length > 0 || r.action === 'edit';
            return (
              <View key={i} style={[styles.revRow, { borderBottomColor: theme.glassBorder }]}>
                <Pressable
                  accessibilityRole={canOpen ? 'button' : 'text'}
                  accessibilityState={canOpen ? { expanded: open } : undefined}
                  disabled={!canOpen}
                  onPress={() => setOpenRev((s0) => ({ ...s0, [i]: !open }))}
                  style={{ minHeight: canOpen ? 44 : undefined, justifyContent: 'center' }}
                >
                  <Text style={[styles.revAction, { color: theme.accent }]}>
                    {r.action}{own.length > 0 ? ` · ${t('reports.n_field_changes', { count: own.length })}` : ''}{canOpen ? ` ${open ? '▾' : '▸'}` : ''}
                  </Text>
                  <Text style={[styles.revMeta, { color: theme.textSoft }]}>
                    {r.actor?.name ?? t('admin.system_actor')} · {formatDateTime(r.created_at, i18n.language, config.signed_in?.calendar.timezone)}{r.note ? ` — ${r.note}` : ''}
                  </Text>
                </Pressable>
                {open ? own.map((c, k) => <ChangeRow key={k} c={c} definition={submission.definition} names={{ ...answerChurchNames(submission.answers), ...churchNames(submission.church_rows) }} />) : null}
              </View>
            );
          })}
          {grouped.rest.length > 0 ? (
            <View style={[styles.revRow, { borderBottomColor: theme.glassBorder }]}>
              <Text style={[styles.revAction, { color: theme.accent }]}>{t('reports.field_changes')}</Text>
              {grouped.rest.map((c, k) => <ChangeRow key={k} c={c} definition={submission.definition} names={{ ...answerChurchNames(submission.answers), ...churchNames(submission.church_rows) }} />)}
            </View>
          ) : null}
        </GlassCard>
      ) : null}

      <Modal visible={returnOpen} title={t('reports.send_back_title')} onClose={() => setReturnOpen(false)}>
        <TextInput
          value={note}
          onChangeText={setNote}
          placeholder={t('reports.note_placeholder')}
          placeholderTextColor={theme.textSoft}
          multiline
          style={[styles.noteInput, { backgroundColor: theme.inputBg, color: theme.text, borderColor: theme.borderStrong }]}
        />
        <NeuButton
          title={t('reports.send_back')}
          disabled={note.trim() === '' || doReturn.isPending}
          onPress={() => run(doReturn, { id: numId, note }, () => setReturnOpen(false))}
        />
      </Modal>
    </Screen>
    </TreasuryProvider>
  );
}

/** One field change of an edit: the field and church, old → new, who and when (L194.11). */
function ChangeRow({ c, definition, names }: { c: FieldChange; definition: Submission['definition']; names: Record<string, string> }) {
  const { t, i18n } = useTranslation();
  const { theme } = useTheme();
  const { config } = useConfig();
  const line = changeLine(definition, { path: c.field_path, old: c.old_value, new: c.new_value }, names, t);
  const words = { loose: t('p11.givers.loose'), removed: t('p11.givers.removed') };
  const show = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : giverText(v, words) ?? (typeof v === 'object' ? JSON.stringify(v) : String(v)));
  return (
    <View style={{ paddingVertical: 6, paddingLeft: 10 }}>
      <Text style={[styles.revMeta, { color: theme.text, fontFamily: Fonts.bodySemi }]}>{line.title}</Text>
      {line.values ? <Text style={[styles.revMeta, { color: theme.textSoft }]}>{show(c.old_value)}  →  {show(c.new_value)}</Text> : null}
      <Text style={[styles.revMeta, { color: theme.textSoft }]}>
        {c.user?.name ?? t('admin.system_actor')} · {formatDateTime(c.at, i18n.language, config.signed_in?.calendar.timezone)}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, marginBottom: 12 },
  title: { fontSize: FontSize.lg, fontFamily: Fonts.headingExtra },
  sub: { fontSize: FontSize.xs, fontFamily: Fonts.body, marginTop: 2 },
  pastorLine: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 4 },
  actions: { flexDirection: 'row', gap: 10, marginBottom: 12, flexWrap: 'wrap' },
  actionsTitle: { fontFamily: Fonts.heading, marginBottom: 8, fontSize: FontSize.base },
  // A column: the revision line first, its field changes underneath (side by side they ran off a phone's width).
  revRow: { paddingVertical: 6, borderBottomWidth: 1 },
  revAction: { width: 90, fontFamily: Fonts.bodySemi, fontSize: FontSize.xs, textTransform: 'uppercase' },
  revMeta: { flex: 1, fontSize: FontSize.xs, fontFamily: Fonts.body },
  noteInput: {
    minHeight: 88,
    borderRadius: Radius.control,
    borderWidth: 1,
    padding: 10,
    fontSize: FontSize.sm,
    fontFamily: Fonts.body,
    textAlignVertical: 'top',
    marginBottom: 12,
  },
  confirmText: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 12 },
});
