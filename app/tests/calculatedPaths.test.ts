import { describe, expect, it } from 'vitest';

import { editedPaths, isCalculatedPath } from '../src/features/forms/calculatedPaths';
import type { SectionDef } from '../src/features/forms/types';

const sections = [
  {
    key: 'stats', layout: 'church_table',
    columns: [{ key: 'ss_membership' }, { key: 'stats_reports', calc: 'church_stat_count()' }],
  },
  { key: 'fin', layout: 'fields', fields: [{ key: 'tithe' }, { key: 'sum', calc: 'tithe * 2' }] },
  { key: 'rows', layout: 'repeating_table', columns: [{ key: 'n' }, { key: 'twice', calc: 'n * 2' }] },
] as unknown as SectionDef[];

describe('calculated paths', () => {
  it('recognises the figures the server works out', () => {
    expect(isCalculatedPath(sections, 'stats._totals.ss_membership')).toBe(true);
    expect(isCalculatedPath(sections, 'stats.church_1.stats_reports')).toBe(true);
    expect(isCalculatedPath(sections, 'fin.sum')).toBe(true);
    expect(isCalculatedPath(sections, 'rows.0.twice')).toBe(true);
  });

  it('keeps typed cells and unknown paths', () => {
    expect(isCalculatedPath(sections, 'stats.church_1.ss_membership')).toBe(false);
    expect(isCalculatedPath(sections, 'fin.tithe')).toBe(false);
    expect(isCalculatedPath(sections, 'rows.0.n')).toBe(false);
    expect(isCalculatedPath(sections, 'na_flags.stats.church_1.ss_membership')).toBe(false);
    expect(isCalculatedPath(sections, 'decl.declaration')).toBe(false);
  });

  it('sends the typed paths once each', () => {
    expect(editedPaths(sections, ['stats.church_1.ss_membership', 'stats._totals.ss_membership', 'stats.church_1.stats_reports', 'stats.church_1.ss_membership']))
      .toEqual(['stats.church_1.ss_membership']);
  });
});
