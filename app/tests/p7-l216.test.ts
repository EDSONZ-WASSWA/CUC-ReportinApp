import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const files = new Map<string, string>();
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

import { statusFormName } from '../src/features/dashboards/api';
import { keepFailedSave } from '../src/features/forms/keepSave';
import { askSession } from '../src/lib/askSession';
import { refuseUnsigned, rememberSignIn, signOutSession } from '../src/lib/meSession';
import { watchOtherTabs } from '../src/lib/otherTabs';
import { onLeaveDevice, onSessionEnded } from '../src/lib/session';
import { getOwner, setOwner, userKey } from '../src/offline/owner';
import { wasWiped, wipeUser } from '../src/offline/person';
import { storage } from '../src/offline/storage';

vi.mock('../src/lib/api', () => ({ api: vi.fn(), ApiError: class extends Error {} }));

const source = (file: string) => readFileSync(resolve(__dirname, '../src', file), 'utf8');

beforeEach(async () => {
  files.clear();
  for (const key of await storage.keys()) await storage.remove(key);
  setOwner(null);
});

describe('L216.1: the by-form chart and the donut name a form by its display name', () => {
  it('reads display_name beside form_title', () => {
    expect(statusFormName({ form_title: 'YOUTH', display_name: 'Youth Monthly' })).toBe('Youth Monthly');
    expect(statusFormName({ form_title: 'All reports' })).toBe('All reports');
  });

  it('is what the chart and the donut call', () => {
    expect(source('app/(app)/dashboard.tsx')).toContain('by_form.map(statusFormName)');
    expect(source('features/dashboards/StatusDonut.tsx')).toContain('statusFormName(status)');
  });
});

describe('L216.2: another tab signs out or signs in', () => {
  const tab = () => {
    let listener: (e: unknown) => void = () => undefined;
    let token: string | null = 'mine';
    const changes: (string | null)[] = [];
    watchOtherTabs(
      { addEventListener: (_: string, l: unknown) => { listener = l as typeof listener; }, removeEventListener: () => undefined } as never,
      { getToken: async () => token, held: () => 'mine', onChange: (t) => void changes.push(t) },
    );
    return { changes, fire: async (key: string | null, next: string | null) => { token = next; listener({ key }); await new Promise((r) => setTimeout(r, 0)); } };
  };

  it('acts only when the stored token is no longer this tab\'s', async () => {
    const t = tab();
    await t.fire('offline:owner', 'mine');
    await t.fire('theme', 'other');
    expect(t.changes).toEqual([]);
    await t.fire('auth.token', null);
    await t.fire('auth.token', 'theirs');
    await t.fire(null, null);
    expect(t.changes).toEqual([null, 'theirs', null]);
  });

  it('a 401 to a request without a token ends the session of the person still shown', async () => {
    const ended = vi.fn();
    const off = onSessionEnded(ended);
    const tokens = { getToken: async () => null, clearToken: async () => undefined };
    await refuseUnsigned(tokens, null);
    setOwner(2);
    await refuseUnsigned(tokens, 1);
    expect(ended).not.toHaveBeenCalled();
    await refuseUnsigned(tokens, 2);
    expect(ended).toHaveBeenCalledTimes(1);
    expect(getOwner()).toBeNull();
    off();
  });
});

describe('L216.3 and L216.4: what leaves the device stays gone', () => {
  it('empties the exports at sign-out and at a wipe', async () => {
    const emptied = vi.fn(async () => undefined);
    const off = onLeaveDevice(emptied);
    await signOutSession({ getToken: async () => null, clearToken: async () => undefined }, 4);
    await wipeUser(4);
    expect(emptied).toHaveBeenCalledTimes(2);
    off();
  });

  it('a late failed save for a wiped account queues nothing and restores no record', async () => {
    setOwner(7);
    const asked = { ...(await askSession(async () => 't')), who: { id: 7, name: 'Ann' } };
    setOwner(null);
    await wipeUser(7);
    const kept = await keepFailedSave(asked, 5, { paths: ['a'], values: { a: 1 }, base_version: 1 }, { status: 0 });
    expect(kept.queue).toBeNull();
    expect((await storage.keys()).filter((k) => k.startsWith('offline:u7:'))).toEqual([]);
    // The account signs in again in the same run: it keeps changes once more.
    await rememberSignIn({ id: 7, status: 'approved' });
    expect(wasWiped(7)).toBe(false);
    expect(await storage.get(userKey(7, 'me'))).not.toBeNull();
  });
});
