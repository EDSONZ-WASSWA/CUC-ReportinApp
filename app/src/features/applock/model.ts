/** The app lock on phones (L279). Pure, so Vitest runs it in node. */
export const MAX_FAILURES = 5;
export const DEFAULT_MINUTES = 5;

const REQUIRED_ROLES = ['system_owner', 'it_admin', 'president', 'executive_secretary', 'executive_treasurer'];

/** L279.2: officers, the IT admin, system owners, and anyone who can see members' giving by name (D2). */
export const lockRequired = (user: { roles: readonly string[]; permissions: readonly string[] }): boolean =>
  user.permissions.includes('giving.view') || user.roles.some((r) => REQUIRED_ROLES.includes(r));

export const lockDue = (leftAt: number | null, now: number, minutes: number): boolean =>
  leftAt !== null && now - leftAt >= minutes * 60_000;

/** A prompt the person or the system closed is not an attempt. */
export const countsAsFailure = (error: string): boolean => !['user_cancel', 'system_cancel', 'app_cancel'].includes(error);

/** The phone has no screen lock left to ask for. */
export const noDeviceLock = (error: string): boolean => ['not_enrolled', 'not_available', 'passcode_not_set'].includes(error);

export type LockScreenKind = 'open' | 'locked' | 'setup' | 'warn';

/** What a signed-in person meets: at start-up with a saved session, or right after signing in. */
export function firstScreen(input: {
  hasDeviceLock: boolean;
  required: boolean;
  switchedOff: boolean;
  warned: boolean;
  freshSignIn: boolean;
}): LockScreenKind {
  const off = !input.required && input.switchedOff;
  if (!input.hasDeviceLock) return input.required ? 'setup' : off || input.warned ? 'open' : 'warn';
  return off || input.freshSignIn ? 'open' : 'locked';
}
