/**
 * Session rules shared by the auth provider, the API client and the entry screens. Kept free of
 * React and Expo imports so Vitest can run them in node.
 */

/** The fields of the signed-in user that decide where the app opens. */
export type SessionUser = {
  status: 'pending' | 'approved' | 'rejected' | 'deactivated' | 'suspended';
  must_change_password: boolean;
  /** L238: absent on the stored user of an older build. */
  second_step?: { required: boolean; enabled: boolean; enrolment_required: boolean };
};

/**
 * Where a user belongs. A temporary password set by the IT admin (D76) comes first: until it is
 * replaced, the only screen is "Choose a new password". Then a required second step that is not set up
 * yet (L238.4): the session is restricted until it is.
 */
export function homeFor(user: SessionUser | null): '/login' | '/change-password' | '/pending' | '/enrol-second-step' | '/(app)/dashboard' {
  if (!user) return '/login';
  if (user.must_change_password) return '/change-password';
  if (user.status === 'pending') return '/pending';
  if (user.status !== 'approved') return '/login';
  if (user.second_step?.enrolment_required) return '/enrol-second-step';
  return '/(app)/dashboard';
}

/** The API refuses everything but /me, the password change and sign-out while a temporary password is in force. */
export function isPasswordChangeRequired(status: number, code: string | undefined): boolean {
  return status === 403 && code === 'password_change_required';
}

type Listener = () => void;
const listeners = new Set<Listener>();

/** Subscribe to "the server says the password must be changed"; returns the unsubscribe. */
export function onPasswordChangeRequired(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** Called by the API client when any request answers 403 password_change_required. */
export function emitPasswordChangeRequired(): void {
  for (const listener of [...listeners]) listener();
}

/** The API refuses everything but enrolment, the password change and sign-out to a restricted session (L238.4). */
export function isEnrolmentRequired(status: number, code: string | undefined): boolean {
  return status === 403 && code === 'second_step_enrolment_required';
}

const enrolListeners = new Set<Listener>();

export function onSecondStepEnrolmentRequired(listener: Listener): () => void {
  enrolListeners.add(listener);
  return () => {
    enrolListeners.delete(listener);
  };
}

/** Called by the API client when any request answers 403 second_step_enrolment_required. */
export function emitSecondStepEnrolmentRequired(): void {
  for (const listener of [...enrolListeners]) listener();
}

const closedListeners = new Set<(code?: string) => void>();

/** Subscribe to "this account is no longer active" (L207.1); returns the unsubscribe. */
export function onAccountClosed(listener: (code?: string) => void): () => void {
  closedListeners.add(listener);
  return () => {
    closedListeners.delete(listener);
  };
}

export function emitAccountClosed(code?: string): void {
  for (const listener of [...closedListeners]) listener(code);
}

const leaveListeners = new Set<() => Promise<void>>();

/** L216.3: files of a person kept outside the offline store register their removal here. */
export function onLeaveDevice(listener: () => Promise<void>): () => void {
  leaveListeners.add(listener);
  return () => {
    leaveListeners.delete(listener);
  };
}

/** At sign-out and at a wipe. A failure never stops either. */
export async function runLeaveDevice(): Promise<void> {
  await Promise.allSettled([...leaveListeners].map((listener) => listener()));
}

/** L239, L262.3: why the server ended the last session; the sign-in screen says so until someone signs in. */
export type SessionEnd = 'idle' | 'ended' | 'lock_failed' | 'no_screen_lock' | null;
let sessionEnd: SessionEnd = null;
export const noteSessionEnd = (end: SessionEnd): void => {
  sessionEnd = end;
};
export const sessionEndNotice = (): SessionEnd => sessionEnd;

const endedListeners = new Set<Listener>();

/** Subscribe to "the server no longer takes this token" (L210.4); returns the unsubscribe. */
export function onSessionEnded(listener: Listener): () => void {
  endedListeners.add(listener);
  return () => {
    endedListeners.delete(listener);
  };
}

export function emitSessionEnded(): void {
  for (const listener of [...endedListeners]) listener();
}
