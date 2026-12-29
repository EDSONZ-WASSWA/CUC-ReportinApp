import { beforeEach, describe, expect, it } from 'vitest';

import { closeByIdentifier, endSession, loadUser, reconnectWatcher, refuseToken, rememberSignIn, signOutSession, storedUser, type TokenStore } from '../src/lib/meSession';
import { homeFor, onAccountClosed } from '../src/lib/session';
import { viewKind } from '../src/lib/viewScope';
import { cacheGet, cacheKeys, cachePut } from '../src/offline/cache';
import { setOwner } from '../src/offline/owner';
import { unsentCount, waitingPeople } from '../src/offline/person';
import { clearQueue, enqueue, getQueue, isRefusal, markRefused, queueStates, subscribeQueue } from '../src/offline/queue';
import { queueRow } from '../src/features/forms/queueRow';
import { filtersFor, refusedFilter, topReminders } from '../src/features/forms/myFormsModel';
import type { MyFormItem } from '../src/features/forms/types';
import { sendQueued, type QueuedPut } from '../src/offline/send';
import { storage } from '../src/offline/storage';

type U = { id: number; status: 'approved' | 'pending' | 'rejected' | 'deactivated' | 'suspended'; must_change_password: boolean; name?: string; email?: string; phone?: string; views?: string[] };

const pastor: U = { id: 7, name: 'Paul Pastor', email: 'Paul@Example.test', phone: '+256700123456', status: 'approved', must_change_password: false, views: ['district', 'department'] };
const offline = () => Promise.reject(Object.assign(new Error('network'), { status: 0 }));
const answer = (status: number) => () => Promise.reject(Object.assign(new Error('x'), { status }));

let token: string | null;
const tokens: TokenStore = { getToken: async () => token, clearToken: async () => { token = null; } };
const load = (fetchMe: () => Promise<U>) => loadUser<U>({ ...tokens, fetchMe });

beforeEach(() => {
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
});

describe('opening with no connection (L205)', () => {
  it('opens signed in with the user of the last /me, views included', async () => {
    await load(async () => pastor);
    const opened = await load(offline);
    expect(opened).toEqual({ user: pastor, stale: true, serverDown: false });
    expect(homeFor(opened!.user)).toBe('/(app)/dashboard');
    expect(viewKind(opened!.user)).toMatchObject({ dual: true, views: ['district', 'department'] });
  });
  it('opens signed in after a sign-in alone', async () => {
    await rememberSignIn(pastor);
    expect((await load(offline))?.user).toEqual(pastor);
  });
  it('shows sign-in when no user is stored, and keeps the token', async () => {
    const opened = await load(offline);
    expect(opened).toEqual({ user: null, stale: true, serverDown: false });
    expect(homeFor(opened!.user)).toBe('/login');
    expect(token).toBe('token');
  });
  it('never uses a stored user without a token', async () => {
    await rememberSignIn(pastor);
    token = null;
    expect(await load(offline)).toEqual({ user: null, stale: false });
  });
  it.each([500, 503])('a %i opens the stored user and says the server is unavailable', async (status) => {
    await rememberSignIn(pastor);
    expect(await load(answer(status))).toEqual({ user: pastor, stale: true, serverDown: true });
    expect(token).toBe('token');
  });
  it('another error changes nothing', async () => {
    await rememberSignIn(pastor);
    expect(await load(answer(429))).toBeNull();
    expect(await storedUser()).toEqual(pastor);
  });
});

describe('what ends the stored session', () => {
  beforeEach(async () => { await rememberSignIn(pastor); });

  it('a 401 clears the token and the user', async () => {
    expect(await load(answer(401))).toEqual({ user: null, stale: false });
    expect([token, await storedUser()]).toEqual([null, null]);
  });
  it('signing out clears both', async () => {
    await endSession(tokens);
    expect([token, await storedUser()]).toEqual([null, null]);
  });
  it.each(['deactivated', 'rejected', 'suspended'] as const)('a %s account clears both', async (status) => {
    const result = await load(async () => ({ ...pastor, status }));
    expect(result?.user?.status).toBe(status);
    expect([token, await storedUser()]).toEqual([null, null]);
  });
  it('another person signing in replaces the user', async () => {
    await rememberSignIn({ ...pastor, id: 8 });
    expect((await storedUser<U>())?.id).toBe(8);
  });
  it('a pending account keeps its session, offline too', async () => {
    const pending: U = { ...pastor, status: 'pending' };
    await load(async () => pending);
    expect(token).toBe('token');
    const opened = await load(offline);
    expect(opened?.user).toEqual(pending);
    expect(homeFor(opened!.user)).toBe('/pending');
  });
});

