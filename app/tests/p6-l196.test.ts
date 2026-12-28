import { describe, expect, it } from 'vitest';

import { canSaveEdit, classifyEditFailure, hiddenCount, hiddenProblemsCount, toReview } from '../src/features/forms/editReview';
import { placesText } from '../src/features/forms/groupWarnings';
import {
  coveredByMark, dropCovered, isMarkConflict, keepsTheirsMasked, valueSide, markConflictSides, markKey, resolveMarkConflict, settleMarks, type MarkConflict,
} from '../src/features/forms/markConflicts';
import { churchStatus, shownStatus } from '../src/features/forms/churchStatus';
import { itemKey } from '../src/features/forms/myFormsModel';
import type { FieldDef, MyFormItem } from '../src/features/forms/types';

describe('M1: a failed edit call is classified the same for the dry run and the real edit', () => {
  it('edit_conflict names who changed the report', () => {
    expect(classifyEditFailure({ code: 'edit_conflict', details: { paths: [{ path: 'a.b', by: { name: 'Pastor Sam' } }] } })).toEqual({ kind: 'conflict', by: 'Pastor Sam' });
    expect(classifyEditFailure({ code: 'edit_conflict' })).toEqual({ kind: 'conflict', by: null });
  });
  it('unacknowledged warnings carry the new list; anything else is other', () => {
    const warnings = [{ id: 'w', message: 'm' }];
    expect(classifyEditFailure({ code: 'warnings_unacknowledged', details: { warnings } })).toEqual({ kind: 'warnings', warnings });
    expect(classifyEditFailure({ code: 'validation_failed' })).toEqual({ kind: 'other' });
    expect(classifyEditFailure(null)).toEqual({ kind: 'other' });
  });
});

describe('M2: a mark inside a block names the block', () => {
  it('uses the full path inside a block and the bare key outside', () => {
    expect(markKey('stats', 'visits')).toBe('visits');
    expect(markKey('stats.church_2.main', 'halls')).toBe('stats.church_2.halls');
  });
  it('two churches\' blocks give two different keys', () => {
    expect(markKey('stats.church_2.main', 'halls')).not.toBe(markKey('stats.church_3.main', 'halls'));
  });
});

describe('M3: a mark toggled again while its save is in flight is not lost', () => {
  it('mark, save in flight, unmark, save returns: the next flush carries false', () => {
    const sent = { X: true }; // the first flush sent the mark
    const touchedNow = { X: false }; // the user lifted it before the save returned
    const s = settleMarks(sent, touchedNow);
    expect(s.touched).toEqual({ X: false });
    expect(s.paths).toEqual(['na_flags.X']);
  });
  it('a mark that was not touched again is settled', () => {
    expect(settleMarks({ X: true }, { X: true })).toEqual({ touched: {}, paths: [] });
  });
  it('keys touched for the first time during the flight stay', () => {
    expect(settleMarks({ X: true }, { X: true, Y: true })).toEqual({ touched: { Y: true }, paths: ['na_flags.Y'] });
  });
});

