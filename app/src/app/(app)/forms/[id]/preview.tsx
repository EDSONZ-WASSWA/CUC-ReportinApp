import { Redirect, router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Radius } from '../../../../constants/theme';
import { useScreenTitles } from '../../../../features/treasury/live/useScreenTitles';
import { usePreview, useSubmission, useSubmit } from '../../../../features/forms/api';
import { PaperPanel } from '../../../../features/forms/paper/PaperPanel';
import { FormRenderer } from '../../../../features/forms/renderer/FormRenderer';
import { pickAndUploadAttachment } from '../../../../features/forms/upload';
import { label, type Answers, type FormDefinition } from '../../../../features/forms/types';
import { deviceOnline } from '../../../../lib/deviceOnline';
import { ApiError } from '../../../../lib/api';
import { useAuth } from '../../../../lib/auth';
import { ackPayload, groupWarnings, placesText } from '../../../../features/forms/groupWarnings';
import { churchNames } from '../../../../features/forms/editChangeLabel';
import { answerChurchNames } from '../../../../features/forms/naFlags';
import { NOTE_MAX, noteErrors } from '../../../../features/forms/noteErrors';
import { useConfDate } from '../../../../lib/useConfDate';
import { useTheme } from '../../../../lib/theme';
import { TreasuryProvider } from '../../../../features/treasury/live/context';
import { DepositSlips } from '../../../../features/treasury/live/DepositSlips';
import { isTreasuryDefinition } from '../../../../features/treasury/live/model';
import { isOnline } from '../../../../offline/net';
import { GlassCard } from '../../../../ui/GlassCard';
import { NeuButton } from '../../../../ui/NeuButton';
import { Screen } from '../../../../ui/Screen';
import { ErrorState, SkeletonBlock } from '../../../../ui/states';
import { asAnswers } from '../../../../features/forms/answers';
import { refusalText } from '../../../../features/treasury/refusals';

/** Up to four headline figures for the summary card: table totals first, then *total* scalars. */
function keyFigures(definition: FormDefinition | undefined, answers: Answers | undefined): { label: string; value: string }[] {
  const out: { label: string; value: string }[] = [];
  if (!definition || !answers) return out;
  const fmt = (v: unknown) => typeof v === 'number' ? v.toLocaleString() : null;

  for (const s of definition.sections) {
    if (out.length >= 4) break;
    const letter = s.letter ?? s.id ?? '';
    const data = answers[s.key];
    if (data && typeof data === 'object' && !Array.isArray(data)) {
      const totals = (data as Record<string, unknown>)._totals;
      if (totals && typeof totals === 'object') {
        for (const col of s.columns ?? []) {
          const text = fmt((totals as Record<string, unknown>)[col.key]);
          if (text !== null) { out.push({ label: `${letter} ${label(col.label)}`.trim(), value: text }); break; }
        }
        continue;
      }
      const d = data as Record<string, unknown>;
      for (const f of [...(s.fields ?? []), ...(s.items ?? []), ...(s.rows ?? [])]) {
        if (!/total/i.test(f.key)) continue;
        const text = fmt(d[f.key]);
        if (text !== null) { out.push({ label: `${letter} ${label(f.label)}`.trim(), value: text }); break; }
      }
    }
  }
  return out;
}

/**
 * Preview & submit — paper-like read-only render, blank-field markers, errors
 * block submit, warnings each need "I have checked this" (+optional note).
 */