describe('the connection returning', () => {
  it('asks /me again and stores the newer answer', async () => {
    await rememberSignIn(pastor);
    const watch = reconnectWatcher();
    const first = await load(offline);
    expect(watch(first!.stale, false)).toBe(false);
    expect(watch(first!.stale, true)).toBe(true);
    const fresh = await load(async () => ({ ...pastor, views: ['district'] }));
    expect(fresh?.stale).toBe(false);
    expect((await storedUser<U>())?.views).toEqual(['district']);
  });
  it('asks nothing when /me was already answered, or the device was never offline', () => {
    const watch = reconnectWatcher();
    expect(watch(true, true)).toBe(false);
    watch(false, false);
    expect(watch(false, true)).toBe(false);
  });
});

const batch = (path: string, value: unknown) => ({ paths: [path], values: { [path]: value }, base_version: 1 });
const other: U = { id: 8, name: 'Sara Second', status: 'approved', must_change_password: false };

/** A signs in, caches a report and My Forms, and queues two changes on report 3. */
async function pastorWorks() {
  await rememberSignIn(pastor);
  await cachePut(cacheKeys.submission(3)!, { submission: { answers: { a: { a1: 1, a2: 2 } } } });
  await cachePut(cacheKeys.submission(4)!, { submission: { answers: {} } });
  await cachePut(cacheKeys.myForms()!, { data: ['mine'] });
  await enqueue(3, batch('a.a1', 5));
  await enqueue(3, batch('a.a3', 9));
}

function recorder() {
  const calls: { id: number; body: QueuedPut }[] = [];
  return { calls, put: async (id: number, body: QueuedPut) => { calls.push({ id, body }); } };
}

describe('the offline store belongs to one person (L206)', () => {
  beforeEach(pastorWorks);

  it('signing out counts what is unsent, then keeps the queue and its report only', async () => {
    expect(await unsentCount(pastor.id)).toBe(2);
    await signOutSession(tokens);
    expect(await unsentCount(pastor.id)).toBe(2);
    expect(await storage.keys()).toEqual(expect.arrayContaining(['offline:u7:queue:3', 'offline:u7:sub:3']));
    expect(await cacheGet('offline:u7:sub:4')).toBeNull();
    expect(await cacheGet('offline:u7:my-forms')).toBeNull();
    // Of the stored /me only who it is stays (no roles or permissions).
    expect(await cacheGet('offline:u7:me')).toEqual({ id: 7, name: 'Paul Pastor', email: 'Paul@Example.test', phone: '+256700123456' });
    expect(await storedUser()).toBeNull();
  });
  it('signing out with nothing unsent leaves nothing of theirs', async () => {
    await storage.remove('offline:u7:queue:3');
    await signOutSession(tokens);
    expect((await storage.keys()).filter((k) => k.startsWith('offline:u7:'))).toEqual([]);
  });
  it('the sign-in note names whose changes are waiting', async () => {
    await signOutSession(tokens);
    expect(await waitingPeople()).toEqual([{ id: 7, name: 'Paul Pastor' }]);
  });
  it('the next person neither sees nor sends them', async () => {
    await signOutSession(tokens);
    token = 'second';
    await rememberSignIn(other);
    expect(await cacheGet(cacheKeys.submission(3))).toBeNull();
    expect(await cacheGet(cacheKeys.myForms())).toBeNull();
    expect(await getQueue(3)).toEqual([]);
    const { calls, put } = recorder();
    expect(await sendQueued(other.id, put)).toEqual([]);
    expect(await sendQueued(pastor.id, put)).toEqual([]);
    expect(calls).toEqual([]);
    expect(await unsentCount(pastor.id)).toBe(2);
  });
  it('a 401 and another sign-in leave them untouched too', async () => {
    await load(answer(401));
    token = 'second';
    await rememberSignIn(other);
    expect(await unsentCount(pastor.id)).toBe(2);
    expect(await getQueue(3)).toEqual([]);
  });
  it('are sent when that person signs in again', async () => {
    await signOutSession(tokens);
    token = 'again';
    await rememberSignIn(pastor);
    const { calls, put } = recorder();
    expect(await sendQueued(pastor.id, put)).toEqual([3]);
    expect(calls).toEqual([{ id: 3, body: { answers: { a: { a1: 5, a2: 2, a3: 9 } }, na_flags: undefined, changed_paths: ['a.a1', 'a.a3'], base_version: 1, form_version: undefined } }]);
    expect(await unsentCount(pastor.id)).toBe(0);
    expect(await waitingPeople()).toEqual([]);
  });
  it('stay queued when the server does not take them', async () => {
    for (const status of [0, 409, 422, 503]) {
      expect(await sendQueued(pastor.id, answer(status))).toEqual([]);
    }
    expect(await unsentCount(pastor.id)).toBe(2);
  });
  it('keep what was queued while they were being sent', async () => {
    await sendQueued(pastor.id, async () => { await enqueue(3, batch('a.a4', 1)); });
    expect(await unsentCount(pastor.id)).toBe(3);
  });
  it.each(['deactivated', 'rejected', 'suspended'] as const)('a %s account is wiped, the queue included', async (status) => {
    await load(async () => ({ ...pastor, status }));
    expect((await storage.keys()).filter((k) => k.startsWith('offline:u7:'))).toEqual([]);
  });
});

