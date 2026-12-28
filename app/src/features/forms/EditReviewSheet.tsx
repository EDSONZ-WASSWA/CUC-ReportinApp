import { useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { Modal } from '../../ui/Modal';
import { NeuButton } from '../../ui/NeuButton';
import { fieldLabelForPath } from './fieldLabel';
import { NOTE_MAX } from './noteErrors';
import { changeLine } from './editChangeLabel';
import { groupWarnings, rowName } from './groupWarnings';
import type { FormDefinition } from './types';

/** The answer of `POST /submissions/{id}/edits` with `dry_run: true` (L182). */
export type EditReview = {
  missing: string[];
  /** The Preview violation shape (L194.4); `row` names the church a finding fires on. */
  errors: { id: string; message: string; severity?: string; code?: string; path?: string | null; row?: string | null }[];
  warnings: { id: string; message: string; severity?: string; code?: string; path?: string | null; row?: string | null }[];
  /** `derived` marks a figure the server worked out from the typed ones, such as a total (L194.5). */
  changes: { path: string; old: unknown; new: unknown; derived?: boolean }[];
};

const show = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));

/**
 * One sheet before an edit of a sent report is saved (L182): the changes old to new, the errors and missing
 * fields that block saving, and each warning with "I have checked this" and an optional note, as in Preview.
 */
