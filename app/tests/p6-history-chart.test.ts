import { describe, expect, it } from 'vitest';

import { changesByRevision, type FieldChange } from '../src/features/forms/historyChanges';
import { labelStep } from '../src/ui/chartLabels';
import { collapseQueue } from '../src/offline/queue';

const ch = (path: string, at: string, over: Partial<FieldChange> = {}): FieldChange => ({ field_path: path, old_value: 1, new_value: 2, user: { id: 2, name: 'Pr. A' }, at, ...over });

describe('History field changes (L194.11)', () => {
  const revs = [
    { action: 'submit', created_at: '2026-12-02T10:00:00Z' },
    { action: 'edit', created_at: '2026-12-03T09:00:00Z' },
    { action: 'edit', created_at: '2026-12-04T15:30:00Z' },
  ];
  it('puts each change under the edit written in the same moment, in the server order', () => {
    const { byRevision, rest } = changesByRevision(revs, [
      ch('churches.church_2.members', '2026-12-03T09:00:01Z'), ch('na_flags.visits', '2026-12-03T09:00:01Z'), ch('a.b', '2026-12-04T15:30:00Z'),
    ]);
    expect(byRevision[1].map((c) => c.field_path)).toEqual(['churches.church_2.members', 'na_flags.visits']);
    expect(byRevision[2].map((c) => c.field_path)).toEqual(['a.b']);
    expect(byRevision[0]).toBeUndefined();
    expect(rest).toEqual([]);
  });
  it('a change that matches no edit is kept, not dropped, and no row is ever made up', () => {
    const { byRevision, rest } = changesByRevision(revs, [ch('x.y', '2026-12-10T00:00:00Z')]);
    expect(Object.keys(byRevision)).toEqual([]);
    expect(rest).toHaveLength(1);
    expect(changesByRevision(revs, [])).toEqual({ byRevision: {}, rest: [] });
  });
});

describe('bar labels (L194.12)', () => {
  it('every label up to 12 bars, every second up to 24, every third above', () => {
    expect([5, 12, 13, 23, 24, 25, 60].map(labelStep)).toEqual([1, 1, 2, 2, 2, 3, 3]);
  });
});

describe('queued N/A marks merge by key (L193.1)', () => {
  it('batches fold their marks instead of the last one replacing the rest', () => {
    const q = [
      { paths: ['na_flags.a'], values: {}, na_flags: { a: true }, base_version: 1, queued_at: 'x' },
      { paths: ['na_flags.b'], values: {}, na_flags: { b: false }, base_version: 1, queued_at: 'y' },
    ];
    expect(collapseQueue(q as never).na_flags).toEqual({ a: true, b: false });
  });
});