describe('items stored before L206', () => {
  const old = async () => {
    await storage.set('offline:sub:3', { submission: {} });
    await storage.set('offline:my-forms', { data: [] });
    await storage.set('offline:queue:3', [{ ...batch('a.a1', 5), queued_at: 'x' }]);
    await storage.set('offline:formdef:youth_q', { key: 'youth_q' });
  };

  it('move under the stored token\'s user at the first /me', async () => {
    await old();
    await load(async () => pastor);
    expect((await storage.keys()).filter((k) => /^offline:(sub|queue|my-forms)/.test(k))).toEqual([]);
    expect(await getQueue(3)).toHaveLength(1);
    expect(await cacheGet(cacheKeys.myForms())).toEqual({ data: [] });
    expect(await cacheGet('offline:formdef:youth_q')).toEqual({ key: 'youth_q' });
  });
  it.each(['no token', 'a refused token'])('stay untouched and are never sent after %s', async (why) => {
    await old();
    if (why === 'no token') token = null;
    await load(why === 'no token' ? offline : answer(401));
    token = 'later';
    await rememberSignIn(other);
    await load(async () => other);
    expect(await getQueue(3)).toEqual([]);
    expect(await storage.keys()).toEqual(expect.arrayContaining(['offline:sub:3', 'offline:queue:3', 'offline:my-forms']));
    const { calls, put } = recorder();
    await sendQueued(other.id, put);
    expect(calls).toEqual([]);
  });
});

const mine = async () => (await storage.keys()).filter((k) => k.startsWith('offline:u7:'));
const refused = (code: string) => () => Promise.reject(Object.assign(new Error('x'), { status: 401, code }));

