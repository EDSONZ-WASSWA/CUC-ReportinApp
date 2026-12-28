import type { Issue } from './api';

type ApiErrorShape = { status: number; code?: string; details?: unknown; fields?: Record<string, string[]> };
const isApiError = (e: unknown): e is ApiErrorShape => e instanceof Error && typeof (e as { status?: unknown }).status === 'number';

/**
 * The definition issues a refused save, submit or publish carries: `422 definition_invalid` lists them in
 * `details` as `{path, code, message}` (error severity only). Null when the error holds none, so the caller
 * keeps the local list.
 */
export function issuesFromError(e: unknown): Issue[] | null {
  if (!isApiError(e) || e.status !== 422) return null;
  // L218.4: another form lists under this name. `details` is one object, `{field, form_key}`; the builder words it.
  if (e.code === 'display_name_taken') {
    const field = (e.details as { field?: unknown } | null | undefined)?.field;
    return [{ path: field === 'title' ? 'title' : 'display_name', code: 'display_name_taken', message: '', severity: 'error' }];
  }
  if (Array.isArray(e.details)) {
    const rows = e.details
      .filter((d): d is { path?: string | null; field?: string; code?: string; message: string; meta?: Issue['meta'] } => !!d && typeof d === 'object' && typeof (d as { message?: unknown }).message === 'string')
      .map((d) => ({ path: d.path ?? d.field ?? null, ...(d.code ? { code: d.code } : {}), ...(d.meta ? { meta: d.meta } : {}), message: d.message, severity: 'error' as const }));
    if (rows.length > 0) return rows;
  }
  if (e.fields && Object.keys(e.fields).length > 0) {
    return Object.entries(e.fields).map(([path, msgs]) => ({ path: path === '_' ? null : path, message: msgs.join('; '), severity: 'error' as const }));
  }
  return null;
}

/** Where an issue points: the node to select and, when it is one property, the property to mark. */
export type IssueTarget = { select: (string | number)[]; prop?: string };

/** `sections[2].personal_data` selects section 2 and marks `personal_data`; other section paths select their section. Null when the path names no section. */
export function issueTarget(path: string | null | undefined): IssueTarget | null {
  // The form's own name fields, on the document node.
  if (path === 'display_name' || path === 'title') return { select: [], prop: path };
  const m = path?.match(/^sections\[(\d+)\](?:\.([a-z_]+))?/);
  if (!m) return null;
  const select: (string | number)[] = ['sections', Number(m[1])];
  return m[2] === 'personal_data' ? { select, prop: 'personal_data' } : { select };
}
