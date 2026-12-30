/**
 * What blocks the whole app: maintenance mode (`503 maintenance`, L274.3) and the forced update
 * (`426 update_required`, L274.4). Fed by refused requests and by live answers of `GET /config`; a cached
 * copy of the config never feeds it, so an offline device is not kept out. Pure, so Vitest runs it in node.
 */
import { isBelow, type Release } from './appVersion';
import { detail } from './secondStep';

export type Maintenance = {
  message: { en: string; lg: string | null };
  started_at: string | null;
  expected_end_at: string | null;
};
export type UpdateNeeded = { min_version: string | null; store_url: string | null };
export type Gate = {
  maintenance: Maintenance | null;
  update: UpdateNeeded | null;
  /** The deployed release from the last live config (L274.4). */
  release: Release | null;
  /** Counts `503 maintenance` answers: a sign-in refused for maintenance brings the screen back. */
  refusals: number;
};

export type GateConfig = {
  app?: {
    min_version?: { android?: string | null; ios?: string | null };
    store_url?: { android?: string | null; ios?: string | null };
    release?: Release | null;
  };
  maintenance?: Maintenance | null;
};

const OPEN: Gate = { maintenance: null, update: null, release: null, refusals: 0 };
let gate: Gate = OPEN;
const listeners = new Set<() => void>();

export const gateNow = (): Gate => gate;

export function subscribeGate(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

function set(next: Partial<Gate>): void {
  const merged = { ...gate, ...next };
  if (JSON.stringify(merged) === JSON.stringify(gate)) return;
  gate = merged;
  for (const listener of [...listeners]) listener();
}

export const resetGate = (): void => set(OPEN);

const messageOf = (value: unknown, fallback: string): Maintenance['message'] => {
  const m = (value ?? {}) as { en?: unknown; lg?: unknown };
  return { en: typeof m.en === 'string' && m.en ? m.en : fallback, lg: typeof m.lg === 'string' && m.lg ? m.lg : null };
};
const textOr = (value: unknown): string | null => (typeof value === 'string' && value ? value : null);

/** A refused request. `client` is the app's: the web is never asked to update (L274.4). */
export function noteRefusal(status: number, code: string | undefined, message: string, details: unknown, client: string | null): void {
  if (status === 503 && code === 'maintenance') {
    set({
      maintenance: {
        message: messageOf(detail(details, 'message'), message),
        started_at: textOr(detail(details, 'started_at')),
        expected_end_at: textOr(detail(details, 'expected_end_at')),
      },
      refusals: gate.refusals + 1,
    });
  } else if (status === 426 && code === 'update_required' && client !== 'web') {
    set({ update: { min_version: textOr(detail(details, 'min_version')), store_url: textOr(detail(details, 'store_url')) } });
  }
}

/** A live answer of `GET /config`. A server without the phase 10 blocks changes nothing. */
export function noteConfig(config: GateConfig, client: string | null, version: string | null): void {
  const next: Partial<Gate> = {};
  if (config.maintenance !== undefined) {
    const m = config.maintenance;
    next.maintenance = m ? { ...m, message: messageOf(m.message, '') } : null;
  }
  if (config.app) {
    next.release = config.app.release ?? null;
    if (client === 'android' || client === 'ios') {
      const minimum = config.app.min_version?.[client] ?? null;
      next.update = isBelow(version, minimum) ? { min_version: minimum, store_url: config.app.store_url?.[client] ?? null } : null;
    }
  }
  set(next);
}

/** L274.3: the IT admin and the system owners work through maintenance. */
export const exemptFromMaintenance = (roles: readonly string[] | undefined): boolean =>
  !!roles?.some((r) => r === 'it_admin' || r === 'system_owner');
