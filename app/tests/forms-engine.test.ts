import { describe, expect, it } from 'vitest';

import { recalculate } from '../src/features/forms/calc';
import { sectionProgress } from '../src/features/forms/progress';
import type { FormDefinition, SectionDef } from '../src/features/forms/types';
import { statusBadge } from '../src/features/forms/status';

const def: FormDefinition = {
  key: 't',
  sections: [
    {
      key: 'a', layout: 'fields',
      fields: [
        { key: 'a1', type: 'integer', required: true },
        { key: 'a2', type: 'integer', required: true },
        { key: 'total', type: 'integer', calc: "$a1 + $a2" },
      ],
    },
    {
      key: 'm', layout: 'matrix',
      rows: [{ key: 'r1' }, { key: 'r2' }],
      columns: [
        { key: 'c1', type: 'integer', total: 'sum' },
        { key: 'c2', type: 'integer', calc: "$c1 * 2" },
      ],
    },
    {
      key: 'office', layout: 'fields', review_panel: true,
      fields: [{ key: 'x', type: 'integer', calc: '99' }],
    },
    {
      key: 'remit', layout: 'church_table', card_layout: true,
      columns: [
        { key: 'tithe', type: 'integer' },
        { key: 'total', type: 'currency', calc: 'sum($tithe)', blank_as_zero: true, read_only: true, total: 'sum' },
      ],
    },
  ],
};

describe('recalculate', () => {
  it('evaluates scalar calc fields', () => {
    const answers: Record<string, any> = { a: { a1: 2, a2: 3 } };
    recalculate(def.sections, answers);
    expect(answers.a.total).toBe(5);
  });

  it('evaluates row calc + sum totals in a matrix', () => {
    const answers: Record<string, any> = { m: { r1: { c1: 4 }, r2: { c1: 6 } } };
    recalculate(def.sections, answers);
    expect(answers.m.r1.c2).toBe(8);
    expect(answers.m._totals.c1).toBe(10);
  });

  it('skips review_panel sections', () => {
    const answers: Record<string, any> = { office: {} };
    recalculate(def.sections, answers);
    expect(answers.office.x).toBeUndefined();
  });

  it('blank_as_zero church-table totals print 0 and still sum district totals', () => {
    const answers: Record<string, any> = {
      remit: {
        church_1: { _church_id: 1, _church_name: 'Alpha' },
        church_2: { _church_id: 2, _church_name: 'Beta', tithe: 250 },
      },
    };
    recalculate(def.sections, answers);
    expect(answers.remit.church_1.total).toBe(0);
    expect(answers.remit.church_2.total).toBe(250);
    expect(answers.remit._totals.total).toBe(250);
  });
});

describe('sectionProgress', () => {
  it('counts filled inputs excluding calc fields', () => {
    const section = def.sections[0] as SectionDef;
    expect(sectionProgress(section, { a1: 1 })).toEqual({ done: 1, total: 2 });
    expect(sectionProgress(section, { a1: 1, a2: 2, total: 3 })).toEqual({ done: 2, total: 2 });
  });
});

describe('statusBadge', () => {
  it('maps every display status to a label', () => {
    expect(statusBadge('overdue').label).toBe('Overdue');
    expect(statusBadge('late').label).toBe('Late');
    expect(statusBadge('returned').label).toBe('Returned');
  });
  it('falls back to not_started for unknown statuses', () => {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    expect(statusBadge('bogus' as any).label).toBe('Not started');
  });
});