export function EditReviewSheet({ review, definition, names = {}, noteProblems = {}, saving, error, onConfirm, onClose }: {
  review: EditReview | null;
  definition?: Pick<FormDefinition, 'sections'> | null;
  /** Church names by row key, for church-table paths. */
  names?: Record<string, string>;
  /** Note problems from the server, by warning id (`422 validation_failed`, L195). */
  noteProblems?: Record<string, string>;
  saving: boolean;
  error: string | null;
  onConfirm: (acknowledged: string[], notes: Record<string, string>) => void;
  onClose: () => void;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [ack, setAck] = useState<Record<string, boolean>>({});
  const [notes, setNotes] = useState<Record<string, string>>({});

  // The server lists a warning once for every row it fires on, all with the same id, and a tick answers the id. One block per id,
  // with how many places it fires on, so the same words do not repeat and one tick does not fill the screen with ticks.
  const typed = (review?.changes ?? []).filter((c) => !c.derived);
  const derived = (review?.changes ?? []).filter((c) => c.derived);
  const changeRow = (c: EditReview['changes'][number], isDerived: boolean) => {
    const line = changeLine(definition, c, names, t);
    return (
      <View key={c.path} style={[styles.change, { borderColor: theme.glassBorder }]}>
        <Text style={[styles.label, { color: theme.text }]}>{isDerived && line.values ? t('reports.edit_total', { field: line.title }) : line.title}</Text>
        {line.values ? (
          <Text style={[styles.values, { color: theme.textSoft }]}>
            <Text style={{ textDecorationLine: 'line-through' }}>{show(c.old)}</Text>
            {'  →  '}
            <Text style={{ color: theme.text, fontFamily: Fonts.bodySemi }}>{show(c.new)}</Text>
          </Text>
        ) : null}
      </View>
    );
  };
  const warnings = groupWarnings(review?.warnings, names);
  const blocking = (review?.errors.length ?? 0) + (review?.missing.length ?? 0);
  const allChecked = warnings.every((w) => ack[w.id]);
  const canSave = !!review && blocking === 0 && allChecked && !saving;

  return (
    <Modal visible={review !== null} title={t('reports.edit_review_title')} onClose={onClose}>
      <ScrollView style={styles.scroll} keyboardShouldPersistTaps="handled">
        {review && review.changes.length === 0 ? <Text style={[styles.hint, { color: theme.textSoft }]}>{t('reports.edit_no_changes')}</Text> : null}
        {typed.map((c) => changeRow(c, false))}
        {derived.length > 0 ? (
          <Text style={[styles.derivedHead, { color: theme.textSoft }]} accessibilityRole="header">{t('reports.edit_derived')}</Text>
        ) : null}
        {derived.map((c) => changeRow(c, true))}

        {blocking > 0 ? (
          <View style={[styles.block, { borderColor: theme.danger }]} accessibilityRole="alert">
            <Text style={[styles.blockTitle, { color: theme.danger }]}>{t('reports.edit_blocking')}</Text>
            {review?.errors.map((e, i) => {
              const place = rowName(e.row, names);
              return <Text key={`${e.id}-${i}`} style={[styles.hint, { color: theme.text }]}>• {e.message}{place ? ` (${place})` : ''}</Text>;
            })}
            {review?.missing.map((m) => (
              <Text key={m} style={[styles.hint, { color: theme.text }]}>• {t('reports.edit_missing', { field: fieldLabelForPath(definition, m) })}</Text>
            ))}
          </View>
        ) : null}

        {warnings.map((w) => (
          <View key={w.id} style={[styles.block, { borderColor: theme.warnBorder }]}>
            <Text style={[styles.blockTitle, { color: theme.warnText }]}>⚠ {w.message}{w.places.length > 0 ? ` (${w.places.join(', ')})` : w.count > 1 ? ` (×${w.count})` : ''}</Text>
            <Pressable
              accessibilityRole="checkbox"
              accessibilityState={{ checked: !!ack[w.id] }}
              accessibilityLabel={t('fill.checked_this')}
              onPress={() => setAck((a) => ({ ...a, [w.id]: !a[w.id] }))}
              style={styles.checkRow}
            >
              <View style={[styles.checkbox, { backgroundColor: theme.inputBg, borderColor: theme.glassBorder }, ack[w.id] && { backgroundColor: theme.accent, borderColor: theme.accent }]}>
                {ack[w.id] ? <Text style={{ color: theme.onAccent }}>✓</Text> : null}
              </View>
              <Text style={[styles.hint, { color: theme.text, flex: 1 }]}>{t('fill.checked_this')}</Text>
            </Pressable>
            {ack[w.id] ? (
              <TextInput
                value={notes[w.id] ?? ''}
                onChangeText={(v) => setNotes((n) => ({ ...n, [w.id]: v }))}
                placeholder={t('fill.optional_note')}
                placeholderTextColor={theme.textSoft}
                accessibilityLabel={t('fill.optional_note')}
                maxLength={NOTE_MAX}
                style={[styles.note, { borderColor: theme.glassBorder, backgroundColor: theme.inputBg, color: theme.text }]}
              />
            ) : null}
            {noteProblems[w.id] ? <Text accessibilityRole="alert" style={[styles.hint, { color: theme.danger, marginTop: 4 }]}>{noteProblems[w.id]}</Text> : null}
          </View>
        ))}
        {error ? <Text accessibilityRole="alert" style={[styles.hint, { color: theme.danger, marginTop: 8 }]}>{error}</Text> : null}
      </ScrollView>
      <View style={styles.actions}>
        <NeuButton title={t('common.cancel')} variant="secondary" onPress={onClose} disabled={saving} />
        <NeuButton
          title={saving ? t('forms.saving') : t('reports.save_changes')}
          disabled={!canSave}
          onPress={() => onConfirm(
            warnings.map((w) => w.id),
            Object.fromEntries(Object.entries(notes).filter(([k, v]) => ack[k] && v.trim() !== '')),
          )}
        />
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  scroll: { maxHeight: 420 },
  hint: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 4 },
  change: { borderBottomWidth: StyleSheet.hairlineWidth, paddingVertical: 8 },
  derivedHead: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, marginTop: 12 },
  label: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi },
  values: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginTop: 2 },
  block: { borderWidth: 1, borderRadius: Radius.control, padding: 10, marginTop: 10 },
  blockTitle: { fontSize: FontSize.sm, fontFamily: Fonts.bodySemi, marginBottom: 4 },
  checkRow: { minHeight: 44, flexDirection: 'row', alignItems: 'center', gap: 10 },
  checkbox: { width: 24, height: 24, borderRadius: 6, borderWidth: 1, alignItems: 'center', justifyContent: 'center' },
  note: { minHeight: 44, borderWidth: 1, borderRadius: Radius.control, paddingHorizontal: 10, fontSize: FontSize.sm, fontFamily: Fonts.body },
  actions: { flexDirection: 'row', justifyContent: 'flex-end', gap: 10, marginTop: 14, flexWrap: 'wrap' },
});
