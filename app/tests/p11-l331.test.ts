/**
 * L331: the app reads other sections as the server does, on every form, and a calculated figure never starts a save loop.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

import { describe, expect, it } from 'vitest';

import { recalculate } from '../src/features/forms/calc';
import { dirtyAfterSave, keepBlankRows } from '../src/features/forms/calculatedPaths';
import type { Answers, FormDefinition } from '../src/features/forms/types';
import { diffPaths } from '../src/features/forms/paths';
import { toV2 } from '../src/features/forms/upgrade';

const form = (name: string) =>
  toV2(JSON.parse(readFileSync(resolve(__dirname, `../../api/database/forms/${name}.json`), 'utf8'))) as FormDefinition;
/** The fill screen's call. */
const filled = (name: string, answers: Answers) => recalculate(form(name).sections, answers);

describe('forms that are not the treasury\'s read other sections as the server does', () => {
  it('district_monthly: churches not submitted is counted from section A', () => {
    const answers = filled('district_monthly', { a: { a_organised_churches: 5 }, e: { e_submitted: 3 } });
    expect((answers.e as Record<string, unknown>).e_not_submitted).toBe(2);
  });

  it('land_q: the summary starts from the rows of the other sections', () => {
    const answers = filled('land_q', {
      a: [{ location: 'Kireka' }, { location: 'Bunga' }],
      b: [{ location: 'Kireka', title_available: 1 }],
      f: {},
    });
    expect(answers.f).toMatchObject({ f_total: 2, f_titles: 1, f_no_titles: 1 });
  });
});

describe('a plain name and a hidden field', () => {
  const sections = [
    { key: 'a', layout: 'fields', fields: [{ key: 'on', type: 'integer' }, { key: 'n', type: 'integer', visible_if: '$on = 1' }] },
    { key: 'b', layout: 'fields', fields: [{ key: 'twice', calc: '$n * 2', blank_as_zero: true }] },
  ] as never;

  it('reads a field hidden by visible_if as blank (L122)', () => {
    expect(recalculate(sections, { a: { on: 0, n: 4 }, b: {} }).b).toEqual({ twice: 0 });
    expect(recalculate(sections, { a: { on: 1, n: 4 }, b: {} }).b).toEqual({ twice: 8 });
  });
});

describe('after a save, a calculated figure is never sent again (L331.3)', () => {
  const sections = form('district_monthly').sections;

  it('leaves nothing to save when only a calculated path differs from the answer', () => {
    const local = { e: { e_submitted: 3, e_not_submitted: null } };
    const server = { e: { e_submitted: 3, e_not_submitted: 2 } };
    expect(dirtyAfterSave(sections, ['e.e_not_submitted', 'e.e_submitted'], local, server)).toEqual([]);
  });

  it('keeps what was typed while the save was on its way', () => {
    const local = { e: { e_submitted: 4, e_not_submitted: 1 } };
    const server = { e: { e_submitted: 3, e_not_submitted: 2 } };
    expect(dirtyAfterSave(sections, ['e.e_not_submitted', 'e.e_submitted'], local, server)).toEqual(['e.e_submitted']);
  });
});

describe('a blank added row never saves without end (L332)', () => {
  const sections = [{ key: 'book', layout: 'repeating_table', columns: [{ key: 'name' }, { key: 'a' }, { key: 'total', calc: '$a', blank_as_zero: true }] }] as never;

  it('is not sent again once the server has dropped it, stays on the screen, and saves once when typed in', () => {
    const stored = { book: [{ name: 'A', a: 1, total: 1 }] };
    const added = { book: [{ name: 'A', a: 1, total: 1 }, {}] };
    expect(dirtyAfterSave(sections, diffPaths(stored, added), added, stored)).toEqual([]);
    const screen = keepBlankRows(sections, added, stored);
    expect(screen.book).toEqual([stored.book[0], {}]);

    const typed = { book: [stored.book[0], { a: 5, total: 5 }] };
    const changed = diffPaths(stored, typed);
    expect(changed).toEqual(['book.1']);
    expect(dirtyAfterSave(sections, changed, typed, { book: [stored.book[0], { total: 5, a: 5 }] })).toEqual([]);
  });

  it('keeps a blank row between two filled ones where it is', () => {
    const local = { book: [{ a: 1 }, {}, { a: 3 }] };
    const server = { book: [{ a: 1, total: 1 }, { a: 3, total: 3 }] };
    expect(keepBlankRows(sections, local, server).book).toEqual([server.book[0], {}, server.book[1]]);
    expect(dirtyAfterSave(sections, ['book.1', 'book.2'], local, server)).toEqual([]);
  });
});

describe('the _district block is recalculated as it is typed (L332, L330.4)', () => {
  it('stewardship_q in district scope: the percentage and the TOTAL row follow', () => {
    const answers = filled('stewardship_q', {
      church: { _district: { head: { total_membership: 100, tithe_participants: 40 }, tithes: { tithe_returned: { m1: 5 }, offering_given: { m1: 7 } } } },
    });
    const block = (answers.church as Record<string, Record<string, Record<string, unknown>>>)._district!;
    expect(block.head!.tithe_pct).toBe(40);
    expect((block.tithes!._totals as Record<string, unknown>).m1).toBe(12);
  });
});