describe('M4: a mark and a typed value on one field', () => {
  it('a block conflict has a three-part mark path and a four-part value path', () => {
    const c: MarkConflict = { path: 'na_flags.stats.church_2.halls', theirs: true, mine: false, value_path: 'stats.church_2.main.halls', value: null };
    expect(isMarkConflict(c)).toBe(true);
    expect(resolveMarkConflict(c, 'mine', 3)).toMatchObject({ key: 'stats.church_2.halls', valuePath: 'stats.church_2.main.halls', paths: ['na_flags.stats.church_2.halls', 'stats.church_2.main.halls'] });
  });
  const conflict: MarkConflict = { path: 'na_flags.visits', theirs: true, mine: false, value_path: 'stats.visits', value: null, by: { id: 2, name: 'Grace' }, at: '2026-12-01' };
  const typed: MarkConflict = { ...conflict, theirs: false, mine: true, value: 14 };
  it('is recognised by the mark path and the value path', () => {
    expect(isMarkConflict(conflict)).toBe(true);
    expect(isMarkConflict({ path: 'stats.visits', theirs: 4 })).toBe(false);
    expect(isMarkConflict({ path: 'na_flags.visits', theirs: true })).toBe(false);
  });
  it('the dialog shows the mark against the typed value, either way round', () => {
    expect(markConflictSides(conflict, 9)).toEqual({ theirs: { kind: 'na' }, mine: { kind: 'value', value: 9 } });
    expect(markConflictSides(typed, 9)).toEqual({ theirs: { kind: 'value', value: 14 }, mine: { kind: 'na' } });
  });
  it('keeping the value re-sends the lifted mark and the value path, both resolved', () => {
    const r = resolveMarkConflict(conflict, 'mine', 9);
    expect(r).toMatchObject({ key: 'visits', mark: false, valuePath: 'stats.visits', value: 9, paths: ['na_flags.visits', 'stats.visits'], resolved: ['na_flags.visits', 'stats.visits'] });
  });
  it('keeping the mark re-sends only the mark path', () => {
    const r = resolveMarkConflict(conflict, 'theirs', 9);
    expect(r).toMatchObject({ mark: true, paths: ['na_flags.visits'], resolved: ['na_flags.visits'] });
    expect(resolveMarkConflict(typed, 'mine', 9)).toMatchObject({ mark: true, paths: ['na_flags.visits'] });
  });
  it('taking their typed value lifts the mark and keeps their value', () => {
    expect(resolveMarkConflict(typed, 'theirs', 9)).toMatchObject({ mark: false, value: 14, paths: ['na_flags.visits', 'stats.visits'] });
  });
  it('loop guard: an answer path under a mark the server holds leaves the dirty set', () => {
    const marks = { visits: true };
    expect(coveredByMark('stats.visits', marks)).toBe(true);
    expect(coveredByMark('stats.other', marks)).toBe(false);
    expect(dropCovered(['stats.visits', 'stats.other', 'na_flags.visits'], marks)).toEqual({ kept: ['stats.other', 'na_flags.visits'], dropped: ['stats.visits'] });
    expect(dropCovered(['stats.visits'], { visits: false }).dropped).toEqual([]);
  });
  it('a block mark covers only that block\'s value', () => {
    const marks = { 'stats.church_2.halls': true };
    expect(dropCovered(['stats.church_2.main.halls', 'stats.church_3.main.halls', 'stats.church_2.main.pews'], marks))
      .toEqual({ kept: ['stats.church_3.main.halls', 'stats.church_2.main.pews'], dropped: ['stats.church_2.main.halls'] });
    expect(coveredByMark('stats.church_2.halls', marks)).toBe(false);
  });
});

describe('m3: problems in parts the editor cannot see block the edit', () => {
  const base = { missing: [], errors: [], warnings: [], changes: [] };
  it('counts the hidden problems and blocks Save', () => {
    const r = toReview({ ...base, hidden: { missing: 1, errors: 0, warnings: 2 } });
    expect(hiddenCount(r)).toBe(3);
    expect(canSaveEdit(r, () => true, false)).toBe(false);
  });
  it('no hidden problems: Save needs every warning ticked and no errors', () => {
    const w = { ...base, warnings: [{ id: 'a', message: 'm' }, { id: 'a', message: 'm' }] };
    expect(hiddenCount(toReview(base))).toBe(0);
    expect(canSaveEdit(toReview(w), () => false, false)).toBe(false);
    expect(canSaveEdit(toReview(w), () => true, false)).toBe(true);
    expect(canSaveEdit(toReview(w), () => true, true)).toBe(false);
    expect(canSaveEdit(toReview({ ...base, errors: [{ path: 'x', message: 'e' }] as never }), () => true, false)).toBe(false);
  });
});

