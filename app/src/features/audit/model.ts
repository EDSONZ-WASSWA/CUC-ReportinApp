/** The audit log (L243), pure: the rows of `GET /admin/audit-logs`, its filters and the names shown. */
export const CATEGORIES = [
  'sign_in', 'accounts', 'roles', 'configuration', 'forms', 'reports', 'giving_views', 'interventions', 'backups', 'other',
] as const;

/** The kinds of record the server names as an entry's subject. */
export const SUBJECT_TYPES = [
  'announcement', 'backup', 'conference', 'currency', 'department', 'edit_request', 'form', 'form_request',
  'intervention', 'period_waiver', 'posting', 'reporting_policy', 'submission', 'support_issue', 'target', 'user', 'zone',
] as const;

/** More rows than this are refused by the Excel export (422 export_too_large). */
export const EXPORT_MAX = 10000;

export type AuditRow = {
  id: number;
  at: string | null;
  action: string;
  category: string;
  user: { id: number; name: string } | null;
  subject: { type: string | null; id: string | number | null };
  ip: string | null;
  user_agent: string | null;
  meta: Record<string, unknown> | null;
  /** Keys of `meta` the server hid because the reader does not receive the report (L243.3). */
  redacted?: string[];
};

export type AuditPage = { data: AuditRow[]; meta: { current_page: number; last_page: number; per_page: number; total: number } };

export type AuditActions = { categories: string[]; actions: { action: string; category: string }[] };

export type AuditFilters = {
  person: { id: number; name: string } | null;
  action: string | null;
  category: string;
  subjectType: string;
  subjectId: string;
  ip: string;
  from: string;
  to: string;
};

export const NO_FILTERS: AuditFilters = { person: null, action: null, category: '', subjectType: '', subjectId: '', ip: '', from: '', to: '' };

/** The dates are conference days with both ends included, so `to` may equal `from` but not precede it. */
export const rangeOk = (from: string, to: string): boolean => from === '' || to === '' || to >= from;

/** The query the list and the export share; empty filters are left out. */
export function auditQuery(f: AuditFilters, page?: number): string {
  const q = new URLSearchParams();
  if (f.person) q.set('user_id', String(f.person.id));
  if (f.action) q.set('action', f.action);
  if (f.category) q.set('category', f.category);
  if (f.subjectType) q.set('subject_type', f.subjectType);
  if (f.subjectId.trim()) q.set('subject_id', f.subjectId.trim());
  if (f.ip.trim()) q.set('ip', f.ip.trim());
  if (f.from) q.set('from', f.from);
  if (f.to && rangeOk(f.from, f.to)) q.set('to', f.to);
  if (page) q.set('page', String(page));
  return q.toString();
}

/** The translation key of an action's name; i18next reads a dot as nesting, so dots become underscores. */
export const actionKey = (action: string): string => `audit.actions.${action.replace(/\./g, '_')}`;

/** An action the app has no name for yet, in words. */
export function plainAction(action: string): string {
  const words = action.replace(/[._]+/g, ' ').trim();
  return words.charAt(0).toUpperCase() + words.slice(1);
}

export const actionName = (t: (key: string, options: { defaultValue: string }) => string, action: string): string =>
  t(actionKey(action), { defaultValue: plainAction(action) });
