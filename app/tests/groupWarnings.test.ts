import { describe, expect, it } from 'vitest';

import { groupWarnings, rowName } from '../src/features/forms/groupWarnings';

describe('groupWarnings (the edit sheet shows one block per warning id)', () => {
  it('counts the rows a warning fires on and keeps the first message and the order', () => {
    const w = [
      { id: 'a', message: 'A fires' },
      { id: 'b', message: 'B fires' },
      { id: 'a', message: 'A fires' },
      { id: 'a', message: 'A fires' },
    ];
    expect(groupWarnings(w)).toEqual([
      { id: 'a', message: 'A fires', count: 3, places: [] },
      { id: 'b', message: 'B fires', count: 1, places: [] },
    ]);
  });

  it('is empty for no warnings', () => {
    expect(groupWarnings([])).toEqual([]);
    expect(groupWarnings(undefined)).toEqual([]);
  });

  it('names the churches a warning fires on, and keeps the count only for findings with no row (L194.4)', () => {
    const names = { church_1: 'Kireka', church_2: 'Matugga' };
    const w = [
      { id: 'a', message: 'A', row: 'church_1' }, { id: 'a', message: 'A', row: 'church_2' }, { id: 'a', message: 'A', row: 'church_1' },
      { id: 'b', message: 'B', row: null }, { id: 'b', message: 'B', row: null },
    ];
    expect(groupWarnings(w, names)).toEqual([
      { id: 'a', message: 'A', count: 0, places: ['Kireka', 'Matugga'] },
      { id: 'b', message: 'B', count: 2, places: [] },
    ]);
  });
  it('maps a row to a church by key or bare id', () => {
    expect(rowName('2', { church_2: 'Matugga' })).toBe('Matugga');
    expect(rowName('church_2', { church_2: 'Matugga' })).toBe('Matugga');
    expect(rowName('zz', {})).toBeNull();
    expect(rowName(null, {})).toBeNull();
  });
});
