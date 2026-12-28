/** The security page (L251), pure. */
export const EVENT_TYPES = ['failed_sign_in', 'lockout', 'new_device', 'second_step_failed'] as const;
export const PERIODS = [7, 30, 90] as const;
export const COUNT_KEYS = ['failed_sign_ins', 'lockouts', 'new_devices', 'second_step_failures'] as const;

export type Warning =
  | { kind: 'address_failures'; ip: string; count: number; from: string; to: string }
  | { kind: 'new_devices'; user: { id: number; name: string } | null; count: number; day: string };

export type Summary = { counts: Record<(typeof COUNT_KEYS)[number], number>; warnings: Warning[] };

export type RoleInfo = { role: string; label: string; permissions: string[]; second_step_required: boolean };

export type EventFilters = { type: string; person: { id: number; name: string } | null; ip: string; from: string; to: string };
export const NO_EVENT_FILTERS: EventFilters = { type: '', person: null, ip: '', from: '', to: '' };

export function eventQuery(f: EventFilters, page: number): string {
  const q = new URLSearchParams();
  if (f.type) q.set('type', f.type);
  if (f.person) q.set('user_id', String(f.person.id));
  if (f.ip.trim()) q.set('ip', f.ip.trim());
  if (f.from) q.set('from', f.from);
  if (f.to && (!f.from || f.to >= f.from)) q.set('to', f.to);
  q.set('page', String(page));
  return q.toString();
}

export type WarningLine = { key: string; params: Record<string, string | number>; userId: number | null };

/** The words of one warning; `format` puts the server's times in the conference's time and the person's language. */
export function warningLine(w: Warning, format: { dateTime: (v: string) => string; day: (v: string) => string; someone: string }): WarningLine {
  if (w.kind === 'address_failures') {
    return { key: 'security.warning.address_failures', params: { ip: w.ip, count: w.count, from: format.dateTime(w.from), to: format.dateTime(w.to) }, userId: null };
  }
  return { key: 'security.warning.new_devices', params: { name: w.user?.name ?? format.someone, count: w.count, day: format.day(w.day) }, userId: w.user?.id ?? null };
}

export const permissionKey = (permission: string): string => `security.permissions.${permission.replace(/\./g, '_')}`;
