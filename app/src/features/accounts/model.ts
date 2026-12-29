/**
 * Accounts and postings (L246, L247): the users list's query, what may be done to an account, and the steps of
 * D25's cascade. Free of React and Expo imports, so Vitest runs it in node.
 */
import type { StatusKey } from '../../constants/theme';

export type Step = 'zone' | 'district' | 'church' | 'department';
export type Optional = 'church' | 'zone_leader' | 'district';

/** A role of `GET /admin/users/form-options`. */
export type RoleOption = {
  role: string;
  label?: string;
  steps: Step[];
  optional: Optional[];
  positions: string[];
  privileged: boolean;
  can_create: boolean;
};

export type SecondStepFlags = { required: boolean; enabled: boolean };

/** What the account actions depend on; the fields the phase 9 API adds may be missing on an older server. */
export type AccountState = {
  id: number;
  status: string;
  roles: readonly string[];
  privileged?: boolean;
  locked?: boolean;
  second_step?: SecondStepFlags;
  can?: { manage?: boolean };
};

export type AccountActions = {
  edit: boolean;
  posting: boolean;
  resetPassword: boolean;
  suspend: boolean;
  unsuspend: boolean;
  deactivate: boolean;
  reactivate: boolean;
  resetSecondStep: boolean;
  unlock: boolean;
  signOut: boolean;
};

const PASTORS = ['district_pastor', 'associate_pastor'];

/**
 * What the person screen offers. `can.manage` false (a privileged account and no right to it) leaves sign-out
 * and unlock only (L256.6); one's own account cannot be suspended or deactivated; reactivate is offered from
 * deactivated only (G4), a suspension ends with unsuspend.
 */
export function actionsFor(user: AccountState, selfId: number | undefined, sessions = 0, locked = !!user.locked): AccountActions {
  const manage = user.can?.manage ?? true;
  const other = user.id !== selfId;
  const approved = user.status === 'approved';
  const suspended = user.status === 'suspended';
  return {
    edit: manage,
    posting: manage && approved && (user.roles.length === 0 || user.roles.some((r) => PASTORS.includes(r))),
    resetPassword: manage && other && (approved || suspended),
    suspend: manage && other && approved,
    unsuspend: manage && other && suspended,
    deactivate: manage && other && (approved || suspended),
    reactivate: manage && user.status === 'deactivated',
    resetSecondStep: manage && other && !!user.second_step?.enabled,
    unlock: locked,
    signOut: sessions > 0 && other,
  };
}

export const ACCOUNT_TONE: Record<string, StatusKey> = {
  approved: 'submitted', suspended: 'returned', deactivated: 'not_started', pending: 'due_soon', rejected: 'not_started',
};

/** The second step as the list words it: on, missing (required, not set up) or off. */
export function secondStepState(s: SecondStepFlags | undefined): 'on' | 'missing' | 'off' | null {
  if (!s) return null;
  if (s.enabled) return 'on';
  return s.required ? 'missing' : 'off';
}

const addDays = (day: string, days: number): string =>
  new Date(Date.parse(`${day}T00:00:00Z`) + days * 86_400_000).toISOString().slice(0, 10);

/** The first and last "until" a suspension may carry: after today, at most 366 days ahead. */
export const suspendLimits = (today: string) => ({ min: addDays(today, 1), max: addDays(today, 366) });

export function suspendReady(until: string, reason: string, today: string): boolean {
  const { min, max } = suspendLimits(today);
  const length = reason.trim().length;
  return /^\d{4}-\d{2}-\d{2}$/.test(until) && until >= min && until <= max && length >= 3 && length <= 500;
}

export const textReady = (value: string, min: number, max = 500): boolean => value.trim().length >= min && value.trim().length <= max;

/** Whole hours of an edit grant, 1 to 168; null when the field does not hold one. */
export function editHours(typed: string): number | null {
  const n = /^\d{1,3}$/.test(typed.trim()) ? Number(typed) : 0;
  return n >= 1 && n <= 168 ? n : null;
}

export type UserFilters = {
  search?: string;
  status?: string;
  role?: string;
  district?: number;
  church?: number;
  department?: number;
  second_step?: 'enabled' | 'missing';
  locked?: boolean;
  sort?: 'name' | 'last_login' | 'last_activity';
  page?: number;
  per_page?: number;
};

export function userQuery(f: UserFilters): string {
  const q = new URLSearchParams();
  for (const key of ['search', 'status', 'role', 'district', 'church', 'department', 'second_step', 'sort', 'per_page'] as const) {
    const value = key === 'search' ? f.search?.trim() : f[key];
    if (value) q.set(key, String(value));
  }
  if (f.locked) q.set('locked', '1');
  q.set('page', String(f.page ?? 1));
  return q.toString();
}

