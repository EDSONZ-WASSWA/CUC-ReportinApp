/** Phase 9 (L245, G9): the request's state and time left, the guard, the notification links and the idle sign-out. */
import { beforeAll, describe, expect, it } from 'vitest';

import { errorKey, grantHours, leftParts, placeLine, reasonReady, stateOf, STATE_TONE, timeLeftMs } from '../src/features/interventions/model';
import { notificationHref, pushHref } from '../src/features/notifications/href';
import { mayOpen } from '../src/lib/adminAccess';
import { refuseToken } from '../src/lib/meSession';
import { noteSessionEnd, sessionEndNotice } from '../src/lib/session';

const NOW = Date.parse('2026-12-28T10:00:00+03:00');
const at = (minutes: number) => new Date(NOW + minutes * 60_000).toISOString();

describe('a request’s state', () => {
  const of = (status: Parameters<typeof stateOf>[0]['status'], expires_at: string | null = null) => stateOf({ status, expires_at }, NOW);

  it('words each status', () => {
    expect(of('pending')).toBe('waiting');
    expect(of('approved', at(5))).toBe('live');
    expect(['refused', 'withdrawn', 'revoked', 'expired'].map((s) => of(s as 'refused'))).toEqual(['refused', 'withdrawn', 'revoked', 'expired']);
    expect(Object.keys(STATE_TONE)).toHaveLength(6);
  });

  it('expires a grant whose end has passed, before the nightly task has', () => {
    expect(of('approved', at(0))).toBe('expired');
    expect(of('approved', null)).toBe('expired');
  });

  it('counts the time left', () => {
    expect(timeLeftMs(at(-1), NOW)).toBe(0);
    expect(leftParts(timeLeftMs(at(23 * 60 + 59), NOW))).toEqual({ key: 'hours', hours: 23, minutes: 59 });
    expect(leftParts(30_000)).toEqual({ key: 'minutes', hours: 0, minutes: 1 });
    expect(leftParts(0)).toBeNull();
  });

  it('takes 1 to 72 hours and a reason of 5 characters', () => {
    expect([grantHours('24'), grantHours('1'), grantHours('72')]).toEqual([24, 1, 72]);
    expect([grantHours('0'), grantHours('73'), grantHours('1.5'), grantHours('')]).toEqual([null, null, null, null]);
    expect(reasonReady('  abcd ')).toBe(false);
    expect(reasonReady('totals')).toBe(true);
  });

  it('names the place once, and words the refusals it knows', () => {
    const named = (name: string) => ({ id: 1, name });
    expect(placeLine({ id: 1, reference_no: null, form: 'F', period: null, subject: { type: 'district', ...named('Makerere') }, district: named('Makerere'), zone: named('Central') })).toBe('Makerere · Central');
    expect(errorKey({ status: 409, code: 'not_pending' })).toBe('not_pending');
    expect(errorKey({ status: 0 })).toBe('no_connection');
    expect(errorKey({ status: 500, code: 'error' })).toBeNull();
  });
});

describe('the guard', () => {
  const can = (...held: string[]) => (p: string) => held.includes(p);

  it('keeps the console page for the requester and Access requests for those who decide', () => {
    expect(mayOpen('/admin/interventions', can('interventions.request'))).toBe(true);
    expect(mayOpen('/(app)/admin/interventions/4', can('interventions.decide', 'users.manage'))).toBe(false);
    expect(mayOpen('/access-requests?id=4', can('interventions.decide'))).toBe(true);
    expect(mayOpen('/(app)/access-requests', can('interventions.request'))).toBe(false);
  });
});

describe('the intervention notifications (G9)', () => {
  const decision = '/(app)/access-requests?id=7';
  const own = '/(app)/admin/interventions?id=7';

  it('open by type, never the report', () => {
    expect(notificationHref({ type: 'intervention_requested', data: { intervention_id: 7, submission_id: 812 } })).toBe(decision);
    expect(notificationHref({ type: 'intervention_decided', data: { intervention_id: 7, decision: 'revoked' } })).toBe(own);
  });

  it('a push names the type in data, and an older one is read by its keys', () => {
    expect(pushHref({ type: 'intervention_decided', intervention_id: 7 })).toBe(own);
    expect(pushHref({ type: 'intervention_requested', intervention_id: 7 })).toBe(decision);
    expect(pushHref({ intervention_id: 7, decision: 'approved' })).toBe(own);
    expect(pushHref({ intervention_id: 7 })).toBe(decision);
    expect(pushHref({ type: 'security_second_step_changed', change: 'enrolled' })).toBe('/(app)/profile?tab=security');
    expect(pushHref({ type: 'account_changed_by_admin', change: 'posting_changed' })).toBe('/(app)/profile?tab=overview');
  });
});

describe('401 session_expired', () => {
  // The offline store reads localStorage when there is one.
  beforeAll(() => {
    const mem = new Map<string, string>();
    (globalThis as { localStorage?: unknown }).localStorage = {
      getItem: (k: string) => mem.get(k) ?? null, setItem: (k: string, v: string) => void mem.set(k, v),
      removeItem: (k: string) => void mem.delete(k), key: (i: number) => [...mem.keys()][i] ?? null,
      get length() { return mem.size; },
    };
  });

  const tokens = () => {
    let token: string | null = 't';
    return { getToken: async () => token, clearToken: async () => { token = null; } };
  };

  it('is remembered for the sign-in notice by its reason, and no other 401 is', async () => {
    noteSessionEnd(null);
    await refuseToken(tokens(), 't', 'unauthenticated', null, 'idle');
    expect(sessionEndNotice()).toBe(null);
    await refuseToken(tokens(), 't', 'session_expired', null, 'idle');
    expect(sessionEndNotice()).toBe('idle');
    // L262.3: the absolute lifetime, or a server that names no reason, is not "without use".
    for (const reason of ['absolute', undefined]) {
      await refuseToken(tokens(), 't', 'session_expired', null, reason);
      expect(sessionEndNotice()).toBe('ended');
    }
    noteSessionEnd(null);
  });
});
