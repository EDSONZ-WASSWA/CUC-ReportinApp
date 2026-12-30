/**
 * L335: rows are matched by id, a conflict waits for the user's choice, half-typed values are not passed on and an
 * added row goes once something is typed in it.
 */
import { describe, expect, it, vi } from 'vitest';

import { addConflicts, byRowId, oneEntryPerRow, reconcile, sendable, type RowsByTable } from '../src/features/forms/afterSave';
import { fieldLabelForPath } from '../src/features/forms/fieldLabel';
import { diffPaths, readPath, removePath, writePath } from '../src/features/forms/paths';
import { nameNewRows, rowId } from '../src/features/forms/rowId';
import { resolveChoices } from '../src/features/forms/resolveChoices';
import { typedValue } from '../src/features/forms/typedInput';
import type { Answers } from '../src/features/forms/types';
import { collapseQueue } from '../src/offline/queue';

vi.mock('../src/i18n', () => ({ default: { language: 'en', t: (_key: string, o: { n: number }) => `row ${o.n}` } }));

const sections = [
  { key: 'h', layout: 'fields', title: { en: 'Head' }, fields: [{ key: 'book_no' }, { key: 'note' }, { key: 'sum', calc: '1' }] },
  { key: 'book', layout: 'repeating_table', title: { en: 'Book' }, columns: [{ key: 'name', label: { en: 'Name' } }, { key: 'a', label: { en: 'Amount' } }] },
] as never;

const clone = <T>(v: T): T => JSON.parse(JSON.stringify(v)) as T;
type Row = { _row: string; name?: string; a?: number | null };
const row = (name: string, a = 1000): Row => ({ _row: name.toLowerCase().padEnd(10, '0'), name, a });
const [akello, bosa, cato, daka] = [row('Akello'), row('Bosa'), row('Cato'), row('Daka')];
const at = (r: Row) => `book.~${r._row}`;
const names = (answers: Answers) => (answers.book as Row[]).map((r) => r.name);

/** The server's part: the paths land on the stored rows by id, then blank rows go. */
function store(stored: Answers, sent: Answers, paths: string[]): { server: Answers; dropped: RowsByTable } {
  const next = clone(stored);
  for (const p of paths) {
    const read = readPath(sent, p);
    if (read.found) writePath(next, p, clone(read.value));
    else removePath(next, p);
  }
  const blank = (r: Row) => !r.name && (r.a === null || r.a === undefined);
  const rows = (next.book ?? []) as Row[];
  const gone = rows.filter(blank).map((r) => r._row);
  return { server: { ...next, book: rows.filter((r) => !blank(r)) }, dropped: gone.length > 0 ? { book: gone } : {} };
}

describe('rows are matched by id (L335, review major 1)', () => {
  const baseline = { h: {}, book: [akello, bosa, cato, daka] };
  const theirs = { h: {}, book: [akello, cato, daka] };

  it('a co-editor removes a row while I save another field: no ghost row, and the next keystroke adds none', () => {
    const local = { ...clone(baseline), h: { book_no: '12' } };
    const { server, dropped } = store(theirs, local, ['h.book_no']);
    const after = reconcile({ sections, changed: ['h.book_no'], base: baseline, sent: clone(local), sentPaths: ['h.book_no'], local, server, dropped });
    expect(names(after.answers)).toEqual(['Akello', 'Cato', 'Daka']);
    expect(after.dirty).toEqual([]);
    expect(after.conflicts).toEqual([]);
    const next = clone(after.answers);
    writePath(next, 'h.book_no', '13');
    const paths = diffPaths(server, next);
    expect(paths).toEqual(['h.book_no']);
    expect(names(store(server, next, paths).server)).toEqual(['Akello', 'Cato', 'Daka']);
  });

  it('a change made during that save lands on the same person', () => {
    const local = { ...clone(baseline), h: { book_no: '12' } };
    const sent = clone(local);
    const { server } = store(theirs, sent, ['h.book_no']);
    writePath(local, `${at(cato)}.a`, 3500);
    const changed = ['h.book_no', `${at(cato)}.a`];
    const after = reconcile({ sections, changed, base: baseline, sent, sentPaths: ['h.book_no'], local, server });
    expect(after.answers.book).toEqual([akello, { ...cato, a: 3500 }, daka]);
    expect(after.dirty).toEqual([`${at(cato)}.a`]);
    expect((store(server, after.answers, after.dirty).server.book as Row[]).map((r) => r.a)).toEqual([1000, 3500, 1000]);
  });

  it('a poll takes the removed row away and keeps the other edits and new rows', () => {
    const added = row('Eyit');
    const local = { h: {}, book: [akello, bosa, { ...cato, a: 5 }, daka, added] };
    const after = reconcile({ sections, changed: diffPaths(baseline, local), base: baseline, local, server: theirs });
    expect(names(after.answers)).toEqual(['Akello', 'Cato', 'Daka', 'Eyit']);
    expect(after.dirty.sort()).toEqual([at(added), `${at(cato)}.a`].sort());
  });

  it('a row I changed and someone removed is a conflict on the device', () => {
    const local = { h: {}, book: [akello, { ...bosa, a: 7 }, cato, daka] };
    const after = reconcile({ sections, changed: [`${at(bosa)}.a`], base: baseline, local, server: theirs });
    expect(after.conflicts).toMatchObject([{ path: at(bosa), reason: 'row_removed', mine: { name: 'Bosa', a: 7 } }]);
    expect(names(after.answers)).toContain('Bosa');
    expect(sendable({ sections, changed: after.dirty, current: after.answers, baseline: theirs, held: [at(bosa)] })).toEqual([]);
  });

  it('a row the server dropped as blank leaves the screen', () => {
    const local = { h: {}, book: [akello, { ...bosa, name: '', a: null }] };
    const base = { h: {}, book: [akello, bosa] };
    const paths = diffPaths(base, local);
    const { server, dropped } = store(base, local, paths);
    const after = reconcile({ sections, changed: paths, base, sent: clone(local), sentPaths: paths, local, server, dropped });
    expect(after.answers.book).toEqual([akello]);
    expect(after.dirty).toEqual([]);
  });
});

