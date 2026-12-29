import type { Page } from '@playwright/test';

import { API, mockP8 } from './p8-mocks';
import { USER } from './p2-mocks';

/**
 * Mocked API for phase 9, part 2 (the second sign-in step, its enrolment, sessions and devices). Shapes follow
 * API_CONTRACT.md "Phase 9"; the rest of the app is answered by the phase 8 mocks. All names, codes and keys are
 * made up.
 */
export type P9Start =
  /** Signed out; the password is answered by a challenge. */
  | 'challenge'
  /** Signed out; the password gives a restricted session. */
  | 'enrol'
  /** The same with a temporary password: D76 first. */
  | 'temporary'
  /** Signed in, the second step on (required). */
  | 'signed-in'
  /** Signed in, the second step off (not required). */
  | 'optional';

export const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
export const CODES = ['ABCDE-FGHJK', 'LMNPQ-RSTUV', 'WXYZ2-34567', '89ABC-DEFGH', 'JKLMN-PQRST', 'UVWXY-Z2345', '6789A-BCDEF', 'GHJKL-MNPQR', 'STUVW-XYZ23', '45678-9ABCD'];

/** A stand-in drawing: the app only draws what the API sends. */
const QR = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 29 29"><rect width="29" height="29" fill="#fff"/><path fill="#000" d="${Array.from({ length: 29 * 29 }, (_, i) => i)
  .filter((i) => (i * 7 + Math.floor(i / 29) * 3) % 5 < 2)
  .map((i) => `M${i % 29} ${Math.floor(i / 29)}h1v1h-1z`)
  .join('')}"/></svg>`;

const later = (minutes: number) => new Date(Date.now() + minutes * 60_000).toISOString();

export async function mockP9(page: Page, start: P9Start) {
  const { requests } = await mockP8(page);
  const state = {
    temporary: start === 'temporary',
    enabled: start === 'challenge' || start === 'signed-in',
    required: start !== 'optional',
    others: true,
  };
  const me = () => ({
    ...USER, name: 'Pr. Paul President', email: 'president@example.test', roles: ['president'],
    permissions: ['reports.view.all', 'reports.export', 'staff.view', 'giving.view'], views: ['conference'], postings: [], zone_leaderships: [],
    must_change_password: state.temporary,
    second_step: { required: state.required, enabled: state.enabled, enrolment_required: state.required && !state.enabled },
    session: { id: 1, client: 'web', class: 'privileged', idle_minutes: 15, expires_at: later(720) },
  });
  if (start !== 'signed-in' && start !== 'optional') {
    // Runs after the phase 8 script, once per tab: the flow starts signed out.
    await page.context().addInitScript(() => {
      if (window.sessionStorage.getItem('p9')) return;
      window.sessionStorage.setItem('p9', '1');
      window.localStorage.removeItem('auth.token');
    });
  }
  const sessions = () => [
    { id: 1, client: 'web', label: 'Chrome on Windows', ip_hint: '41.210.x.x', created_at: later(-90), last_used_at: later(-1), expires_at: later(630), current: true },
    ...(state.others ? [
      { id: 2, client: 'android', label: 'Tecno Camon 30', ip_hint: '102.85.x.x', created_at: later(-9000), last_used_at: later(-2000), expires_at: later(30000), current: false },
      { id: 3, client: 'web', label: 'Safari on iPhone', ip_hint: '154.227.x.x', created_at: later(-600), last_used_at: later(-300), expires_at: later(120), current: false },
    ] : []),
  ];

  await page.route(`${API}/**`, async (route) => {
    const req = route.request();
    const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' };
    const p = new URL(req.url()).pathname.replace('/api/v1/', '');
    const method = req.method();
    const mine = p === 'me' || p === 'config' || p.startsWith('auth/') || p.startsWith('me/second-step') || p.startsWith('me/sessions');
    if (method === 'OPTIONS' || !mine || p === 'config') return route.fallback();
    const body = req.postData() ? req.postDataJSON() : null;
    requests.push({ method, path: p, search: '', body });
    const json = (data: unknown, status = 200) => route.fulfill({ status, headers: cors, contentType: 'application/json', body: JSON.stringify(data) });
    const fail = (status: number, code: string, details?: unknown) => json({ error: { code, message: code, details } }, status);

    if (p === 'me') return json({ user: me() });
    if (p === 'auth/login') {
      return start === 'challenge'
        ? json({ second_step: { challenge: 'z'.repeat(64), expires_at: later(10), methods: ['totp', 'recovery', 'email'], email_hint: 'p•••@e•••.test', attempts_left: 5 } })
        : json({ token: 'test-token', user: me() });
    }
    if (p === 'auth/second-step') {
      if (body.code === '999999') return fail(422, 'second_step_code_invalid', { field: 'code', attempts_left: 0, locked_until: later(15) });
      return body.code === '123456' || body.code === CODES[0]
        ? json({ token: 'test-token', user: me() })
        : fail(422, 'second_step_code_invalid', { field: 'code', attempts_left: 4 });
    }
    if (p === 'auth/second-step/email') return json({ sent: true, expires_at: later(10), resend_after: 60 }, 202);
    if (p === 'auth/password') {
      state.temporary = false;
      return json({ ok: true });
    }
    if (p === 'me/second-step' && method === 'GET') {
      return json({ required: state.required, enabled: state.enabled, method: state.enabled ? 'totp' : null, confirmed_at: state.enabled ? '2026-12-01T09:00:00+03:00' : null, recovery_codes_left: state.enabled ? 8 : 0, email_fallback: { available: true, blocked_until: null }, pending: null });
    }
    if (p === 'me/second-step' && method === 'DELETE') {
      state.enabled = false;
      return json({ ok: true });
    }
    if (p === 'me/second-step/totp') {
      return body.current_password === 'wrong-one'
        ? fail(422, 'current_password_wrong', { field: 'current_password' })
        : json({ secret: SECRET, otpauth_uri: `otpauth://totp/CUC:president@example.test?secret=${SECRET}`, qr_svg: QR, expires_at: later(15) });
    }
    if (p === 'me/second-step/totp/confirm') {
      if (body.code !== '123456') return fail(422, 'second_step_code_invalid', { field: 'code', attempts_left: 4 });
      state.enabled = true;
      return json({ recovery_codes: CODES, confirmed_at: later(0) });
    }
    if (p === 'me/second-step/recovery-codes') return json({ recovery_codes: CODES });
    if (p === 'me/sessions') return json({ data: sessions() });
    if (p === 'me/sessions/sign-out-others') {
      state.others = false;
      return json({ revoked: 2 });
    }
    return json({ ok: true });
  });
  return { requests };
}
