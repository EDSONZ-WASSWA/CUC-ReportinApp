import { describe, expect, it } from 'vitest';

import { diffPaths, readPath, removePath, writePath } from '../src/features/forms/paths';

describe('diffPaths', () => {
  it('returns leaf paths for changed scalars', () => {
    const prev = { a: { a1: 1, a2: 2 }, b: { b1: 'x' } };
    const next = { a: { a1: 5, a2: 2 }, b: { b1: 'x' } };
    expect(diffPaths(prev, next)).toEqual(['a.a1']);
  });

  it('names a changed, removed or added row by its id', () => {
    const [a, b] = [{ _row: 'aaaaaaaaaa', organisation: 'A' }, { _row: 'bbbbbbbbbb', organisation: 'B' }];
    expect(diffPaths({ media: [a, b] }, { media: [a, { ...b, organisation: 'C' }] })).toEqual(['media.~bbbbbbbbbb.organisation']);
    expect(diffPaths({ media: [a, b] }, { media: [b] })).toEqual(['media.~aaaaaaaaaa']);
    expect(diffPaths({ media: [] }, { media: [a] })).toEqual(['media.~aaaaaaaaaa']);
  });

  it('sends a table with a row without an id whole, never a row by its place (L336)', () => {
    const rows = [{ organisation: 'A' }, { organisation: 'B' }];
    expect(diffPaths({ media: rows }, { media: [rows[0]!, { organisation: 'C' }] })).toEqual(['media']);
    expect(diffPaths({ media: rows }, { media: [rows[0]!] })).toEqual(['media']);
    expect(diffPaths({ media: [] }, { media: [{ organisation: 'A' }] })).toEqual(['media']);
    expect(diffPaths({ media: rows }, { media: rows.map((r) => ({ ...r })) })).toEqual([]);
  });

  it('ignores _meta (server-owned)', () => {
    const prev = { _meta: { carry: { 'a.a1': true } }, a: { a1: 1 } };
    const next = { _meta: { scope: 'district' }, a: { a1: 1 } };
    expect(diffPaths(prev, next)).toEqual([]);
  });

  it('treats numeric strings as equal to numbers', () => {
    expect(diffPaths({ a: { a1: 5 } }, { a: { a1: '5' } })).toEqual([]);
  });

  it('reports a newly created nested node at the node path', () => {
    expect(diffPaths({}, { stats: { church_1: { '4a': 3 } } })).toEqual(['stats']);
  });
});

describe('read/write/remove path', () => {
  it('round-trips nested values', () => {
    const data = {};
    writePath(data, 'stats.church_1.4a', 7);
    expect(readPath(data, 'stats.church_1.4a')).toEqual({ found: true, value: 7 });
    removePath(data, 'stats.church_1.4a');
    expect(readPath(data, 'stats.church_1.4a').found).toBe(false);
  });
});