describe('a conflict waits for the choice (L335, review major 3 and minor 1)', () => {
  const baseline = { h: { book_no: '1', note: '' }, book: [akello] };
  const conflict = { path: 'h.book_no', theirs: '2', mine: '3', by: null, at: '' };

  it('the conflicting path is not sent by a save, and a poll keeps both the value and the wait', () => {
    const local = { h: { book_no: '3', note: 'x' }, book: [akello] };
    const changed = ['h.book_no', 'h.note'];
    expect(sendable({ sections, changed, current: local, baseline, held: ['h.book_no'] })).toEqual(['h.note']);
    const after = reconcile({ sections, changed, base: baseline, local, server: { h: { book_no: '4' }, book: [akello] }, held: ['h.book_no'] });
    expect((after.answers.h as Answers).book_no).toBe('3');
    expect(sendable({ sections, changed: after.dirty, current: after.answers, baseline, held: ['h.book_no'] })).toEqual(['h.note']);
  });

  it('"theirs" takes the poll\'s copy, not the refusal\'s', () => {
    const out = resolveChoices({
      conflicts: [conflict], choices: { 'h.book_no': 'theirs' }, answers: { h: { book_no: '3' } }, latest: { h: { book_no: '4' } },
      marks: {}, touched: {}, changed: ['h.book_no'],
    });
    expect((out.answers.h as Answers).book_no).toBe('4');
  });

  it('the server\'s entry and the device\'s for one path are asked once, with the name', () => {
    const server = { path: at(bosa), by: 'A' };
    expect(addConflicts([], [server, { path: at(bosa), by: 'someone' }])).toEqual([server]);
    const held = [server];
    expect(addConflicts(held, [{ path: at(bosa), by: 'someone' }])).toBe(held);
  });

  it('a 409 for a removed row offers it once: restore sends the whole row, leave removes it', () => {
    const local = { h: {}, book: [akello, { ...bosa, a: 7 }] };
    const list = oneEntryPerRow(
      [{ path: `${at(bosa)}.a`, mine: 7, theirs: null, by: null, at: '', reason: 'row_removed' }, { path: `${at(bosa)}.name`, mine: 'Bosa', theirs: null, by: null, at: '', reason: 'row_removed' }],
      local,
    );
    expect(list).toMatchObject([{ path: at(bosa), mine: { name: 'Bosa', a: 7 } }]);
    const input = { conflicts: list, answers: local, latest: { h: {}, book: [akello] }, marks: {}, touched: {}, changed: [`${at(bosa)}.a`] };
    const restore = resolveChoices({ ...input, choices: { [at(bosa)]: 'mine' } });
    expect(restore.changed).toEqual([at(bosa)]);
    expect(restore.resolved).toEqual([at(bosa)]);
    expect(store(input.latest, restore.answers, restore.changed).server.book).toEqual([akello, { ...bosa, a: 7 }]);
    const leave = resolveChoices({ ...input, choices: { [at(bosa)]: 'theirs' } });
    expect(leave.answers.book).toEqual([akello]);
    expect(leave.changed).toEqual([]);
  });

  it('the field with the cursor is not written over, and a change to it by someone else is a conflict', () => {
    const local = { h: { note: 'mine' }, book: [akello] };
    const server = { h: { note: 'theirs' }, book: [akello] };
    const after = reconcile({ sections, changed: ['h.note'], base: baseline, local, server, focus: 'h.note' });
    expect((after.answers.h as Answers).note).toBe('mine');
    expect(after.conflicts).toMatchObject([{ path: 'h.note', theirs: 'theirs', mine: 'mine' }]);
  });

  it('a row removed while its field has the cursor is offered back, never silently added again', () => {
    const after = reconcile({ sections, changed: [], base: baseline, local: clone(baseline), server: { h: baseline.h, book: [] }, focus: `${at(akello)}.a` });
    expect(after.conflicts).toMatchObject([{ path: at(akello), reason: 'row_removed' }]);
  });
});

