/**
 * Versions and route patterns for the request headers and the forced update (API_CONTRACT "Phase 10",
 * L270.5, L274.4). Pure, so Vitest runs it in node.
 */
const VERSION = /^\d{1,5}(\.\d{1,5}){0,3}$/;
const BUILD = /^[A-Za-z0-9._-]{1,40}$/;

/** `<version>` or `<version>+<build>`; null when the version breaks the contract's rule. */
export function versionHeader(version: string | null | undefined, build: string | null | undefined): string | null {
  if (!version || !VERSION.test(version)) return null;
  return build && BUILD.test(build) ? `${version}+${build}` : version;
}

/** The version part is compared number by number (`1.10.0` is above `1.9.0`); the build is not compared. */
export function isBelow(version: string | null | undefined, minimum: string | null | undefined): boolean {
  const have = version?.split('+')[0];
  if (!have || !minimum || !VERSION.test(have) || !VERSION.test(minimum)) return false;
  const a = have.split('.').map(Number);
  const b = minimum.split('.').map(Number);
  for (let i = 0; i < Math.max(a.length, b.length); i++) {
    if ((a[i] ?? 0) !== (b[i] ?? 0)) return (a[i] ?? 0) < (b[i] ?? 0);
  }
  return false;
}

/** The expo-router pattern of the shown screen, brackets kept and groups left out (`/reports/[id]`). */
export function screenPattern(segments: readonly string[]): string {
  const path = segments.filter((s) => !(s.startsWith('(') && s.endsWith(')'))).join('/');
  return `/${path}`.replace(/[^A-Za-z0-9/_\-[\]().]/g, '').slice(0, 100);
}

export type Release = { version: string | null; commit: string | null };

/** `<version>+<commit>`; null unless both are known, so nothing is compared with a half release. */
export function releaseId(release: Release | null | undefined): string | null {
  return release?.version && release.commit ? `${release.version}+${release.commit}` : null;
}

/**
 * L274.4: the server release the web app should reload for, or null. It reloads once per server release:
 * a server that serves an older web export never causes a loop.
 */
export function releaseToReload(server: Release | null | undefined, own: string | null, reloadedFor: string | null): string | null {
  const wanted = releaseId(server);
  return wanted && own && own.includes('+') && wanted !== own && wanted !== reloadedFor ? wanted : null;
}

/** How long after the page starts a release learned for the first time still counts as the cold start. */
export const COLD_START_MS = 15_000;

/** L283.10: a new web release reloads the app by itself only at a cold start, or when the user goes to Home. */
export function reloadsByItself(input: { firstRelease: boolean; sinceStart: number; from: string; to: string; home: string }): boolean {
  return (input.firstRelease && input.sinceStart < COLD_START_MS) || (input.to === input.home && input.from !== input.to);
}
