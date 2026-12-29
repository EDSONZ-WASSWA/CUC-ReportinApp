/**
 * Phase 9 (L238, L239): the sign-in answers, where the app opens, the restricted session, the code fields and the
 * notification links.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';

import { notificationHref, pushHref } from '../src/features/notifications/href';
import { api, ApiError, assertSignedIn } from '../src/lib/api';
import { newDeviceId } from '../src/lib/deviceId';
import { anyCodeReady, challengeIn, cleanAnyCode, cleanCode, clientFor, codeReady, groupSecret, refusal, resendWait } from '../src/lib/secondStep';
import { homeFor, isEnrolmentRequired, onPasswordChangeRequired, onSecondStepEnrolmentRequired, type SessionUser } from '../src/lib/session';

const session = vi.hoisted(() => {
  (globalThis as { __DEV__?: boolean }).__DEV__ = false;
  return { token: 'restricted' as string | null };
});
vi.mock('react-native', () => ({ Platform: { OS: 'ios' } }));
vi.mock('expo-constants', () => ({ default: { expoConfig: { extra: { apiBaseUrl: 'http://api.test' } } } }));
vi.mock('../src/lib/storage', () => ({
  getToken: async () => session.token,
  clearToken: async () => { session.token = null; },
}));

const CHALLENGE = { challenge: 'c'.repeat(64), expires_at: '2026-12-28T10:10:00+03:00', methods: ['totp', 'recovery', 'email'], email_hint: 'j•••@g•••.com', attempts_left: 5 };
const user = (extra: Partial<SessionUser> = {}): SessionUser => ({ status: 'approved', must_change_password: false, ...extra });
const step = (enrolment_required: boolean) => ({ required: true, enabled: !enrolment_required, enrolment_required });

describe('the sign-in answer', () => {
  it('is a challenge with no token', () => {
    const answer = { second_step: CHALLENGE };
    expect(challengeIn(answer)).toEqual(CHALLENGE);
    expect(() => assertSignedIn(answer)).toThrow();
  });

  it('is otherwise a token, or nothing usable', () => {
    expect(challengeIn({ token: 't', user: { id: 1, second_step: step(true) } })).toBeNull();
    expect(challengeIn({})).toBeNull();
    expect(challengeIn({ second_step: { challenge: '' } })).toBeNull();
  });

  it('names the client', () => {
    expect([clientFor('web'), clientFor('ios'), clientFor('android'), clientFor('windows')]).toEqual(['web', 'ios', 'android', 'web']);
  });

  it('makes a device id the contract accepts', () => {
    expect(newDeviceId()).toMatch(/^[0-9a-f]{32}$/);
    expect(newDeviceId(undefined)).not.toBe(newDeviceId(undefined));
    expect(newDeviceId({})).toMatch(/^[0-9a-f]{32}$/);
  });
});

describe('where the app opens', () => {
  it('sends a restricted session to enrolment', () => {
    expect(homeFor(user({ second_step: step(true) }))).toBe('/enrol-second-step');
    expect(homeFor(user({ second_step: step(false) }))).toBe('/(app)/dashboard');
    expect(homeFor(user())).toBe('/(app)/dashboard');
  });

  it('changes the temporary password before enrolling (L238.5)', () => {
    expect(homeFor(user({ must_change_password: true, second_step: step(true) }))).toBe('/change-password');
  });

  it('keeps a pending or closed account where it was', () => {
    expect(homeFor(user({ status: 'pending', second_step: step(true) }))).toBe('/pending');
    expect(homeFor(user({ status: 'deactivated', second_step: step(true) }))).toBe('/login');
  });
});

describe('403 second_step_enrolment_required', () => {
  afterEach(() => vi.unstubAllGlobals());
  const answer = (code: string) => vi.stubGlobal('fetch', async () => new Response(JSON.stringify({ error: { code, message: 'no' } }), { status: 403 }));

  it('flags the session, and only that code does', async () => {
    const enrol = vi.fn();
    const password = vi.fn();
    const stop = [onSecondStepEnrolmentRequired(enrol), onPasswordChangeRequired(password)];
    answer('second_step_enrolment_required');
    await expect(api('dashboard')).rejects.toBeInstanceOf(ApiError);
    expect([enrol.mock.calls.length, password.mock.calls.length]).toEqual([1, 0]);
    answer('forbidden');
    await expect(api('dashboard')).rejects.toBeInstanceOf(ApiError);
    answer('password_change_required');
    await expect(api('dashboard')).rejects.toBeInstanceOf(ApiError);
    expect([enrol.mock.calls.length, password.mock.calls.length]).toEqual([1, 1]);
    expect(isEnrolmentRequired(422, 'second_step_enrolment_required')).toBe(false);
    stop.forEach((s) => s());
  });
});

describe('the code fields', () => {
  it('keeps six digits of an authenticator or email code', () => {
    expect(cleanCode('totp', '123 456')).toBe('123456');
    expect(cleanCode('email', '12a34567')).toBe('123456');
    expect(codeReady('totp', '12345')).toBe(false);
    expect(codeReady('totp', '123456')).toBe(true);
  });

  it('writes a recovery code as XXXXX-XXXXX', () => {
    expect(cleanCode('recovery', 'abcde fghjk')).toBe('ABCDE-FGHJK');
    expect(cleanCode('recovery', 'ABCDE-FGHJKLM')).toBe('ABCDE-FGHJK');
    expect(cleanCode('recovery', 'abcde-')).toBe('ABCDE');
    expect(codeReady('recovery', 'ABCDE-FGHJ')).toBe(false);
    expect(codeReady('recovery', 'ABCDE-FGHJK')).toBe(true);
  });

  it('takes either where the server does', () => {
    expect(cleanAnyCode('123 456')).toBe('123456');
    expect(cleanAnyCode('abcde23456')).toBe('ABCDE-23456');
    expect(cleanAnyCode('2345678')).toBe('23456-78');
    expect(anyCodeReady('123456')).toBe(true);
    expect(anyCodeReady('ABCDE-23456')).toBe(true);
    expect(anyCodeReady('ABC')).toBe(false);
  });

  it('groups the secret in fours', () => {
    expect(groupSecret('JBSWY3DPEHPK3PXP')).toBe('JBSW Y3DP EHPK 3PXP');
  });
});

describe('refusals', () => {
  const of = (status: number, code: string, details?: unknown) => refusal(new ApiError(status, code, 'm', undefined, details));

  it('counts the tries, whichever shape `details` has', () => {
    expect(of(422, 'second_step_code_invalid', { attempts_left: 3 })).toEqual({ key: 'code_invalid_left', params: { count: 3 }, attemptsLeft: 3 });
    expect(of(422, 'second_step_code_invalid', [{ field: 'code', attempts_left: 2 }]).attemptsLeft).toBe(2);
    expect(of(422, 'second_step_code_invalid').key).toBe('code_invalid');
  });

  it('words the others', () => {
    expect(of(401, 'second_step_challenge_expired').restart).toBe(true);
    expect(of(429, 'second_step_locked', { minutes: 15 })).toEqual({ key: 'locked', params: { count: 15 }, locked: true });
    // L258.2: the failure that locks says so at once, with no tries left to count.
    const locking = { status: 422, code: 'second_step_code_invalid', details: { attempts_left: 0, locked_until: '2026-12-28T10:15:00Z' } };
    expect(refusal(locking, Date.parse('2026-12-28T10:00:00Z'))).toEqual({ key: 'locked', params: { count: 15 }, locked: true });
    expect(of(422, 'second_step_method_unavailable', { reason: 'email_recently_changed', until: '2026-12-31' })).toEqual({ key: 'email_recently_changed', params: {}, until: '2026-12-31' });
    expect(of(503, 'mail_unavailable').key).toBe('mail_unavailable');
    expect(of(0, 'network').key).toBe('no_connection');
    expect(of(500, 'error').key).toBeNull();
  });

  it('reads resend_after as seconds or a time', () => {
    expect(resendWait(60)).toBe(60);
    expect(resendWait('2026-12-28T10:01:00Z', Date.parse('2026-12-28T10:00:00Z'))).toBe(60);
    expect(resendWait(undefined)).toBe(60);
  });
});

describe('the security notifications', () => {
  it('open Profile, from the inbox and from a push', () => {
    const security = '/(app)/profile?tab=security';
    expect(notificationHref({ type: 'security_new_device', data: { session_id: 4 } })).toBe(security);
    expect(notificationHref({ type: 'security_second_step_changed', data: { change: 'enrolled' } })).toBe(security);
    expect(notificationHref({ type: 'account_changed_by_admin', data: { change: 'second_step_reset' } })).toBe(security);
    expect(notificationHref({ type: 'account_changed_by_admin', data: { change: 'posting_changed' } })).toBe('/(app)/profile?tab=overview');
    expect(pushHref({ session_id: 4 })).toBe(security);
    expect(pushHref({ change: 'disabled' })).toBe(security);
  });
});
