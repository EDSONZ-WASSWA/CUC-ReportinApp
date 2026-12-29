import { describe, expect, it, vi } from 'vitest';

import type { PaperModel } from '../src/features/forms/paper/types';
import { churchWeeks, type Rollups } from '../src/features/forms/rollups';
import { declarationPaper, pendingMerge } from '../src/features/treasury/live/model';
import { mayOpenAnalysis } from '../src/lib/adminAccess';

// `label()` reads the app language, which would pull Expo into a node test.
vi.mock('../src/i18n', () => ({ default: { language: 'en' } }));

const paper = (blocks: unknown[]) => ({
  title: "Church Treasurer's Cash Book", title_block: [{ label: 'SDA Church', value: 'Bunga Central' }],
  page: { size: 'A4', orientation: 'landscape', font_pt: 9, margins_mm: { top: 10, right: 10, bottom: 10, left: 10 }, width_mm: 297, height_mm: 210 },
  blocks,
}) as unknown as PaperModel;

describe('the declaration alone (?part=declaration)', () => {
  it('starts at the letterhead page, portrait, with its title and no cash book title block', () => {
    const cut = declarationPaper(paper([
      { kind: 'table' }, { kind: 'page_break' },
      { kind: 'section_title', title: 'DECLARATION', letterhead: true, instructions: null }, { kind: 'lines', items: [] },
    ]))!;
    expect(cut.title).toBe('DECLARATION');
    expect(cut.title_block).toEqual([]);
    expect([cut.page.orientation, cut.page.width_mm, cut.page.height_mm]).toEqual(['portrait', 210, 297]);
    expect(cut.blocks.map((b) => b.kind)).toEqual(['lines']);
  });
  it('is nothing for a paper with no second page', () => {
    expect(declarationPaper(paper([{ kind: 'table' }]))).toBeNull();
  });
});

describe('a church row filled by its weekly reports', () => {
  const meta = (weeks_final: number, weeks_expected: number) => ({ value: '1.0000', weeks_final, weeks_expected, locked: true });
  const columns = ['m1_received', 'm1_remitted', 'm2_received', 'typed'].map((key) => ({ key, type: 'currency', label: { en: key }, ...(key === 'typed' ? {} : { rollup: { part: `month_${key[1]}` } }) }));
  const rollups = { 't.church_1.m1_received': meta(1, 5), 't.church_1.m1_remitted': meta(1, 5), 't.church_1.m2_received': meta(4, 4) } as Rollups;

  it('counts each month once', () => {
    expect(churchWeeks(rollups, 't.church_1', columns as never)).toEqual({ confirmed: 5, expected: 9 });
  });
  it('is nothing for a church with no figure from them', () => {
    expect(churchWeeks(rollups, 't.church_2', columns as never)).toBeNull();
  });
});

it('finds a waiting merge of the two names whichever is kept', () => {
  const merges = [{ status: 'refused', keep: { id: 1 }, merge: { id: 2 } }, { status: 'pending', keep: { id: 2 }, merge: { id: 1 } }];
  expect(pendingMerge(merges, 1, 2)).toBe(merges[1]);
  expect(pendingMerge(merges, 1, 3)).toBeUndefined();
});

it('opens the analysis only where the server says so', () => {
  expect(mayOpenAnalysis({ abilities: { treasury_analysis: true } })).toBe(true);
  expect(mayOpenAnalysis({ abilities: { treasury_analysis: false } })).toBe(false);
  expect(mayOpenAnalysis({})).toBe(false);
});
