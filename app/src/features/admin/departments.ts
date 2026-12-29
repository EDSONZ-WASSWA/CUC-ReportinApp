/** Departments: rename, retire, restore and history (L246.7, L248.2, L256.16), pure. */
export type DepartmentRow = { id: number; key: string; name: string; kind?: string; members: number; sort?: number; retired_on?: string | null };

export type DepartmentAction = 'rename' | 'retire' | 'restore' | 'members';

/** The officers' offices are never retired; a retired department is only restored or read. */
export function departmentActions(d: Pick<DepartmentRow, 'kind' | 'retired_on'>): DepartmentAction[] {
  if (d.retired_on) return ['restore'];
  return d.kind === 'office' ? ['members', 'rename'] : ['members', 'rename', 'retire'];
}

/** What keeps a unit from being retired (`409 department_in_use {members, forms}`); null for any other failure. */
export function inUseOf(error: unknown): { members: number; forms: string[] } | null {
  const { code, details } = (error ?? {}) as { code?: string; details?: { members?: number; forms?: string[] } };
  return code === 'department_in_use' ? { members: details?.members ?? 0, forms: details?.forms ?? [] } : null;
}

export type HistoryEntry = {
  id: number;
  action: string;
  at: string;
  by: { id: number; name: string } | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
};

const shown = (v: unknown): string => (v === null || v === undefined || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));

/** One line per field that changed: `name: Youth → Youth Ministries`. */
export function changeLines(entry: Pick<HistoryEntry, 'before' | 'after'>, label: (field: string) => string): string[] {
  const fields = [...new Set([...Object.keys(entry.before ?? {}), ...Object.keys(entry.after ?? {})])];
  return fields.map((f) => `${label(f)}: ${shown(entry.before?.[f])} → ${shown(entry.after?.[f])}`);
}
