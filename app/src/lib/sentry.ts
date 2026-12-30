/**
 * L270.1: crash reports, only when `EXPO_PUBLIC_SENTRY_DSN` is set. Without it the library is not loaded.
 * What may leave the device is decided by `scrub.ts`.
 */
import { sentryOptions, setSensitive } from './scrub';

type SentryModule = typeof import('@sentry/react-native');

let sentry: SentryModule | null = null;
let starting = false;
let person: { id: string } | null = null;

export function initSentry(dsn: string | undefined = process.env.EXPO_PUBLIC_SENTRY_DSN): void {
  if (!dsn || starting) return;
  starting = true;
  // Imported only when a DSN is configured, so the web loads none of it without one.
  void import('@sentry/react-native').then((module) => {
    module.init(sentryOptions(dsn));
    module.setUser(person);
    sentry = module;
  });
}

/** The user is an id only; their name, email and phone are told to the scrubber, not to Sentry. */
export function setSentryPerson(user: { id: number; name?: string; email?: string; phone?: string } | null): void {
  setSensitive(user ? [user.name, user.email, user.phone] : []);
  person = user ? { id: String(user.id) } : null;
  sentry?.setUser(person);
}

export function noteScreen(pattern: string): void {
  sentry?.setTag('screen', pattern);
  sentry?.addBreadcrumb({ category: 'navigation', data: { to: pattern } });
}

export function captureError(error: unknown): void {
  sentry?.captureException(error);
}
