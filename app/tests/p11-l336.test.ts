/**
 * L336: a refused save's paths are held at once, no save path names a row by place, half-typed text stays, and rows
 * follow the server's order.
 */
import { describe, expect, it } from 'vitest';

import { addConflicts, isOldAnswer, reconcile, sendable } from '../src/features/forms/afterSave';
import type { DraftConflict } from '../src/features/forms/ConflictModal';
import { diffPaths, readPath, writePath } from '../src/features/forms/paths';
import { holdRefusal } from '../src/features/forms/refusal';
import { draftAfterBlur, halfTypedKey, numericText, shownDraft, typedValue } from '../src/features/forms/typedInput';
import type { Answers } from '../src/features/forms/types';

const sections = [
  { key: 'h', layout: 'fields', fields: [{ key: 'book_no' }, { key: 'note' }] },
  { key: 'book', layout: 'repeating_table', columns: [{ key: 'name' }, { key: 'a' }] },
  { key: 'church', layout: 'blocks', block_sections: [{ key: 'list', layout: 'repeating_table', columns: [{ key: 'name' }] }] },
] as never;
const clone = <T>(v: T): T => JSON.parse(JSON.stringify(v)) as T;
const row = (name: string, a = 1) => ({ _row: name.toLowerCase().padEnd(10, '0'), name, a });
const [akello, bosa, cato] = [row('Akello'), row('Bosa'), row('Cato')];
const byPlace = /(^|\.)\d+(\.|$)/;

describe('a 409 holds its conflicts at once (major 1)', () => {
  it('a save in the window before the follow-up poll does not send the refused path', () => {
    const baseline = { h: { book_no: '1' }, book: [] };
    const current = { h: { book_no: '3' }, book: [] };
    let held: DraftConflict[] = [];
    const patched = holdRefusal({
      details: { paths: [{ path: 'h.book_no', theirs: '2', mine: '3', by: { id: 1, name: 'A' }, at: '' }] },
      sent: current, baseline, hold: (found) => { held = addConflicts(held, found); },
    });
    // No poll has answered: the next keystroke.
    writePath(current, 'h.note', 'x');
    const paths = sendable({ sections, changed: diffPaths(baseline, current), current, baseline, held: held.map((c) => c.path) });
    expect(paths).toEqual(['h.note']);
    expect((patched!.h as { book_no: string }).book_no).toBe('2');
    // The poll's own find for the same path does not replace the server's entry.
    expect(addConflicts(held, [{ ...held[0]!, by: null }])[0]!.by?.name).toBe('A');
  });
});

describe('no save path names a repeating row by place (major 2)', () => {
  const old = { h: {}, book: [{ name: 'Akello', a: 1 }, { name: 'Bosa', a: 2 }, { name: 'Cato', a: 3 }] };
  const send = (current: Answers, baseline: Answers, changed = diffPaths(baseline, current)) =>
    sendable({ sections, changed, current, baseline });

  it('a table with a row without an id is sent whole, whatever was done to it', () => {
    const edited = clone(old);
    edited.book[1]!.a = 9;
    const removed = clone(old);
    removed.book.splice(1, 1);
    const emptied = { h: {}, book: [] };
    const added = { h: {}, book: [...clone(old).book, row('Daka')] };
    for (const current of [edited, removed, emptied, added]) expect(send(current, old)).toEqual(['book']);
    expect(send(clone(old), old)).toEqual([]);
  });

  it('a path by place, or into such a table, becomes the table', () => {
    expect(send(clone(old), old, ['book.1.a', 'book.~bosa000000.a'])).toEqual(['book']);
    expect(send({ h: {}, book: [akello] }, { h: {}, book: [] }, ['book.0.a'])).toEqual(['book']);
    const block = { church: { church_1: { list: [{ name: 'x' }] } } };
    expect(send(block, block, ['church.church_1.list.0.name'])).toEqual(['church.church_1.list']);
  });

  it('nothing typed during the first save lands on another giver', () => {
    const local = clone(old);
    local.book[0]!.a = 5;
    const sent = clone(local);
    // Bosa cleared and Cato changed while the save is on its way; the server names the rows it stored.
    local.book.splice(1, 1);
    local.book[1]!.a = 99;
    const server = { h: {}, book: [row('Akello', 5), row('Bosa', 2), row('Cato', 3)] };
    const after = reconcile({ sections, changed: ['book'], base: old, sent, sentPaths: ['book'], local, server });
    expect(after.answers.book).toEqual(local.book);
    const paths = send(after.answers, server, after.dirty);
    expect(paths).toEqual(['book']);
    expect((readPath(after.answers, 'book').value as { name: string; a: number }[]).map((r) => [r.name, r.a])).toEqual([['Akello', 5], ['Cato', 99]]);
  });

  it('every path for rows with ids names them by id', () => {
    const base = { h: {}, book: [akello, bosa] };
    const current = { h: {}, book: [{ ...bosa, a: 7 }, cato] };
    const paths = send(current, base);
    expect(paths.some((p) => byPlace.test(p))).toBe(false);
    expect(paths.sort()).toEqual([`book.~${akello._row}`, `book.~${bosa._row}.a`, `book.~${cato._row}`].sort());
  });
});

describe('an older poll answer (minor 1)', () => {
  it('is ignored at or below the version the screen has', () => {
    expect([4, 5, 6, undefined].map((v) => isOldAnswer(v, 5))).toEqual([true, true, false, false]);
  });
});

describe('rows follow the server\'s order (N2)', () => {
  it('then the rows only this screen has', () => {
    const added = row('Daka');
    const local = { h: {}, book: [added, akello, bosa] };
    const after = reconcile({ sections, changed: [`book.~${added._row}`], base: { h: {}, book: [akello, bosa] }, local, server: { h: {}, book: [bosa, cato, akello] } });
    expect((after.answers.book as { name: string }[]).map((r) => r.name)).toEqual(['Bosa', 'Cato', 'Akello', 'Daka']);
  });
});

describe('half-typed text (minor 2, N1)', () => {
  it('has its error until it is a value or is cleared', () => {
    expect(halfTypedKey('date', '2026-1')).toBe('forms.err_date');
    expect(halfTypedKey('month', '2026-')).toBe('forms.err_month');
    expect(halfTypedKey('currency', '-')).toBe('forms.err_number');
    expect(halfTypedKey('date', '2026-12-30')).toBeNull();
    expect(halfTypedKey('date', '')).toBeNull();
  });

  it('stays in the field after the cursor leaves, until a value arrives from elsewhere', () => {
    const kept = draftAfterBlur('date', { text: '2026-1' }, '2026-03-01');
    expect(shownDraft(kept, false, '2026-03-01')).toBe('2026-1');
    expect(shownDraft(kept, false, '2026-04-01')).toBeNull();
    expect(draftAfterBlur('date', { text: '2026-03-02' }, '2026-03-02')).toBeNull();
    expect(draftAfterBlur('date', { text: '' }, '')).toBeNull();
  });

  it('a whole-number field refuses the dot instead of dropping it', () => {
    expect(numericText('integer', '1.5')).toBeNull();
    expect(numericText('integer', '1,500')).toBe('1500');
    expect(numericText('currency', '1.5')).toBe('1.5');
    expect(typedValue('integer', '15')).toBe(15);
  });
});
