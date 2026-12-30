import { beforeEach, describe, expect, it } from 'vitest';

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