export default function PreviewScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { t } = useTranslation();
  const cd = useConfDate();
  const { theme } = useTheme();
  const { user, can } = useAuth();
  const numId = Number(id);
  const { data: submission, error: loadError, refetch } = useSubmission(numId);
  const preview = usePreview();
  const submit = useSubmit();
  const screenDefinition = useScreenTitles(submission?.definition);

  const [ack, setAck] = useState<Record<string, boolean>>({});
  const [notes, setNotes] = useState<Record<string, string>>({});
  const [confirm, setConfirm] = useState(false);
  // L174: Preview & submit opens on the paper view; the key figures sit behind a toggle.
  const [showFigures, setShowFigures] = useState(false);
  const [submitted, setSubmitted] = useState<string | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [noteProblems, setNoteProblems] = useState<Record<string, string>>({});
  const [attaching, setAttaching] = useState(false);

  // eslint-disable-next-line react-hooks/exhaustive-deps -- run once per id
  useEffect(() => { if (numId) preview.mutate(numId); }, [numId]);

  const result = preview.data;
  const errors = (result?.violations ?? []).filter((v) => v.severity === 'error');
  // One tick and one note per warning id, the same as the edit sheet; the churches a warning fires on are named (L196).
  const warningNames = { ...answerChurchNames(submission?.answers), ...churchNames(submission?.church_rows) };
  const warnings = groupWarnings((result?.violations ?? []).filter((v) => v.severity === 'warning'), warningNames);
  const missing = new Set(result?.completeness.missing ?? []);
  const allAcked = warnings.every((w) => ack[w.id]);
  const canSubmit = missing.size === 0 && errors.length === 0 && allAcked && confirm && !submit.isPending;
  const sectionCount = (submission?.definition?.sections ?? []).filter((s) => !s.review_panel).length;
  const figures = keyFigures(submission?.definition, result?.answers);

  // L322.2: nothing is sent from an audited period.
  if (submission?.closed) return <Redirect href={`/(app)/reports/${numId}` as never} />;

  if (!submission) {
    return (
      <Screen>
        {loadError ? (
          <ErrorState message={loadError instanceof ApiError && loadError.status === 0 ? t(deviceOnline() ? 'auth.server_unavailable' : 'fill.not_on_device') : loadError.message} onRetry={() => void refetch()} />
        ) : <SkeletonBlock height={200} />}
      </Screen>
    );
  }
  // L219.1: the check needs the server; offline the stored report is still shown.
  const offline = preview.error instanceof ApiError && preview.error.status === 0;

  const doSubmit = () => {
    setSubmitError(null);
    setNoteProblems({});
    void isOnline().then((online) => {
      if (!online) {
        setSubmitError(t('fill.offline_submit_blocked'));
        return;
      }
      submit.mutate(
        {
          id: numId,
          ...ackPayload(warnings, ack, notes),
        },
        {
          onSuccess: (d) => setSubmitted(d.submission.reference_no ?? `#${d.submission.id}`),
          onError: (e) => {
            // A bad warning note is shown against its warning, not as a bare error (L195).
            const problems = noteErrors(e);
            setNoteProblems(problems);
            if (Object.keys(problems).length > 0) { setSubmitError(null); return; }
            // D63: the other treasurer sent it first.
            if (e instanceof ApiError && e.code === 'already_sent') {
              setSubmitError(t('p11.send.already_sent', { name: (e.details as { sent_by?: { name?: string } } | undefined)?.sent_by?.name ?? '' }));
              return;
            }
            setSubmitError(e instanceof ApiError && e.code === 'already_submitted' ? t('fill.already_submitted') : refusalText(e, (k, v) => t(k, v ?? {})) ?? e.message);
          },
        },
      );
    });
  };

  const treasury = isTreasuryDefinition(submission.definition);
  const slipField = submission.definition?.sign_off_requires?.find((c) => c.startsWith('attachment:'))?.slice('attachment:'.length);

  return (
    <TreasuryProvider submission={submission} editable={false}>
    <Screen>
      <Pressable accessibilityRole="button" onPress={() => (router.canGoBack() ? router.back() : router.replace('/(app)/forms' as never))}>
        <Text style={[styles.backLink, { color: theme.textSoft }]}>‹ {t('fill.back_to_form')}</Text>
      </Pressable>
      <Text style={[styles.title, { color: theme.text }]}>{t('fill.preview_submit_title')}</Text>
      <Text style={[styles.sub, { color: theme.textSoft }]}>
        {label(submission.form.title)} · {submission.period?.label} · {submission.district ?? submission.zone ?? ''}
      </Text>

      {submitted ? (
        <GlassCard style={{ marginTop: 16 }}>
          <Text style={[styles.successTitle, { color: theme.good }]}>{t('fill.submitted_title')}</Text>
          <Text style={[styles.sub, { color: theme.textSoft }]}>{t('fill.reference_number')}</Text>
          <Text style={[styles.refNo, { color: theme.text }]}>{submitted}</Text>
          <NeuButton title={t('fill.back_to_my_forms')} onPress={() => router.replace('/(app)/forms' as never)} />
        </GlassCard>
      ) : offline && submission.definition ? (
        <>
          <ErrorState message={t('fill.preview_offline')} onRetry={() => preview.mutate(numId)} />
          <GlassCard style={{ marginTop: 12 }}>
            <FormRenderer rollups={submission.rollups}
              definition={screenDefinition!}
              answers={submission.answers as Answers}
              readOnly
              autoValues={submission.auto_values}
              senderName={user?.name}
            />
          </GlassCard>
        </>
      ) : preview.isError ? (
        <ErrorState message={preview.error.message} onRetry={() => preview.mutate(numId)} />
      ) : preview.isPending || !result ? (
        <SkeletonBlock height={220} />
      ) : (
        <>
          {missing.size === 0 && errors.length === 0 ? (
            <GlassCard style={[styles.okCard, { borderColor: theme.okBorder }]}>
              <Text style={[styles.okTitle, { color: theme.good }]}>✓ {t('fill.all_sections_complete', { count: sectionCount })}</Text>
              <Text style={[styles.okSub, { color: theme.textSoft }]}>
                {warnings.length > 0
                  ? t('fill.warnings_pending', { count: warnings.length })
                  : t('fill.nothing_sent')}
              </Text>
            </GlassCard>
          ) : (
            <GlassCard style={[styles.errorCard, { borderColor: theme.dangerBorder }]}>
              <Text style={[styles.errorTitle, { color: theme.danger }]}>{t('fill.incomplete')}</Text>
              <Text style={[styles.errorText, { color: theme.text }]}>
                {missing.size > 0 ? t('fill.missing_count', { count: missing.size }) : null}
                {errors.length > 0 ? ` ${t('fill.errors_title')}` : null}
              </Text>
              <NeuButton title={t('fill.back_to_form')} variant="secondary" onPress={() => (router.canGoBack() ? router.back() : router.replace('/(app)/forms' as never))} />
            </GlassCard>
          )}

          <GlassCard style={{ marginTop: 12 }}>
            <PaperPanel
              submissionId={numId}
              details={(
                <FormRenderer rollups={submission.rollups}
                  definition={screenDefinition!}
                  answers={asAnswers(result.answers, submission.definition)}
                  readOnly
                  missing={missing}
                  autoValues={submission.auto_values}
                  senderName={user?.name}
                />
              )}
            />
            <Pressable accessibilityRole="button" accessibilityState={{ expanded: showFigures }} onPress={() => setShowFigures((v) => !v)} style={styles.figuresToggle}>
              <Text style={[styles.fullLink, { color: theme.accent }]}>
                {showFigures ? t('fill.hide_key_figures') : t('fill.show_key_figures')}
              </Text>
            </Pressable>
            {showFigures ? figures.map((f, i) => (
              <View key={i} style={[styles.figureRow, { borderBottomColor: theme.glassBorder }]}>
                <Text style={[styles.figureLabel, { color: theme.text }]} numberOfLines={1}>{f.label}</Text>
                <Text style={[styles.figureValue, { color: theme.text }]}>{f.value}</Text>
              </View>
            )) : null}
          </GlassCard>

          {(submission.recipients ?? []).length > 0 ? (
            <GlassCard style={{ marginTop: 12 }}>
              <Text style={[styles.recvTitle, { color: theme.text }]}>{t('fill.who_receives')}</Text>
              {submission.recipients!.map((r, i) => (
                <View key={i} style={[styles.recvRow, { borderBottomColor: theme.glassBorder }]}>
                  <Text style={[styles.recvLabel, { color: theme.text }]}>{r.label}</Text>
                  <View style={[styles.recvTag, { borderColor: theme.glassBorder }]}>
                    <Text style={[styles.recvTagText, { color: theme.textSoft }]}>{t(`fill.recv_${r.tag}`, r.tag)}</Text>
                  </View>
                </View>
              ))}
            </GlassCard>
          ) : null}

          {errors.length > 0 ? (
            <GlassCard style={[styles.errorCard, { borderColor: theme.dangerBorder }]}>
              <Text style={[styles.errorTitle, { color: theme.danger }]}>{t('fill.errors_title')}</Text>
              {errors.map((v, i) => <Text key={i} style={[styles.errorText, { color: theme.text }]}>• {v.message}</Text>)}
            </GlassCard>
          ) : null}

          {warnings.map((w, i) => {
            const key = w.id;
            return (
              <GlassCard key={i} style={[styles.warnCard, { borderColor: theme.warnBorder }]}>
                <Text style={[styles.warnTitle, { color: theme.warnText }]}>⚠ {w.message}{placesText(w)}</Text>
                <Pressable
                  accessibilityRole="checkbox"
                  accessibilityState={{ checked: !!ack[key] }}
                  accessibilityLabel={t('fill.checked_this')}
                  onPress={() => setAck((a) => ({ ...a, [key]: !a[key] }))}
                  style={styles.checkRow}
                >
                  <View style={[styles.checkbox, { backgroundColor: theme.inputBg, borderColor: theme.glassBorder }, ack[key] && { backgroundColor: theme.accent, borderColor: theme.accent }]}>
                    {ack[key] ? <Text style={[styles.checkmark, { color: theme.onAccent }]}>✓</Text> : null}
                  </View>
                  <Text style={[styles.checkLabel, { color: theme.text }]}>{t('fill.checked_this')}</Text>
                </Pressable>
                {ack[key] ? (
                  <TextInput
                    value={notes[key] ?? ''}
                    onChangeText={(v) => setNotes((n) => ({ ...n, [key]: v }))}
                    placeholder={t('fill.optional_note')}
                    placeholderTextColor={theme.textSoft}
                    style={[styles.note, { borderColor: theme.glassBorder, backgroundColor: theme.inputBg, color: theme.text }]}
                    accessibilityLabel={t('fill.optional_note')}
                    maxLength={NOTE_MAX}
                  />
                ) : null}
                {noteProblems[key] ? <Text accessibilityRole="alert" style={{ color: theme.danger, marginTop: 4 }}>{noteProblems[key]}</Text> : null}
              </GlassCard>
            );
          })}

          {treasury && slipField ? (
            <GlassCard style={{ marginTop: 12 }}>
              <Text style={[styles.attachTitle, { color: theme.text }]}>{t('p11.slip.title')}</Text>
              <Text style={[styles.attachLine, { color: theme.textSoft }]}>{t('p11.slip.send_without')}</Text>
              <DepositSlips submission={submission} fieldKey={slipField} mayFill={can('reports.fill.church')} />
            </GlassCard>
          ) : null}

          {!treasury && (submission.status === 'draft' || submission.status === 'returned') ? (
            <GlassCard style={{ marginTop: 12 }}>
              <Text style={[styles.attachTitle, { color: theme.text }]}>{t('fill.stamped_page')}</Text>
              {(submission.attachments ?? []).map((a) => (
                <Text key={a.id} style={[styles.attachLine, { color: theme.textSoft }]}>
                  • {a.field_key} — {a.mime === 'application/pdf' ? 'PDF' : t('fill.photo')}, {Math.round(a.size / 1024)} KB
                </Text>
              ))}
              <NeuButton
                title={attaching ? t('common.uploading') : t('fill.attach_stamped')}
                variant="secondary"
                disabled={attaching}
                onPress={() => {
                  setSubmitError(null);
                  void isOnline().then((online) => {
                    if (!online) {
                      setSubmitError(t('fill.attach_offline'));
                      return;
                    }
                    setAttaching(true);
                    pickAndUploadAttachment(numId, 'stamped_page')
                      .catch((e) => {
                        if (!(e instanceof ApiError && e.code === 'cancelled')) {
                          setSubmitError(refusalText(e, (k, v) => t(k, v ?? {})) ?? (e instanceof Error ? e.message : t('fill.upload_failed')));
                        }
                      })
                      .finally(() => setAttaching(false));
                  });
                }}
              />
            </GlassCard>
          ) : null}

          {(submission.status === 'draft' || submission.status === 'returned') ? (
            <GlassCard style={{ marginTop: 12 }}>
              <Pressable
                accessibilityRole="checkbox"
                accessibilityState={{ checked: confirm }}
                accessibilityLabel={t('fill.confirm_correct')}
                onPress={() => setConfirm((v) => !v)}
                style={styles.checkRow}
              >
                <View style={[styles.checkbox, { backgroundColor: theme.inputBg, borderColor: theme.glassBorder }, confirm && { backgroundColor: theme.accent, borderColor: theme.accent }]}>
                  {confirm ? <Text style={[styles.checkmark, { color: theme.onAccent }]}>✓</Text> : null}
                </View>
                <View style={{ flex: 1 }}>
                  <Text style={[styles.checkLabel, { color: theme.text }]}>{t('fill.confirm_correct')}</Text>
                  <Text style={[styles.confirmSub, { color: theme.textSoft }]}>
                    {t('fill.confirm_line', {
                      name: user?.name ?? '',
                      date: cd.dateTime(new Date().toISOString()),
                    })}
                  </Text>
                </View>
              </Pressable>
            </GlassCard>
          ) : null}

          {submitError ? <ErrorState message={submitError} /> : null}

          <NeuButton
            title={submit.isPending ? t('common.submitting') : t('fill.submit_report')}
            disabled={!canSubmit}
            onPress={doSubmit}
          />
          <View style={{ height: 30 }} />
        </>
      )}
    </Screen>
    </TreasuryProvider>
  );
}