describe('a closed account leaves the device (L207.1)', () => {
  beforeEach(pastorWorks);

  it.each(['account_deactivated', 'account_rejected', 'account_suspended'])('a 401 %s wipes, ends the session and says so', async (code) => {
    let told = 0;
    const off = onAccountClosed(() => { told += 1; });
    await refuseToken(tokens, 'token', code);
    off();
    expect([await mine(), token, await storedUser(), told]).toEqual([[], null, null, 1]);
  });
  it('the same on the /me of a start', async () => {
    expect(await load(refused('account_deactivated'))).toEqual({ user: null, stale: false, closed: true });
    expect(await mine()).toEqual([]);
  });
  it('a plain 401 wipes nothing', async () => {
    await refuseToken(tokens, 'token', 'unauthenticated');
    expect(token).toBeNull();
    expect(await unsentCount(pastor.id)).toBe(2);
    expect(await cacheGet('offline:u7:my-forms')).not.toBeNull();
  });
  it.each(['paul@example.test ', '0700 123 456', '+256700123456'])('a refused sign-in as %s wipes a signed-out person', async (identifier) => {
    await signOutSession(tokens);
    expect(await closeByIdentifier(tokens, identifier)).toBe(true);
    expect([await mine(), await waitingPeople()]).toEqual([[], []]);
  });
  it('a refused sign-in also finds the person after a plain 401, and ends a live session', async () => {
    expect(await closeByIdentifier(tokens, 'paul@example.test')).toBe(true);
    expect([await mine(), token]).toEqual([[], null]);
  });
  it.each(['someone@example.test', '0700999999', ''])('an identifier that matches nobody stored (%s) wipes nothing', async (identifier) => {
    const before = await storage.keys();
    expect(await closeByIdentifier(tokens, identifier)).toBe(false);
    expect(await storage.keys()).toEqual(before);
    expect(token).toBe('token');
  });
});

describe('unsent and refused changes in My Forms and Home (L207.3)', () => {
  beforeEach(pastorWorks);
  const item = (submission_id: number | null, display_status = 'draft') => ({
    form: { key: `f${submission_id}`, title: 't' }, period: { id: 1, label: 'Q4', due_on: '2027-01-05' }, submission_id, display_status, completeness_pct: 0, days_left: 20,
  }) as MyFormItem;

  it('a queued report is waiting to send and opens the report', async () => {
    const states = await queueStates();
    expect(queueRow(item(3), states)).toEqual({ state: 'waiting', labelKey: 'forms.waiting_to_send', tone: 'soon', href: '/(app)/forms/3' });
    expect(queueRow(item(4), states)).toBeNull();
    expect(queueRow(item(null), states)).toBeNull();
  });
  it('one the server refused needs attention, until it is sent or dropped', async () => {
    let changes = 0;
    const off = subscribeQueue(() => { changes += 1; });
    await sendQueued(pastor.id, answer(409));
    expect(queueRow(item(3), await queueStates())).toMatchObject({ state: 'refused', labelKey: 'forms.needs_attention', href: '/(app)/forms/3' });
    await sendQueued(pastor.id, async () => undefined);
    off();
    expect(await queueStates()).toEqual({});
    expect(changes).toBe(2);
  });
  it('the fill screen marks only what is queued', async () => {
    await markRefused(3);
    await markRefused(4);
    expect(await queueStates()).toEqual({ 3: 'refused' });
    await clearQueue(3);
    expect(await queueStates()).toEqual({});
  });
  it('only a refusal marks, and only the signed-in person sees it', async () => {
    expect([409, 422, 403].map(isRefusal)).toEqual([true, true, true]);
    expect([0, 401, 408, 429, 500].map(isRefusal)).toEqual([false, false, false, false, false]);
    token = 'second';
    await rememberSignIn(other);
    expect(await queueStates()).toEqual({});
  });
  it('signing out keeps the refused mark with the queue', async () => {
    await markRefused(3);
    await signOutSession(tokens);
    expect(await mine()).toContain('offline:u7:refused:3');
  });
  it('My Forms opens on the tab of a refused report', () => {
    const rows = [{ ...item(1), form: { key: 'm', title: 'm', cycle: 'monthly' } }, { ...item(2), form: { key: 'q', title: 'q', cycle: 'quarterly' } }];
    const filters = filtersFor(rows);
    expect(refusedFilter(rows, filters, { 1: 'refused' })).toBe('monthly');
    expect(refusedFilter(rows, filters, { 2: 'refused' })).toBe('quarterly');
    expect(refusedFilter(rows, filters, { 1: 'waiting' })).toBeUndefined();
  });
  it('the Home card puts a refused report first, a sent one too', () => {
    const items = [1, 2, 3, 4, 5, 6].map((id) => item(id));
    const r = topReminders([...items, item(9, 'submitted')], 5, { 9: 'refused', 6: 'waiting' });
    expect(r.shown[0].submission_id).toBe(9);
    expect(r.total).toBe(7);
  });
});