describe('a change someone else made to what I have not sent yet (L335.8)', () => {
  const seen = { h: { book_no: '1' }, book: [akello] };
  const local = { h: { book_no: '3' }, book: [{ ...akello, a: 7 }] };
  const changed = ['h.book_no', `${at(akello)}.a`];
  const server = { h: { book_no: '2' }, book: [{ ...akello, a: 9 }] };
  const poll = (s: Answers, base: Answers, held: string[] = [], inFlight: string[] = []) =>
    reconcile({ sections, changed, base, seen: base, local, server: s, held, inFlight });

  it('is held as a conflict and not sent', () => {
    const after = poll(server, seen);
    expect(after.conflicts.map((c) => [c.path, c.theirs, c.mine])).toEqual([['h.book_no', '2', '3'], [`${at(akello)}.a`, 9, 7]]);
    expect(sendable({ sections, changed: after.dirty, current: after.answers, baseline: server, held: after.conflicts.map((c) => c.path) })).toEqual([]);
  });

  it('is not asked again once chosen: the two server copies then agree', () => {
    expect(poll(server, server).conflicts).toEqual([]);
  });

  it('is not raised by a server that did not move, by my own value, or by a save of mine still on its way', () => {
    expect(poll(seen, seen).conflicts).toEqual([]);
    expect(poll(local, seen).conflicts).toEqual([]);
    expect(poll(server, seen, [], changed).conflicts).toEqual([]);
  });

  it('a row I removed that someone else changed is a conflict too', () => {
    const after = reconcile({ sections, changed: [at(akello)], base: seen, seen, local: { h: seen.h, book: [] }, server });
    expect(after.conflicts).toMatchObject([{ path: at(akello) }]);
    expect(after.answers.book).toEqual([]);
  });

  it('a section first written here goes field by field when someone else wrote in it', () => {
    const after = reconcile({ sections, changed: ['h'], base: { book: [] }, seen: { book: [] }, local: { h: { book_no: '3' }, book: [] }, server: { h: { note: 'theirs' }, book: [] } });
    expect(after.dirty).toEqual(['h.book_no']);
    expect(after.answers.h).toEqual({ note: 'theirs', book_no: '3' });
  });
});

describe('what is typed is what is stored (L335, review major 2)', () => {
  it('a pause in the middle of a text keeps the text', () => {
    const local = { h: { note: 'Members travel far and ' }, book: [] };
    const after = reconcile({ sections, changed: ['h.note'], base: { h: {}, book: [] }, sent: clone(local), local, server: clone(local), focus: 'h.note' });
    expect((after.answers.h as Answers).note).toBe('Members travel far and ');
    expect(after.dirty).toEqual([]);
    expect(after.conflicts).toEqual([]);
  });

  it('a server that cuts the outer spaces raises no conflict and does not take the text from under the cursor', () => {
    const local = { h: { note: 'far and ' }, book: [] };
    const after = reconcile({ sections, changed: ['h.note'], base: { h: {}, book: [] }, sent: clone(local), local, server: { h: { note: 'far and' }, book: [] }, focus: 'h.note' });
    expect(after.conflicts).toEqual([]);
    expect((after.answers.h as Answers).note).toBe('far and ');
  });

  it('a half-typed date, month or number is not passed on', () => {
    expect(['2026-1', '2026-02-30', '2026-12-30', ''].map((t) => typedValue('date', t))).toEqual([undefined, undefined, '2026-12-30', null]);
    expect(['2026-1', '2026-12'].map((t) => typedValue('month', t))).toEqual([undefined, '2026-12']);
    expect(['-', '3.', '35'].map((t) => typedValue('integer', t))).toEqual([undefined, undefined, 35]);
    expect(['.', '1.', '1.5'].map((t) => typedValue('currency', t))).toEqual([undefined, 1, 1.5]);
  });

  it("'', null and absent are the same", () => {
    expect(diffPaths({ h: {} }, { h: { note: '' } })).toEqual([]);
    expect(diffPaths({ h: { note: null } }, { h: {} })).toEqual([]);
  });
});

