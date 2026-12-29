import { pathWords } from '../src/features/treasury/live/model';
import { awaitsSignOff } from '../src/features/forms/signOff';
import { describe, expect, it, vi } from 'vitest';

import { applyRollups, lockedPaths, type Rollups } from '../src/features/forms/rollups';
import type { FormDefinition } from '../src/features/forms/types';
import { cleanFunds, fundProblem, moveFund, type Fund } from '../src/features/settings/funds';
import { cellName, correctable, correctionPath } from '../src/features/treasury/live/correctable';
import { currentWeek, definitionPart, screenTitles } from '../src/features/treasury/live/model';
import { periodName } from '../src/features/treasury/live/workspaceRows';
import { navFor } from '../src/lib/nav';

// `label()` reads the app language, which would pull Expo into a node test.
vi.mock('../src/i18n', () => ({ default: { language: 'en' } }));

const meta = { currency: 'UGX', weeks_final: 3, weeks_expected: 4, locked: true };

describe('roll-up figures (L307.4)', () => {
  const rollups: Rollups = { 'tithe.church_3.received': { ...meta, value: '3500000.0000' } };

  it('writes the weeks\' figure and keeps the one it took the place of', () => {
    const answers = { tithe: { church_3: { received: 3400000, note: 'x' } } };
    const filled = applyRollups(answers, rollups);
    expect(filled.answers).toEqual({ tithe: { church_3: { received: 3500000, note: 'x' } } });
    expect(filled.replaced).toEqual({ 'tithe.church_3.received': 3400000 });
    expect(answers.tithe.church_3.received).toBe(3400000);
  });
  it('says nothing for an empty or an equal figure, and keeps the same object when nothing differs', () => {
    expect(applyRollups({}, rollups).replaced).toEqual({});
    const same = { tithe: { church_3: { received: 3500000 } } };
    expect(applyRollups(same, rollups).answers).toBe(same);
    expect(applyRollups(same, undefined).answers).toBe(same);
  });
  it('locks the paths the server fills', () => {
    expect([...lockedPaths(rollups)]).toEqual(['tithe.church_3.received']);
    expect(lockedPaths({}).size).toBe(0);
  });
});

describe('corrections on any input field (L310.4)', () => {
  const definition = {
    sections: [
      { key: 'head', layout: 'fields', fields: [{ key: 'book_no', type: 'text' }, { key: 'sum', type: 'calculated' }, { key: 'tithe', type: 'currency' }] },
      { key: 'count', layout: 'matrix', rows: [{ key: 'notes', label: { en: 'Notes' } }], columns: [{ key: 'n', type: 'integer' }, { key: 'total', type: 'integer', calc: '1' }] },
      { key: 'book', layout: 'repeating_table', columns: [{ key: 'receipt_no', type: 'integer' }, { key: 'denomination', type: 'integer', read_only: true }] },
      { key: 'sign', layout: 'sign_off' },
    ],
  } as unknown as FormDefinition;
  const answers = { book: [{ receipt_no: 1 }, { receipt_no: 2 }] };
  const sections = correctable(definition, answers, (_row, i) => `Row ${i + 1}`);

  it('offers typed cells only, rows from 0', () => {
    expect(sections.map((s) => [s.key, s.fields.map((f) => f.key)])).toEqual([['head', ['book_no', 'tithe']], ['count', ['n']], ['book', ['receipt_no']]]);
    expect(sections[2].rows?.map((r) => r.key)).toEqual(['0', '1']);
    expect(correctionPath('book', '1', 'receipt_no')).toBe('book.1.receipt_no');
    expect(cellName(sections, 'count.notes.n')).toBe('count, Notes, n');
    expect(cellName(sections, 'book.9.receipt_no')).toBeNull();
  });
  it('leaves out a field the weekly reports fill', () => {
    const locked = correctable(definition, answers, () => '', new Set(['head.tithe']));
    expect(locked[0].fields.map((f) => f.key)).toEqual(['book_no']);
  });
});

describe('the fund list (D91)', () => {
  const fund = (key: string, extra: Partial<Fund> = {}): Fund => ({ key, label: { en: key, lg: '' }, kind: 'trust', order: 9, active: true, ...extra });

  it('numbers the order, drops an empty Luganda name and a group off a fund that is not combined', () => {
    expect(cleanFunds([fund('tithe', { group: 'g' }), fund('camp', { kind: 'combined', group: 'combined_offering' })])).toEqual([
      { key: 'tithe', label: { en: 'tithe' }, kind: 'trust', order: 1, active: true },
      { key: 'camp', label: { en: 'camp' }, kind: 'combined', group: 'combined_offering', order: 2, active: true },
    ]);
    expect(moveFund([fund('a'), fund('b')], 1, -1).map((f) => f.key)).toEqual(['b', 'a']);
    expect(moveFund([fund('a')], 0, -1).map((f) => f.key)).toEqual(['a']);
  });
  it('names what the server would refuse', () => {
    expect(fundProblem([fund('Bad')], 0)).toBe('key_format');
    expect(fundProblem([fund('local_1')], 0)).toBe('key_local');
    expect(fundProblem([fund('a'), fund('a')], 1)).toBe('key_taken');
    expect(fundProblem([fund('a', { label: { en: ' ' } })], 0)).toBe('name');
    expect(fundProblem([fund('a', { kind: 'combined' })], 0)).toBe('group');
    expect(fundProblem([fund('a')], 0)).toBeNull();
  });
});

