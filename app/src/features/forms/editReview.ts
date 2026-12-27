/** The answer of `POST /submissions/{id}/edits` with `dry_run: true` (L182), and what the app does with it. */
export type EditReview = {
  missing: string[];
  /** The Preview violation shape (L194.4); `row` names the church a finding fires on. */
  errors: { id: string; message: string; severity?: string; code?: string; path?: string | null; row?: string | null }[];
  warnings: { id: string; message: string; severity?: string; code?: string; path?: string | null; row?: string | null }[];
  /** `derived` marks a figure the server worked out from the typed ones, such as a total (L194.5). */
  changes: { path: string; old: unknown; new: unknown; derived?: boolean }[];
  /** Problems in parts of the report the editor cannot see (L196.8): counts only. */
  hidden?: { missing: number; errors: number; warnings: number };
};

export function toReview(r: Partial<EditReview> | null | undefined): EditReview {
  return { missing: r?.missing ?? [], errors: r?.errors ?? [], warnings: r?.warnings ?? [], changes: r?.changes ?? [], hidden: r?.hidden };
}

/** How many problems sit in parts the editor cannot see; above 0 the edit is blocked and someone who can see them must make it. */
export function hiddenCount(r: EditReview | null | undefined): number {
  const h = r?.hidden;
  return h ? (h.missing || 0) + (h.errors || 0) + (h.warnings || 0) : 0;
}

/** Whether the sheet may save: nothing blocks, nothing hidden blocks, every warning is ticked. */
export function canSaveEdit(r: EditReview | null, ticked: (id: string) => boolean, saving: boolean): boolean {
  if (!r || saving || hiddenCount(r) > 0) return false;
  if (r.errors.length + r.missing.length > 0) return false;
  return [...new Set(r.warnings.map((w) => w.id))].every(ticked);
}

/** What to do with a failed edit call, the same for the dry run and the real edit (L196.2). */
export type EditFailure =
  | { kind: 'conflict'; by: string | null }
  | { kind: 'hidden'; count: number }
  | { kind: 'warnings'; warnings: { id: string; message: string; row?: string | null }[] }
  | { kind: 'other' };

/** The count in `422 hidden_problems` (`details.hidden` = {missing, errors, warnings}), for the same message as the sheet's block. */
export function hiddenProblemsCount(details: unknown): number {
  const h = (details as { hidden?: { missing?: number; errors?: number; warnings?: number } } | null | undefined)?.hidden;
  return h ? (h.missing || 0) + (h.errors || 0) + (h.warnings || 0) : 0;
}

export function classifyEditFailure(e: unknown): EditFailure {
  const err = e as { code?: string; details?: unknown } | null;
  if (err?.code === 'hidden_problems') return { kind: 'hidden', count: Math.max(1, hiddenProblemsCount(err.details)) };
  if (err?.code === 'edit_conflict') {
    const by = (err.details as { paths?: { by?: { name?: string } | null }[] } | undefined)?.paths?.[0]?.by?.name;
    return { kind: 'conflict', by: by ?? null };
  }
  if (err?.code === 'warnings_unacknowledged') {
    const w = (err.details as { warnings?: { id: string; message: string; row?: string | null }[] } | undefined)?.warnings;
    if (w) return { kind: 'warnings', warnings: w };
  }
  return { kind: 'other' };
}
