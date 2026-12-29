/**
 * Phase 10, the app's part (API_CONTRACT "Phase 10"): the request headers and the reference, maintenance and the
 * forced update, the web reload, the sync health report and the app lock's rules.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { countsAsFailure, firstScreen, lockDue, lockRequired, noDeviceLock } from '../src/features/applock/model';
import { notificationHref, pushHref } from '../src/features/notifications/href';
import { keepFailedSave } from '../src/features/forms/keepSave';
import { api, ApiError } from '../src/lib/api';
import { exemptFromMaintenance, gateNow, noteConfig, noteRefusal, resetGate } from '../src/lib/appGate';
import { setAppIdentity, setScreen } from '../src/lib/appHeaders';
import { COLD_START_MS, isBelow, releaseToReload, reloadsByItself, screenPattern, versionHeader } from '../src/lib/appVersion';
import { homePath } from '../src/lib/nav';
import { requestIdOf, withReference } from '../src/lib/requestRef';
import { setOwner } from '../src/offline/owner';
import { enqueue, isRefusal, markRefused } from '../src/offline/queue';
import { sendQueued } from '../src/offline/send';
import { storage } from '../src/offline/storage';
import { collectHealth, noteSynced, settleQueue, startSyncHealth, type SyncHealth } from '../src/offline/syncHealth';

const session = vi.hoisted(() => {
  (globalThis as { __DEV__?: boolean }).__DEV__ = false;
  return { token: 'token' as string | null };
});
vi.mock('react-native', () => ({ Platform: { OS: 'android' } }));
vi.mock('expo-constants', () => ({ default: { expoConfig: { extra: { apiBaseUrl: 'http://api.test' } } } }));
vi.mock('../src/lib/storage', () => ({ getToken: async () => session.token, clearToken: async () => { session.token = null; } }));

const memory = new Map<string, string>();
beforeEach(() => {
  memory.clear();
  (globalThis as { localStorage?: unknown }).localStorage = {
    getItem: (k: string) => memory.get(k) ?? null,
    setItem: (k: string, v: string) => void memory.set(k, v),
    removeItem: (k: string) => void memory.delete(k),
    key: (i: number) => [...memory.keys()][i] ?? null,
    get length() { return memory.size; },
  };
  setOwner(5);
});
afterEach(() => {
  resetGate();
  setOwner(null);
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

const answer = (status: number, body: unknown, headers: Record<string, string> = {}) =>
  new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', ...headers } });

describe('request headers', () => {
  it('writes the version, the build and the screen pattern as the contract says', () => {
    expect(versionHeader('1.2.0', '42')).toBe('1.2.0+42');
    expect(versionHeader('1.0.0', '6fbc9d0')).toBe('1.0.0+6fbc9d0');
    expect(versionHeader('1.0.0', 'bad build')).toBe('1.0.0');
    expect(versionHeader('beta', '1')).toBeNull();
    expect(screenPattern(['(app)', 'reports', '[id]'])).toBe('/reports/[id]');
    expect(screenPattern([])).toBe('/');
  });

  it('sends them on every API request', async () => {
    const seen: Record<string, string>[] = [];
    vi.stubGlobal('fetch', async (_url: string, init: { headers: Record<string, string> }) => {
      seen.push(init.headers);
      return answer(200, {});
    });
    setAppIdentity('android', '1.2.0+42');
    setScreen('/reports/[id]');
    await api('me', { auth: false });
    expect(seen[0]).toMatchObject({ 'X-App-Client': 'android', 'X-App-Version': '1.2.0+42', 'X-App-Screen': '/reports/[id]' });
  });
});

describe('the reference', () => {
  it('is shown on an error, not on field errors', async () => {
    vi.stubGlobal('fetch', async () => answer(500, { error: { code: 'server_error', message: 'Something broke.' } }, { 'X-Request-Id': 'K7Q2M9XD4TWP' }));
    const error = await api('me').catch((e: ApiError) => e) as ApiError;
    expect(error.requestId).toBe('K7Q2M9XD4TWP');
    expect(error.message).toBe('Something broke.\nReference: K7Q2M9XD4TWP');
    expect(withReference(error.message, error)).toBe(error.message);
    expect(withReference('Could not load.', error)).toBe('Could not load.\nReference: K7Q2M9XD4TWP');
    expect(new ApiError(422, 'validation_failed', 'Check the fields.', {}, undefined, 'K7Q2M9XD4TWP').message).toBe('Check the fields.');
  });

  it('takes only a well-formed id', () => {
    expect(requestIdOf({ 'x-request-id': 'K7Q2M9XD4TWP' })).toBe('K7Q2M9XD4TWP');
    expect(requestIdOf({ 'X-Request-Id': '<script>' })).toBeUndefined();
  });
});

describe('maintenance and the forced update', () => {
  const details = { message: { en: 'We are updating.', lg: null }, started_at: '2026-12-29T18:00:00+03:00', expected_end_at: null };

  it('hears a 503 maintenance answer and a live config', async () => {
    vi.stubGlobal('fetch', async () => answer(503, { error: { code: 'maintenance', message: 'We are updating.', details } }));
    await api('dashboard').catch(() => undefined);
    expect(gateNow().maintenance?.message).toEqual({ en: 'We are updating.', lg: null });
    expect(gateNow().refusals).toBe(1);
    noteConfig({ maintenance: null }, 'android', '1.0.0');
    expect(gateNow().maintenance).toBeNull();
    // A server, or a mock, without the phase 10 blocks changes nothing.
    noteConfig({ maintenance: { ...details } }, 'android', '1.0.0');
    noteConfig({}, 'android', '1.0.0');
    expect(gateNow().maintenance).not.toBeNull();
  });

  it('lets the IT admin and the owners through', () => {
    expect(exemptFromMaintenance(['it_admin'])).toBe(true);
    expect(exemptFromMaintenance(['system_owner'])).toBe(true);
    expect(exemptFromMaintenance(['president'])).toBe(false);
    expect(exemptFromMaintenance(undefined)).toBe(false);
  });

  it('asks a phone below the minimum to update, and never the web', () => {
    expect(isBelow('1.9.0+5', '1.10.0')).toBe(true);
    expect(isBelow('1.10.0', '1.9.0')).toBe(false);
    expect(isBelow('1.2', '1.2.0')).toBe(false);
    const app = { min_version: { android: '1.2.0', ios: null }, store_url: { android: 'https://store.example.test', ios: null } };
    noteConfig({ app }, 'web', '1.0.0+abc');
    expect(gateNow().update).toBeNull();
    noteConfig({ app }, 'android', '1.0.0+4');
    expect(gateNow().update).toEqual({ min_version: '1.2.0', store_url: 'https://store.example.test' });
    noteConfig({ app }, 'android', '1.2.0+9');
    expect(gateNow().update).toBeNull();
    noteRefusal(426, 'update_required', '', { min_version: '2.0.0', store_url: null }, 'web');
    expect(gateNow().update).toBeNull();
    noteRefusal(426, 'update_required', '', { min_version: '2.0.0', store_url: null }, 'ios');
    expect(gateNow().update).toEqual({ min_version: '2.0.0', store_url: null });
  });

  it('keeps a save that was refused for an old build or maintenance on the device', async () => {
    expect(isRefusal(426)).toBe(false);
    const asked = { owner: 5, who: null, token: 'token', unchanged: async () => true };
    for (const status of [426, 503]) {
      const kept = await keepFailedSave(asked, status, { paths: ['a'], values: { a: 1 }, base_version: 1 }, { status });
      expect(kept.queue).toHaveLength(1);
      expect(await storage.get(`offline:u5:refused:${status}`)).toBeNull();
    }
    const sent = await sendQueued(5, async () => { throw new ApiError(426, 'update_required', 'Update'); });
    expect(sent).toEqual([]);
    expect(await storage.get('offline:u5:refused:426')).toBeNull();
  });

  it('reloads the web once for a new release', () => {
    const server = { version: '1.0.0', commit: 'bbb' };
    expect(releaseToReload(server, '1.0.0+aaa', null)).toBe('1.0.0+bbb');
    expect(releaseToReload(server, '1.0.0+aaa', '1.0.0+bbb')).toBeNull();
    expect(releaseToReload(server, '1.0.0+bbb', null)).toBeNull();
    expect(releaseToReload({ version: '1.0.0', commit: null }, '1.0.0+aaa', null)).toBeNull();
    expect(releaseToReload(server, '1.0.0', null)).toBeNull();
    expect(releaseToReload(null, '1.0.0+aaa', null)).toBeNull();
  });

  it('opens nothing for the maintenance notices', () => {
    for (const type of ['maintenance_started', 'maintenance_ended']) expect(notificationHref({ type, data: {} })).toBeNull();
    expect(pushHref({ type: 'maintenance_started' })).toBeNull();
  });
});

describe('sync health', () => {
  const batch = { paths: ['a'], values: { a: 'SECRET-ANSWER' }, base_version: 1 };

  it('counts, ages and codes only', async () => {
    vi.useFakeTimers({ now: new Date('2026-12-29T08:00:00Z') });
    await enqueue(1, batch);
    vi.setSystemTime(new Date('2026-12-29T09:00:00Z'));
    await enqueue(1, batch); // merged: the age is still counted from the first change
    await enqueue(2, batch);
    await markRefused(2, 5, 'edit_window_closed');
    const health = await collectHealth(5);
    expect(health).toEqual({ queued: 1, oldest_queued_seconds: 3600, failed: 1, last_error_code: 'edit_window_closed', last_success_at: null });
    expect(JSON.stringify(health)).not.toContain('SECRET');
    await settleQueue(1, 5);
    expect(await collectHealth(5)).toMatchObject({ queued: 0, oldest_queued_seconds: null, last_success_at: '2026-12-29T09:00:00.000Z' });
  });

  it('posts at start-up and on a change, at most once an hour', async () => {
    vi.useFakeTimers({ now: new Date('2026-12-29T08:00:00Z') });
    const posted: SyncHealth[] = [];
    const post = async (h: SyncHealth) => void posted.push(h);
    let stop = startSyncHealth(5, post);
    await vi.advanceTimersByTimeAsync(0);
    expect(posted).toHaveLength(1);

    await enqueue(1, batch);
    await vi.advanceTimersByTimeAsync(1000);
    expect(posted).toHaveLength(1);
    await vi.advanceTimersByTimeAsync(3_600_000);
    expect(posted).toHaveLength(2);
    expect(posted[1]).toMatchObject({ queued: 1 });

    // Started again inside the hour with nothing new: nothing is sent.
    stop();
    stop = startSyncHealth(5, post);
    await vi.advanceTimersByTimeAsync(1000);
    expect(posted).toHaveLength(2);
    stop();
    // A day later the start-up report goes although nothing changed.
    vi.setSystemTime(new Date('2026-12-30T08:00:00Z'));
    stop = startSyncHealth(5, post);
    await vi.advanceTimersByTimeAsync(0);
    expect(posted).toHaveLength(3);
    stop();
    await noteSynced(5);
  });

  it('tries again at the next change when the post fails', async () => {
    let fail = true;
    const posted: SyncHealth[] = [];
    const stop = startSyncHealth(5, async (h) => { if (fail) throw new Error('offline'); posted.push(h); });
    await new Promise((r) => setTimeout(r, 10));
    fail = false;
    await enqueue(3, batch);
    await new Promise((r) => setTimeout(r, 10));
    expect(posted).toHaveLength(1);
    stop();
  });
});

describe('the app lock', () => {
  it('is required for officers, the IT admin, system owners and anyone who sees giving by name', () => {
    for (const role of ['president', 'executive_secretary', 'executive_treasurer', 'it_admin', 'system_owner']) expect(lockRequired({ roles: [role], permissions: [] })).toBe(true);
    expect(lockRequired({ roles: ['church_treasurer'], permissions: ['giving.view'] })).toBe(true);
    expect(lockRequired({ roles: ['departmental_director'], permissions: ['reports.export'] })).toBe(false);
  });

  it('locks after the minutes in the background', () => {
    expect(lockDue(0, 5 * 60_000, 5)).toBe(true);
    expect(lockDue(0, 5 * 60_000 - 1, 5)).toBe(false);
    expect(lockDue(null, 10_000_000, 5)).toBe(false);
  });

  it('decides what a person meets', () => {
    const base = { hasDeviceLock: true, required: false, switchedOff: false, warned: false, freshSignIn: false };
    expect(firstScreen(base)).toBe('locked');
    expect(firstScreen({ ...base, freshSignIn: true })).toBe('open');
    expect(firstScreen({ ...base, switchedOff: true })).toBe('open');
    expect(firstScreen({ ...base, switchedOff: true, required: true })).toBe('locked');
    expect(firstScreen({ ...base, hasDeviceLock: false, required: true, freshSignIn: true })).toBe('setup');
    expect(firstScreen({ ...base, hasDeviceLock: false })).toBe('warn');
    expect(firstScreen({ ...base, hasDeviceLock: false, warned: true })).toBe('open');
  });

  it('does not count a closed prompt as an attempt', () => {
    expect(countsAsFailure('user_cancel')).toBe(false);
    expect(countsAsFailure('authentication_failed')).toBe(true);
    expect(countsAsFailure('lockout')).toBe(true);
    expect(noDeviceLock('passcode_not_set')).toBe(true);
  });
});

describe('L283.10: when a new web release reloads by itself', () => {
  const at = (firstRelease: boolean, sinceStart: number, from: string, to: string, home = '/dashboard') =>
    reloadsByItself({ firstRelease, sinceStart, from, to, home });

  it('reloads at a cold start', () => {
    expect(at(true, 800, '/forms/[id]', '/forms/[id]')).toBe(true);
  });

  it('waits when the release is learned later, or has changed while the app runs', () => {
    expect(at(true, COLD_START_MS, '/churches', '/churches')).toBe(false);
    expect(at(false, 800, '/churches', '/churches')).toBe(false);
    expect(at(false, 800, '/churches', '/reports')).toBe(false);
  });

  it('reloads when the user goes to Home, not while already there', () => {
    expect(at(false, 90_000, '/reports', '/dashboard')).toBe(true);
    expect(at(false, 90_000, '/dashboard', '/dashboard')).toBe(false);
  });

  it("takes each role's own Home from the menu (L285.3)", () => {
    const can = () => true;
    expect(homePath(['district_pastor'], can)).toBe('/dashboard');
    expect(homePath(['president'], can)).toBe('/dashboard');
    expect(homePath(['it_admin'], can)).toBe('/admin');
    expect(at(false, 90_000, '/reports', '/admin', homePath(['it_admin'], can))).toBe(true);
    expect(at(false, 90_000, '/admin/users', '/reports', homePath(['it_admin'], can))).toBe(false);
  });
});
