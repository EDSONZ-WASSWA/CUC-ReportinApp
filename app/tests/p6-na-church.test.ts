import { describe, expect, it, vi } from 'vitest';

vi.mock('../src/i18n', () => ({ default: { language: 'en', t: (_k: string, o: { n: number }) => `row ${o.n}` } }));

import { NOTE_MAX, noteErrors } from '../src/features/forms/noteErrors';
import { changeLine, churchNames } from '../src/features/forms/editChangeLabel';
import { answerChurchNames, answersFor, isMarkOnly, naFromSubmission } from '../src/features/forms/naFlags';
import type { FormDefinition } from '../src/features/forms/types';

const def = {
  sections: [{
    key: 'churches', title: 'Church figures', layout: 'church_table',
    columns: [{ key: 'members', label: 'Members', type: 'integer' }],
  }, {
    key: 'a', title: 'A', layout: 'fields', fields: [{ key: 'visits', label: 'Visits made', type: 'integer' }],
  }],
} as unknown as FormDefinition;

// A stand-in for i18next's t: the key and its params, so the test checks what is asked for.
const t = ((k: string, o?: Record<string, string>) => `${k}|${o?.field ?? ''}`) as never;

describe('not applicable marks of a saved report', () => {
  it('seeds only the truthy marks, and nothing from an older server', () => {
    expect(naFromSubmission({ visits: true, 'b.x': 1, other: false })).toEqual({ visits: true, 'b.x': true });
    expect(naFromSubmission(undefined)).toEqual({});
    expect(naFromSubmission(null)).toEqual({});
  });
  it('the edit sheet reads a mark change as not applicable to answered, or the reverse', () => {
    expect(changeLine(def, { path: 'na_flags.visits', old: true, new: false }, {}, t)).toEqual({ title: 'reports.edit_na_to_answered|Visits made', values: false });
    expect(changeLine(def, { path: 'na_flags.visits', old: false, new: true }, {}, t)).toEqual({ title: 'reports.edit_answered_to_na|Visits made', values: false });
  });
});

describe('church names in the edit sheet', () => {
  it('names the church for a church-table path, from church_rows', () => {
    const names = churchNames([{ church_id: 2, name: 'Nakulabye' }]);
    expect(changeLine(def, { path: 'churches.church_2.members', old: 410, new: 380 }, names, t)).toEqual({ title: 'Nakulabye · Members', values: true });
  });
  it('falls back to the column label when the church is unknown, and reads names from the answers', () => {
    expect(changeLine(def, { path: 'churches.church_9.members', old: 1, new: 2 }, {}, t).title).toBe('Members');
    expect(answerChurchNames({ churches: { church_4: { _church_name: 'Mulago' }, _totals: {} } })).toEqual({ church_4: 'Mulago' });
  });
});

describe('a save that only sets or lifts a mark (L195)', () => {
  it('sends answers {} with the mark path and nothing else', () => {
    expect(isMarkOnly(['na_flags.visits'])).toBe(true);
    expect(answersFor(['na_flags.visits'], { a: { b: 1 } })).toEqual({});
  });
  it('a mixed save, or no path at all, keeps the answers', () => {
    expect(isMarkOnly(['na_flags.visits', 'a.b'])).toBe(false);
    expect(isMarkOnly([])).toBe(false);
    expect(answersFor(['na_flags.visits', 'a.b'], { a: { b: 1 } })).toEqual({ a: { b: 1 } });
  });
});

describe('warning note problems (L195)', () => {
  it('maps a 422 details list to the warning it belongs to', () => {
    const e = { fields: { 'warning_notes.ss-j4': ['Too long'], other: ['y'] } };
    expect(noteErrors(e)).toEqual({ 'ss-j4': 'Too long' });
    expect(noteErrors(new Error('x'))).toEqual({});
    expect(NOTE_MAX).toBe(2000);
  });
  it('round trip: a note problem on a plain id maps back to that id', () => {
    const e = { fields: { 'warning_notes.w1': ['Too long'] } };
    const sent = Object.keys({ w1: 'x' });
    expect(Object.keys(noteErrors(e))).toEqual(sent);
  });
});