it('names a month, and leaves another period as it is', () => {
  const month = (y: number, m: number) => `M${m}`;
  expect(periodName('2026-11', month)).toBe('M11 2026');
  expect(periodName('2026-Q4', month)).toBe('2026-Q4');
});

describe('the weekly report on screen', () => {
  const definition = {
    pages: [{ no: 1, sections: ['head', 'cash_book', 'remitted', 'sign_cb'] }, { no: 2, title: { en: 'CASH DECLARATION FORM' }, sections: ['decl_head', 'cash'] }],
    sections: [
      { key: 'head', layout: 'fields', fields: [{ key: 'book_no', label: { en: 'B No.' } }] },
      { key: 'cash_book', layout: 'repeating_table', columns: [{ key: 'giver', type: 'giver' }] },
      { key: 'remitted', layout: 'table', columns: [{ key: 'fund', label: { en: 'Trust Funds Remitted' } }] },
      { key: 'sign_cb', layout: 'sign_off', entries: [{ role: 'treasurer' }, { role: 'pastor' }] },
      { key: 'decl_head', layout: 'fields', fields: [{ key: 'a' }, { key: 'b' }] },
      { key: 'cash', layout: 'repeating_table', title: { en: 'Cash' }, columns: [] },
    ],
  } as unknown as FormDefinition;
  const words = { cashBook: 'Cash book', cashCount: 'Cash count', totals: 'Totals', signatures: 'Signatures' };

  it('names the untitled parts and keeps a title the form has', () => {
    expect(screenTitles(definition, words).sections.map((s) => (s.title as { en: string }).en)).toEqual(['B No.', 'Cash book', 'Trust Funds Remitted', 'Signatures', 'CASH DECLARATION FORM', 'Cash']);
  });
  it('leaves any other form as it is', () => {
    const other = { sections: [{ key: 's', layout: 'fields', fields: [] }] } as unknown as FormDefinition;
    expect(screenTitles(other, words)).toBe(other);
  });
  it('splits the parts at the paper\'s second page', () => {
    expect(definitionPart(definition, 1).sections.map((s) => s.key)).toEqual(['head', 'cash_book', 'remitted', 'sign_cb']);
    expect(definitionPart(definition, 2).sections.map((s) => s.key)).toEqual(['decl_head', 'cash']);
  });
});

it('keeps Targets out of the IT admin\'s menu (officers only, L249)', () => {
  const perms = ['users.manage', 'auditors.assign', 'staff.view', 'settings.manage', 'targets.manage'];
  const menu = navFor({ roles: ['it_admin'], can: (p) => perms.includes(p) });
  expect(menu.map((i) => i.labelKey)).not.toContain('nav.targets');
});

describe('this week, out of a year of unsent ones', () => {
  const week = (ends_on: string, display_status = 'not_started') => ({ form: { cycle: 'weekly' }, display_status, period: { ends_on, due_on: ends_on } });
  const listed = [week('2027-01-02'), week('2026-12-26'), week('2026-10-24'), week('2026-01-03')];

  it('takes the last Sabbath that has been, not the oldest open week', () => {
    expect(currentWeek(listed, '2026-12-29')?.period.ends_on).toBe('2026-12-26');
  });
  it('puts a returned report first', () => {
    expect(currentWeek([...listed, week('2026-12-12', 'returned')], '2026-12-29')?.period.ends_on).toBe('2026-12-12');
  });
  it('stays on this week once it is sent, rather than going back to an old draft', () => {
    const items = [week('2026-10-24', 'draft'), week('2026-12-26', 'submitted'), week('2027-01-02')];
    expect(currentWeek(items, '2026-12-29')?.period.ends_on).toBe('2026-12-26');
  });
});

describe('a confirmed report asks for no second confirmation', () => {
  const base = { can: { sign_off: true }, status: 'submitted' as const };
  const done = { by: 'Test Pastor', at: '2026-12-29T15:27:25+00:00' };

  it('waits while no pastor confirmation is live', () => {
    expect(awaitsSignOff({ ...base, sign_off: { treasurer: done, pastor: null, finalised_at: null } })).toBe(true);
  });

  it('does not wait once confirmed, although can.sign_off stays true', () => {
    expect(awaitsSignOff({ ...base, sign_off: { treasurer: done, pastor: done, finalised_at: done.at } })).toBe(false);
  });
});

it('names an answer path in words where no definition is at hand', () => {
  expect(pathWords('statement.cash_in_hand')).toBe('statement · cash in hand');
  expect(pathWords('remittance.0.amount')).toBe('remittance · 1 · amount');
});
