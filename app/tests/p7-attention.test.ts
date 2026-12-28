import type { TFunction } from 'i18next';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { needsAttention, requestReason, showValue, unsentRows } from '../src/features/forms/attention';
import { notSentReports } from '../src/features/forms/notSent';
import type { FormDefinition, MyFormItem } from '../src/features/forms/types';
import en from '../src/i18n/en.json';
import { closeRefusedSignIn, rememberSignIn, signOutSession, type TokenStore } from '../src/lib/meSession';
import { cacheKeys, cachePut } from '../src/offline/cache';
import { setOwner } from '../src/offline/owner';
import { clearQueue, enqueue, getQueue, markRefused, queueStates } from '../src/offline/queue';
import { sendQueued, type QueuedPut } from '../src/offline/send';
import { storage } from '../src/offline/storage';

// The app's i18n pulls in expo-localization; this reads the same English strings.
const t = ((key: string, values: Record<string, unknown> = {}) => {
  const [ns, name] = key.split('.');
  const words = (en as unknown as Record<string, Record<string, string>>)[ns];
  const text = (typeof values.count === 'number' ? words[`${name}_${values.count === 1 ? 'one' : 'other'}`] : undefined) ?? words[name];
  return text.replace(/\{\{(\w+)\}\}/g, (_, v: string) => String(values[v]));
}) as unknown as TFunction;
vi.mock('../src/i18n', () => ({ default: { language: 'en', t: (key: string) => key } }));

const pastor = { id: 7, name: 'Paul', email: 'paul@example.test', phone: '+256700123456', status: 'approved' as const, must_change_password: false };
let token: string | null;
const tokens: TokenStore = { getToken: async () => token, clearToken: async () => { token = null; } };

const definition = {
  sections: [{ key: 'stats', title: 'Statistics', fields: [{ key: 'a', label: 'Baptisms' }, { key: 'b', label: 'Visits' }] }],
} as unknown as FormDefinition;
const submission = { form: { key: 'district_monthly', title: 'District Monthly' }, period: { id: 1, label: 'June 2025', due_on: '2025-07-05' }, definition, answers: { stats: { a: 1 } } };
const batch = (paths: string[], values: Record<string, unknown>, extra: Record<string, unknown> = {}) => ({ paths, values, base_version: 3, ...extra });
const refuse = (status: number) => Promise.reject(Object.assign(new Error('x'), { status }));

beforeEach(async () => {
  token = 'token';
  setOwner(null);
  const mem = new Map<string, string>();
  (globalThis as { localStorage?: unknown }).localStorage = {
    getItem: (k: string) => mem.get(k) ?? null,
    setItem: (k: string, v: string) => void mem.set(k, v),
    removeItem: (k: string) => void mem.delete(k),
    key: (i: number) => [...mem.keys()][i] ?? null,
    get length() { return mem.size; },
  };
  await rememberSignIn(pastor);
  await cachePut(cacheKeys.submission(3), { submission });
  await enqueue(3, batch(['stats.a', 'stats.b'], { 'stats.a': 4, 'stats.b': 2 }));
});