describe('an added row is sent once something is typed in it (review minor 2, N1, N2)', () => {
  const baseline = { h: {}, book: [akello] };

  it('the blank row is left out, then goes whole', () => {
    const local = { h: { book_no: '9' }, book: [akello, { _row: rowId() }] };
    const changed = diffPaths(baseline, local);
    expect(sendable({ sections, changed, current: local, baseline })).toEqual(['h.book_no']);
    writePath(local, `book.~${local.book[1]!._row}.a`, 5);
    expect(sendable({ sections, changed, current: local, baseline })).toEqual(['h.book_no', `book.~${local.book[1]!._row}`]);
  });

  it('a row removed before it was ever sent sends nothing; one already sent sends its removal', () => {
    const changed = ['book.~new0000000.a'];
    expect(sendable({ sections, changed, current: baseline, baseline })).toEqual([]);
    expect(sendable({ sections, changed, current: baseline, baseline, sentRows: new Set(['new0000000']) })).toEqual(['book.~new0000000']);
  });

  it('only calculated paths waiting are not waiting', () => {
    expect(sendable({ sections, changed: ['h.sum'], current: baseline, baseline })).toEqual([]);
    expect(reconcile({ sections, changed: ['h.sum'], base: baseline, local: baseline, server: baseline }).dirty).toEqual([]);
  });

  it('a row written into an empty place gets an id, and its path names it', () => {
    const next = { book: [] as Row[] } as Answers;
    writePath(next, 'book.0.a', 5);
    nameNewRows({ book: [] }, next, 'book.0.a');
    expect((next.book as Row[])[0]!._row).toMatch(/^[a-z0-9]{10}$/);
    expect(byRowId(next, 'book.0.a')).toBe(`book.~${(next.book as Row[])[0]!._row}.a`);
  });

  it('dropped rows are read under any table name', () => {
    const local = { h: {}, book: [akello, bosa] };
    const after = reconcile({ sections, changed: [], base: local, sent: clone(local), sentPaths: [at(bosa)], local, server: baseline, dropped: { renamed: [bosa._row] } });
    expect(after.answers.book).toEqual([akello]);
  });

  it('a queued row removal takes the values queued inside it', () => {
    const out = collapseQueue([
      { paths: [`${at(bosa)}.a`], values: { [`${at(bosa)}.a`]: 5 }, base_version: 1, queued_at: '' },
      { paths: [at(bosa)], values: {}, base_version: 1, queued_at: '' },
    ]);
    expect(out.values).toEqual({});
  });

  it('a path by id is labelled with the row\'s number', () => {
    expect(fieldLabelForPath({ sections }, `${at(cato)}.a`, { book: [akello, cato] })).toContain('2');
  });
});

describe('rows stored before they had ids (L335)', () => {
  const [a, b] = [{ name: 'Akello', a: 1 }, { name: 'Bosa', a: 2 }];
  const stored = { h: {}, book: [a, b] };

  it('an edit sends the index path, and after the answer gives ids the next edit uses the id', () => {
    const local = clone(stored);
    writePath(local, 'book.1.a', 5);
    const paths = diffPaths(stored, local);
    expect(paths).toEqual(['book.1.a']);
    const server = { h: {}, book: [{ ...a, _row: akello._row }, { ...b, a: 5, _row: bosa._row }] };
    const sent = clone(local);
    writePath(local, 'book.0.a', 7);
    const after = reconcile({ sections, changed: [...paths, 'book.0.a'], base: stored, sent, sentPaths: paths, local, server });
    expect(after.dirty).toEqual([`book.~${akello._row}.a`]);
    expect(after.answers.book).toEqual([{ ...a, a: 7, _row: akello._row }, server.book[1]]);
    const next = clone(after.answers);
    writePath(next, `book.~${bosa._row}.a`, 6);
    expect(diffPaths(server, next).sort()).toEqual([`book.~${akello._row}.a`, `book.~${bosa._row}.a`].sort());
  });

  it('a new row on such a table stays after the stored rows, and no stored row is given an id', () => {
    const added = { _row: rowId(), name: 'Cato', a: 3 };
    const local = { h: {}, book: [a, { ...b, a: 9 }, added] };
    const after = reconcile({ sections, changed: diffPaths(stored, local), base: stored, local, server: clone(stored) });
    expect(after.answers.book).toEqual([a, { ...b, a: 9 }, added]);
    expect(after.dirty.sort()).toEqual([`book.~${added._row}`, 'book.1.a'].sort());
  });
});