/** A paged answer: the Laravel paginator's own shape (`admin/users`) or `{data, meta}`. */
export type Paged<T> = { data: T[]; current_page?: number; last_page?: number; total?: number; meta?: { current_page: number; last_page: number; total: number } };

export const pageOf = <T>(answer: Paged<T> | undefined) => ({
  rows: answer?.data ?? [],
  page: answer?.meta?.current_page ?? answer?.current_page ?? 1,
  last: answer?.meta?.last_page ?? answer?.last_page ?? 1,
  total: answer?.meta?.total ?? answer?.total ?? answer?.data.length ?? 0,
});

export type Choice = {
  role: string;
  position: string;
  zone_id: number | null;
  district_id: number | null;
  church_id: number | null;
  department_id: number | null;
  zone_leader: boolean;
};

export const EMPTY_PICK: Choice = { role: '', position: '', zone_id: null, district_id: null, church_id: null, department_id: null, zone_leader: false };

/** A step is asked when the role names it, and shown when the role may take it (`optional`). */
export const asks = (option: RoleOption | undefined, step: Step): boolean =>
  !!option && (option.steps.includes(step) || (option.optional as string[]).includes(step));

/** A new role starts over; its first position is the usual one. */
export const pickRole = (options: readonly RoleOption[], role: string): Choice =>
  ({ ...EMPTY_PICK, role, position: options.find((o) => o.role === role)?.positions[0] ?? '' });

/** A change high up empties what was chosen below it. */
export function pickZone(pick: Choice, zone_id: number | null): Choice {
  return pick.zone_id === zone_id ? pick : { ...pick, zone_id, district_id: null, church_id: null, zone_leader: false };
}

export function pickDistrict(pick: Choice, district_id: number | null): Choice {
  return pick.district_id === district_id ? pick : { ...pick, district_id, church_id: null, zone_leader: false };
}

const VALUE: Record<Step, keyof Choice> = { zone: 'zone_id', district: 'district_id', church: 'church_id', department: 'department_id' };

/** Every required step of the role holds a choice. */
export function pickReady(option: RoleOption | undefined, pick: Choice): boolean {
  if (!option || option.role !== pick.role) return false;
  if (option.positions.length > 1 && !option.positions.includes(pick.position)) return false;
  return option.steps.every((step) => pick[VALUE[step]] !== null);
}

/** The posting fields of `POST /admin/users`: only what the role's steps ask. */
export function pickBody(option: RoleOption, pick: Choice): Record<string, unknown> {
  const body: Record<string, unknown> = { role: option.role };
  if (option.positions.length) body.position = pick.position || option.positions[0];
  for (const step of ['zone', 'district', 'church', 'department'] as const) {
    if (asks(option, step) && pick[VALUE[step]] !== null) body[VALUE[step]] = pick[VALUE[step]];
  }
  if (option.optional.includes('zone_leader') && pick.zone_leader) body.zone_leader = true;
  return body;
}

/** Which current posting would make the chosen one a second holder (D31), as `GET /admin/postings` filters. */
export type HolderQuery = { position: string; zone?: number; district?: number; church?: number; department?: number };

export function holderQueries(pick: Choice): HolderQuery[] {
  const out: HolderQuery[] = [];
  const add = (position: string, key: 'zone' | 'district' | 'church' | 'department', id: number | null) => {
    if (id !== null) out.push({ position, [key]: id });
  };
  if (pick.role === 'district_pastor') {
    add('district_pastor', 'district', pick.district_id);
    if (pick.zone_leader) add('zone_leader', 'zone', pick.zone_id);
  }
  if (pick.role === 'zone_leader') {
    add('zone_leader', 'zone', pick.zone_id);
    add('district_pastor', 'district', pick.district_id);
  }
  if (pick.role === 'church_treasurer' && pick.position !== 'assistant_treasurer') add('church_treasurer', 'church', pick.church_id);
  if (pick.role === 'departmental_director') add('director', 'department', pick.department_id);
  return out;
}

export const postingsQuery = (params: Record<string, string | number | null | undefined>): string =>
  new URLSearchParams(Object.entries(params).filter(([, v]) => v !== '' && v !== null && v !== undefined).map(([k, v]) => [k, String(v)])).toString();

/** The server's posting warnings of a `409 posting_warnings` answer; null for any other failure. */
export function warningsOf(error: unknown): string[] | null {
  const { code, details } = (error ?? {}) as { code?: string; details?: unknown };
  if (code !== 'posting_warnings') return null;
  return (details as { warnings?: string[] } | undefined)?.warnings ?? [];
}
