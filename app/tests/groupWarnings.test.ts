import { describe, expect, it } from 'vitest';

import { groupWarnings } from '../src/features/forms/groupWarnings';

describe('groupWarnings (the edit sheet shows one block per warning id)', () => {
  it('counts the rows a warning fires on and keeps the first message and the order', () => {
    const w = [
      { id: 'a', message: 'A fires' },
      { id: 'b', message: 'B fires' },
      { id: 'a', message: 'A fires' },
      { id: 'a', message: 'A fires' },
    ];
    expect(groupWarnings(w)).toEqual([
      { id: 'a', message: 'A fires', count: 3 },
      { id: 'b', message: 'B fires', count: 1 },
    ]);
  });

  it('is empty for no warnings', () => {
    expect(groupWarnings([])).toEqual([]);
    expect(groupWarnings(undefined)).toEqual([]);
  });
});
