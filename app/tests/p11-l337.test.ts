/** L337: the printed blank row's id, older answers, rows without ids, table conflicts in words and half-typed input. */
import { describe, expect, it, vi } from 'vitest';

import { isBehind, isOldAnswer } from '../src/features/forms/afterSave';
import { tableText } from '../src/features/forms/conflictRows';
import { hasUnnamedRows, readPath } from '../src/features/forms/paths';
import { holdRefusal } from '../src/features/forms/refusal';
import { holdBlankRow, isGoneRow, spareFor } from '../src/features/forms/rowId';
import { unfinishedPath, type Unfinished } from '../src/features/forms/unfinished';
import { cellName, correctable, correctionPath } from '../src/features/treasury/live/correctable';
import { isRemovedRow } from '../src/features/treasury/live/model';
import type { Answers } from '../src/features/forms/types';

vi.mock('../src/i18n', () => ({ default: { language: 'en' } }));

describe('the printed blank row (minor 1)', () => {
  it('gets a new id once its id is among the rows, so a removed row\'s id is never reused', () => {
    expect(spareFor('aaaaaaaaaa', [])).toBe('aaaaaaaaaa');
    expect(spareFor('aaaaaaaaaa', [{ _row: 'bbbbbbbbbb' }])).toBe('aaaaaaaaaa');
    const next = spareFor('aaaaaaaaaa', [{ _row: 'aaaaaaaaaa' }]);
    expect(next).toMatch(/^[a-z0-9]{10}$/);
    expect(next).not.toBe('aaaaaaaaaa');
    expect(spareFor(next, [])).toBe(next);
  });
});

describe('answers older than the screen\'s (minor 2)', () => {
  it('a save\'s or a refusal\'s copy is older below the screen\'s version, a poll\'s at or below it', () => {
    expect([4, 5, 6, undefined].map((v) => isBehind(v, 5))).toEqual([true, false, false, false]);
    expect([4, 5, 6].map((v) => isOldAnswer(v, 5))).toEqual([true, true, false]);
  });
});

describe('a copy from before rows had ids (minor 3)', () => {
  it('is known by a row without an id, inside blocks too', () => {
    expect(hasUnnamedRows({ h: { x: 1, tags: ['a'] }, book: [{ _row: 'aaaaaaaaaa' }] })).toBe(false);
    expect(hasUnnamedRows({ book: [{ name: 'A' }] })).toBe(true);
    expect(hasUnnamedRows({ church: { church_1: { list: [{ name: 'A' }] } } })).toBe(true);
    expect(hasUnnamedRows(null)).toBe(false);
  });
});

describe('a refusal patches a copy (N1)', () => {
  it('leaves the cached server copy as it was', () => {
    const cached = { h: { x: 1 } };
    const out = holdRefusal({
      details: { paths: [{ path: 'h.x', theirs: 2, mine: 3, by: null, at: '' }] },
      sent: { h: { x: 3 } }, baseline: { ...cached }, hold: () => undefined,
    });
    expect(out).toEqual({ h: { x: 2 } });
    expect(cached.h.x).toBe(1);
  });
});

describe('a whole-table conflict (N2)', () => {
  it('shows the rows that differ with names and amounts, never JSON or ids', () => {
    const giver = (name: string) => ({ giver_id: 1, name });
    const theirs = [{ _row: 'aaaaaaaaaa', giver: giver('Akello'), tithe: 5 }, { _row: 'bbbbbbbbbb', giver: giver('Bosa'), tithe: 9, receipt_total: 9 }];
    const mine = [theirs[0], { ...theirs[1], tithe: 7 }];
    const text = tableText(theirs, mine, (key) => (key === 'tithe' ? 'Tithe' : key));
    expect(text).toBe('2. Bosa · Tithe 9');
    expect(tableText(mine, theirs, () => 'Tithe')).toBe('2. Bosa · Tithe 7');
  });
});

describe('half-typed input holds back the send (N5)', () => {
  const answers = { h: { on: '2026-03-01' }, book: [{ _row: 'aaaaaaaaaa', a: 1 }] } as Answers;
  const store = (...entries: [string, string][]): Unfinished => new Map(entries.map(([path, over]) => [path, { text: '2026-1', over }]));

  it('names the field while its value is as it was', () => {
    expect(unfinishedPath(store(['h.on', '2026-03-01']), answers)).toBe('h.on');
    expect(unfinishedPath(store(['book.~aaaaaaaaaa.a', '1']), answers)).toBe('book.~aaaaaaaaaa.a');
    expect(unfinishedPath(store(['h.missing', '']), answers)).toBe('h.missing');
  });

  it('not once a value has arrived from elsewhere or its row is gone', () => {
    expect(unfinishedPath(store(['h.on', '2026-02-01'], ['book.~bbbbbbbbbb.a', '']), answers)).toBeNull();
    expect(unfinishedPath(new Map(), answers)).toBeNull();
  });
});

describe("the auditor's finding names a row by its id (L337.7)", () => {
  const definition = {
    sections: [
      { key: 'cash_book', layout: 'repeating_table', title: { en: 'Cash book' }, columns: [{ key: 'fund_tithe', type: 'currency', label: { en: 'Tithe' } }] },
    ],
  } as never;
  const answers = { cash_book: [{ _row: 'aaaaaaaaaa', fund_tithe: 1 }, { _row: 'bbbbbbbbbb', fund_tithe: 2 }, { fund_tithe: 3 }] };
  const sections = correctable(definition, answers, (_row, i) => `Row ${i + 1}`);

  it('offers each row by its id, and by place only where it has none', () => {
    expect(sections[0]!.rows!.map((r) => r.key)).toEqual(['~aaaaaaaaaa', '~bbbbbbbbbb', '2']);
    const path = correctionPath('cash_book', '~bbbbbbbbbb', 'fund_tithe');
    expect(path).toBe('cash_book.~bbbbbbbbbb.fund_tithe');
    // The value the auditor saw goes with it.
    expect(readPath(answers, path).value).toBe(2);
  });

  it('still reads a path the server gives by place', () => {
    expect(cellName(sections, 'cash_book.1.fund_tithe')).toBe('Cash book, Row 2, Tithe');
    expect(cellName(sections, 'cash_book.~aaaaaaaaaa.fund_tithe')).toBe('Cash book, Row 1, Tithe');
  });

  it('shows no id for a row that is gone (N6)', () => {
    expect(isRemovedRow('cash_book.~cccccccccc.fund_tithe', true)).toBe(true);
    expect(isRemovedRow('cash_book.1.fund_tithe', false)).toBe(false);
    expect(isRemovedRow('h.book_no', true)).toBe(false);
  });
});

describe('a change that arrives for a removed row (L338.2)', () => {
  it('is known as such; a row in the table and a blank row on the screen are not', () => {
    const answers = { book: [{ _row: 'aaaaaaaaaa' }], church: { church_1: { list: [] } } };
    expect(isGoneRow(answers, 'book.~aaaaaaaaaa.giver')).toBe(false);
    expect(isGoneRow(answers, 'book.~bbbbbbbbbb.giver')).toBe(true);
    expect(isGoneRow(answers, 'church.church_1.list.~bbbbbbbbbb.name')).toBe(true);
    expect(isGoneRow(answers, 'h.book_no')).toBe(false);
    const release = holdBlankRow('cccccccccc');
    expect(isGoneRow(answers, 'book.~cccccccccc.giver')).toBe(false);
    release();
    expect(isGoneRow(answers, 'book.~cccccccccc.giver')).toBe(true);
  });
});