const styles = StyleSheet.create({
  backLink: { fontSize: FontSize.sm, marginBottom: 6 },
  title: { fontSize: FontSize.lg, fontWeight: '800' },
  sub: { fontSize: FontSize.xs, marginTop: 2 },
  okCard: { marginTop: 14 },
  okTitle: { fontWeight: '800', fontSize: FontSize.base },
  okSub: { fontSize: FontSize.xs, marginTop: 4 },
  figureRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', paddingVertical: 10, borderBottomWidth: 1 },
  figureLabel: { flex: 1, fontSize: FontSize.sm, marginRight: 10 },
  figureValue: { fontSize: FontSize.lg, fontWeight: '800' },
  figuresToggle: { minHeight: 44, justifyContent: 'center' },
  fullLink: { fontSize: FontSize.sm, fontWeight: '700', marginTop: 12 },
  recvTitle: { fontWeight: '800', fontSize: FontSize.base, marginBottom: 6 },
  recvRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 8, borderBottomWidth: 1, gap: 10 },
  recvLabel: { flex: 1, fontSize: FontSize.sm },
  recvTag: { borderWidth: 1, borderRadius: 999, paddingHorizontal: 10, paddingVertical: 3 },
  recvTagText: { fontSize: FontSize.xs, fontWeight: '600' },
  confirmSub: { fontSize: FontSize.xs, marginTop: 2 },
  errorCard: { marginTop: 12 },
  errorTitle: { fontWeight: '800', marginBottom: 6 },
  errorText: { fontSize: FontSize.sm, marginBottom: 4 },
  warnCard: { marginTop: 12 },
  warnTitle: { fontWeight: '700', marginBottom: 8, fontSize: FontSize.sm },
  attachTitle: { fontWeight: '800', marginBottom: 8, fontSize: FontSize.base },
  attachLine: { fontSize: FontSize.xs, marginBottom: 4 },
  checkRow: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 44 },
  checkbox: {
    width: 26,
    height: 26,
    borderRadius: 6,
    borderWidth: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  checkmark: { fontWeight: '800' },
  checkLabel: { fontSize: FontSize.sm, fontWeight: '600' },
  note: {
    marginTop: 6,
    minHeight: 44,
    borderRadius: Radius.control,
    borderWidth: 1,
    paddingHorizontal: 12,
    fontSize: FontSize.sm,
  },
  actions: { flexDirection: 'row', justifyContent: 'space-between', marginTop: 18, marginBottom: 30 },
  successTitle: { fontSize: FontSize.lg, fontWeight: '800', marginBottom: 8 },
  refNo: { fontSize: FontSize.xl, fontWeight: '800', marginVertical: 10 },
});
