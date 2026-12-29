/**
 * Technical interventions (L245, D62, D69): the request's state, the time a grant has left and the refusals.
 * Free of React and Expo imports, so Vitest runs it in node.
 */
import type { StatusKey } from '../../constants/theme';

export type Named = { id: number; name: string };

export type Intervention = {
  id: number;
  status: 'pending' | 'approved' | 'refused' | 'revoked' | 'withdrawn' | 'expired';
  submission: {
    id: number;
    reference_no: string | null;
    form: string;
    form_display_name?: string | null;
    period: string | null;
    subject?: { type: string; id: number; name: string } | null;
    zone?: Named | null;
    district?: Named | null;
  } | null;
  requester: Named | null;
  reason: string;
  requested_at: string;
  decided_at: string | null;
  decided_by?: Named | null;
  decision_note?: string | null;
  grant_hours?: number | null;
  expires_at: string | null;
  views?: { count: number; last_at: string | null };
  can?: { approve?: boolean; refuse?: boolean; revoke?: boolean; withdraw?: boolean; open?: boolean };
};

export type State = 'waiting' | 'live' | 'refused' | 'withdrawn' | 'revoked' | 'expired';

export const timeLeftMs = (expiresAt: string | null | undefined, now = Date.now()): number => {
  const at = expiresAt ? Date.parse(expiresAt) : NaN;
  return Number.isNaN(at) ? 0 : Math.max(0, at - now);
};

/** An approved grant whose end has passed is expired, whether or not the nightly task has said so. */
export function stateOf(i: Pick<Intervention, 'status' | 'expires_at'>, now = Date.now()): State {
  if (i.status === 'pending') return 'waiting';
  if (i.status === 'approved') return timeLeftMs(i.expires_at, now) > 0 ? 'live' : 'expired';
  return i.status;
}

export const STATE_TONE: Record<State, StatusKey> = {
  waiting: 'due_soon', live: 'submitted', refused: 'returned', revoked: 'returned', withdrawn: 'not_started', expired: 'not_started',
};

/** The time left in words: a key under `access.left` and its figures; null when there is none. */
export function leftParts(ms: number): { key: 'hours' | 'minutes'; hours: number; minutes: number } | null {
  if (ms <= 0) return null;
  const total = Math.ceil(ms / 60_000);
  return { key: total >= 60 ? 'hours' : 'minutes', hours: Math.floor(total / 60), minutes: total % 60 };
}

export const DEFAULT_HOURS = 24;

/** The hours of an approval, 1 to 72; null when the field does not hold one. */
export function grantHours(typed: string): number | null {
  const n = /^\d{1,2}$/.test(typed.trim()) ? Number(typed) : 0;
  return n >= 1 && n <= 72 ? n : null;
}

/** A reason of 5 characters or more (the server's rule). */
export const reasonReady = (reason: string): boolean => reason.trim().length >= 5;

/** The church, district or zone a report is about, then what it lies in. */
export function placeLine(s: Intervention['submission']): string {
  const names = [s?.subject?.name, s?.district?.name, s?.zone?.name].filter(Boolean) as string[];
  return names.filter((name, i) => names.indexOf(name) === i).join(' · ');
}

const CODES = ['intervention_pending', 'not_pending', 'intervention_not_live'];

/** A key under `access.error` for a refusal the app words itself; null to show the server's message. */
export function errorKey(error: unknown): string | null {
  const { code, status } = (error ?? {}) as { code?: string; status?: number };
  if (status === 0) return 'no_connection';
  return code && CODES.includes(code) ? code : null;
}
