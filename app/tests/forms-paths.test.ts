import { describe, expect, it } from 'vitest';

import { diffPaths, readPath, removePath, writePath } from '../src/features/forms/paths';

describe('diffPaths', () => {
  it('returns leaf paths for changed scalars', () => {
    const prev = { a: { a1: 1, a2: 2 }, b: { b1: 'x' } };
    const next = { a: { a1: 5, a2: 2 }, b: { b1: 'x' } };
    expect(diffPaths(prev, next)).toEqual(['a.a1']);
  });

  it('diffs repeating-table rows positionally', () => {
    const prev = { media: [{ organisation: 'A' }, { organisation: 'B' }] };
    const next = { media: [{ organisation: 'A' }, { organisation: 'C' }] };
    expect(diffPaths(prev, next)).toEqual(['media.1.organisation']);
  });

  it('lists the row path when a repeating row is deleted', () => {
    const prev = { media: [{ organisation: 'A' }, { organisation: 'B' }] };
    const next = { media: [{ organisation: 'A' }] };
    expect(diffPaths(prev, next)).toEqual(['media.1']);
  });

  it('lists the row path when a repeating row is added', () => {
    const prev = { media: [] };
    const next = { media: [{ organisation: 'A', subs: 10 }] };
    expect(diffPaths(prev, next)).toEqual(['media.0']);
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
