/**
 * The second sign-in step (L238, API_CONTRACT "Phase 9"): the sign-in answers, the code fields and the refusals.
 * Free of React and Expo imports, so Vitest runs it in node.
 */
export type Method = 'totp' | 'recovery' | 'email';

export type Challenge = {
  challenge: string;
  expires_at: string;
  methods: Method[];
  email_hint: string | null;
  attempts_left: number;
};

export type Client = 'web' | 'ios' | 'android';

export const clientFor = (os: string): Client => (os === 'ios' || os === 'android' ? os : 'web');

/** The challenge in a `POST /auth/login` answer; null for any other answer (a token, or a captive portal's page). */
export function challengeIn(data: unknown): Challenge | null {
  const step = (data as { second_step?: Partial<Challenge> } | null | undefined)?.second_step;
  if (!step || typeof step.challenge !== 'string' || step.challenge === '' || !Array.isArray(step.methods)) return null;
  return {
    challenge: step.challenge,
    expires_at: String(step.expires_at ?? ''),
    methods: step.methods,
    email_hint: step.email_hint ?? null,
    attempts_left: Number(step.attempts_left ?? 0),
  };
}

/** What the field keeps of what was typed or pasted: 6 digits, or a recovery code as `XXXXX-XXXXX`. */
export function cleanCode(method: Method, typed: string): string {
  if (method !== 'recovery') return typed.replace(/\D/g, '').slice(0, 6);
  const chars = typed.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 10);
  return chars.length > 5 ? `${chars.slice(0, 5)}-${chars.slice(5)}` : chars;
}

export const codeReady = (method: Method, code: string): boolean =>
  method === 'recovery' ? /^[A-Z0-9]{5}-[A-Z0-9]{5}$/.test(code) : /^\d{6}$/.test(code);

/** A code of either kind, where the server takes "a current TOTP or a recovery code": digits alone are a TOTP. */
export function cleanAnyCode(typed: string): string {
  return /^[\d\s]*$/.test(typed) && typed.replace(/\s/g, '').length <= 6 ? cleanCode('totp', typed) : cleanCode('recovery', typed);
}

export const anyCodeReady = (code: string): boolean => codeReady('totp', code) || codeReady('recovery', code);

/** The secret in groups of four, for typing by hand. */
export const groupSecret = (secret: string): string => secret.replace(/(.{4})(?=.)/g, '$1 ');

/** A value of a refusal's `details`, whether it is one object or the baseline list of `{field, message}`. */
export function detail(details: unknown, key: string): unknown {
  for (const entry of Array.isArray(details) ? details : [details]) {
    const value = (entry as Record<string, unknown> | null | undefined)?.[key];
    if (value !== undefined) return value;
  }
  return undefined;
}

export type Refusal = {
  /** A key under `second_step.error`; null when the server's own message is the best there is. */
  key: string | null;
  params: Record<string, string | number>;
  /** The challenge is gone: back to the password. */
  restart?: true;
  attemptsLeft?: number;
  until?: string;
  /** This failure locked the second step (L258.2): there are no tries left to count. */
  locked?: true;
};

const UNAVAILABLE = ['no_email', 'email_recently_changed', 'no_email_code', 'no_recovery_codes'];
const PLAIN = ['current_password_wrong', 'mail_unavailable', 'too_many_requests', 'second_step_required', 'second_step_no_pending', 'second_step_not_enabled', 'account_deactivated', 'account_rejected'];

/** A second-step refusal in the app's own words. */
export function refusal(error: unknown, now = Date.now()): Refusal {
  const { status, code, details } = (error ?? {}) as { status?: number; code?: string; details?: unknown };
  const minutes = Number(detail(details, 'minutes') ?? 0);
  const until = detail(details, 'until');
  const at = typeof until === 'string' ? { until } : {};
  if (status === 0) return { key: 'no_connection', params: {} };
  if (code === 'second_step_challenge_expired') return { key: 'challenge_expired', params: {}, restart: true };
  if (code === 'second_step_code_invalid') {
    const lockedUntil = detail(details, 'locked_until');
    if (typeof lockedUntil === 'string') {
      const wait = Math.ceil((Date.parse(lockedUntil) - now) / 60_000);
      return { key: 'locked', params: { count: wait > 0 ? wait : 1 }, locked: true };
    }
    const left = detail(details, 'attempts_left');
    // No tries and no lock: the challenge is spent, so back to the password.
    if (left !== undefined && Number(left) <= 0) return { key: 'challenge_expired', params: {}, restart: true };
    return left === undefined ? { key: 'code_invalid', params: {} } : { key: 'code_invalid_left', params: { count: Number(left) }, attemptsLeft: Number(left) };
  }
  if (code === 'second_step_method_unavailable') {
    const reason = String(detail(details, 'reason'));
    return { key: UNAVAILABLE.includes(reason) ? reason : 'method_unavailable', params: {}, ...at };
  }
  if (code === 'second_step_locked') return { key: 'locked', params: { count: minutes }, locked: true };
  if (code === 'too_many_attempts') return { key: 'too_many_attempts', params: { count: minutes } };
  if (code === 'account_suspended') return { key: 'account_suspended', params: {}, ...at };
  return { key: code && PLAIN.includes(code) ? code : null, params: {} };
}

/** Seconds to wait before another email may be asked for: the contract's `resend_after`, seconds or a time. */
export function resendWait(resendAfter: unknown, now = Date.now()): number {
  if (typeof resendAfter === 'number') return Math.max(0, Math.ceil(resendAfter));
  const at = typeof resendAfter === 'string' ? Date.parse(resendAfter) : NaN;
  return Number.isNaN(at) ? 60 : Math.max(0, Math.ceil((at - now) / 1000));
}
