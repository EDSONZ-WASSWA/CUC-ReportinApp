import { router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { Colors, FontSize, Radius } from '../../../../constants/theme';
import { usePreview, useSubmission, useSubmit } from '../../../../features/forms/api';
import { FormRenderer } from '../../../../features/forms/renderer/FormRenderer';
import { pickAndUploadAttachment } from '../../../../features/forms/upload';
import { label, type Violation } from '../../../../features/forms/types';
import { ApiError } from '../../../../lib/api';
import { useTheme } from '../../../../lib/theme';
import { isOnline } from '../../../../offline/net';
import { GlassCard } from '../../../../ui/GlassCard';
import { NeuButton } from '../../../../ui/NeuButton';
import { Screen } from '../../../../ui/Screen';
import { ErrorState, SkeletonBlock } from '../../../../ui/states';

/**
 * Preview & submit — paper-like read-only render, blank-field markers, errors
 * block submit, warnings each need "I have checked this" (+optional note).
 */
export default function PreviewScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { t } = useTranslation();
  const { theme } = useTheme();
  const numId = Number(id);
  const { data: submission } = useSubmission(numId);
  const preview = usePreview();
  const submit = useSubmit();

  const [ack, setAck] = useState<Record<string, boolean>>({});
  const [notes, setNotes] = useState<Record<string, string>>({});
  const [submitted, setSubmitted] = useState<string | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [attaching, setAttaching] = useState(false);

  // eslint-disable-next-line react-hooks/exhaustive-deps -- run once per id
  useEffect(() => { if (numId) preview.mutate(numId); }, [numId]);

  const result = preview.data;
  const errors = (result?.violations ?? []).filter((v) => v.severity === 'error');
  const warnings = (result?.violations ?? []).filter((v) => v.severity === 'warning');
  const missing = new Set(result?.completeness.missing ?? []);
  const allAcked = warnings.every((w) => ack[warningKey(w)]);
  const canSubmit = missing.size === 0 && errors.length === 0 && allAcked && !submit.isPending;

  if (!submission) return <Screen><SkeletonBlock height={200} /></Screen>;

  const doSubmit = () => {
    setSubmitError(null);
    void isOnline().then((online) => {
      if (!online) {
        setSubmitError(t('fill.offline_submit_blocked'));
        return;
      }
      submit.mutate(
        {
          id: numId,
          acknowledged_warnings: warnings.filter((w) => ack[warningKey(w)]).map(warningKey),
          warning_notes: Object.fromEntries(Object.entries(notes).filter(([, v]) => v.trim() !== '')),
        },
        {
          onSuccess: (d) => setSubmitted(d.submission.reference_no ?? `#${d.submission.id}`),
          onError: (e) => setSubmitError(
            e instanceof ApiError && e.code === 'already_submitted'
              ? t('fill.already_submitted')
              : e.message,
          ),
        },
      );
    });
  };

  return (
    <Screen>
      <Text style={[styles.title, { color: theme.text }]}>{t('fill.preview_title', { title: label(submission.form.title) })}</Text>
      <Text style={[styles.sub, { color: theme.textSoft }]}>{submission.period?.label} · {submission.district ?? submission.zone ?? ''}</Text>

      {submitted ? (
        <GlassCard style={{ marginTop: 16 }}>
          <Text style={styles.successTitle}>{t('fill.submitted_title')}</Text>
          <Text style={[styles.sub, { color: theme.textSoft }]}>{t('fill.reference_number')}</Text>
          <Text style={[styles.refNo, { color: theme.text }]}>{submitted}</Text>
          <NeuButton title={t('fill.back_to_my_forms')} onPress={() => router.replace('/(app)/forms' as never)} />
        </GlassCard>
      ) : preview.isError ? (
        <ErrorState message={preview.error.message} />
      ) : preview.isPending || !result ? (
        <SkeletonBlock height={220} />
      ) : (
        <>
          <GlassCard style={{ marginTop: 14 }}>
            <FormRenderer
              definition={submission.definition!}
              answers={result.answers}
              readOnly
              missing={missing}
            />
          </GlassCard>

          {missing.size > 0 ? (
            <GlassCard style={styles.errorCard}>
              <Text style={styles.errorTitle}>{t('fill.incomplete')}</Text>
              <Text style={[styles.errorText, { color: theme.text }]}>
                {t('fill.missing_count', { count: missing.size })}
              </Text>
              <NeuButton title={t('fill.back_to_form')} variant="secondary" onPress={() => router.back()} />
            </GlassCard>
          ) : null}

          {errors.length > 0 ? (
            <GlassCard style={styles.errorCard}>
              <Text style={styles.errorTitle}>{t('fill.errors_title')}</Text>
              {errors.map((v, i) => <Text key={i} style={[styles.errorText, { color: theme.text }]}>• {v.message}</Text>)}
            </GlassCard>
          ) : null}

          {warnings.map((w, i) => {
            const key = warningKey(w);
            return (
              <GlassCard key={i} style={styles.warnCard}>
                <Text style={styles.warnTitle}>⚠ {w.message}</Text>
                <Pressable
                  accessibilityRole="checkbox"
                  accessibilityState={{ checked: !!ack[key] }}
                  accessibilityLabel={t('fill.checked_this')}
                  onPress={() => setAck((a) => ({ ...a, [key]: !a[key] }))}
                  style={styles.checkRow}
                >
                  <View style={[styles.checkbox, { backgroundColor: theme.inputBg, borderColor: theme.glassBorder }, ack[key] && styles.checkboxOn]}>
                    {ack[key] ? <Text style={styles.checkmark}>✓</Text> : null}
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
                  />
                ) : null}
              </GlassCard>
            );
          })}

          {(submission.status === 'draft' || submission.status === 'returned') ? (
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
                          setSubmitError(e instanceof Error ? e.message : t('fill.upload_failed'));
                        }
                      })
                      .finally(() => setAttaching(false));
                  });
                }}
              />
            </GlassCard>
          ) : null}

          {submitError ? <ErrorState message={submitError} /> : null}

          <View style={styles.actions}>
            <NeuButton title={t('fill.back_to_form')} variant="secondary" onPress={() => router.back()} />
            <NeuButton
              title={submit.isPending ? t('common.submitting') : t('fill.submit_report')}
              disabled={!canSubmit}
              onPress={doSubmit}
            />
          </View>
        </>
      )}
    </Screen>
  );
}

function warningKey(v: Violation): string {
  return `${v.id}${v.row ? `:${v.row}` : ''}`;
}

const styles = StyleSheet.create({
  title: { fontSize: FontSize.lg, fontWeight: '800' },
  sub: { fontSize: FontSize.xs, marginTop: 2 },
  errorCard: { borderColor: 'rgba(178,59,59,0.5)', marginTop: 12 },
  errorTitle: { fontWeight: '800', color: Colors.danger, marginBottom: 6 },
  errorText: { fontSize: FontSize.sm, marginBottom: 4 },
  warnCard: { borderColor: 'rgba(178,106,0,0.5)', marginTop: 12 },
  warnTitle: { fontWeight: '700', color: Colors.warning, marginBottom: 8, fontSize: FontSize.sm },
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
  checkboxOn: { backgroundColor: Colors.teal, borderColor: Colors.teal },
  checkmark: { color: Colors.white, fontWeight: '800' },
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
  successTitle: { fontSize: FontSize.lg, fontWeight: '800', color: Colors.success, marginBottom: 8 },
  refNo: { fontSize: FontSize.xl, fontWeight: '800', marginVertical: 10 },
});
