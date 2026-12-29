/** The support log (L253), pure. */
export const STATUSES = ['open', 'in_progress', 'escalated', 'resolved'] as const;
export type Status = (typeof STATUSES)[number];
export const CATEGORIES = ['sign_in', 'submission', 'upload', 'offline_sync', 'security', 'other'] as const;
export type Category = (typeof CATEGORIES)[number];

type Named = { id: number; name: string };

export type Issue = {
  id: number;
  title: string;
  category: Category;
  status: Status;
  description: string | null;
  resolution: string | null;
  reporter: { user: Named | null; name: string | null };
  account: Named | null;
  reference_no: string | null;
  created_by: Named | null;
  created_at: string;
  updated_at: string;
  escalated_at: string | null;
  resolved_at: string | null;
  resolved_by: Named | null;
};

export type IssuePage = { data: Issue[]; meta: { current_page: number; last_page: number; per_page: number; total: number } };

/** The list's first view: everything not yet resolved. */
export const UNRESOLVED = 'open,in_progress,escalated';

export type ListFilters = { status: string; category: string; search: string; accountId?: number };

export function listQuery(f: ListFilters, page: number): string {
  const q = new URLSearchParams();
  if (f.status) q.set('status', f.status);
  if (f.category) q.set('category', f.category);
  if (f.search.trim()) q.set('search', f.search.trim());
  if (f.accountId) q.set('account_id', String(f.accountId));
  q.set('page', String(page));
  return q.toString();
}

export type Draft = {
  title: string;
  category: Category;
  status: Status;
  description: string;
  resolution: string;
  reporter: Named | null;
  reporterName: string;
  account: Named | null;
  reference: string;
};

export function draftOf(issue: Issue | null, category?: string): Draft {
  return {
    title: issue?.title ?? '',
    category: issue?.category ?? (CATEGORIES.find((c) => c === category) ?? 'sign_in'),
    status: issue?.status ?? 'open',
    description: issue?.description ?? '',
    resolution: issue?.resolution ?? '',
    reporter: issue?.reporter.user ?? null,
    reporterName: issue?.reporter.user ? '' : issue?.reporter.name ?? '',
    account: issue?.account ?? null,
    reference: issue?.reference_no ?? '',
  };
}

/** Resolving needs what was done (422 resolution_required). */
export const needsResolution = (d: Pick<Draft, 'status' | 'resolution'>): boolean => d.status === 'resolved' && d.resolution.trim() === '';

export function draftReady(d: Draft): boolean {
  const title = d.title.trim().length;
  return title >= 3 && title <= 200 && d.description.length <= 5000 && d.resolution.length <= 5000
    && d.reporterName.length <= 120 && d.reference.length <= 60 && !needsResolution(d);
}

/** `POST` (no `issue`) takes what was filled in; `PUT` also takes the state, and null clears a field. */
export function issueBody(d: Draft, existing: boolean): Record<string, unknown> {
  const body: Record<string, unknown> = {
    title: d.title.trim(),
    category: d.category,
    description: d.description.trim() || null,
    reporter_user_id: d.reporter?.id ?? null,
    reporter_name: d.reporter ? null : d.reporterName.trim() || null,
    account_id: d.account?.id ?? null,
    reference_no: d.reference.trim() || null,
  };
  if (existing) return { ...body, status: d.status, resolution: d.resolution.trim() || null };
  return Object.fromEntries(Object.entries(body).filter(([, v]) => v !== null));
}
