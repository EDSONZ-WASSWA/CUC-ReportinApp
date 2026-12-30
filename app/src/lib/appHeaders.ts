/**
 * The three request headers of every API request (L268.1, L270.5). The values are set by `appInfo.ts` and
 * the screen tracker; this module has no native imports, so the API client stays testable in node.
 */
let client: string | null = null;
let version: string | null = null;
let screen: string | null = null;

export function setAppIdentity(nextClient: string, nextVersion: string | null): void {
  client = nextClient;
  version = nextVersion;
}

export function setScreen(pattern: string): void {
  screen = pattern;
}

export const appIdentity = (): { client: string | null; version: string | null } => ({ client, version });

export function appHeaders(): Record<string, string> {
  return {
    ...(client ? { 'X-App-Client': client } : {}),
    ...(version ? { 'X-App-Version': version } : {}),
    ...(screen ? { 'X-App-Screen': screen } : {}),
  };
}