describe('L196.10', () => {
  const col = (o: Record<string, unknown>) => ({ type: 'integer', ...o }) as unknown as FieldDef;
  it('no required column: a typed cell counts, a calculated or read-only one does not', () => {
    const cols = [col({ key: 'a' }), col({ key: 'sum', calc: 'a+1' }), col({ key: 'carried', read_only: true })];
    expect(churchStatus({ a: 3 }, cols)).toBe('filled');
    expect(churchStatus({ carried: 5 }, cols)).toBe('not_started');
    expect(churchStatus({ sum: 4 }, cols)).toBe('not_started');
  });
  it('required columns keep read-only ones', () => {
    const cols = [col({ key: 'a', required: true }), col({ key: 'carried', required: true, read_only: true })];
    expect(churchStatus({ a: 1 }, cols)).toBe('started');
    expect(churchStatus({ a: 1, carried: 2 }, cols)).toBe('filled');
  });
  it('a column hidden by its visible_if is skipped', () => {
    const cols = [col({ key: 'a', required: true }), col({ key: 'why', required: true, visible_if: '$a == 0' })];
    expect(churchStatus({ a: 5 }, cols)).toBe('filled');
    expect(churchStatus({ a: 0 }, cols)).toBe('started');
  });
  it('the server\'s needs_correction is shown as it is', () => {
    expect(shownStatus({}, [], 'church_3', [{ church_id: 3, name: 'K', status: 'needs_correction' }], false)).toBe('needs_correction');
  });
  it('a report item key carries the subject, so two subjects of one form and period differ', () => {
    const mk = (id: number) => ({
      form: { key: 'f', title: 'F', cycle: 'monthly' }, period: { id: 1, label: 'M', due_on: '2026-04-05' },
      submission_id: null, display_status: 'not_started', completeness_pct: 0, subject: { type: 'district', id },
    }) as unknown as MyFormItem;
    expect(itemKey(mk(1))).not.toBe(itemKey(mk(2)));
  });
  it('an id with named and unnamed findings shows both', () => {
    expect(placesText({ places: ['Kireka', 'Matugga'], count: 2 })).toBe(' (Kireka, Matugga, ×2)');
    expect(placesText({ places: ['Kireka'], count: 0 })).toBe(' (Kireka)');
    expect(placesText({ places: [], count: 3 })).toBe(' (×3)');
    expect(placesText({ places: [], count: 1 })).toBe('');
  });
});

describe('masked conflict values and hidden_problems', () => {
  const masked: MarkConflict = { path: 'na_flags.halls', theirs: false, mine: true, value_path: 'main.halls', value: '•••', by: null };
  it('a masked value is a value you cannot see, not the dots', () => {
    expect(markConflictSides(masked, 3).theirs).toEqual({ kind: 'masked' });
    expect(markConflictSides({ ...masked, theirs: true, mine: false, value: null }, '•••').mine).toEqual({ kind: 'masked' });
    expect(valueSide('•••')).toEqual({ kind: 'masked' });
    expect(valueSide(5)).toEqual({ kind: 'value', value: 5 });
  });
  it('keeping a masked value never sends the dots as an answer', () => {
    const r = resolveMarkConflict(masked, 'theirs', 3);
    expect(r.skipValue).toBe(true);
    expect(r.value).toBeUndefined();
    expect(r.paths).toEqual(['na_flags.halls']);
    expect(resolveMarkConflict(masked, 'mine', 3)).toMatchObject({ mark: true, paths: ['na_flags.halls'], skipValue: false });
  });
  it('a plain two-values conflict with a masked "theirs" sends nothing for the path', () => {
    expect(keepsTheirsMasked({ theirs: '•••' }, 'theirs')).toBe(true);
    expect(keepsTheirsMasked({ theirs: '•••' }, 'mine')).toBe(false);
    expect(keepsTheirsMasked({ theirs: 5 }, 'theirs')).toBe(false);
  });
  it('the re-send shapes match the contract', () => {
    const c: MarkConflict = { path: 'na_flags.halls', theirs: true, mine: false, value_path: 'main.halls', value: 3 };
    expect(resolveMarkConflict(c, 'theirs', 9)).toMatchObject({ key: 'halls', mark: true, paths: ['na_flags.halls'] });
    expect(resolveMarkConflict(c, 'mine', 9)).toMatchObject({ key: 'halls', mark: false, value: 9, paths: ['na_flags.halls', 'main.halls'] });
  });
  it('422 hidden_problems gives the count for the sheet\'s message', () => {
    expect(hiddenProblemsCount({ hidden: { missing: 1, errors: 2, warnings: 0 } })).toBe(3);
    expect(classifyEditFailure({ code: 'hidden_problems', details: { hidden: { missing: 0, errors: 0, warnings: 2 } } })).toEqual({ kind: 'hidden', count: 2 });
    expect(classifyEditFailure({ code: 'hidden_problems' })).toEqual({ kind: 'hidden', count: 1 });
  });
});
