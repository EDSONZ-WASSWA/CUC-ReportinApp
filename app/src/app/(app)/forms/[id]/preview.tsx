import { router, useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { Colors, FontSize, Radius } from '../../../../constants/theme';
import { usePreview, useSubmission, useSubmit } from '../../../../features/forms/api';
import { FormRenderer } from '../../../../features/forms/renderer/FormRenderer';
import { pickAndUploadAttachment } from '../../../../features/forms/upload';
import { label, type Violation } from '../../../../features/forms/types';
import { ApiError } from '../../../../lib/api';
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
        setSubmitError('You are offline — submitting requires a connection. Your draft is saved on this device.');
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
              ? 'This report was already submitted by another pastor.'
              : e.message,
          ),
        },
      );
    });
  };

  return (
    <Screen>
      <Text style={styles.title}>Preview — {label(submission.form.title)}</Text>
      <Text style={styles.sub}>{submission.period?.label} · {submission.district ?? submission.zone ?? ''}</Text>

      {submitted ? (
        <GlassCard style={{ marginTop: 16 }}>
          <Text style={styles.successTitle}>Submitted</Text>
          <Text style={styles.sub}>Reference number</Text>
          <Text style={styles.refNo}>{submitted}</Text>
          <NeuButton title="Back to My Forms" onPress={() => router.replace('/(app)/forms' as never)} />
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
              <Text style={styles.errorTitle}>Incomplete</Text>
              <Text style={styles.errorText}>
                {missing.size} required field{missing.size === 1 ? '' : 's'} still blank — go back and fill them.
              </Text>
              <NeuButton title="Back to form" variant="secondary" onPress={() => router.back()} />
            </GlassCard>
          ) : null}

          {errors.length > 0 ? (
            <GlassCard style={styles.errorCard}>
              <Text style={styles.errorTitle}>Errors — must fix before submitting</Text>
              {errors.map((v, i) => <Text key={i} style={styles.errorText}>• {v.message}</Text>)}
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
                  onPress={() => setAck((a) => ({ ...a, [key]: !a[key] }))}
                  style={styles.checkRow}
                >
                  <View style={[styles.checkbox, ack[key] && styles.checkboxOn]}>
                    {ack[key] ? <Text style={styles.checkmark}>✓</Text> : null}
                  </View>
                  <Text style={styles.checkLabel}>I have checked this</Text>
                </Pressable>
                {ack[key] ? (
                  <TextInput
                    value={notes[key] ?? ''}
                    onChangeText={(t) => setNotes((n) => ({ ...n, [key]: t }))}
                    placeholder="Optional note"
                    placeholderTextColor={Colors.inkSoft}
                    style={styles.note}
                  />
                ) : null}
              </GlassCard>
            );
          })}

          {(submission.status === 'draft' || submission.status === 'returned') ? (
            <GlassCard style={{ marginTop: 12 }}>
              <Text style={styles.attachTitle}>Stamped page (optional)</Text>
              {(submission.attachments ?? []).map((a) => (
                <Text key={a.id} style={styles.attachLine}>
                  • {a.field_key} — {a.mime === 'application/pdf' ? 'PDF' : 'photo'}, {Math.round(a.size / 1024)} KB
                </Text>
              ))}
              <NeuButton
                title={attaching ? 'Uploading…' : 'Attach photo of stamped page'}
                variant="secondary"
                disabled={attaching}
                onPress={() => {
                  setSubmitError(null);
                  void isOnline().then((online) => {
                    if (!online) {
                      setSubmitError('Attachments upload online only — reconnect and try again.');
                      return;
                    }
                    setAttaching(true);
                    pickAndUploadAttachment(numId, 'stamped_page')
                      .catch((e) => {
                        if (!(e instanceof ApiError && e.code === 'cancelled')) {
                          setSubmitError(e instanceof Error ? e.message : 'Upload failed');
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
            <NeuButton title="Back to form" variant="secondary" onPress={() => router.back()} />
            <NeuButton
              title={submit.isPending ? 'Submitting…' : 'Submit report'}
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
  title: { fontSize: FontSize.lg, fontWeight: '800', color: Colors.navy },
  sub: { fontSize: FontSize.xs, color: Colors.inkSoft, marginTop: 2 },
  errorCard: { borderColor: 'rgba(178,59,59,0.5)', marginTop: 12 },
  errorTitle: { fontWeight: '800', color: Colors.danger, marginBottom: 6 },
  errorText: { color: Colors.ink, fontSize: FontSize.sm, marginBottom: 4 },
  warnCard: { borderColor: 'rgba(178,106,0,0.5)', marginTop: 12 },
  warnTitle: { fontWeight: '700', color: Colors.warning, marginBottom: 8, fontSize: FontSize.sm },
  attachTitle: { fontWeight: '800', color: Colors.navy, marginBottom: 8, fontSize: FontSize.base },
  attachLine: { fontSize: FontSize.xs, color: Colors.inkSoft, marginBottom: 4 },
  checkRow: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 44 },
  checkbox: {
    width: 26,
    height: 26,
    borderRadius: 6,
    borderWidth: 1,
    borderColor: 'rgba(0,51,101,0.3)',
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: Colors.white,
  },
  checkboxOn: { backgroundColor: Colors.teal, borderColor: Colors.teal },
  checkmark: { color: Colors.white, fontWeight: '800' },
  checkLabel: { fontSize: FontSize.sm, color: Colors.ink, fontWeight: '600' },
  note: {
    marginTop: 6,
    minHeight: 44,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: 'rgba(0,51,101,0.18)',
    backgroundColor: Colors.neuBase,
    paddingHorizontal: 12,
    fontSize: FontSize.sm,
    color: Colors.ink,
  },
  actions: { flexDirection: 'row', justifyContent: 'space-between', marginTop: 18, marginBottom: 30 },
  successTitle: { fontSize: FontSize.lg, fontWeight: '800', color: Colors.success, marginBottom: 8 },
  refNo: { fontSize: FontSize.xl, fontWeight: '800', color: Colors.navy, marginVertical: 10 },
});
