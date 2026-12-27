/** One row of `GET /submissions/{id}/changes` (API_CONTRACT). Members' giving rows come from the server only; the app never makes one. */
export type FieldChange = {
  field_path: string;
  old_value: unknown;
  new_value: unknown;
  user: { id: number; name: string } | null;
  reason?: string | null;
  at: string;
};

export type RevisionLike = { action: string; created_at: string };

/** A change belongs to the edit revision written in the same moment (same request, a few seconds apart at most). */
const WINDOW_MS = 5_000;

/**
 * Sorts the field changes under the edit revision they were written with (L194.11). Returns, per revision index, its
 * changes in the server's order; changes that match no edit revision come back as `rest`, so none is lost.
 */
export function changesByRevision(revisions: RevisionLike[], changes: FieldChange[]): { byRevision: Record<number, FieldChange[]>; rest: FieldChange[] } {
  const byRevision: Record<number, FieldChange[]> = {};
  const rest: FieldChange[] = [];
  for (const c of changes) {
    const at = new Date(c.at).getTime();
    let best = -1;
    let bestGap = Infinity;
    revisions.forEach((r, i) => {
      if (r.action !== 'edit') return;
      const gap = Math.abs(new Date(r.created_at).getTime() - at);
      if (gap <= WINDOW_MS && gap < bestGap) { best = i; bestGap = gap; }
    });
    if (best >= 0) (byRevision[best] ??= []).push(c);
    else rest.push(c);
  }
  return { byRevision, rest };
}
