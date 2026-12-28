import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.hoisted(() => {
  const data = new Map<string, string>();
  (globalThis as { localStorage?: unknown }).localStorage = {
    getItem: (k: string) => data.get(k) ?? null,
    setItem: (k: string, v: string) => void data.set(k, v),
    removeItem: (k: string) => void data.delete(k),
    key: (i: number) => [...data.keys()][i] ?? null,
    get length() { return data.size; },
  };
});

import { chooseForOffline, storeForOffline, type OfflineDeps } from '../src/features/forms/readyOffline';
import type { MyFormItem } from '../src/features/forms/types';
import { setOwner, userKey } from '../src/offline/owner';
import { storage } from '../src/offline/storage';

const item = (id: number | null, days: number, status = 'draft', extra: Partial<MyFormItem> = {}): MyFormItem => ({
  form: { key: `f${id}`, title: 'F' }, period: { id: 1, label: 'Q4', due_on: '2027-01-05' }, submission_id: id,
  display_status: status as MyFormItem['display_status'], completeness_pct: 0, days_left: days, ...extra,
});

const deps = (over: Partial<OfflineDeps> = {}) => ({
  getToken: async () => 't',
  online: async () => true,
  fetchReport: vi.fn(async (_id: number) => ({ submission: { answers_version: 3 } })),
  ...over,
});

beforeEach(async () => {
  for (const key of await storage.keys()) await storage.remove(key);
  setOwner(1);
});

describe('L219.2: which reports are stored for offline', () => {
  it('takes the drafts and returned reports among the ten most urgent, overdue first', () => {
    const items = [
      item(3, 9), item(1, -4, 'overdue'), item(null, -9, 'overdue'), item(2, -1, 'returned'), item(4, 2, 'submitted'),
      ...Array.from({ length: 8 }, (_, i) => item(100 + i, 20 + i)),
    ];
    const ids = chooseForOffline(items).map((i) => i.submission_id);
    expect(ids.slice(0, 3)).toEqual([1, 2, 3]);
    // Ten most urgent: the one with no draft takes a place; the sent one does not count.
    expect(ids).toEqual([1, 2, 3, 100, 101, 102, 103, 104, 105]);
  });

  it('fetches nothing offline', async () => {
    const d = deps({ online: async () => false });
    await storeForOffline([item(1, 1)], d);
    expect(d.fetchReport).not.toHaveBeenCalled();
    expect(await storage.keys()).toEqual([]);
  });

  it('stores under the person who asked, and skips a copy at the same version', async () => {
    const d = deps();
    await storeForOffline([item(1, 1, 'draft', { answers_version: 3 })], d);
    expect(await storage.get(userKey(1, 'sub:1'))).toEqual({ submission: { answers_version: 3 } });
    await storeForOffline([item(1, 1, 'draft', { answers_version: 3 })], d);
    expect(d.fetchReport).toHaveBeenCalledTimes(1);
    await storeForOffline([item(1, 1, 'draft', { answers_version: 4 })], d);
    expect(d.fetchReport).toHaveBeenCalledTimes(2);
  });

  it('goes one at a time and stops when the person changes, storing nothing for the next one', async () => {
    const d = deps({
      fetchReport: vi.fn(async (_id: number) => {
        setOwner(2);
        return { submission: { answers_version: 1 } };
      }),
    });
    await storeForOffline([item(1, 1), item(2, 2)], d);
    expect(d.fetchReport).toHaveBeenCalledTimes(1);
    expect(await storage.keys()).toEqual([]);
  });
});
