import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

import { runChecks } from '../src/features/builder/testFill';
import { recalculate } from '../src/features/forms/calc';
import { sectionProgress } from '../src/features/forms/progress';
import { buildUnits, paginate } from '../src/features/forms/paper/layout';
import type { Answers, FormDefinition } from '../src/features/forms/types';

const def = JSON.parse(readFileSync(new URL('../../api/database/forms/youth_q.json', import.meta.url), 'utf8')) as FormDefinition;
const paper = JSON.parse(readFileSync(new URL('../e2e/fixtures/youth_q-d87-paper.json', import.meta.url), 'utf8'));

const answers = (over: Answers = {}): Answers => recalculate(def.sections, {
  a: { a1: 12, a2: 8 },
  a_membership: { adventurer: { male: 10, female: 12 }, pathfinder: { male: 15, female: 18 }, ambassador: { male: 6, female: 9 }, young_adult: { male: 11, female: 14 } },
  a4a: 2, a4b: 1,
  a_persons: { adventurers: { invested: 6, inducted: 4 }, pathfinders: { invested: 9, inducted: 5 }, ambassadors: { invested: 3, inducted: 2 }, mg_syl: { invested: 2, inducted: 1 } },
  ...over,
});
const fired = (a: Answers) => runChecks(def, a).violations.map((v) => v.id);

describe('youth_q after D87 on the fill screen', () => {
  it('the persons matrix has four rows, two columns and a sum total row', () => {
    const s = def.sections.find((x) => x.key === 'a_persons')!;
    expect(s.layout).toBe('matrix');
    expect((s.rows as { key: string }[]).map((r) => r.key)).toEqual(['adventurers', 'pathfinders', 'ambassadors', 'mg_syl']);
    expect((s.columns as { key: string; total?: string }[]).map((c) => [c.key, c.total])).toEqual([['invested', 'sum'], ['inducted', 'sum']]);
    const totals = (answers().a_persons as { _totals: Record<string, number> })._totals;
    expect(totals).toMatchObject({ invested: 20, inducted: 12 });
  });
  it('the services 4a and 4b carry their own numbers and the section has its instructions', () => {
    const s = def.sections.find((x) => x.key === 'a_services')!;
    expect((s.rows as { key: string }[]).map((r) => r.key)).toEqual(['a4a', 'a4b']);
    expect(JSON.stringify(def.sections.find((x) => x.key === 'a_persons')!.instructions)).toContain('own young people');
  });
  it('a complete, consistent report trips none of the six warnings', () => {
    expect(fired(answers())).toEqual([]);
  });
  it('persons invested with no investiture service, and inducted with no induction service, are warned', () => {
    const v = runChecks(def, answers({ a4a: 0 })).violations;
    expect(v.map((x) => x.id)).toContain('yq-4-invested-no-service');
    expect(v.every((x) => x.severity === 'warning')).toBe(true);
    expect(fired(answers({ a4b: 0 }))).toContain('yq-4-inducted-no-service');
  });
  it('more persons than club members, or than the leaders of item 2, are warned per club', () => {
    expect(fired(answers({ a_persons: { adventurers: { invested: 30, inducted: 0 }, pathfinders: { invested: 0, inducted: 0 }, ambassadors: { invested: 0, inducted: 0 }, mg_syl: { invested: 9, inducted: 0 } } })))
      .toEqual(expect.arrayContaining(['yq-4-adventurer-members', 'yq-4-mg-syl-leaders']));
  });
  it('the persons matrix counts its eight cells as required and fills them from the answers', () => {
    const s = def.sections.find((x) => x.key === 'a_persons')!;
    expect(sectionProgress(s, undefined, {}).total).toBe(8);
    expect(sectionProgress(s, answers().a_persons, answers()).done).toBe(8);
  });
});

describe('youth_q paper model after D87 (L129)', () => {
  it('breaks into the PDF\'s two pages: the persons matrix ends page 1 and B starts page 2', () => {
    const units = buildUnits(paper);
    const heights = units.map((u) => (u.kind === 'table_row' || u.kind === 'table_totals' ? 26 : u.kind === 'table_header' ? 26 : u.kind === 'section_title' ? 40 : u.kind === 'note' ? 40 : u.kind === 'head' ? 215 : 0));
    const pages = paginate(units, heights, 1123 - 2 * 68);
    expect(pages.length).toBe(2);
    const title = (n: number) => pages[n].units.filter((i) => units[i].kind === 'section_title').map((i) => (units[i] as { block: { letter: string | null; title: string } }).block.title);
    expect(title(0).some((t) => /persons invested and inducted/i.test(t))).toBe(true);
    expect(title(1)[0]).toMatch(/PUBLIC CAMPUS MINISTRIES/i);
  });
});