describe('a batch that cannot be resent (L208.1)', () => {
  const rows = async () => unsentRows(definition, submission.answers, null, await getQueue(3), {}, t);

  it('shows for a sent report with a queue, not while it is being edited', () => {
    expect(needsAttention('submitted', true, false)).toBe(true);
    expect([needsAttention('submitted', true, true), needsAttention('draft', true, false), needsAttention('submitted', false, false)]).toEqual([false, false, false]);
  });
  it('lists the unsent values beside the current ones', async () => {
    expect((await rows()).map((r) => [r.title, showValue(r.current, t), showValue(r.unsent, t)])).toEqual([['Baptisms', '1', '4'], ['Visits', '—', '2']]);
  });
  it('the discard confirmation names the count, and discarding clears only that report’s queue', async () => {
    await enqueue(4, batch(['stats.a'], { 'stats.a': 9 }));
    await markRefused(3);
    expect(t('fill.unsent_discard_confirm', { count: (await rows()).length })).toContain('2 unsent changes');
    await clearQueue(3);
    expect(await queueStates()).toEqual({ 4: 'waiting' });
    expect(await getQueue(3)).toEqual([]);
  });
  it('Ask to edit carries the changed fields, with the note after them', async () => {
    expect(requestReason(await rows(), ' I was offline. ', t)).toBe('Changes not yet sent: Baptisms, Visits.\nI was offline.');
    expect(requestReason(await rows(), 'x'.repeat(3000), t)).toHaveLength(2000);
  });

  describe('sending once the report is open again', () => {
    const put = () => refuse(422);
    const get = (can: boolean, status = 'submitted') => async () => ({ submission: { status: status as never, can: { edit: can } } });

    it('a sent report that is open takes the queue as an edit, with the queued base_version', async () => {
      const edits: [number, Omit<QueuedPut, 'form_version'>][] = [];
      expect(await sendQueued(7, put, { get: get(true), edit: async (id, body) => void edits.push([id, body]) })).toEqual([3]);
      expect(edits).toEqual([[3, expect.objectContaining({ changed_paths: ['stats.a', 'stats.b'], base_version: 3, answers: { stats: { a: 4, b: 2 } } })]]);
      expect(await queueStates()).toEqual({});
    });
    it('while it is closed nothing is edited and the queue stays refused', async () => {
      let edited = 0;
      expect(await sendQueued(7, put, { get: get(false), edit: async () => void edited++ })).toEqual([]);
      expect([edited, await queueStates()]).toEqual([0, { 3: 'refused' }]);
    });
    it('a refused edit (changed by someone else) keeps the queue for review', async () => {
      expect(await sendQueued(7, put, { get: get(true), edit: () => refuse(409) })).toEqual([]);
      expect(await queueStates()).toEqual({ 3: 'refused' });
    });
    it('a lost connection on the way leaves it waiting', async () => {
      expect(await sendQueued(7, put, { get: () => refuse(0), edit: async () => undefined })).toEqual([]);
      expect(await queueStates()).toEqual({ 3: 'waiting' });
    });
    it('a returned report takes the ordinary save', async () => {
      expect(await sendQueued(7, async () => undefined, { get: get(false, 'returned'), edit: () => refuse(500) })).toEqual([3]);
    });
  });
});

describe('queued reports the server does not list (L208.2)', () => {
  const listed = (id: number) => [{ submission_id: id }] as MyFormItem[];

  it('come from the device queue with the cached title and period', async () => {
    expect(await notSentReports(listed(99))).toEqual([{ id: 3, state: 'waiting', title: 'District Monthly', period: 'June 2025', due_on: '2025-07-05' }]);
  });
  it('a listed report is not repeated', async () => {
    expect(await notSentReports(listed(3))).toEqual([]);
  });
  it('refused come first, and one without a cached copy still shows', async () => {
    await enqueue(5, batch(['stats.a'], { 'stats.a': 1 }));
    await markRefused(5);
    expect((await notSentReports([])).map((r) => [r.id, r.state, r.title])).toEqual([[5, 'refused', null], [3, 'waiting', 'District Monthly']]);
  });
  it('are only the signed-in person’s', async () => {
    setOwner(8);
    expect(await notSentReports([])).toEqual([]);
  });
});

describe('a refused sign-in (L208.3)', () => {
  beforeEach(async () => { await signOutSession(tokens); });
  const left = async () => (await storage.keys()).filter((k) => k.startsWith('offline:u7:'));

  it.each(['account_rejected', 'account_deactivated'])('403 %s wipes the stored person’s data', async (code) => {
    expect((await left()).length).toBeGreaterThan(0);
    expect(await closeRefusedSignIn(tokens, 'paul@example.test', { status: 403, code })).toBe(true);
    expect(await left()).toEqual([]);
  });
  it.each([[403, 'account_pending'], [401, 'account_rejected'], [422, undefined]])('%i %s wipes nothing', async (status, code) => {
    const before = await left();
    expect(await closeRefusedSignIn(tokens, 'paul@example.test', { status, code })).toBe(false);
    expect(await left()).toEqual(before);
  });
});
