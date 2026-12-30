import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';

import { FontSize, Fonts, Radius } from '../../constants/theme';
import { useTheme } from '../../lib/theme';
import { Modal } from '../../ui/Modal';
import { fieldLabelForPath } from './fieldLabel';
import { isMarkConflict, markConflictSides, valueSide, type Side } from './markConflicts';
import type { Answers, FormDefinition } from './types';
import { NeuButton } from '../../ui/NeuButton';

/** One path both people changed (409 draft_conflict, D66). */
export type DraftConflict = {
  path: string;
  theirs: unknown;
  mine: unknown;
  by: { id: number; name: string | null } | null;
  at: string;
  /** A mark against a typed value (L196.5): `path` is `na_flags.<key>`, `theirs` and `mine` are the mark on each side. */
  value_path?: string;
  value?: unknown;
  /** L335: someone removed the row at `path`; "mine" restores it, "theirs" leaves it removed. */
  reason?: string;
};

export type ConflictChoice = 'theirs' | 'mine';

/** What a row holds, to tell it apart. */
const rowText = (row: unknown) => Object.entries((row ?? {}) as Record<string, unknown>)
  .filter(([k, v]) => !k.startsWith('_') && !k.endsWith('_total') && v !== null && v !== '')
  .map(([, v]) => (typeof v === 'object' ? (v as { name?: string }).name ?? '' : String(v)))
  .filter(Boolean)
  .join(' · ');

const show = (v: unknown): string => (v === null || v === undefined || v === '' ? '—' : typeof v !== 'object' ? String(v) : '_row' in v ? rowText(v) : JSON.stringify(v));

/** A row the user removed while someone else was changing it: there is no value of theirs to show. */
const removedByMe = (c: DraftConflict) => c.mine === null && c.path.split('.').pop()!.startsWith('~');

/** Asks, per field, whether to keep the other person's value or your own. */
export function ConflictModal({
  conflicts,
  definition,
  answers,
  myValueOf,
  onResolve,
  onClose,
}: {
  conflicts: DraftConflict[] | null;
  definition?: Pick<FormDefinition, 'sections'> | null;
  /** The screen's answers, to number the rows a path names by id. */
  answers?: Answers | null;
  /** Your current value at an answer path, for a mark conflict. */
  myValueOf?: (path: string) => unknown;
  onResolve: (choices: Record<string, ConflictChoice>) => void;
  onClose: () => void;
}) {
  const { t } = useTranslation();
  const { theme } = useTheme();
  const [choices, setChoices] = useState<Record<string, ConflictChoice>>({});
  const list = conflicts ?? [];
  const choose = (path: string, c: ConflictChoice) => setChoices((s) => ({ ...s, [path]: c }));
  const complete = list.length > 0 && list.every((c) => choices[c.path]);

  return (
    <Modal visible={conflicts !== null} title={t('fill.conflict_title')} onClose={onClose}>
      <Text style={[styles.hint, { color: theme.textSoft }]}>{t('fill.conflict_hint')}</Text>
      {list.map((c) => {
        const mark = isMarkConflict(c);
        const sides = mark ? markConflictSides(c, myValueOf?.(c.value_path as string)) : null;
        const name = c.by?.name ?? t('fill.conflict_someone');
        const sideText = (k: 'theirs' | 'mine', side: Side) => (side.kind === 'na'
          ? t(k === 'theirs' ? 'fill.conflict_marked_na' : 'fill.conflict_mine_na', { name })
          : side.kind === 'masked' ? t('fill.conflict_masked')
          : t(k === 'theirs' ? 'fill.conflict_typed' : 'fill.conflict_mine_typed', { name, value: show(side.value) }));
        return (
          <View key={c.path} style={[styles.row, { borderColor: theme.glassBorder }]}>
            <Text style={[styles.path, { color: theme.text }]}>{fieldLabelForPath(definition, mark ? (c.value_path as string) : c.path, answers)}</Text>
            {c.reason === 'row_removed' ? (
              <Text style={[styles.optLabel, { color: theme.textSoft }]}>{t('fill.conflict_row_removed', { name })} {rowText(c.mine)}</Text>
            ) : null}
            {(['theirs', 'mine'] as const).map((k) => {
              const on = choices[c.path] === k;
              return (
                <Pressable
                  key={k}
                  accessibilityRole="radio"
                  accessibilityState={{ selected: on }}
                  onPress={() => choose(c.path, k)}
                  style={[styles.option, { borderColor: on ? theme.accent : theme.glassBorder, backgroundColor: theme.inputBg }]}
                >
                  {c.reason === 'row_removed' ? (
                    <Text style={[styles.optValue, { color: theme.text }]}>{t(k === 'mine' ? 'fill.conflict_restore_row' : 'fill.conflict_leave_removed')}</Text>
                  ) : sides ? (
                    <Text style={[styles.optValue, { color: theme.text }]}>{sideText(k, sides[k])}</Text>
                  ) : (
                    <>
                      <Text style={[styles.optLabel, { color: theme.textSoft }]}>
                        {k === 'theirs' ? t('fill.conflict_theirs', { name }) : t('fill.conflict_mine')}
                      </Text>
                      <Text style={[styles.optValue, { color: theme.text }]}>{(() => {
                        if (k === 'mine' && removedByMe(c)) return t('forms.remove_row');
                        const s = valueSide(k === 'theirs' ? c.theirs : c.mine);
                        return s.kind === 'masked' ? t('fill.conflict_masked') : show(k === 'theirs' ? c.theirs : c.mine);
                      })()}</Text>
                    </>
                  )}
                </Pressable>
              );
            })}
          </View>
        );
      })}
      <NeuButton title={t('fill.conflict_apply')} disabled={!complete} onPress={() => { onResolve(choices); setChoices({}); }} />
    </Modal>
  );
}

const styles = StyleSheet.create({
  hint: { fontSize: FontSize.sm, fontFamily: Fonts.body, marginBottom: 10 },
  row: { borderBottomWidth: 1, paddingVertical: 8, gap: 6 },
  path: { fontFamily: Fonts.bodySemi, fontSize: FontSize.sm },
  option: { borderWidth: 1.5, borderRadius: Radius.control, padding: 10 },
  optLabel: { fontSize: FontSize.xs, fontFamily: Fonts.body },
  optValue: { fontSize: FontSize.base, fontFamily: Fonts.body },
});
