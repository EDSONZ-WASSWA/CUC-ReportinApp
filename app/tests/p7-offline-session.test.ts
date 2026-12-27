import { beforeEach, describe, expect, it } from 'vitest';

import { endSession, loadUser, reconnectWatcher, rememberSignIn, storedUser, type TokenStore } from '../src/lib/meSession';
import { homeFor } from '../src/lib/session';
import { viewKind } from '../src/lib/viewScope';

type U = { id: number; status: 'approved' | 'pending' | 'rejected' | 'deactivated'; must_change_password: boolean; views?: string[] };

const pastor: U = { id: 7, status: 'approved', must_change_password: false, views: ['district', 'department'] };
const offline = () => Promise.reject(Object.assign(new Error('network'), { status: 0 }));
const answer = (status: number) => () => Promise.reject(Object.assign(new Error('x'), { status }));

let token: string | null;
const tokens: TokenStore = { getToken: async () => token, clearToken: async () => { token = null; } };
const load = (fetchMe: () => Promise<U>) => loadUser<U>({ ...tokens, fetchMe });

beforeEach(() => {
  token = 'token';
  const mem = new Map<string, string>();
  (globalThis as { localStorage?: unknown }).localStorage = {
    getItem: (k: string) => mem.get(k) ?? null,
    setItem: (k: string, v: string) => void mem.set(k, v),
    removeItem: (k: string) => void mem.delete(k),
  };
});

describe('opening with no connection (L205)', () => {
  it('opens signed in with the user of the last /me, views included', async () => {
    await load(async () => pastor);
    const opened = await load(offline);
    expect(opened).toEqual({ user: pastor, stale: true });
    expect(homeFor(opened!.user)).toBe('/(app)/dashboard');
    expect(viewKind(opened!.user)).toMatchObject({ dual: true, views: ['district', 'department'] });
  });
  it('opens signed in after a sign-in alone', async () => {
    await rememberSignIn(pastor);
    expect((await load(offline))?.user).toEqual(pastor);
  });
  it('shows sign-in when no user is stored, and keeps the token', async () => {
    const opened = await load(offline);
    expect(opened).toEqual({ user: null, stale: true });
    expect(homeFor(opened!.user)).toBe('/login');
    expect(token).toBe('token');
  });
  it('never uses a stored user without a token', async () => {
    await rememberSignIn(pastor);
    token = null;
    expect(await load(offline)).toEqual({ user: null, stale: false });
  });
  it('a server error changes nothing', async () => {
    await rememberSignIn(pastor);
    expect(await load(answer(500))).toBeNull();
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
  it.each(['deactivated', 'rejected', 'pending'] as const)('a %s account clears both', async (status) => {
    const result = await load(async () => ({ ...pastor, status }));
    expect(result?.user?.status).toBe(status);
    expect([token, await storedUser()]).toEqual([null, null]);
  });
  it('another person signing in replaces the user, and a pending one leaves none', async () => {
    await rememberSignIn({ ...pastor, id: 8 });
    expect((await storedUser<U>())?.id).toBe(8);
    await rememberSignIn({ ...pastor, id: 9, status: 'pending' });
    expect(await storedUser()).toBeNull();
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
