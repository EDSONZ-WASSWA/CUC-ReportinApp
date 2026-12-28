import { beforeEach, describe, expect, it } from 'vitest';

import { mergeRemoteAnswers } from '../src/offline/merge';
import { setOwner } from '../src/offline/owner';
import { collapseQueue, enqueue, getQueue, queueLength, clearQueue } from '../src/offline/queue';
import { storage } from '../src/offline/storage';

// Node test env → Platform.OS is 'web' path? storage backend picks localStorage;
// provide a shim so the adapter works under vitest.
beforeEach(() => {
  setOwner(1); // L206: the queue belongs to the signed-in person
  const mem = new Map<string, string>();
  (globalThis as { localStorage?: Storage }).localStorage = {
    getItem: (k: string) => mem.get(k) ?? null,
    setItem: (k: string, v: string) => void mem.set(k, v),
    removeItem: (k: string) => void mem.delete(k),
    clear: () => mem.clear(),
    key: () => null,
    length: 0,
  } as Storage;
});

describe('offline queue', () => {
  it('persists batches per submission and replays in order', async () => {
    await enqueue(1, { paths: ['a.a1'], values: { 'a.a1': 5 }, base_version: 1 });
    await enqueue(1, { paths: ['a.a2'], values: { 'a.a2': 7 }, base_version: 1 });
    await enqueue(1, { paths: ['a.a1'], values: { 'a.a1': 9 }, base_version: 2 });

    const queue = await getQueue(1);
    expect(queue).toHaveLength(2); // same-base batches fold together
    expect(await queueLength(1)).toBe(3);

    const collapsed = collapseQueue(queue);
    expect(collapsed.paths).toEqual(['a.a1', 'a.a2']);
    expect(collapsed.values).toEqual({ 'a.a1': 9, 'a.a2': 7 }); // later write wins
    expect(collapsed.base_version).toBe(2);
  });

  it('records row deletions as paths without values', async () => {
    await enqueue(2, { paths: ['media.0'], values: {}, base_version: 3 });
    const collapsed = collapseQueue(await getQueue(2));
    expect(collapsed.paths).toEqual(['media.0']);
    expect('media.0' in collapsed.values).toBe(false);
  });

  it('clearQueue empties the store', async () => {
    await enqueue(3, { paths: ['a.a1'], values: { 'a.a1': 1 }, base_version: 1 });
    await clearQueue(3);
    expect(await getQueue(3)).toEqual([]);
    expect(await queueLength(3)).toBe(0);
  });
});

describe('mergeRemoteAnswers', () => {
  it('keeps pending local paths, adopts everything else remote', () => {
    const local = { a: { a1: 5, a2: 100 }, b: { b1: 'x' } };
    const remote = { a: { a1: 999, a2: 100, a3: 7 }, b: { b1: 'y' } };
    const { merged, applied } = mergeRemoteAnswers(local, remote, ['a.a1']);
    expect(merged).toEqual({ a: { a1: 5, a2: 100, a3: 7 }, b: { b1: 'y' } });
    expect(applied.sort()).toEqual(['a.a3', 'b.b1']);
  });

  it('pending delete removes the node locally', () => {
    const local = { media: [{}] };
    const remote = { media: [{ org: 'x' }, { org: 'y' }] };
    const { merged } = mergeRemoteAnswers(local, remote, ['media.1']);
    // pending path media.1 absent locally → deleted from merged remote
    expect(merged.media).toEqual([{ org: 'x' }]);
  });

  it('skips _meta paths', () => {
    const { applied } = mergeRemoteAnswers(
      { a: 1, _meta: { carry: { 'a.a1': true } } },
      { a: 2, _meta: { carry: {} } },
      [],
    );
    expect(applied).toEqual(['a']);
  });
});
