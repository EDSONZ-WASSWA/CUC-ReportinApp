import { describe, expect, it } from 'vitest';

import { ackPayload, groupWarnings, rowName } from '../src/features/forms/groupWarnings';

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
  it('maps a row to a church: the row key itself, or the block key of a block finding (L195)', () => {
    const names = { church_2: 'Matugga' };
    expect(rowName('church_2', names)).toBe('Matugga');
    expect(rowName('church_2.adults', names)).toBe('Matugga');
    expect(rowName('church_2.0', names)).toBe('Matugga');
  });
  it('a repeating-table index, a matrix row, the district block and null name no church', () => {
    const names = { church_2: 'Matugga' };
    expect(rowName('0', names)).toBeNull();
    expect(rowName('adults', names)).toBeNull();
    expect(rowName('_district', names)).toBeNull();
    expect(rowName('_district.adults', names)).toBeNull();
    expect(rowName(null, names)).toBeNull();
  });
});

describe('Preview sends plain warning ids (L196)', () => {
  const names = { church_1: 'Kireka', church_2: 'Matugga' };
  it('the same warning on two church rows is one id and one note', () => {
    const g = groupWarnings([{ id: 'w1', message: 'M', row: 'church_1' }, { id: 'w1', message: 'M', row: 'church_2' }], names);
    expect(g).toHaveLength(1);
    expect(ackPayload(g, { w1: true }, { w1: '  checked with the treasurer ' })).toEqual({
      acknowledged_warnings: ['w1'], warning_notes: { w1: 'checked with the treasurer' },
    });
  });
  it('a block-row warning sends no dotted or colon key', () => {
    const g = groupWarnings([{ id: 'w2', message: 'M', row: 'church_2.adults' }], names);
    expect(g[0].places).toEqual(['Matugga']);
    const body = ackPayload(g, { w2: true }, { w2: 'n' });
    expect(body.acknowledged_warnings).toEqual(['w2']);
    expect(Object.keys(body.warning_notes).every((k) => !/[.:]/.test(k))).toBe(true);
  });
  it('an unticked warning and an empty note are left out', () => {
    expect(ackPayload([{ id: 'a' }, { id: 'b' }], { a: true }, { a: '  ', b: 'x' })).toEqual({ acknowledged_warnings: ['a'], warning_notes: {} });
  });
});
