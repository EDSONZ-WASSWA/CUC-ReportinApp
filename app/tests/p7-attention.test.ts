import type { TFunction } from 'i18next';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { clearIfNothingChanges, holdsQueued, needsAttention, offersFinish, requestReason, showValue, unsentRows } from '../src/features/forms/attention';
import { homeNeedsNotSentCard, notSentReports } from '../src/features/forms/notSent';
import type { FieldDef, FormDefinition, MyFormItem } from '../src/features/forms/types';
import en from '../src/i18n/en.json';
import { closeRefusedSignIn, rememberSignIn, signOutSession, type TokenStore } from '../src/lib/meSession';
import { cacheKeys, cachePut } from '../src/offline/cache';
import { setOwner } from '../src/offline/owner';
import { clearQueue, enqueue, getQueue, markRefused, queueStates } from '../src/offline/queue';
import { sendQueued } from '../src/offline/send';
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

  describe('L209.1: nothing is sent onto a sent report by itself', () => {
    it('only the draft save is tried, and its refusal leaves the queue for Review and send', async () => {
      const puts: number[] = [];
      expect(await sendQueued(7, async (id) => { puts.push(id); return refuse(422); })).toEqual([]);
      expect([puts, await queueStates(), (await getQueue(3)).length]).toEqual([[3], { 3: 'refused' }, 1]);
    });
    it('a draft still goes by itself', async () => {
      expect(await sendQueued(7, async () => undefined)).toEqual([3]);
      expect(await queueStates()).toEqual({});
    });
  });

  describe('L209.2: a queued edit that changes nothing', () => {
    const held = { definition, answers: { stats: { a: '4', b: 2 } } };
    it.each([['422 no_changes', { status: 422, code: 'no_changes' }], ['a dry run with no change', { changes: [] }]])('%s clears that report’s queue and attention', async (_name, outcome) => {
      await enqueue(4, batch(['stats.a'], { 'stats.a': 9 }));
      await markRefused(3);
      expect(await clearIfNothingChanges(3, outcome, held)).toBe('cleared');
      expect(await queueStates()).toEqual({ 4: 'waiting' });
      expect(needsAttention('submitted', (await getQueue(3)).length > 0, false)).toBe(false);
    });
    it.each([{ changes: [{ path: 'stats.a' }] }, { code: 'edit_conflict' }, undefined])('%j keeps it', async (outcome) => {
      expect(await clearIfNothingChanges(3, outcome, held)).toBe(null);
      expect(await queueStates()).toEqual({ 3: 'waiting' });
    });
  });

  describe('L210.5: "already there" only when the report holds the values', () => {
    const none = { code: 'no_changes' };
    it.each([
      ['another value', { definition, answers: { stats: { a: 4, b: 3 } } }],
      ['a section that is not shown', { definition: { sections: [] } as unknown as FormDefinition, answers: {} }],
    ])('keeps the queue for %s', async (_name, report) => {
      expect(await clearIfNothingChanges(3, none, report)).toBe('differs');
      expect((await getQueue(3)).length).toBe(1);
    });
    it('an emptied field counts only where the definition shows it', () => {
      const queue = [{ ...batch(['stats.a'], {}), queued_at: '' }];
      expect(holdsQueued({ definition, answers: {} }, queue)).toBe(true);
      expect(holdsQueued({ definition: { sections: [] } as unknown as FormDefinition, answers: {} }, queue)).toBe(false);
    });
  });

  it('L209.3: a sent report offers no Preview & submit; a draft, a returned one and an edit do', () => {
    expect([offersFinish('submitted', false), offersFinish('draft', false), offersFinish('returned', false), offersFinish('submitted', true)]).toEqual([false, true, true, true]);
  });

  it('L209.4: unsent numbers use the grid’s format', () => {
    const field = (type: string, decimals?: number) => ({ key: 'x', label: 'X', type, decimals }) as FieldDef;
    expect(showValue(9800000, t, field('currency'))).toBe('9,800,000');
    expect(showValue(12345, t, field('integer'))).toBe('12,345');
    expect(showValue(1234.5678, t, field('decimal', 3))).toBe('1,234.568');
    expect(showValue('2026', t, field('text'))).toBe('2026');
    const def = { sections: [{ key: 'c', columns: [field('currency')] }] } as unknown as FormDefinition;
    expect(unsentRows(def, {}, null, [{ ...batch(['c.church_1.x'], { 'c.church_1.x': 5000 }), queued_at: '' }], {}, t)[0].field?.type).toBe('currency');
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

describe('the Home "Not sent" card (L209.5)', () => {
  it('shows on every Home view but the district one, which lists them in its reminders', () => {
    for (const view of ['zone', 'department', 'conference', undefined]) expect(homeNeedsNotSentCard(view, false)).toBe(true);
    expect([homeNeedsNotSentCard('district', false), homeNeedsNotSentCard(undefined, true)]).toEqual([false, false]);
  });
  it('lists every queued report of the person there', async () => {
    expect((await notSentReports([])).map((r) => r.id)).toEqual([3]);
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
